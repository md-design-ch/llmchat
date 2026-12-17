import asyncio
import base64
import hashlib
import importlib
import time
from urllib.parse import parse_qs, urlsplit

import pytest
from starlette.testclient import TestClient

from app.auth import BooksOAuthProvider, Store, sign_ticket, verify_ticket


@pytest.fixture
def server(tmp_path, monkeypatch):
    monkeypatch.setenv("MCP_PUBLIC_URL", "https://books.example.test/book-tools")
    monkeypatch.setenv("MCP_CHAT_URL", "https://books.example.test/chat")
    monkeypatch.setenv("MCP_SHARED_SECRET", "test-secret-" * 4)
    monkeypatch.setenv("MCP_STATE_PATH", str(tmp_path / "oauth.sqlite"))
    monkeypatch.setenv("DATABASE_URL", "postgresql://unused")
    from app import server
    return importlib.reload(server)


def run(coroutine):
    return asyncio.run(coroutine)


def register(client):
    response = client.post("/register", json={
        "client_name": "Test Agent", "redirect_uris": ["https://agent.example/callback"],
        "token_endpoint_auth_method": "none", "grant_types": ["authorization_code", "refresh_token"],
        "response_types": ["code"], "scope": "books:read offline_access",
    })
    assert response.status_code == 201, response.text
    return response.json()["client_id"]


def authorize(server, client, client_id, approved=True):
    verifier = "a" * 64
    challenge = base64.urlsafe_b64encode(hashlib.sha256(verifier.encode()).digest()).decode().rstrip("=")
    response = client.get("/authorize", params={
        "client_id": client_id, "redirect_uri": "https://agent.example/callback",
        "response_type": "code", "scope": "books:read offline_access", "state": "test-state",
        "code_challenge": challenge, "code_challenge_method": "S256", "resource": server.provider.resource,
    }, follow_redirects=False)
    assert response.status_code == 302, response.text
    ticket = parse_qs(urlsplit(response.headers["location"]).query)["ticket"][0]
    consent = verify_ticket(ticket, server.provider.secret, "consent")
    approval = sign_ticket({"purpose": "approval", "request_id": consent["request_id"],
                            "user_id": 7, "approved": approved, "exp": int(time.time()) + 60}, server.provider.secret)
    response = client.get("/approve", params={"ticket": approval}, follow_redirects=False)
    assert response.status_code == 303
    result = parse_qs(urlsplit(response.headers["location"]).query)
    assert result["state"] == ["test-state"]
    assert client.get("/approve", params={"ticket": approval}, follow_redirects=False).status_code == 400
    return result, verifier


def test_oauth_pkce_rotation_replay_and_revocation(server):
    with TestClient(server.app, base_url="https://books.example.test") as client:
        metadata = client.get("/.well-known/oauth-authorization-server").json()
        assert metadata["token_endpoint"] == "https://books.example.test/book-tools/token"
        assert "S256" in metadata["code_challenge_methods_supported"]
        assert "offline_access" in metadata["scopes_supported"]
        resource_metadata = client.get("/.well-known/oauth-protected-resource/book-tools/mcp")
        assert resource_metadata.status_code == 200
        assert resource_metadata.json()["resource"] == server.provider.resource
        response = client.post("/mcp", json={"jsonrpc": "2.0", "id": 1, "method": "tools/list"})
        assert response.status_code == 401
        assert "oauth-protected-resource/book-tools/mcp" in response.headers["www-authenticate"]
        client_id = register(client)
        result, verifier = authorize(server, client, client_id)
        data = {"client_id": client_id, "grant_type": "authorization_code", "code": result["code"][0],
                "redirect_uri": "https://agent.example/callback", "code_verifier": "wrong" * 13}
        assert client.post("/token", data=data).status_code == 400
        data["code_verifier"] = verifier
        assert client.post("/token", data={**data, "resource": "https://other.example/mcp"}).status_code == 400
        response = client.post("/token", data=data)
        assert response.status_code == 200, response.text
        tokens = response.json()
        assert client.post("/token", data=data).status_code == 400
        token = run(server.provider.load_access_token(tokens["access_token"]))
        assert token.subject == "7" and token.resource == server.provider.resource
        response = client.post("/mcp", headers={"Authorization": "Bearer " + tokens["access_token"],
                                                "Accept": "application/json, text/event-stream"},
                               json={"jsonrpc": "2.0", "id": 1, "method": "tools/list"})
        assert response.status_code == 200, response.text
        assert len(response.json()["result"]["tools"]) == 5
        # Tokens survive service restart; tokens are stored by digest, not plaintext.
        restarted = BooksOAuthProvider(Store(server.provider.store.path), server.PUBLIC_URL, server.CHAT_URL, server.provider.secret)
        assert run(restarted.load_access_token(tokens["access_token"])).subject == "7"
        with server.provider.store.connect() as db:
            assert tokens["access_token"] not in str(db.execute("SELECT * FROM records").fetchall())
        refresh = {"client_id": client_id, "grant_type": "refresh_token", "refresh_token": tokens["refresh_token"]}
        renewed = client.post("/token", data=refresh)
        assert renewed.status_code == 200, renewed.text
        assert run(server.provider.load_access_token(tokens["access_token"])) is None
        # Replay of the consumed refresh token revokes its whole connection.
        assert client.post("/token", data=refresh).status_code == 400
        assert run(server.provider.load_access_token(renewed.json()["access_token"])) is None
        result, verifier = authorize(server, client, client_id)
        data.update(code=result["code"][0], code_verifier=verifier)
        tokens = client.post("/token", data=data).json()
        assert client.post("/revoke", data={"client_id": client_id, "token": tokens["refresh_token"]}).status_code == 200
        assert run(server.provider.load_access_token(tokens["access_token"])) is None


