# Private Study Chat

PHP 8.5 / Symfony 7.4 LTS frontend for a private llama.cpp instance, with username/password login, streamed conversations, PDF ingestion, OCR/image classification, and per-user pgvector retrieval. The public endpoint is `https://mdsolutions.swiss/chat`; llama.cpp remains on the Windows host and is reachable only through Tailscale.

## Architecture

```text
Browser → existing Hetzner nginx (/chat) → Symfony PHP-FPM (`llmchat_app:9000`)
                                      ├→ PostgreSQL + pgvector
                                      ├→ RAG worker (127.0.0.1:8090)
                                      └→ Tailscale private network
                                                   ↓ encrypted WireGuard transport
                                        Windows `llama-pc` → llama.cpp :8080
```

No Mercure hub is needed: Symfony streams each llama.cpp response directly to the initiating browser. This avoids another public service and preserves back-pressure. Mercure would be useful later for background-ingestion status or multi-device conversation updates.

## 1. Deploy on Hetzner

The verified DNS addresses on 24 August 2026 are `91.99.233.183` and `2a01:4f8:c2c:bc64::1`.

```bash
sudo apt update
sudo apt install -y docker.io docker-compose-plugin nginx
sudo mkdir -p /opt/study-chat
sudo chown "$USER":"$USER" /opt/study-chat
# copy/clone this repository into /opt/study-chat
cd /opt/study-chat
cp .env.local.example .env.local
chmod 600 .env.local
```

Generate each secret independently (`openssl rand -hex 32`) and edit `.env.local`. Then:

```bash
docker compose --env-file .env.local build
docker compose --env-file .env.local up -d database rag
# First RAG start downloads about 1 GB of model weights; watch until ready:
docker compose --env-file .env.local logs -f rag
docker compose --env-file .env.local up -d app
docker compose --env-file .env.local exec app php bin/console app:create-user yourname
```

The PHP-FPM entrypoint waits for PostgreSQL, runs pending migrations, clears and warms the production cache, then starts FPM. These match Symfony's documented deployment tasks. Set `RUN_MIGRATIONS=0` only when migrations are handled by a separate release job. The create-user command prompts invisibly for a password. A password argument is supported for automation but is discouraged because shell history and process listings can expose it.

For local development, overlay the development Compose file. It bind-mounts the source, installs all Composer dependencies into a named volume, enables timestamp-aware OPcache and debug mode, and runs migrations before FPM:

```bash
docker compose --env-file .env.local.example -f compose.yaml -f compose.dev.yaml up --build
```

Production uses `APP_ENV=prod`, optimized dependencies built into the image, and non-validating OPcache. Development uses `APP_ENV=dev` and clears cache without warming it. Both modes use `docker/php/entrypoint.sh`; neither starts PHP's built-in web server.

## 2. Add `/chat` to the existing nginx website

Copy the two locations from `infrastructure/mdsolutions.conf.chat-snippet` into the existing HTTPS `server` block in `mdsolutions.conf`, before its generic `location /`. Do not replace the current website configuration.

```bash
sudo nginx -t
sudo systemctl reload nginx
```

The snippet sends only `/chat` and `/chat/*` to Symfony; the existing site keeps every other URL. It disables FastCGI buffering so generated tokens appear immediately. PHP-FPM is exposed only to the existing external `nginx-proxy` Docker network and publishes no host port.

## 3. Connect Hetzner and Windows with Tailscale

Create or sign in to one Tailscale account. On Hetzner, install the official package and join the tailnet:

```bash
curl -fsSL https://tailscale.com/install.sh | sh
sudo tailscale up --hostname=mdsolutions-chat
tailscale ip -4
```

Open the authentication URL printed by `tailscale up`. On Windows 10/11, install the official client from `https://tailscale.com/download/windows`, sign into the same tailnet, and enable **Run unattended** so connectivity survives sign-out. In the Tailscale admin console, rename the Windows device to `llama-pc` and leave MagicDNS enabled.

Verify name resolution and connectivity on Hetzner:

```bash
tailscale status
tailscale ping llama-pc
getent hosts llama-pc
```

Tailscale assigns stable `100.x.y.z` addresses and stable MagicDNS names. Because the PHP process runs on a Docker bridge where host split-DNS behavior varies, use the stable numeric address: replace `WINDOWS_TAILSCALE_IP` in `.env.local` with the output of this PowerShell command:

```powershell
tailscale ip -4
```

## 4. Make llama.cpp reachable only through Tailscale

Record both private addresses:

```bash
# Hetzner address; use this as <HETZNER_TAILSCALE_IP> below
tailscale ip -4
```

```powershell
# Windows address; use this as <WINDOWS_TAILSCALE_IP>
tailscale ip -4
```

The clean setup is to start `llama-server` with `--host 0.0.0.0 --port 8080`, then allow only the Hetzner Tailscale peer through Windows Firewall (run PowerShell as Administrator):

```powershell
New-NetFirewallRule -DisplayName "llama.cpp from mdsolutions-chat" -Direction Inbound -Action Allow -Protocol TCP -LocalAddress <WINDOWS_TAILSCALE_IP> -LocalPort 8080 -RemoteAddress <HETZNER_TAILSCALE_IP>
```

If llama.cpp must remain bound to `192.168.1.4:8080`, proxy only the Tailscale address to it:

```powershell
Set-Service iphlpsvc -StartupType Automatic
Start-Service iphlpsvc
netsh interface portproxy add v4tov4 listenaddress=<WINDOWS_TAILSCALE_IP> listenport=8080 connectaddress=192.168.1.4 connectport=8080
New-NetFirewallRule -DisplayName "llama.cpp proxy from mdsolutions-chat" -Direction Inbound -Action Allow -Protocol TCP -LocalAddress <WINDOWS_TAILSCALE_IP> -LocalPort 8080 -RemoteAddress <HETZNER_TAILSCALE_IP>
```

From Hetzner, verify `curl http://<WINDOWS_TAILSCALE_IP>:8080/health`. Do not open TCP 8080 in the Hetzner Cloud firewall, UFW, or the router. Tailscale needs no inbound router port-forward. For least privilege, you can additionally replace Tailscale's default allow policy with a grant permitting only the Hetzner device to reach the Windows device on TCP 8080.

## PDF/RAG behavior

For each PDF page the worker:

1. extracts and overlaps machine-readable text;
2. extracts embedded images and uses CLIP zero-shot classification (diagram, graph, formula, scientific illustration, map, table, photo, drawing, screenshot, decoration);
3. runs Tesseract OCR over visuals;
4. renders, classifies, and OCRs a full page when it appears scanned;
5. embeds the resulting text and visual descriptions with multilingual MiniLM into 384-dimensional pgvector rows.

Retrieval is filtered by the logged-in user ID. The six closest chunks are injected into the system context with document title, page, and material type. Original PDFs live in a private Docker volume and are not web-addressable.

For another book language, add its Debian Tesseract package to `rag/Dockerfile`, add its language code to `OCR_LANGUAGES`, and rebuild `rag`. For handwritten notes or highly specialized diagrams, a vision-capable captioning model is the recommended next upgrade; CLIP classification plus OCR is deterministic and local but does not fully explain arbitrary diagrams.

## Operations

```bash
docker compose --env-file .env.local ps
docker compose --env-file .env.local logs --tail=100 app rag database
curl http://127.0.0.1:8090/health
curl http://<WINDOWS_TAILSCALE_IP>:8080/health
docker compose --env-file .env.local exec app php bin/console app:create-user another-user
```

Back up both the PostgreSQL database and the `uploads` volume. Database backups alone preserve embeddings and chat history, but not the original books.
