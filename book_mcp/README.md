# Connect agents to your production books

This service, included in `compose.yaml`, exposes the existing library over MCP Streamable HTTP. It
uses the existing RAG index; no re-ingestion or OpenAI API key is required.
MCP clients can discover every indexed book belonging to the account they link,
search passages, inspect chapter outlines and fetch extracted PDF pages.

## Deployment

Add these settings to your production `.env`:

```dotenv
MCP_PUBLIC_URL=https://mdsolutions.swiss/book-tools
MCP_CHAT_URL=https://mdsolutions.swiss/chat
MCP_SHARED_SECRET=REPLACE_WITH_A_SEPARATE_RANDOM_SECRET
```

Generate the secret with `openssl rand -hex 32`. The same secret must reach the
MCP service and PHP-FPM; the main Compose configuration does that. Keep the production
database settings already used by RAG. No database migration is needed.

From the deployed repository:

```bash
docker compose up -d --build
```

Add the locations in
[`mdsolutions.conf.mcp-snippet`](../infrastructure/mdsolutions.conf.mcp-snippet)
to the existing HTTPS server block. Keep the existing chat locations: OAuth
consent and authenticated source links run through Symfony. Test and reload the
nginx instance that serves the public domain using your existing deployment
procedure. The snippet uses the existing `nginx-proxy` network/Docker DNS setup.

If changing the public hostname or `/book-tools` prefix, update the environment
settings and all nginx locations together. `MCP_PUBLIC_URL` is the OAuth issuer;
the MCP endpoint is **`MCP_PUBLIC_URL/mcp`**. The separate `.well-known` locations
are necessary for standards-compliant OAuth discovery with a path-based issuer.

Verify from outside the server:

```bash
curl -f https://mdsolutions.swiss/book-tools/health
curl -f https://mdsolutions.swiss/.well-known/oauth-authorization-server/book-tools
curl -f https://mdsolutions.swiss/.well-known/oauth-protected-resource/book-tools/mcp
```

A request to `/book-tools/mcp` without a bearer token must return `401` with a
`WWW-Authenticate` header pointing to the protected-resource metadata.

## Connect ChatGPT or another MCP client

Use **`https://mdsolutions.swiss/book-tools/mcp`** as the remote MCP server URL
and choose OAuth authentication. The server supports dynamic client registration
(DCR), authorization-code flow with S256 PKCE and the standard discovery endpoints.
Clients that only support manually pre-registered OAuth credentials or CIMD without
DCR will need an additional integration; not every chat agent supports remote MCP.

In ChatGPT web, open Plugins, select **+ → Add custom MCP server**, enter the URL,
choose OAuth and create/install the plugin (workspace permissions apply). In the
browser sign-in flow, log in with your existing private chat account, verify the
agent's return destination and approve book access. Then select the plugin with
`@` when asking a question. No public directory submission is needed for your own
custom connection. See [OpenAI connection instructions](https://developers.openai.com/api/docs/guides/custom-mcp-server).

The requested scope is `books:read`; clients should also request `offline_access`
for renewable access. Access tokens last one hour. Refresh tokens last 30 days
and rotate on every use. Without `offline_access`, reconnect when the access token
expires. A connection includes all of the linked account's indexed books,
including books added later; it does not include other users' books.

For clients that accept an Authorization header but cannot perform OAuth, issue
a one-hour bearer token on the server:

```bash
docker compose exec book-mcp python -m app.manage issue --username YOUR_USERNAME
```

Store that token in the client's secret store and send it as
`Authorization: Bearer TOKEN`. OAuth is the convenient option for ongoing use.

## Using the tools

| Tool | Usage |
| --- | --- |
| `list_categories` | The user's categories (e.g. one per class) with their book counts. |
| `list_books` | Discover books and their categories; pass `category` to list one category; follow `next_offset` for libraries larger than one page. |
| `search` | Find passages across the library, or restrict by `document_id` or `category` (name or ID). |
| `get_book_outline` | Find chapters and their complete PDF page spans. |
| `fetch` | Read `book:12:pages:40-45`; request at most 20 pages at a time. |

To read a chapter longer than 20 pages, divide its outline span into successive
ranges. Follow `next_id` when a fetch response reaches the 60,000-character
response budget. Oversized individual pages are explicitly marked `truncated`;
the tools never claim that truncated content is complete. Page numbers refer to
physical PDF pages, which may differ from printed page labels. Source links open
an authenticated, owner-checked page showing the extracted content in your chat
website. Search errors are surfaced to the agent rather than treated as no matches.

Suggested agent instructions:

> My books are grouped into categories, one per class. When I name a class, search
> only that category. Search my books before answering questions about their content. Read the relevant
> passages, cite the book and PDF page, and distinguish what the books say from
> additional explanation. Say when the retrieved material is insufficient.

The original PDFs and embeddings stay on your server. Retrieved text is sent to
the connected agent provider. The current tools return extracted text, OCR and
visual descriptions, not original figure images.

## Operations and revocation

Revoke every agent connection and operator-issued token for an account:

```bash
docker compose exec book-mcp python -m app.manage revoke --username YOUR_USERNAME
```

Agents must then repeat login and consent. Deleting an account also stops its tool
access. Restarting the container preserves connections in the `mcp_state` volume;
back up that volume as sensitive authentication state. Restoring an old backup
can restore old grants: revoke the affected accounts after restoring it. Remove
expired registrations and tokens periodically (for example, daily via cron):

```bash
docker compose exec -T book-mcp python -m app.manage cleanup
```

The MCP service runs as an unprivileged user, publishes no host port, and makes
read-only database transactions. Opaque bearer tokens are stored by digest.
Authorization codes and pending requests are short-lived and single-use; PKCE
protects code exchange. Refresh replay revokes its connection. Tool inputs never
accept an owner ID. The RAG API remains internal and should not be exposed directly.
Keep authorization query strings out of access logs; the nginx MCP snippet disables
access logging for its routes. The `/chat/mcp/authorize` consent route also carries
short-lived signed tickets, so exclude its query string from your nginx/FastCGI
logs using your existing logging configuration.

## Verification

```bash
python -m venv .venv
.venv/bin/pip install -r book_mcp/requirements.txt pytest
PYTHONPATH=book_mcp .venv/bin/pytest -q book_mcp/tests
```

Tests exercise HTTP OAuth discovery, consent completion, denial, PKCE, code replay,
refresh rotation/replay, persistence, revocation, authenticated MCP tool discovery,
cross-user book denial and bounded page retrieval. The Symfony controller and Twig
templates should also pass the repository's normal container lint commands.
