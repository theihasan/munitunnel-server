<?php

return [
    'auth_mode' => env('MUNITUNNEL_AUTH_MODE', 'shared'),
    'auth_token' => env('MUNITUNNEL_AUTH_TOKEN', ''),
    'subdomain_tokens' => env('MUNITUNNEL_SUBDOMAIN_TOKENS', ''),
    'subdomain_takeover' => env('MUNITUNNEL_SUBDOMAIN_TAKEOVER', 'token'),
    'public_url_template' => env('MUNITUNNEL_PUBLIC_URL_TEMPLATE', 'http://{subdomain}.localtest.me:8080'),
    'max_control_connections' => (int) env('MUNITUNNEL_MAX_CONTROL_CONNECTIONS', 0),
    'max_proxy_connections' => (int) env('MUNITUNNEL_MAX_PROXY_CONNECTIONS', 0),
    'ip_allowlist' => env('MUNITUNNEL_IP_ALLOWLIST', ''),
    'ip_denylist' => env('MUNITUNNEL_IP_DENYLIST', ''),
    'ip_enforce_scope' => env('MUNITUNNEL_IP_ENFORCE_SCOPE', 'ws'),
    'trust_proxy_headers' => env('MUNITUNNEL_TRUST_PROXY_HEADERS', false),
    'request_timeout' => 15,
    'proxy_ping_interval' => 10,
    'proxy_stale_timeout' => 30,
    'max_body_bytes' => 1048576,
    'max_header_bytes' => 8192,
    'max_pending_requests' => 200,
    'max_pending_per_subdomain' => 50,
    'subdomain_max_length' => 63,
];
