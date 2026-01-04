<?php

return [
    'auth_token' => env('MUNITUNNEL_AUTH_TOKEN', ''),
    'request_timeout' => 15,
    'proxy_ping_interval' => 10,
    'proxy_stale_timeout' => 30,
    'max_body_bytes' => 1048576,
    'max_header_bytes' => 8192,
    'max_pending_requests' => 200,
    'max_pending_per_subdomain' => 50,
    'subdomain_max_length' => 63,
];
