"""Koordinasi batch, runtime graph, dan pekerjaan latar belakang."""
from __future__ import annotations

from datetime import datetime, timezone
import logging
import threading
from concurrent.futures import Executor, Future, ThreadPoolExecutor
from dataclasses import dataclass, field
from typing import Any, Callable

from app.agent.graph import InboxGraph
from app.config import ConfigError
from app.contracts import (
    LLMUnavailableError,
    PlanItem as InboxPlanItem,
    ReviewDecision,
)
from app.gmail.auth import ReauthRequired, auth_status
from app.gmail.factory import GmailConfigError, gmail_backend
from app.privacy.contract import PlanSnapshot, RawThreadMeta, build_plan_snapshot
from app.privacy.redact import pii_map_for, redact, release_pii_map
from app.server.errors import AgentError
from app.server.schemas import ExecuteBatchRequest, ExecuteDecision

logger = logging.getLogger("agent.server.manager")

_PRE_EXECUTION_STATES = (
    "queued",
    "scanning",
    "classifying",
    "drafting",
    "awaiting_review",
)
# Aksi kontrak → aksi internal PlanItem untuk aksi pengganti tanpa draf.
_INTERNAL_ACTIONS = {"label_only": "keep", "archive": "archive", "trash": "trash"}
# Status yang sedang memakai token Gmail; memutus Gmail ditolak selama status ini.
_GMAIL_BUSY_STATES = ("queued", "scanning", "classifying", "drafting", "executing")


def _effective_action(decision: ExecuteDecision, planned_action: str) -> str:
    """Aksi yang benar-benar dijalankan: pilihan pengguna, atau usulan agen."""
    return decision.action or planned_action


def _decision_is_valid(decision: ExecuteDecision, planned_action: str) -> bool:
    fields = decision.model_fields_set
    if decision.decision != "approve":
        # Penolakan tidak membawa aksi, draf, atau konfirmasi apa pun.
        return not fields & {"edited_draft_body", "action", "also_archive"}
    action = _effective_action(decision, planned_action)
    if "edited_draft_body" in fields and action != "draft_reply":
        return False
    if "also_archive" in fields and decision.action != "draft_reply":
        return False
    # Draf yang tidak disusun agen harus ditulis pengguna (tidak boleh kosong).
    if (
        action == "draft_reply"
        and planned_action != "draft_reply"
        and not (decision.edited_draft_body or "").strip()
    ):
        return False
    return True


class BatchCancelled(Exception):
    """Batch dibatalkan atau kehilangan transisi status yang diharapkan."""


class InlineExecutor(Executor):
    """Executor sinkron untuk tes endpoint tanpa thread latar belakang."""

    def submit(self, fn: Callable[..., Any], /, *args: Any, **kwargs: Any) -> Future:
        future: Future = Future()
        if future.set_running_or_notify_cancel():
            try:
                result = fn(*args, **kwargs)
            except BaseException as exc:
                future.set_exception(exc)
            else:
                future.set_result(result)
        return future

    def shutdown(
        self, wait: bool = True, *, cancel_futures: bool = False
    ) -> None:
        del wait, cancel_futures
        return None


@dataclass
class _BatchRuntime:
    cancel: threading.Event = field(default_factory=threading.Event)
    graph: InboxGraph | None = None
    plan_snapshot: PlanSnapshot | None = None
    item_to_thread: dict[str, str] = field(default_factory=dict)
    thread_to_item: dict[str, str] = field(default_factory=dict)
    plan_by_item: dict[str, InboxPlanItem] = field(default_factory=dict)
    models: list[dict[str, Any]] = field(default_factory=list)
    # Status kegiatan untuk UI (kontrak bagian 5, field progress): nama langkah, hitungan,
    # dan waktu saja.
    progress: list[dict[str, Any]] = field(default_factory=list)
    fallback: dict[str, str] | None = None


