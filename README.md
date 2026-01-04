# MuniTunnel Server

Lightweight tunnel server built on Laravel Zero + ReactPHP. It accepts HTTP
requests, routes them by subdomain, and forwards each request to a connected
client over WebSockets. The client replies over a proxy socket and the server
returns the response to the original HTTP caller.

## What it does
- Listens for HTTP requests (default `http://127.0.0.1:8080`).
- Uses the first label of the `Host` header as the subdomain key.
- Notifies a registered control client to create a proxy for the request.
- Relays the request path to a proxy socket and waits for a response.

## Quick start
```bash
composer install
php application serve --host=127.0.0.1 --port=8080 --ws-port=8081
```

Defaults:
- HTTP: `http://{host}:{port}`
- Control WS: `ws://{host}:{ws-port}`
- Proxy WS: `ws://{host}:{ws-port+1}`

## Command
```bash
php application serve [--host=127.0.0.1] [--port=8080] [--ws-port=8081]
```

## Protocol overview
The server exposes two WebSocket endpoints:
- **Control channel** (`ws-port`): long-lived client connection.
- **Proxy channel** (`ws-port+1`): per-request connection.

### Control channel events
Client registers a subdomain:
```json
{"event":"register","data":{"subdomain":"demo"}}
```

Server replies:
```json
{"event":"registered","data":{"publicUrl":"http://demo.localtest.me:8080"}}
```

When an HTTP request arrives for `demo.*`, the server sends:
```json
{"event":"createProxy","data":{"requestId":"req_..."}}
```

### Proxy channel events
Client opens a new proxy socket and registers it:
```json
{"event":"registerProxy","data":{"requestId":"req_..."}}
```

Server sends the request:
```json
{"event":"httpRequest","data":{"requestId":"req_...","path":"/"}} 
```

Client responds:
```json
{"event":"httpResponse","data":{"requestId":"req_...","status":200,"body":"OK"}}
```

## Request lifecycle
1. HTTP request arrives with `Host: <subdomain>.*`.
2. Server notifies the registered control client with `createProxy`.
3. Client opens a proxy WebSocket and registers with the `requestId`.
4. Server sends `httpRequest` (currently only the path).
5. Client replies with `httpResponse`.
6. Server resolves the HTTP request with the provided status/body.

## Notes and limitations
- Only the URL path is forwarded (no method, headers, query, or body).
- Responses are returned as `text/plain; charset=utf-8`.
- No auth, TLS, or persistence; intended for local/dev use.

## Code map
- `app/Commands/ServeCommand.php`: HTTP server and socket wiring.
- `app/WS/ControlWs.php`: control channel, subdomain registry.
- `app/WS/ProxyWs.php`: per-request proxy handling.

## Build (optional)
This project includes `box.json` for building a PHAR with Box if needed.
