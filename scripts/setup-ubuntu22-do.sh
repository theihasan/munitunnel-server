#!/usr/bin/env bash
set -euo pipefail

DOMAIN="${DOMAIN:-}"
EMAIL="${EMAIL:-}"
DO_API_TOKEN="${DO_API_TOKEN:-}"
MUNITUNNEL_DIR="${MUNITUNNEL_DIR:-}"
ENABLE_UFW="${ENABLE_UFW:-0}"

if [[ -z "$DOMAIN" || -z "$EMAIL" || -z "$DO_API_TOKEN" || -z "$MUNITUNNEL_DIR" ]]; then
  echo "Missing required vars. Set DOMAIN, EMAIL, DO_API_TOKEN, MUNITUNNEL_DIR."
  exit 1
fi

if [[ ! -d "$MUNITUNNEL_DIR" ]]; then
  echo "MUNITUNNEL_DIR does not exist: $MUNITUNNEL_DIR"
  exit 1
fi

sudo apt-get update
sudo apt-get install -y curl git ufw golang-go debian-keyring debian-archive-keyring apt-transport-https

if ! command -v caddy >/dev/null 2>&1; then
  curl -1sLf 'https://dl.cloudsmith.io/public/caddy/stable/gpg.key' | sudo tee /etc/apt/trusted.gpg.d/caddy-stable.asc
  curl -1sLf 'https://dl.cloudsmith.io/public/caddy/stable/debian.deb.txt' | sudo tee /etc/apt/sources.list.d/caddy-stable.list
  sudo apt-get update
  sudo apt-get install -y caddy
fi

if ! command -v xcaddy >/dev/null 2>&1; then
  go install github.com/caddyserver/xcaddy/cmd/xcaddy@latest
fi

XCADDY_BIN="$(command -v xcaddy || true)"
if [[ -z "$XCADDY_BIN" ]]; then
  XCADDY_BIN="${HOME}/go/bin/xcaddy"
fi

"$XCADDY_BIN" build --with github.com/caddy-dns/digitalocean
sudo mv ./caddy /usr/bin/caddy
sudo chmod +x /usr/bin/caddy

sudo tee /etc/caddy/caddy.env >/dev/null <<EOF
DO_API_TOKEN="${DO_API_TOKEN}"
DOMAIN="${DOMAIN}"
EOF

sudo tee /etc/caddy/Caddyfile >/dev/null <<EOF
{
  email ${EMAIL}
}

(tls_dns) {
  tls {
    dns digitalocean {env.DO_API_TOKEN}
  }
}

*.{\$DOMAIN} {
  import tls_dns
  reverse_proxy 127.0.0.1:8080
}

control.{\$DOMAIN} {
  import tls_dns
  reverse_proxy 127.0.0.1:8081
}

proxy.{\$DOMAIN} {
  import tls_dns
  reverse_proxy 127.0.0.1:8082
}
EOF

sudo mkdir -p /etc/systemd/system/caddy.service.d
sudo tee /etc/systemd/system/caddy.service.d/override.conf >/dev/null <<EOF
[Service]
EnvironmentFile=/etc/caddy/caddy.env
EOF

sudo systemctl daemon-reload
sudo systemctl restart caddy
sudo systemctl enable caddy

sudo mkdir -p /etc/munitunnel
sudo tee /etc/munitunnel/munitunnel.env >/dev/null <<EOF
MUNITUNNEL_PUBLIC_URL_TEMPLATE="https://{subdomain}.${DOMAIN}"
MUNITUNNEL_AUTH_MODE=per-subdomain
MUNITUNNEL_SUBDOMAIN_TOKENS='{"demo":"token-1"}'
MUNITUNNEL_TRUST_PROXY_HEADERS=true
EOF

RUN_USER="$(id -un)"
sudo tee /etc/systemd/system/munitunnel.service >/dev/null <<EOF
[Unit]
Description=MuniTunnel Server
After=network.target

[Service]
Type=simple
WorkingDirectory=${MUNITUNNEL_DIR}
ExecStart=/usr/bin/php application serve --host=127.0.0.1 --port=8080 --ws-port=8081
EnvironmentFile=/etc/munitunnel/munitunnel.env
User=${RUN_USER}
Group=${RUN_USER}
Restart=always
RestartSec=2
LimitNOFILE=20000

[Install]
WantedBy=multi-user.target
EOF

sudo systemctl daemon-reload

if command -v composer >/dev/null 2>&1; then
  (cd "$MUNITUNNEL_DIR" && composer install --no-dev --no-interaction)
else
  echo "Composer not found. Install PHP 8.2+ and Composer, then run 'composer install' in $MUNITUNNEL_DIR."
fi

if [[ "$ENABLE_UFW" == "1" ]]; then
  sudo ufw allow 443/tcp
  sudo ufw allow 80/tcp
  sudo ufw --force enable
fi

echo "Setup complete. Edit /etc/munitunnel/munitunnel.env and start the server:"
echo "  sudo systemctl enable --now munitunnel"
