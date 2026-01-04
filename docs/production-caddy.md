# Production Setup (Caddy + Wildcard DNS, Ubuntu 22.04)

This guide targets a DigitalOcean Ubuntu 22.04 VM with DigitalOcean DNS.
It also works on AWS EC2, Azure, or any Linux VM if you swap the DNS plugin.
It includes a quickstart and a manual walkthrough.

## Quickstart (copy/paste)
1. Create a wildcard DNS record in DigitalOcean:
   - `*.example.com -> <server-ip>`
   - `control.example.com` and `proxy.example.com` will resolve via the wildcard.
2. On the VM, clone the repo and enter the server directory:
```bash
git clone <repo-url>
cd munitunnel/server
```
3. Export the required variables:
```bash
export DOMAIN="example.com"
export EMAIL="you@example.com"
export DO_API_TOKEN="your-digitalocean-token"
export MUNITUNNEL_DIR="$(pwd)"
```
4. Run the one-shot setup script:
```bash
chmod +x scripts/setup-ubuntu22-do.sh
./scripts/setup-ubuntu22-do.sh
```
5. Update `/etc/munitunnel/munitunnel.env` with your shared token.
6. Start the server:
```bash
sudo systemctl enable --now munitunnel
```
7. Connect a client:
```bash
cd /path/to/munitunnel/client
./application connect \
  --url=wss://control.example.com \
  --proxy-url=wss://proxy.example.com \
  --subdomain=demo \
  --token=token-1 \
  --upstream=http://127.0.0.1:8000
```

## Manual setup (step by step)

### 1) DNS (DigitalOcean)
Create a wildcard A record pointing to your VM:
- `*.example.com -> <server-ip>`

### 2) Install dependencies (Ubuntu 22.04)
```bash
sudo apt-get update
sudo apt-get install -y curl git ufw golang-go debian-keyring debian-archive-keyring apt-transport-https
```

### 3) Install Caddy + DigitalOcean DNS plugin
Install Caddy from the official repo:
```bash
curl -1sLf 'https://dl.cloudsmith.io/public/caddy/stable/gpg.key' | sudo tee /etc/apt/trusted.gpg.d/caddy-stable.asc
curl -1sLf 'https://dl.cloudsmith.io/public/caddy/stable/debian.deb.txt' | sudo tee /etc/apt/sources.list.d/caddy-stable.list
sudo apt-get update
sudo apt-get install -y caddy
```

Build a Caddy binary with the DNS plugin:
```bash
go install github.com/caddyserver/xcaddy/cmd/xcaddy@latest
~/go/bin/xcaddy build --with github.com/caddy-dns/digitalocean
sudo mv ./caddy /usr/bin/caddy
sudo chmod +x /usr/bin/caddy
```

If you use another DNS provider (Route53, Cloudflare, Azure DNS), swap the plugin
in the `xcaddy build` command.

### 4) Caddy environment file
Create `/etc/caddy/caddy.env`:
```bash
DO_API_TOKEN="your-digitalocean-token"
DOMAIN="example.com"
```

### 5) Caddyfile
Create `/etc/caddy/Caddyfile`:
```caddyfile
{
  email you@example.com
}

(tls_dns) {
  tls {
    dns digitalocean {env.DO_API_TOKEN}
  }
}

*.{$DOMAIN} {
  import tls_dns
  reverse_proxy 127.0.0.1:8080
}

control.{$DOMAIN} {
  import tls_dns
  reverse_proxy 127.0.0.1:8081
}

proxy.{$DOMAIN} {
  import tls_dns
  reverse_proxy 127.0.0.1:8082
}
```

Load the env file into Caddy:
```bash
sudo systemctl edit caddy
```

Add:
```bash
[Service]
EnvironmentFile=/etc/caddy/caddy.env
```

Reload:
```bash
sudo systemctl daemon-reload
sudo systemctl restart caddy
sudo systemctl enable caddy
```

### 6) Firewall
Only expose:
- `443/tcp` (Caddy)
Optional:
- `80/tcp` (redirects)

Example with UFW:
```bash
sudo ufw allow 443/tcp
sudo ufw allow 80/tcp
sudo ufw enable
```