def test_deny_tampering_expiry_and_registration(server):
    with TestClient(server.app, base_url="https://books.example.test") as client:
        client_id = register(client)
        result, _ = authorize(server, client, client_id, approved=False)
        assert result["error"] == ["access_denied"]
        assert client.get("/approve", params={"ticket": "forged.signature"}).status_code == 400
        for uri in ["http://evil.example/callback", "javascript:alert(1)", "https://agent.example/cb#fragment"]:
            assert client.post("/register", json={"redirect_uris": [uri]}).status_code == 400
    ticket = sign_ticket({"purpose": "approval", "exp": int(time.time()) - 1}, server.provider.secret)
    with pytest.raises(ValueError):
        verify_ticket(ticket, server.provider.secret, "approval")


def test_tools_are_authenticated_and_read_only(server):
    with pytest.raises(ValueError, match="Authentication required"):
        server.current_user_id()
    tools = run(server.mcp.list_tools())
    assert {tool.name for tool in tools} == {"list_categories", "list_books", "get_book_outline", "search", "fetch"}
    for tool in tools:
        assert tool.annotations.readOnlyHint
        assert "user_id" not in tool.inputSchema["properties"]


def test_foreign_book_never_falls_back_to_other_books(server, monkeypatch):
    class EmptyDB:
        def __enter__(self): return self
        def __exit__(self, *args): pass
        def execute(self, query, params):
            assert "owner_id=%s" in query and params == (42, 7)
            return self
        def fetchone(self): return None
    monkeypatch.setattr(server, "current_user_id", lambda: 7)
    monkeypatch.setattr(server, "database", EmptyDB)
    with pytest.raises(ValueError, match="Book unavailable"):
        server.search("anything", document_id=42)
    with pytest.raises(ValueError, match="Book unavailable"):
        server.fetch("book:42:pages:1-2")


def test_fetch_pagination_reports_incomplete_content(server, monkeypatch):
    class DB:
        def __enter__(self): return self
        def __exit__(self, *args): pass
        def execute(self, query, params): return self
        def fetchall(self):
            return [{"page": 1, "kind": "text", "content": "a" * 40000},
                    {"page": 2, "kind": "text", "content": "b" * 40000}]
    monkeypatch.setattr(server, "current_user_id", lambda: 7)
    monkeypatch.setattr(server, "database", DB)
    monkeypatch.setattr(server, "owned_book", lambda *args: {"id": 42, "title": "Test"})
    result = server.fetch("book:42:pages:1-2")
    assert len(result["pages"]) == 1 and result["incomplete"]
    assert result["next_id"] == "book:42:pages:2-2"
    assert not server.fetch(result["next_id"])["incomplete"]


class RecordingDB:
    """Answers queries in order and records them, so tests can check ownership scoping."""
    def __init__(self, answers):
        self.answers, self.queries = list(answers), []
    def __call__(self): return self
    def __enter__(self): return self
    def __exit__(self, *args): pass
    def execute(self, query, params):
        self.queries.append((query, params))
        self.current = self.answers.pop(0)
        return self
    def fetchone(self): return self.current
    def fetchall(self): return self.current


def test_unknown_or_foreign_category_is_rejected(server, monkeypatch):
    db = RecordingDB([None])
    monkeypatch.setattr(server, "current_user_id", lambda: 7)
    monkeypatch.setattr(server, "database", db)
    with pytest.raises(ValueError, match="Unknown category"):
        server.list_books(category="Statistics")
    query, params = db.queries[0]
    assert "owner_id=%s" in query and params[0] == 7


def test_search_is_scoped_to_the_category_books(server, monkeypatch):
    db = RecordingDB([{"id": 3, "name": "Statistics"}, [{"id": 11}, {"id": 12}],
                      {"id": 12, "title": "Stats book"}])
    sent = {}

    class Client:
        def __init__(self, **kwargs): pass
        def __enter__(self): return self
        def __exit__(self, *args): pass
        def post(self, url, json):
            sent.update(json)
            class R:
                def raise_for_status(self): pass
                def json(self): return {"results": [{"document_id": 12, "page": 4, "content": "mean"}]}
            return R()

    monkeypatch.setattr(server, "current_user_id", lambda: 7)
    monkeypatch.setattr(server, "database", db)
    monkeypatch.setattr(server.httpx, "Client", Client)
    result = server.search("average", category="statistics")
    assert sent["document_ids"] == [11, 12] and sent["user_id"] == 7
    assert result["results"][0]["id"] == "book:12:pages:4-4"
    assert db.queries[1][1] == (3, 7)


def test_search_in_empty_category_returns_nothing_without_searching_everything(server, monkeypatch):
    db = RecordingDB([{"id": 3, "name": "Statistics"}, []])
    monkeypatch.setattr(server, "current_user_id", lambda: 7)
    monkeypatch.setattr(server, "database", db)
    monkeypatch.setattr(server.httpx, "Client", lambda **kwargs: pytest.fail("RAG must not be called"))
    result = server.search("average", category="Statistics")
    assert result["results"] == [] and "no indexed books" in result["note"]
