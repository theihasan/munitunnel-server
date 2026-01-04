# Production Setup (Caddy + Wildcard DNS)

This guide assumes:
- Linux VM (DigitalOcean or similar).
- Wildcard DNS for `*.example.com`.
- Only port `443` exposed publicly.

## DNS
Create a wildcard record pointing to your VM:
- `*.example.com -> <server-ip>`
- `control.example.com` and `proxy.example.com` will also resolve via the wildcard.

## Caddy with DNS challenge
Wildcard TLS requires DNS-01. For DigitalOcean, use the `caddy-dns/digitalocean` plugin.

Example build:
```bash
xcaddy build --with github.com/caddy-dns/digitalocean
```

Set your DNS API token:
```bash
export DO_API_TOKEN="your-token"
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

Set the `DOMAIN` environment variable for Caddy (example):
```bash
export DOMAIN=example.com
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

Keep these internal:
- `8080` (HTTP)
- `8081` (control WS)
- `8082` (proxy WS)