### 7) Run the server locally
Install PHP 8.2+ and Composer, then:
```bash
cd /path/to/munitunnel/server
composer install
export MUNITUNNEL_PUBLIC_URL_TEMPLATE="https://{subdomain}.example.com"
export MUNITUNNEL_AUTH_MODE=shared
export MUNITUNNEL_AUTH_TOKEN="your-secret"
export MUNITUNNEL_TRUST_PROXY_HEADERS=true
php application serve --host=127.0.0.1 --port=8080 --ws-port=8081
```

### 8) Optional: systemd service
Create `/etc/munitunnel/munitunnel.env`:
```bash
MUNITUNNEL_PUBLIC_URL_TEMPLATE="https://{subdomain}.example.com"
MUNITUNNEL_AUTH_MODE=shared
MUNITUNNEL_AUTH_TOKEN="your-secret"
MUNITUNNEL_TRUST_PROXY_HEADERS=true
```

Create `/etc/systemd/system/munitunnel.service`:
```ini
[Unit]
Description=MuniTunnel Server
After=network.target

[Service]
Type=simple
WorkingDirectory=/path/to/munitunnel/server
ExecStart=/usr/bin/php application serve --host=127.0.0.1 --port=8080 --ws-port=8081
EnvironmentFile=/etc/munitunnel/munitunnel.env
Restart=always
RestartSec=2
LimitNOFILE=20000

[Install]
WantedBy=multi-user.target
```

Enable it:
```bash
sudo systemctl daemon-reload
sudo systemctl enable --now munitunnel
```

## Quick guide: publish a local site on http://127.0.0.1:8000
This exposes a local dev server to the public internet via your hosted tunnel.

1. Run your local app:
```bash
php artisan serve --host=127.0.0.1 --port=8000
```

2. On the local machine, connect the client to your hosted server:
```bash
cd /path/to/munitunnel/client
./application connect \
  --url=wss://control.example.com \
  --proxy-url=wss://proxy.example.com \
  --subdomain=perfumance \
  --token=token-1 \
  --upstream=http://127.0.0.1:8000
```

3. Visit the public URL:
```bash
curl -I https://perfumance.example.com
```

## Client connection (public)
```bash
cd /path/to/munitunnel/client
./application connect \
  --url=wss://control.example.com \
  --proxy-url=wss://proxy.example.com \
  --subdomain=demo \
  --token=token-1 \
  --upstream=http://127.0.0.1:8000
```

## Verification
```bash
curl -I https://demo.example.com
```

## Notes
- Caddy handles WebSocket upgrades automatically.
- If you enable `MUNITUNNEL_TRUST_PROXY_HEADERS=true`, Caddy should be the only public entrypoint.

## Token generation and rotation
Generate a strong shared token on the server:
```bash
openssl rand -hex 32
```

Set it in `/etc/munitunnel/munitunnel.env`:
```bash
MUNITUNNEL_AUTH_MODE=shared
MUNITUNNEL_AUTH_TOKEN="your-generated-token"
```

Restart the service to rotate the token:
```bash
sudo systemctl restart munitunnel
```

Clients must update `--token` (or `MUNITUNNEL_AUTH_TOKEN`) after rotation.

## Troubleshooting
- `502` or `Upstream error`: the local app is not reachable; confirm `--upstream` and that your local server is running.
- `503 Proxy not connected`: the client isn't connected or lost connection; restart the client.
- `404 Unknown subdomain`: the subdomain isn't registered or token doesn't match; check `MUNITUNNEL_SUBDOMAIN_TOKENS`.
- `401 Unauthorized`: missing or incorrect token; pass `--token` or set `MUNITUNNEL_AUTH_TOKEN`.
- `429 Too many requests`: rate limits are too low; tune `MUNITUNNEL_HTTP_RATE_LIMIT_*`.
- `Response body too large`: increase `MUNITUNNEL_MAX_RESPONSE_BYTES`.
- `IP not allowed`: update `MUNITUNNEL_IP_ALLOWLIST` / `MUNITUNNEL_IP_DENYLIST` or set `MUNITUNNEL_IP_ENFORCE_SCOPE=none`.
- TLS fails for `*.example.com`: DNS-01 not set or API token lacks permissions.
- WebSocket fails: ensure `wss://control.example.com` and `wss://proxy.example.com` resolve to your VM and Caddy is running.
- Too many open files: raise `LimitNOFILE` in the systemd unit.
