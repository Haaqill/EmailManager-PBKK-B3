"""Workflow LangGraph batch (A).

fetch → classify → draft → build_plan → [berhenti] → review → execute → summarize

- LLM tidak memanggil tool Gmail; semua tool lewat dispatcher dari node.
- Graph berhenti sebelum `review` (interrupt_before; langgraph 0.2.45 belum
  punya interrupt()/Command). UI membaca plan, lalu resume(decisions).
- State hanya berisi data teredaksi; PiiMap diambil lewat pii_map_for(batch_id)
  dan dibebaskan di report.
- Fatal (FatalToolError, LLMUnavailableError) diteruskan ke pemanggil.
"""
from __future__ import annotations

import json
import logging
import re
from typing import Any, Callable

from langgraph.checkpoint.memory import MemorySaver
from langgraph.graph import END, START, StateGraph
from pydantic import BaseModel
from pydantic import ValidationError as PydanticValidationError

from app.agent.dispatcher import dispatch
from app.agent.prompts import (
    SUBMIT_CLASSIFICATION_TOOL,
    SUBMIT_DRAFT_TOOL,
    SYSTEM_CLASSIFY,
    SYSTEM_DRAFT,
    ClassificationOutput,
    DraftOutput,
    build_thread_message,
)
from app.agent.state import InboxState
from app.contracts import (
    ActionRecord,
    LLMClient,
    LLMOutputError,
    PlanItem,
    ReviewDecision,
    ToolResult,
    ToolContext,
)
from app.gmail.tools import register_all_tools
from app.privacy.redact import pii_map_for, release_pii_map

READ_TOOLS = {"scan_emails", "fetch_thread"}
WRITE_TOOLS = {"label_thread", "archive_thread", "create_draft_reply"}
# Hanya diizinkan di node execute, dan hanya dipanggil untuk item trash yang dikonfirmasi.
TRASH_TOOL = "trash_thread"
MAX_BATCH = 10
MAX_CORRECTIONS = 2
# Field hasil per item → nama langkah yang dilaporkan saat aksi itu gagal.
_FAILURE_STEPS = {
    "labels": "label",
    "archived": "archive",
    "trashed": "trash",
    "draft_id": "draft",
}

logger = logging.getLogger("gmail_agent.graph")


