# MuniTunnel Server

Lightweight tunnel server built on Laravel Zero + ReactPHP. It accepts HTTP
requests, routes them by subdomain, and forwards each request to a persistent
proxy WebSocket connection. The client replies on that same socket and the
server returns the response to the original HTTP caller.

## What it does
- Listens for HTTP requests (default `http://127.0.0.1:8080`).
- Uses the first label of the `Host` header as the subdomain key.
- Requires a proxy connection registered for the subdomain.
- Relays the request over that proxy socket and waits for a response.

## How it works
- Client connects to the control socket and registers a subdomain.
- Client opens a persistent proxy socket for that subdomain.
- HTTP requests are forwarded over the proxy socket with method, headers, query, and body.
- Client replies with an `httpResponse`; the server returns it to the caller.
- Server pings the proxy connection and drops it if it goes stale.

## Architecture
```
HTTP client
  |
  |  http://server:8080  (Host: demo.example.com)
  v
MuniTunnel Server
  |  control WS :8081  (register subdomain)
  |<----------------------------------> Client
  |  proxy   WS :8082  (httpRequest/httpResponse, ping/pong)
  |<----------------------------------> Client
                                     |
                                     v
                             Local service (optional)
```

## Quick start
```bash
composer install
php application serve --host=127.0.0.1 --port=8080 --ws-port=8081
```

Defaults:
- HTTP: `http://{host}:{port}`
- Control WS: `ws://{host}:{ws-port}`
- Proxy WS: `ws://{host}:{ws-port+1}`

## Hosting and running
1. Install PHP 8.2+ and Composer.
2. Clone the repo and enter the server directory:
   ```bash
   git clone <repo-url>
   cd munitunnel/server
   ```
3. Install dependencies:
   ```bash
   composer install
   ```
4. Run the server (bind to all interfaces if hosting):
   ```bash
   php application serve --host=0.0.0.0 --port=8080 --ws-port=8081
   ```
5. Open firewall ports:
   - `8080` (HTTP)
   - `8081` (control WS)
   - `8082` (proxy WS)
6. Point a wildcard DNS record to the host (for example `*.example.com`).
7. Clients connect to the control socket and register a subdomain; HTTP traffic
   arrives at `http://<subdomain>.example.com:8080`.
8. Set `MUNITUNNEL_PUBLIC_URL_TEMPLATE` if you want the server to announce your
   real public URL (defaults to `http://{subdomain}.localtest.me:8080`).

Production (Caddy + wildcard DNS):
- See `docs/production-caddy.md` for a TLS-terminated setup on port 443.

Local dev shortcut:
- `localtest.me` resolves to `127.0.0.1` automatically, so you can use
  `http://demo.localtest.me:8080` without extra DNS setup.

## Full setup (server + client)
1. Start the server:
   ```bash
   cd munitunnel/server
   composer install
   php application serve --host=0.0.0.0 --port=8080 --ws-port=8081
   ```
2. Start the client (from a second terminal):
   ```bash
   cd munitunnel/client
   composer install
   ./application connect --url=ws://127.0.0.1:8081 --subdomain=demo --proxy-url=ws://127.0.0.1:8082
   ```
3. Send a request:
   ```bash
   curl -H "Host: demo.localtest.me" http://127.0.0.1:8080/
   ```

## Command
```bash
php application serve [--host=127.0.0.1] [--port=8080] [--ws-port=8081] [--timeout=15]
```

