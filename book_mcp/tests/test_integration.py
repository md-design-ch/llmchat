"""Opt-in, read-only checks against a running stack; never print book text or credentials."""
import importlib
import os
import secrets

import pytest
from starlette.testclient import TestClient


@pytest.mark.skipif(os.getenv("MCP_INTEGRATION") != "1", reason="requires a running RAG/database stack")
def test_real_library_search_and_pages(tmp_path, monkeypatch):
    monkeypatch.setenv("MCP_PUBLIC_URL", "https://books.example.test/book-tools")
    monkeypatch.setenv("MCP_CHAT_URL", "https://books.example.test/chat")
    monkeypatch.setenv("MCP_SHARED_SECRET", secrets.token_hex(32))
    monkeypatch.setenv("MCP_STATE_PATH", str(tmp_path / "oauth.sqlite"))
    from app import server
    server = importlib.reload(server)
    with server.database() as db:
        account = db.execute("SELECT owner_id FROM document WHERE status='ready' ORDER BY id LIMIT 1").fetchone()
    assert account, "An indexed book is required for this check"
    with server.provider.store.connect() as db:
        token = server.provider.issue(db, "integration-test", str(account["owner_id"]), ["books:read"], "test")
    with TestClient(server.app, base_url="https://books.example.test") as client:
        def call(name, arguments):
            response = client.post("/mcp", headers={"Authorization": "Bearer " + token.access_token,
                                                    "MCP-Protocol-Version": "2025-06-18",
                                                    "Accept": "application/json, text/event-stream"},
                                   json={"jsonrpc": "2.0", "id": 1, "method": "tools/call",
                                         "params": {"name": name, "arguments": arguments}})
            assert response.status_code == 200
            result = response.json()["result"]
            assert not result.get("isError"), "MCP tool failed"
            return result["structuredContent"]
        books = call("list_books", {})["books"]
        assert books
        book = books[0]
        outline = call("get_book_outline", {"document_id": book["id"]})
        assert outline["book"]["id"] == book["id"]
        results = call("search", {"query": book["title"], "document_id": book["id"]})["results"]
        assert results
        pages = call("fetch", {"id": results[0]["id"]})
        assert pages["pages"] and pages["pages"][0]["text"]