class BatchManager:
    """Mengelola batch; isi email dan snapshot hanya tinggal di memori."""

    def __init__(
        self,
        registry: Any,
        llm_factory: Callable[..., Any],
        gmail_factory: Callable[..., Any],
        executor: Executor | None = None,
    ) -> None:
        self.registry = registry
        self.llm_factory = llm_factory
        self.gmail_factory = gmail_factory
        self.executor = (
            executor if executor is not None else ThreadPoolExecutor(max_workers=2)
        )
        self._runtimes: dict[str, _BatchRuntime] = {}
        self._lock = threading.RLock()

    def shutdown(self) -> None:
        self.executor.shutdown(wait=True)

    def start_batch(self, user_id: str, max_results: int) -> dict[str, str]:
        backend = self._gmail_backend()
        if backend == "gmail":
            try:
                status = auth_status(user_id)
            except ReauthRequired:
                raise AgentError(
                    503, "gmail_unavailable", "Gmail tidak tersedia."
                ) from None
            if status != "connected":
                raise AgentError(
                    409, "gmail_not_connected", "Gmail belum terhubung."
                )

        try:
            llm = self.llm_factory()
        except (ConfigError, LLMUnavailableError):
            raise AgentError(
                503, "llm_unavailable", "Layanan LLM tidak tersedia."
            ) from None

        batch_id = self.registry.create_batch(user_id, max_results)
        runtime = _BatchRuntime()
        with self._lock:
            self._runtimes[batch_id] = runtime
        try:
            self.executor.submit(
                self._run_start, batch_id, user_id, max_results, llm, runtime
            )
        except Exception as exc:
            self._log_failure(batch_id, exc)
            self._fail(batch_id, ("queued",))
            self._discard(batch_id)
            raise
        return {"batch_id": batch_id, "status": "queued"}

    def has_active_batch(self, user_id: str) -> bool:
        """Apakah user punya batch yang sedang membaca atau mengubah Gmail.

        Batch yang menunggu review tidak dihitung: belum ada akses Gmail yang berjalan,
        dan eksekusi setelah izin dicabut gagal dengan jelas. Laravel memblokir lebih
        ketat (semua batch aktif) dengan pesan untuk pengguna.
        """
        with self._lock:
            batch_ids = list(self._runtimes)
        for batch_id in batch_ids:
            record = self.registry.get(batch_id, user_id)
            if record is not None and record["status"] in _GMAIL_BUSY_STATES:
                return True
        return False

    def get_batch(self, batch_id: str, user_id: str) -> dict[str, Any]:
        record = self._require_owned(batch_id, user_id)
        status = record["status"]
        plan = None
        report = None
        models: list[dict[str, Any]] = []
        progress: dict[str, Any] | None = None
        with self._lock:
            runtime = self._runtimes.get(batch_id)
            if runtime is not None:
                models = list(runtime.models)
                if runtime.progress:
                    progress = {
                        "steps": [dict(step) for step in runtime.progress],
                        "fallback": dict(runtime.fallback) if runtime.fallback else None,
                    }
            if status == "awaiting_review" and runtime is not None:
                if runtime.plan_snapshot is not None:
                    plan = runtime.plan_snapshot.model_dump(mode="json")

        if status == "done" or (
            status == "failed" and self.registry.was_executing(batch_id)
        ):
            report = self.registry.build_report(batch_id)

        payload = {
            "batch_id": batch_id,
            "status": status,
            "filters": {"max_results": record["max_results"]},
            "plan": plan,
            "report": report,
        }
        if models:
            payload["models"] = models
        if progress is not None:
            payload["progress"] = progress
        return payload

    def _record_progress(
        self, runtime: _BatchRuntime, llm: Any, step: str, done: int, total: int
    ) -> None:
        now = datetime.now(timezone.utc).isoformat()
        with self._lock:
            last = runtime.progress[-1] if runtime.progress else None
            if last is not None and last["step"] == step:
                last["done"], last["total"] = done, total
            else:
                runtime.progress.append(
                    {"step": step, "done": done, "total": total, "at": now}
                )
            # Peralihan ke model cadangan dicatat sekali, saat pertama terlihat.
            if runtime.fallback is None:
                for model in getattr(llm, "used_models", []):
                    if model.get("fallback"):
                        runtime.fallback = {"provider": model["provider"], "at": now}
                        break

    def execute(
        self, batch_id: str, user_id: str, request: ExecuteBatchRequest
    ) -> dict[str, str]:
        record = self._require_owned(batch_id, user_id)
        item_actions = self.registry.get_item_actions(batch_id)
        decisions_by_item: dict[str, Any] = {}
        for decision in request.decisions:
            if decision.item_id not in item_actions:
                raise AgentError(422, "invalid_request", "Permintaan tidak valid.")
            if decision.item_id in decisions_by_item:
                raise AgentError(422, "invalid_request", "Permintaan tidak valid.")
            if not _decision_is_valid(decision, item_actions[decision.item_id]):
                raise AgentError(422, "invalid_request", "Permintaan tidak valid.")
            decisions_by_item[decision.item_id] = decision

        if record["status"] in {"executing", "done"}:
            return {"status": "executing"}
        if record["status"] != "awaiting_review":
            raise AgentError(409, "invalid_state", "Status batch tidak valid.")
        if request.plan_version != record["plan_version"]:
            raise AgentError(
                409, "plan_version_mismatch", "Versi rencana sudah berubah."
            )

        with self._lock:
            runtime = self._runtimes.get(batch_id)
        if runtime is None or runtime.graph is None:
            raise AgentError(409, "invalid_state", "Status batch tidak valid.")

        if not self.registry.transition(batch_id, ["awaiting_review"], "executing"):
            current = self.registry.get(batch_id, user_id)
            if current is not None and current["status"] in {"executing", "done"}:
                return {"status": "executing"}
            raise AgentError(409, "invalid_state", "Status batch tidak valid.")

        try:
            self.registry.save_decisions(
                batch_id,
                {
                    item_id: decision.decision
                    for item_id, decision in decisions_by_item.items()
                },
            )
            self.executor.submit(
                self._run_execute,
                batch_id,
                runtime,
                list(decisions_by_item.values()),
            )
        except Exception as exc:
            self._log_failure(batch_id, exc)
            self._fail(batch_id, ("executing",))
            self._discard(batch_id)
            raise
        return {"status": "executing"}

    def cancel(self, batch_id: str, user_id: str) -> dict[str, str]:
        record = self._require_owned(batch_id, user_id)
        if record["status"] == "cancelled":
            with self._lock:
                runtime = self._runtimes.get(batch_id)
                if runtime is not None:
                    runtime.cancel.set()
            self._discard(batch_id)
            return {"status": "cancelled"}
        if record["status"] not in _PRE_EXECUTION_STATES:
            raise AgentError(409, "invalid_state", "Status batch tidak valid.")
        if not self.registry.transition(
            batch_id, _PRE_EXECUTION_STATES, "cancelled"
        ):
            current = self.registry.get(batch_id, user_id)
            if current is not None and current["status"] == "cancelled":
                return {"status": "cancelled"}
            raise AgentError(409, "invalid_state", "Status batch tidak valid.")

        with self._lock:
            runtime = self._runtimes.get(batch_id)
            if runtime is not None:
                runtime.cancel.set()
        self._discard(batch_id)
        return {"status": "cancelled"}

    def require_owned(self, batch_id: str, user_id: str) -> dict[str, Any]:
        return self._require_owned(batch_id, user_id)

    def _require_owned(self, batch_id: str, user_id: str) -> dict[str, Any]:
        record = self.registry.get(batch_id, user_id)
        if record is None:
            raise AgentError(404, "batch_not_found", "Batch tidak ditemukan.")
        return record

    @staticmethod
    def _gmail_backend() -> str:
        try:
            backend = gmail_backend()
        except GmailConfigError:
            raise AgentError(
                503, "gmail_unavailable", "Gmail tidak tersedia."
            ) from None
        if backend not in {"mock", "gmail"}:
            raise AgentError(503, "gmail_unavailable", "Gmail tidak tersedia.")
        return backend

    def _run_start(
        self,
        batch_id: str,
        user_id: str,
        max_results: int,
        llm: Any,
        runtime: _BatchRuntime,
    ) -> None:
        try:
            gmail_client = self.gmail_factory(user_id=user_id)
            previous_stage = {"scanning": "queued", "classifying": "scanning",
                              "drafting": "classifying"}

            def on_stage(stage: str) -> None:
                if runtime.cancel.is_set():
                    raise BatchCancelled
                if not self.registry.transition(
                    batch_id, [previous_stage[stage]], stage
                ):
                    raise BatchCancelled

            def on_item_result(thread_id: str, result: dict[str, Any]) -> None:
                item_id = runtime.thread_to_item[thread_id]
                self.registry.record_item_result(
                    batch_id,
                    item_id,
                    result["status"],
                    result["labels"],
                    result["archived"],
                    result["draft_id"],
                    result["actions_ok"],
                    result["actions_failed"],
                    result.get("failures", []),
                )

            def on_progress(step: str, done: int, total: int) -> None:
                self._record_progress(runtime, llm, step, done, total)

            graph = InboxGraph(
                llm,
                gmail_client,
                on_stage=on_stage,
                on_item_result=on_item_result,
                on_progress=on_progress,
            )
            runtime.graph = graph
            plan = graph.start(batch_id, max_results)
            self._ensure_not_cancelled(runtime)
            runtime.models = list(getattr(llm, "used_models", []))

            raw_threads = {}
            for item in plan:
                self._ensure_not_cancelled(runtime)
                thread = gmail_client.get_thread(
                    thread_id=item.thread_id, max_messages=5
                )
                raw_threads[item.thread_id] = RawThreadMeta.model_validate(
                    {
                        "thread_id": item.thread_id,
                        "subject": thread.subject,
                        "from": thread.messages[0].from_,
                        "date": thread.messages[-1].date,
                        "attachments": thread.attachments,
                        "reply_to": thread.reply_to,
                    }
                )

            snapshot = build_plan_snapshot(
                [item.model_dump() for item in plan],
                raw_threads,
                pii_map_for(batch_id),
                plan_version=1,
            )
            self._ensure_not_cancelled(runtime)
            by_thread = {item.thread_id: item for item in plan}
            runtime.plan_snapshot = snapshot
            runtime.item_to_thread = {
                item.item_id: item.thread_id for item in snapshot.items
            }
            runtime.thread_to_item = {
                item.thread_id: item.item_id for item in snapshot.items
            }
            runtime.plan_by_item = {
                item.item_id: by_thread[item.thread_id] for item in snapshot.items
            }
            self.registry.set_plan(
                batch_id,
                [item.item_id for item in snapshot.items],
                1,
                item_actions={
                    item.item_id: item.action for item in snapshot.items
                },
            )
            self._ensure_not_cancelled(runtime)
            if not self.registry.transition(
                batch_id, ["drafting"], "awaiting_review"
            ):
                raise BatchCancelled
        except BatchCancelled:
            self._discard(batch_id)
        except Exception as exc:
            self._log_failure(batch_id, exc)
            self._fail(batch_id, ("queued", "scanning", "classifying", "drafting"))
            self._discard(batch_id)

    def _run_execute(
        self,
        batch_id: str,
        runtime: _BatchRuntime,
        decisions: list[ExecuteDecision],
    ) -> None:
        try:
            graph = runtime.graph
            if graph is None:
                raise RuntimeError("Graph batch tidak tersedia.")
            pii_map = pii_map_for(batch_id)
            internal_decisions: list[ReviewDecision] = []
            for decision in decisions:
                thread_id = runtime.item_to_thread[decision.item_id]
                plan_item = runtime.plan_by_item[decision.item_id]
                if decision.decision == "reject":
                    internal_decisions.append(
                        ReviewDecision(thread_id=thread_id, status="rejected")
                    )
                    continue
                plan_snapshot = runtime.plan_snapshot
                if plan_snapshot is None:
                    raise RuntimeError("Snapshot batch tidak tersedia.")
                snapshot_item = next(
                    item
                    for item in plan_snapshot.items
                    if item.item_id == decision.item_id
                )
                # Konfirmasi Sampah mengikuti aksi akhir, bukan usulan awal: usulan Sampah
                # yang diganti arsip tidak butuh konfirmasi, dan sebaliknya.
                action = _effective_action(decision, snapshot_item.action)
                is_trash = action == "trash"
                if is_trash and not decision.confirmed_trash:
                    continue
                confirmed_trash = bool(is_trash and decision.confirmed_trash)
                if decision.action is None and decision.edited_draft_body is None:
                    internal_decisions.append(
                        ReviewDecision(
                            thread_id=thread_id,
                            status="approved",
                            confirmed_trash=confirmed_trash,
                        )
                    )
                    continue
                if decision.action is None:
                    # Hanya isi draf yang diubah; aksi usulan (termasuk arsip) tetap.
                    update = {
                        "draft_body": redact(decision.edited_draft_body, pii_map),
                        "needs_reply": True,
                    }
                elif action == "draft_reply":
                    body = (
                        redact(decision.edited_draft_body, pii_map)
                        if decision.edited_draft_body is not None
                        else plan_item.draft_body
                    )
                    update = {
                        "action": "archive" if decision.also_archive else "keep",
                        "draft_body": body,
                        "needs_reply": True,
                    }
                else:
                    update = {
                        "action": _INTERNAL_ACTIONS[action],
                        "draft_body": None,
                        "needs_reply": False,
                    }
                edited = InboxPlanItem.model_validate(
                    plan_item.model_copy(update=update).model_dump()
                )
                internal_decisions.append(
                    ReviewDecision(
                        thread_id=thread_id,
                        status="edited",
                        edited=edited,
                        confirmed_trash=confirmed_trash,
                    )
                )

            graph.resume(batch_id, internal_decisions)
            if not self.registry.transition(batch_id, ["executing"], "done"):
                self._discard(batch_id)
                return
            self._discard(batch_id)
        except Exception as exc:
            self._log_failure(batch_id, exc)
            self._fail(batch_id, ("executing",))
            self._discard(batch_id)

    @staticmethod
    def _ensure_not_cancelled(runtime: _BatchRuntime) -> None:
        if runtime.cancel.is_set():
            raise BatchCancelled

    def _fail(self, batch_id: str, from_statuses: tuple[str, ...]) -> None:
        try:
            self.registry.transition(batch_id, from_statuses, "failed")
        except Exception as exc:
            self._log_failure(batch_id, exc)

    @staticmethod
    def _log_failure(batch_id: str, exc: Exception) -> None:
        logger.warning("Batch %s gagal (%s).", batch_id, type(exc).__name__)

    def _discard(self, batch_id: str) -> None:
        release_pii_map(batch_id)
        with self._lock:
            self._runtimes.pop(batch_id, None)