## Configuration
Defaults live in `config/munitunnel.php`:
- `auth_mode` (`shared`, `per-subdomain`, `hybrid`, `none`)
- `auth_token` (shared token)
- `subdomain_tokens` (JSON map for per-subdomain mode)
- `subdomain_takeover` (`token`, `deny`, `any`)
- `public_url_template` (string with `{subdomain}` placeholder)
- `max_control_connections` (0 = unlimited)
- `max_proxy_connections` (0 = unlimited)
- `ip_allowlist` (comma-separated or JSON list)
- `ip_denylist` (comma-separated or JSON list)
- `ip_enforce_scope` (`ws`, `http`, `both`, `none`)
- `trust_proxy_headers` (use `X-Forwarded-For` / `X-Real-IP`)
- `http_rate_limit_per_ip` (requests per window)
- `http_rate_limit_per_subdomain` (requests per window)
- `http_rate_window` (seconds)
- `ws_register_rate_limit` (registrations per window per IP)
- `ws_register_rate_window` (seconds)
- `rate_limit_max_entries` (in-memory limiter entries)
- `request_timeout` (seconds)
- `max_response_bytes` (bytes)
- `max_pending_body_bytes` (bytes)
- `proxy_ping_interval` (seconds)
- `proxy_stale_timeout` (seconds)

Auth examples:
```bash
# Shared token for all subdomains
export MUNITUNNEL_AUTH_MODE=shared
export MUNITUNNEL_AUTH_TOKEN=your-secret

# Per-subdomain tokens
export MUNITUNNEL_AUTH_MODE=per-subdomain
export MUNITUNNEL_SUBDOMAIN_TOKENS='{"demo":"token-1","acme":"token-2"}'

# IP allow/deny (WS only by default)
export MUNITUNNEL_IP_ALLOWLIST="203.0.113.10,203.0.113.0/24"
export MUNITUNNEL_IP_DENYLIST="198.51.100.0/24"
export MUNITUNNEL_IP_ENFORCE_SCOPE=ws
export MUNITUNNEL_TRUST_PROXY_HEADERS=true

# Rate limiting
export MUNITUNNEL_HTTP_RATE_LIMIT_PER_IP=120
export MUNITUNNEL_HTTP_RATE_LIMIT_PER_SUBDOMAIN=600
export MUNITUNNEL_HTTP_RATE_WINDOW=60
export MUNITUNNEL_WS_REGISTER_RATE_LIMIT=30
export MUNITUNNEL_WS_REGISTER_RATE_WINDOW=60
```

## Protocol overview
The server exposes two WebSocket endpoints:
- **Control channel** (`ws-port`): long-lived client connection.
- **Proxy channel** (`ws-port+1`): persistent proxy connection.

### Control channel events
Client registers a subdomain:
```json
{"event":"register","data":{"subdomain":"demo"}}
```

Server replies:
```json
{"event":"registered","data":{"publicUrl":"http://demo.localtest.me:8080"}}
```

### Proxy channel events
Client opens a persistent proxy socket and registers it:
```json
{"event":"registerProxy","data":{"subdomain":"demo"}}
```

Server sends the request:
```json
{"event":"httpRequest","data":{"requestId":"req_...","method":"GET","path":"/","query":"","headers":{},"body":""}}
```

Client responds:
```json
{"event":"httpResponse","data":{"requestId":"req_...","status":200,"body":"OK"}}
```

Server heartbeat:
```json
{"event":"ping","data":{"ts":1690000000}}
```

Client replies:
```json
{"event":"pong","data":{"ts":1690000000}}
```

## Request lifecycle
1. HTTP request arrives with `Host: <subdomain>.*`.
2. Server checks that a proxy WebSocket is registered for the subdomain.
3. Server sends `httpRequest` over the persistent proxy connection.
4. Client replies with `httpResponse`.
5. Server resolves the HTTP request with the provided status/body.

## Notes and limitations
- Request forwarding includes method, query, headers, and body (no streaming).
- Responses are returned as `text/plain; charset=utf-8`.
- No auth or TLS; intended for local/dev use.

## Code map
- `app/Commands/ServeCommand.php`: HTTP server and socket wiring.
- `app/WS/ControlWs.php`: control channel, subdomain registry.
- `app/WS/ProxyWs.php`: persistent proxy channel and heartbeat.

## Build (optional)
This project includes `box.json` for building a PHAR with Box if needed.