class InboxGraph:
    """Workflow satu batch. Satu batch = satu thread_id checkpointer (batch_id)."""

    def __init__(
        self,
        llm: LLMClient,
        gmail_client: Any,
        *,
        checkpointer: Any = None,
        on_stage: Callable[[str], None] | None = None,
        on_item_result: Callable[[str, dict[str, Any]], None] | None = None,
        on_progress: Callable[[str, int, int], None] | None = None,
    ) -> None:
        self.llm = llm
        self.gmail_client = gmail_client
        self.on_stage = on_stage
        self.on_item_result = on_item_result
        # Kemajuan per langkah untuk UI: hanya nama langkah dan hitungan x dari N,
        # tanpa thread_id, subjek, atau isi email.
        self.on_progress = on_progress
        register_all_tools()

        g = StateGraph(InboxState)
        # Nama node tidak boleh sama dengan key state (plan, report).
        for name, fn in (("fetch", self._fetch), ("classify", self._classify),
                         ("draft", self._draft), ("build_plan", self._plan),
                         ("review", self._review), ("execute", self._execute),
                         ("summarize", self._report)):
            g.add_node(name, fn)
        g.add_edge(START, "fetch")
        g.add_edge("fetch", "classify")
        g.add_edge("classify", "draft")
        g.add_edge("draft", "build_plan")
        g.add_edge("build_plan", "review")
        g.add_edge("review", "execute")
        g.add_edge("execute", "summarize")
        g.add_edge("summarize", END)
        self.graph = g.compile(
            checkpointer=checkpointer or MemorySaver(), interrupt_before=["review"]
        )

    # ------------------------------------------------------------ API untuk UI
    def start(self, batch_id: str, batch_size: int = MAX_BATCH) -> list[PlanItem]:
        """Jalankan sampai berhenti di review. Kembalikan plan (teks teredaksi)."""
        size = max(1, min(batch_size, MAX_BATCH))
        self.graph.invoke(
            {"batch_id": batch_id, "batch_size": size, "errors": [], "action_history": []},
            self._config(batch_id),
        )
        return self.get_plan(batch_id)

    def get_plan(self, batch_id: str) -> list[PlanItem]:
        values = self.graph.get_state(self._config(batch_id)).values
        return [PlanItem(**p) for p in values.get("plan", [])]

    def get_errors(self, batch_id: str) -> list[dict]:
        return list(self.graph.get_state(self._config(batch_id)).values.get("errors", []))

    def resume(self, batch_id: str, decisions: list[ReviewDecision]) -> dict:
        """Lanjutkan dari review dengan keputusan pengguna. Kembalikan report."""
        config = self._config(batch_id)
        self.graph.update_state(config, {"decisions": [d.model_dump() for d in decisions]})
        final = self.graph.invoke(None, config)
        return final["report"]

    @staticmethod
    def _config(batch_id: str) -> dict:
        return {"configurable": {"thread_id": batch_id}}

    def _ctx(self, batch_id: str, allowed: set[str]) -> ToolContext:
        return ToolContext(
            batch_id=batch_id,
            pii_map=pii_map_for(batch_id),
            allowed_tools=set(allowed),
            gmail_client=self.gmail_client,
        )

    def _progress(self, step: str, done: int, total: int) -> None:
        if self.on_progress:
            self.on_progress(step, done, total)

    # ------------------------------------------------------------ node
    def _fetch(self, state: InboxState) -> dict:
        if self.on_stage:
            self.on_stage("scanning")
        ctx = self._ctx(state["batch_id"], READ_TOOLS)
        errors = list(state.get("errors", []))
        scan = dispatch("scan_emails", {"max_results": state["batch_size"]}, ctx)
        if not scan.ok:
            errors.append(_err("", "fetch", scan.message))
            return {"threads": [], "errors": errors}

        threads = []
        total = len(scan.data.threads)
        self._progress("scan", 0, total)
        for index, summary in enumerate(scan.data.threads, start=1):
            res = dispatch("fetch_thread", {"thread_id": summary.thread_id}, ctx)
            self._progress("scan", index, total)
            if res.ok:
                threads.append(res.data.thread.model_dump(by_alias=True))
            else:
                errors.append(_err(summary.thread_id, "fetch", res.message))
        return {"threads": threads, "errors": errors}

    def _classify(self, state: InboxState) -> dict:
        if self.on_stage:
            self.on_stage("classifying")
        errors = list(state.get("errors", []))
        results = []
        confidence_missing = 0   # hanya jumlah; isi email tidak dicatat
        threads = state.get("threads", [])
        for index, thread in enumerate(threads, start=1):
            self._progress("classify", index, len(threads))
            out = self._ask(SYSTEM_CLASSIFY, thread, SUBMIT_CLASSIFICATION_TOOL,
                            ClassificationOutput, "classify", errors)
            if out is not None:
                confidence_missing += out.confidence is None
                results.append(out.model_dump())
        return {"classifications": results, "errors": errors,
                "confidence_missing": confidence_missing}

    def _draft(self, state: InboxState) -> dict:
        if self.on_stage:
            self.on_stage("drafting")
        errors = list(state.get("errors", []))
        by_id = {t["thread_id"]: t for t in state.get("threads", [])}
        drafts = {}
        perlu = [c for c in state.get("classifications", []) if c["needs_reply"]]
        for index, c in enumerate(perlu, start=1):
            self._progress("draft", index, len(perlu))
            out = self._ask(SYSTEM_DRAFT, by_id[c["thread_id"]], SUBMIT_DRAFT_TOOL,
                            DraftOutput, "draft", errors)
            if out is not None:
                drafts[c["thread_id"]] = out.body
        return {"drafts": drafts, "errors": errors}

    def _plan(self, state: InboxState) -> dict:
        self._progress("plan", 0, 0)
        errors = list(state.get("errors", []))
        drafts = state.get("drafts", {})
        plan = []
        for c in state.get("classifications", []):
            body = drafts.get(c["thread_id"])
            item = {**c, "draft_body": body, "needs_reply": c["needs_reply"] and body is not None}
            try:
                plan.append(PlanItem(**item).model_dump())
            except PydanticValidationError as exc:
                errors.append(_err(c["thread_id"], "plan", _short(exc)))
        return {"plan": plan, "errors": errors}

    def _review(self, state: InboxState) -> dict:
        """Normalisasi keputusan: thread tanpa keputusan dianggap rejected."""
        errors = list(state.get("errors", []))
        plan_ids = [p["thread_id"] for p in state.get("plan", [])]
        given: dict[str, dict] = {}
        for raw in state.get("decisions") or []:
            try:
                d = ReviewDecision(**raw)
            except PydanticValidationError as exc:
                errors.append(_err(str(raw.get("thread_id", "")), "review", _short(exc)))
                continue
            if d.thread_id not in plan_ids:
                errors.append(_err(d.thread_id, "review", "thread_id tidak ada di plan"))
                continue
            given[d.thread_id] = d.model_dump()
        decisions = [
            given.get(tid, ReviewDecision(thread_id=tid, status="rejected").model_dump())
            for tid in plan_ids
        ]
        return {"decisions": decisions, "errors": errors}

    def _execute(self, state: InboxState) -> dict:
        ctx = self._ctx(state["batch_id"], WRITE_TOOLS | {TRASH_TOOL})
        plan = {p["thread_id"]: p for p in state.get("plan", [])}
        history = list(state.get("action_history", []))

        def run(tid: str, tool: str, args: dict) -> ToolResult[Any]:
            res = dispatch(tool, {"thread_id": tid, **args}, ctx)
            history.append(ActionRecord(thread_id=tid, tool=tool, ok=res.ok,
                                        error_code=res.error_code).model_dump())
            return res

        dijalankan = [d for d in state.get("decisions", []) if d["status"] != "rejected"]
        for index, d in enumerate(dijalankan, start=1):
            self._progress("execute", index, len(dijalankan))
            item = d["edited"] if d["status"] == "edited" else plan[d["thread_id"]]
            tid = d["thread_id"]
            hasil = {
                "status": "skipped",
                "labels": [],
                "archived": False,
                "draft_id": None,
                "trashed": False,
                "actions_ok": 0,
                "actions_failed": 0,
                # Alasan gagal per langkah: hanya nama langkah dan ErrorCode, tanpa pesan
                # galat atau isi email, agar aman dikirim ke Laravel.
                "failures": [],
            }
            is_trash = item["action"] == "trash"
            # Trash tanpa konfirmasi eksplisit tidak menyentuh Gmail sama sekali.
            if not is_trash or d.get("confirmed_trash"):
                hasil["status"] = "ok"

                def catat(
                    tool_result: ToolResult[Any], field: str, target: str
                ) -> None:
                    if tool_result.ok:
                        hasil["actions_ok"] += 1
                        if tool_result.data is not None:
                            hasil[target] = getattr(tool_result.data, field)
                    else:
                        hasil["actions_failed"] += 1
                        hasil["status"] = "failed"
                        hasil["failures"].append(
                            {
                                "step": _FAILURE_STEPS[target],
                                "code": tool_result.error_code.value
                                if tool_result.error_code
                                else "internal",
                            }
                        )

                label_result = run(
                    tid,
                    "label_thread",
                    {
                        "category": item["category"],
                        "priority": item["priority"],
                        "reason": item["reason"],
                    },
                )
                catat(label_result, "applied", "labels")
                if item["action"] == "archive":
                    archive_result = run(tid, "archive_thread", {})
                    catat(archive_result, "archived", "archived")
                if is_trash:
                    trash_result = run(tid, TRASH_TOOL, {})
                    catat(trash_result, "trashed", "trashed")
                if item.get("draft_body") and not is_trash:
                    draft_result = run(
                        tid, "create_draft_reply", {"body": item["draft_body"]}
                    )
                    catat(draft_result, "draft_id", "draft_id")
            if self.on_item_result:
                self.on_item_result(tid, hasil)
        return {"action_history": history}

    def _report(self, state: InboxState) -> dict:
        decisions = state.get("decisions", [])
        history = state.get("action_history", [])
        per_tool: dict[str, dict[str, int]] = {}
        for rec in history:
            stat = per_tool.setdefault(rec["tool"], {"ok": 0, "gagal": 0})
            stat["ok" if rec["ok"] else "gagal"] += 1
        report = {
            "batch_id": state["batch_id"],
            "threads": len(state.get("threads", [])),
            "planned": len(state.get("plan", [])),
            "approved": sum(d["status"] in ("approved", "edited") for d in decisions),
            "rejected": sum(d["status"] == "rejected" for d in decisions),
            "actions_ok": sum(r["ok"] for r in history),
            "actions_failed": sum(not r["ok"] for r in history),
            "per_tool": per_tool,
            "failed": [r for r in history if not r["ok"]],
            # klasifikasi tanpa confidence yang valid (hilang atau tidak dikenal)
            "confidence_missing": state.get("confidence_missing", 0),
            "errors": list(state.get("errors", [])),
        }
        release_pii_map(state["batch_id"])
        return {"report": report}

    # ------------------------------------------------------------ LLM
    def _ask(self, system: str, thread: dict, tool: dict, model: type[BaseModel],
             stage: str, errors: list[dict]) -> BaseModel | None:
        """Satu keluaran tool tervalidasi Pydantic, dengan koreksi maks 2 kali.

        thread_id dipaksa sama dengan thread yang diproses. LLMOutputError dan
        validasi yang tetap gagal dicatat di errors; thread dilewati.
        """
        tid = thread["thread_id"]
        name = tool["function"]["name"]
        # Instruksi eksplisit di akhir pesan user: tanpa ini isi email (data) adalah satu-satunya
        # konten user, dan model bisa menjawab/menanggapi email alih-alih memanggil tool.
        task = f"\n\nTugasmu sekarang: panggil tool {name} untuk thread_id {tid}. Jangan jawab dengan teks."
        messages = [{"role": "system", "content": system},
                    {"role": "user", "content": build_thread_message(thread) + task}]
        problem = ""
        for attempt in range(MAX_CORRECTIONS + 1):
            try:
                resp = self.llm.call_llm(messages, tools=[tool])
            except LLMOutputError as exc:
                errors.append(_err(tid, stage, str(exc)))
                return None
            call = next((c for c in resp.tool_calls if _same_tool(c.name, name)), None)
            if call is None:
                logger.warning(
                    "LLM tidak memanggil tool keluaran yang diwajibkan",
                    extra={
                        "thread_id": tid,
                        "stage": stage,
                        "attempt": attempt,
                        "expected_tool": name,
                        "response_tool_names": [c.name for c in resp.tool_calls],
                    },
                )
                problem = _not_called_message(name, resp)
                messages += [{"role": "assistant", "content": resp.content or ""},
                             {"role": "user", "content": f"{problem}. Panggil {name}."}]
            else:
                try:
                    return model(**{**call.arguments, "thread_id": tid})
                except PydanticValidationError as exc:
                    problem = _short(exc)
                    messages += [
                        {"role": "assistant", "content": resp.content, "tool_calls": [{
                            "id": call.id, "type": "function",
                            "function": {"name": name, "arguments": json.dumps(call.arguments)},
                        }]},
                        {"role": "tool", "tool_call_id": call.id,
                         "content": f"Argumen tidak valid: {problem}. Perbaiki dan panggil {name} lagi."},
                    ]
        errors.append(_err(tid, stage, f"keluaran tetap tidak valid setelah {MAX_CORRECTIONS} koreksi: {problem}"))
        return None


def _norm_tool_name(raw: str) -> str:
    """`functions.submit_x`, `default_api:submit_x`, `submit_x:0`, ` Submit_X ` -> `submit_x`."""
    name = re.sub(r":\d+$", "", (raw or "").strip().lower())
    return re.split(r"[.:/]", name)[-1]


def _same_tool(got: str, expected: str) -> bool:
    return _norm_tool_name(got) == _norm_tool_name(expected)


def _not_called_message(name: str, resp: Any) -> str:
    """Pesan diagnostik: apa yang sebenarnya dikembalikan LLM (tanpa membocorkan isi panjang)."""
    called = [c.name for c in resp.tool_calls]
    text = (resp.content or "").strip().replace("\n", " ")[:80]
    if called:
        return f"tool {name} tidak dipanggil (LLM memanggil: {called})"
    return f"tool {name} tidak dipanggil (LLM hanya membalas teks: {text!r})"


def _err(thread_id: str, stage: str, message: str | None) -> dict:
    return {"thread_id": thread_id, "stage": stage, "message": message or ""}


def _short(exc: PydanticValidationError) -> str:
    return "; ".join(f"{'.'.join(map(str, e['loc']))}: {e['msg']}" for e in exc.errors())[:300]
