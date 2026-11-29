"""Sampah (trash_thread): hanya untuk Spam, hanya dengan konfirmasi, tidak pernah hapus permanen."""
from __future__ import annotations

from pathlib import Path
from unittest.mock import MagicMock

import pytest
from fastapi.testclient import TestClient
from pydantic import ValidationError

from app.agent import dispatcher as d
from app.agent.graph import InboxGraph
from app.agent.prompts import ClassificationOutput, SYSTEM_CLASSIFY
from app.contracts import ErrorCode, ReviewDecision, ToolContext
from app.gmail.client import GmailAPIClient
from app.gmail.mock_client import MockGmailAPIClient
from app.gmail.tools import ALL_TOOLS_MVP, TRASH_TOOL, register_all_tools
from app.llm.mock import DatasetLLM
from app.privacy.contract import PlanSnapshot
from app.privacy.redact import pii_map_for
from tests.test_server_batches import _buat_app, _headers

DATASET = Path(__file__).resolve().parents[1] / "eval" / "dataset.json"
SPAM = "t006"


@pytest.fixture(autouse=True)
def _registry_bersih(monkeypatch):
    monkeypatch.setenv("GMAIL_BACKEND", "mock")
    d.clear_registry()
    register_all_tools()
    yield
    d.clear_registry()


def _labels(client: MockGmailAPIClient, thread_id: str) -> list[str]:
    return client._threads[thread_id].labels


# ------------------------------------------------------------------ klien dan tool
def test_mock_trash_memindahkan_ke_sampah():
    gmail = MockGmailAPIClient(DATASET)
    assert gmail.trash(thread_id=SPAM).trashed is True
    assert "TRASH" in _labels(gmail, SPAM) and "INBOX" not in _labels(gmail, SPAM)


def test_klien_asli_memakai_threads_trash_bukan_delete():
    service = MagicMock()
    client = GmailAPIClient.__new__(GmailAPIClient)
    client._service = service
    client._execute = lambda request: request

    assert client.trash(thread_id="abc").trashed is True
    service.users().threads().trash.assert_called_once_with(userId="me", id="abc")
    service.users().threads().delete.assert_not_called()


def _ctx(allowed: set[str]) -> ToolContext:
    return ToolContext(batch_id="b-trash-tool", pii_map=pii_map_for("b-trash-tool"),
                       allowed_tools=allowed, gmail_client=MockGmailAPIClient(DATASET))


def test_tool_trash_hanya_jika_diizinkan_konteks():
    ditolak = d.dispatch(TRASH_TOOL, {"thread_id": SPAM}, _ctx(set(ALL_TOOLS_MVP)))
    assert ditolak.ok is False and ditolak.error_code == ErrorCode.NOT_ALLOWED

    ok = d.dispatch(TRASH_TOOL, {"thread_id": SPAM}, _ctx({TRASH_TOOL}))
    assert ok.ok is True and ok.data.trashed is True

    hilang = d.dispatch(TRASH_TOOL, {"thread_id": "tidak-ada"}, _ctx({TRASH_TOOL}))
    assert hilang.ok is False and hilang.error_code == ErrorCode.NOT_FOUND


# ------------------------------------------------------------------ klasifikasi
BASE = dict(thread_id="t", summary="s", priority="Nanti", needs_reply=False, reason="r")


def test_trash_hanya_untuk_spam():
    assert ClassificationOutput(**BASE, category="Spam", action="trash").action == "trash"
    for category in ("Promosi", "Pengumuman", "Tugas"):
        with pytest.raises(ValidationError, match="trash hanya boleh untuk kategori Spam"):
            ClassificationOutput(**{**BASE, "category": category, "action": "trash"})


def test_rubrik_menyebut_trash_untuk_spam():
    aksi = SYSTEM_CLASSIFY.split("- action:", 1)[1].split("- needs_reply", 1)[0]
    assert "trash untuk Spam" in aksi and "selain Spam" in aksi


def test_konfirmasi_tidak_boleh_untuk_keputusan_ditolak():
    with pytest.raises(ValidationError):
        ReviewDecision(thread_id="t", status="rejected", confirmed_trash=True)


# ------------------------------------------------------------------ workflow
def test_graph_menjalankan_trash_hanya_dengan_konfirmasi():
    for confirmed, expected_trashed in ((False, False), (True, True)):
        gmail = MockGmailAPIClient(DATASET)
        results = {}
        graph = InboxGraph(DatasetLLM(str(DATASET)), gmail,
                           on_item_result=lambda tid, r: results.__setitem__(tid, r))
        batch = f"b-graph-{confirmed}"
        plan = graph.start(batch)
        spam = next(p for p in plan if p.thread_id == SPAM)
        assert spam.action == "trash"

        graph.resume(batch, [ReviewDecision(thread_id=SPAM, status="approved",
                                            confirmed_trash=confirmed)])

        assert ("TRASH" in _labels(gmail, SPAM)) is expected_trashed
        assert results[SPAM]["trashed"] is expected_trashed
        assert results[SPAM]["status"] == ("ok" if confirmed else "skipped")
        assert results[SPAM]["draft_id"] is None


# ------------------------------------------------------------------ server (kontrak 6g)
def _trash_item(client: TestClient, batch_id: str) -> str:
    payload = client.get(f"/v1/batches/{batch_id}", headers=_headers()).json()
    snapshot = PlanSnapshot.model_validate(payload["plan"])
    item = next(i for i in snapshot.items if i.action == "trash")
    assert item.requires_confirmation is True
    return item.item_id


@pytest.mark.parametrize("confirmed", [False, True])
def test_server_trash_butuh_confirmed_trash(tmp_path, confirmed):
    app, registry, klien = _buat_app(tmp_path / f"trash-{confirmed}.sqlite")
    try:
        with TestClient(app) as client:
            batch_id = client.post("/v1/batches", json={"filters": {"max_results": 10}},
                                   headers=_headers()).json()["batch_id"]
            item_id = _trash_item(client, batch_id)
            decision = {"item_id": item_id, "decision": "approve"}
            if confirmed:
                decision["confirmed_trash"] = True

            executed = client.post(f"/v1/batches/{batch_id}/execute",
                                   json={"plan_version": 1, "decisions": [decision]},
                                   headers=_headers())
            assert executed.status_code == 202

            done = client.get(f"/v1/batches/{batch_id}", headers=_headers()).json()
            result = next(r for r in done["report"]["results"] if r["item_id"] == item_id)
            gmail = klien[-1]
            assert ("TRASH" in _labels(gmail, SPAM)) is confirmed
            assert result["status"] == ("ok" if confirmed else "skipped")
    finally:
        registry.close()
