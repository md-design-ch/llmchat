"""Persistent OAuth provider. Symfony handles login and explicit, CSRF-protected consent."""
import base64
import hashlib
import hmac
import json
import os
import secrets
import sqlite3
import time
from pathlib import Path
from urllib.parse import urlencode, urlsplit

from mcp.server.auth.provider import (
    AccessToken, AuthorizationCode, AuthorizationParams, AuthorizeError,
    RefreshToken, RegistrationError, TokenError, construct_redirect_uri,
)
from mcp.shared.auth import OAuthClientInformationFull, OAuthToken


def sign_ticket(payload: dict, secret: str) -> str:
    body = base64.urlsafe_b64encode(json.dumps(payload, separators=(",", ":")).encode()).decode().rstrip("=")
    return body + "." + hmac.new(secret.encode(), body.encode(), hashlib.sha256).hexdigest()


def verify_ticket(ticket: str, secret: str, purpose: str) -> dict:
    try:
        body, signature = ticket.split(".")
        expected = hmac.new(secret.encode(), body.encode(), hashlib.sha256).hexdigest()
        if not hmac.compare_digest(signature, expected):
            raise ValueError()
        payload = json.loads(base64.urlsafe_b64decode(body + "=" * (-len(body) % 4)))
        if payload["purpose"] != purpose or not time.time() < payload["exp"] <= time.time() + 600:
            raise ValueError()
        return payload
    except (ValueError, KeyError, TypeError):
        raise ValueError("Invalid or expired authorization ticket") from None


class Store:
    def __init__(self, path: str):
        Path(path).parent.mkdir(parents=True, exist_ok=True)
        self.path = path
        with self.connect() as db:
            db.execute("PRAGMA journal_mode=WAL")
            db.execute("CREATE TABLE IF NOT EXISTS records (kind TEXT, key TEXT, data TEXT, expires REAL, family TEXT, PRIMARY KEY(kind,key))")
        os.chmod(path, 0o600)

    def connect(self):
        return sqlite3.connect(self.path, timeout=10)

    @staticmethod
    def key(value):
        return hashlib.sha256(value.encode()).hexdigest()

    def put(self, kind, key, data, expires, family=None, db=None):
        if db is None:
            with self.connect() as connection:
                return self.put(kind, key, data, expires, family, connection)
        db.execute("INSERT INTO records VALUES (?,?,?,?,?)", (kind, self.key(key), json.dumps(data), expires, family))

    def get(self, kind, key, db=None):
        if db is None:
            with self.connect() as connection:
                return self.get(kind, key, connection)
        row = db.execute("SELECT data,expires,family FROM records WHERE kind=? AND key=?", (kind, self.key(key))).fetchone()
        if row is None or row[1] <= time.time():
            return None
        return json.loads(row[0]), row[2]

    def take(self, kind, key, db):
        result = self.get(kind, key, db)
        if result:
            db.execute("DELETE FROM records WHERE kind=? AND key=?", (kind, self.key(key)))
        return result


