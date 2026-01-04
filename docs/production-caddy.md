# Production Setup (Caddy + Wildcard DNS)

This guide assumes:
- Linux VM (DigitalOcean or similar).
- Wildcard DNS for `*.example.com`.
- Only port `443` exposed publicly (port `80` optional for redirects).

## DNS
Create a wildcard record pointing to your VM:
- `*.example.com -> <server-ip>`
- `control.example.com` and `proxy.example.com` will also resolve via the wildcard.

## Install Caddy with DNS challenge
Wildcard TLS requires DNS-01. For DigitalOcean, use the `caddy-dns/digitalocean` plugin.
If you use another DNS provider, swap the plugin accordingly.

Install build tools (example for Ubuntu):
```bash
sudo apt-get update
sudo apt-get install -y curl debian-keyring debian-archive-keyring apt-transport-https
```

Install Caddy (official repo):
```bash
curl -1sLf 'https://dl.cloudsmith.io/public/caddy/stable/gpg.key' | sudo tee /etc/apt/trusted.gpg.d/caddy-stable.asc
curl -1sLf 'https://dl.cloudsmith.io/public/caddy/stable/debian.deb.txt' | sudo tee /etc/apt/sources.list.d/caddy-stable.list
sudo apt-get update
sudo apt-get install -y caddy
```

Build a Caddy binary with the DigitalOcean DNS plugin:
```bash
xcaddy build --with github.com/caddy-dns/digitalocean
```

Replace the system binary with the plugin build:
```bash
sudo mv ./caddy /usr/bin/caddy
sudo chmod +x /usr/bin/caddy
```

## Caddy environment
Set your DNS API token and domain in an env file that systemd reads.

Create `/etc/caddy/caddy.env`:
```bash
DO_API_TOKEN="your-token"
DOMAIN="example.com"
```

## Caddyfile
Create `/etc/caddy/Caddyfile` (example):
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

Make sure the systemd unit loads `/etc/caddy/caddy.env`:
```bash
sudo systemctl edit caddy
```

Add:
```bash
[Service]
EnvironmentFile=/etc/caddy/caddy.env
```

Reload and start:
```bash
sudo systemctl daemon-reload
sudo systemctl restart caddy
sudo systemctl enable caddy
```

## Run the server (localhost only)
```bash
cd /path/to/munitunnel/server
export MUNITUNNEL_PUBLIC_URL_TEMPLATE="https://{subdomain}.example.com"
export MUNITUNNEL_AUTH_MODE=per-subdomain
export MUNITUNNEL_SUBDOMAIN_TOKENS='{"demo":"token-1"}'
export MUNITUNNEL_TRUST_PROXY_HEADERS=true
php application serve --host=127.0.0.1 --port=8080 --ws-port=8081
```

## Client connection (public)
```bash
cd /path/to/munitunnel/client
./application connect \
  --url=wss://control.example.com \
  --proxy-url=wss://proxy.example.com \
  --subdomain=demo \
  --token=token-1
```

## Firewall
Only expose:
- `443` (Caddy)
Optional:
- `80` (redirect to HTTPS)

Keep these internal:
- `8080` (HTTP)
- `8081` (control WS)
- `8082` (proxy WS)

## Notes
- Caddy handles WebSocket upgrades automatically with `reverse_proxy`.
- If you enable `MUNITUNNEL_TRUST_PROXY_HEADERS=true`, Caddy should be the only public entrypoint.