class BooksOAuthProvider:
    def __init__(self, store: Store, public_url: str, chat_url: str, secret: str):
        if len(secret) < 32:
            raise ValueError("MCP_SHARED_SECRET must contain at least 32 characters")
        self.store, self.public_url, self.chat_url, self.secret = store, public_url, chat_url, secret
        self.resource = public_url + "/mcp"

    async def get_client(self, client_id):
        row = self.store.get("client", client_id)
        return OAuthClientInformationFull.model_validate(row[0]) if row else None

    async def register_client(self, client_info):
        for uri in client_info.redirect_uris:
            parsed = urlsplit(str(uri))
            if parsed.fragment or parsed.username or parsed.scheme not in ("http", "https") or (
                parsed.scheme == "http" and parsed.hostname not in ("localhost", "127.0.0.1", "::1")
            ):
                raise RegistrationError("invalid_redirect_uri", "Use HTTPS or loopback HTTP callbacks")
        # A bounded registration lifetime prevents abandoned registrations living forever.
        self.store.put("client", client_info.client_id, client_info.model_dump(mode="json"), time.time() + 365 * 86400)

    async def authorize(self, client, params: AuthorizationParams):
        if params.resource not in (None, self.resource):
            raise AuthorizeError("invalid_request", "Unknown resource")
        scopes = params.scopes or ["books:read"]
        if "books:read" not in scopes or not set(scopes) <= {"books:read", "offline_access"}:
            raise AuthorizeError("invalid_scope", "Request books:read and optionally offline_access")
        request_id = secrets.token_urlsafe(32)
        expires = int(time.time()) + 600
        self.store.put("pending", request_id, {"client_id": client.client_id, "params": params.model_dump(mode="json")}, expires)
        ticket = sign_ticket({"purpose": "consent", "request_id": request_id, "exp": expires,
                              "client_name": client.client_name or client.client_id,
                              "redirect_uri": str(params.redirect_uri)}, self.secret)
        return self.chat_url + "/mcp/authorize?" + urlencode({"ticket": ticket})

    def complete_consent(self, ticket):
        payload = verify_ticket(ticket, self.secret, "approval")
        user_id = payload.get("user_id")
        if not isinstance(user_id, int) or isinstance(user_id, bool) or user_id < 1:
            raise ValueError("Invalid account")
        with self.store.connect() as db:
            db.execute("BEGIN IMMEDIATE")
            pending = self.store.take("pending", payload["request_id"], db)
            if pending is None:
                raise ValueError("Authorization request expired or already used")
            data = pending[0]
            params = AuthorizationParams.model_validate(data["params"])
            if not payload.get("approved"):
                return construct_redirect_uri(str(params.redirect_uri), error="access_denied", state=params.state)
            code = secrets.token_urlsafe(32)
            authorization = AuthorizationCode(
                code=code, client_id=data["client_id"], scopes=params.scopes or ["books:read"],
                expires_at=time.time() + 120, code_challenge=params.code_challenge,
                redirect_uri=params.redirect_uri, redirect_uri_provided_explicitly=params.redirect_uri_provided_explicitly,
                resource=self.resource, subject=str(user_id),
            )
            self.store.put("code", code, authorization.model_dump(mode="json", exclude={"code"}), authorization.expires_at, db=db)
            return construct_redirect_uri(str(params.redirect_uri), code=code, state=params.state)

    async def load_authorization_code(self, client, authorization_code):
        row = self.store.get("code", authorization_code)
        if row and row[0]["client_id"] == client.client_id:
            return AuthorizationCode(code=authorization_code, **row[0])

    def issue(self, db, client_id, subject, scopes, family):
        now = int(time.time())
        access = secrets.token_urlsafe(32)
        token = AccessToken(token=access, client_id=client_id, subject=subject,
                            scopes=scopes, resource=self.resource, expires_at=now + 3600)
        self.store.put("access", access, token.model_dump(mode="json", exclude={"token"}), token.expires_at, family, db)
        refresh = None
        if "offline_access" in scopes:
            refresh = secrets.token_urlsafe(32)
            token = RefreshToken(token=refresh, client_id=client_id, subject=subject,
                                 scopes=scopes, resource=self.resource, expires_at=now + 30 * 86400)
            self.store.put("refresh", refresh, token.model_dump(mode="json", exclude={"token"}), token.expires_at, family, db)
        return OAuthToken(access_token=access, token_type="Bearer", expires_in=3600,
                          refresh_token=refresh, scope=" ".join(scopes))

    async def exchange_authorization_code(self, client, authorization_code):
        with self.store.connect() as db:
            db.execute("BEGIN IMMEDIATE")
            row = self.store.take("code", authorization_code.code, db)
            if row is None or row[0]["client_id"] != client.client_id:
                raise TokenError("invalid_grant", "Code expired or already exchanged")
            data = row[0]
            return self.issue(db, client.client_id, data["subject"], data["scopes"], secrets.token_hex(16))

    async def load_refresh_token(self, client, refresh_token):
        with self.store.connect() as db:
            used = self.store.get("used_refresh", refresh_token, db)
            if used and used[0]["client_id"] == client.client_id:
                db.execute("DELETE FROM records WHERE family=?", (used[1],))
                return None
        row = self.store.get("refresh", refresh_token)
        if row and row[0]["client_id"] == client.client_id:
            return RefreshToken(token=refresh_token, **row[0])

    async def exchange_refresh_token(self, client, refresh_token, scopes):
        with self.store.connect() as db:
            db.execute("BEGIN IMMEDIATE")
            row = self.store.take("refresh", refresh_token.token, db)
            if row is None or row[0]["client_id"] != client.client_id:
                used = self.store.get("used_refresh", refresh_token.token, db)
                if used and used[0]["client_id"] == client.client_id:
                    db.execute("DELETE FROM records WHERE family=?", (used[1],))
                # Commit replay revocation before raising, including concurrent refreshes.
                db.commit()
                raise TokenError("invalid_grant", "Refresh token expired or already exchanged")
            if not set(scopes) <= set(row[0]["scopes"]):
                raise TokenError("invalid_scope", "Cannot increase permissions")
            db.execute("DELETE FROM records WHERE family=? AND kind IN ('access','refresh')", (row[1],))
            self.store.put("used_refresh", refresh_token.token, {"client_id": client.client_id},
                           time.time() + 30 * 86400, row[1], db)
            return self.issue(db, client.client_id, row[0]["subject"], scopes, row[1])

    async def load_access_token(self, token):
        row = self.store.get("access", token)
        return AccessToken(token=token, **row[0]) if row else None

    async def revoke_token(self, token):
        kind = "access" if isinstance(token, AccessToken) else "refresh"
        with self.store.connect() as db:
            row = self.store.get(kind, token.token, db)
            if row:
                db.execute("DELETE FROM records WHERE family=?", (row[1],))
