<?php

namespace App\Commands;

use App\Support\IpAccess;
use App\Support\RateLimiter;
use App\Support\Subdomain;
use App\WS\ControlWs;
use App\WS\ProxyWs;
use Illuminate\Console\Command;
use Psr\Http\Message\ServerRequestInterface;
use Ratchet\Server\IoServer;
use React\EventLoop\Loop;
use React\Http\HttpServer;
use React\Http\Message\Response;
use React\Promise\Deferred;
use React\Socket\SocketServer;

class ServeCommand extends Command
{
    public static array $pendingRequests = [];
    public static array $pendingResponses = [];
    public static array $pendingTimeouts = [];
    public static array $pendingBySubdomain = [];
    public static int $pendingBodyBytes = 0;
    protected $signature = 'serve {--host=127.0.0.1} {--port=8080} {--ws-port=8081} {--timeout=}';
    protected $description = 'Start the local ReactPHP HTTP server';

    public function handle(): int
    {
        $host  = (string) $this->option('host');
        $port  = (int) $this->option('port');
        $wsPort = (int) $this->option('ws-port');
        $timeoutOption = $this->option('timeout');
        $timeoutSeconds = is_numeric($timeoutOption) ? (int) $timeoutOption : 0;
        if ($timeoutSeconds <= 0) {
            $timeoutSeconds = (int) config('munitunnel.request_timeout', 15);
        }
        if ($timeoutSeconds <= 0) {
            $timeoutSeconds = 15;
        }
        $proxyPort = $wsPort + 1;

        $this->info("Starting server at http://{$host}:{$port}");

        $server = new HttpServer(function(ServerRequestInterface $request) use ($timeoutSeconds) {
            if (IpAccess::shouldEnforceHttp()) {
                $ip = IpAccess::extractFromRequest($request);
                if (!IpAccess::allows($ip)) {
                    return new Response(
                        403,
                        ['Content-Type' => 'text/plain; charset=utf-8'],
                        'IP not allowed.'
                    );
                }
            }

            $path = $request->getUri()->getPath();
            $query = $request->getUri()->getQuery();
            $method = $request->getMethod();
            $headers = $request->getHeaders();
            $body = (string) $request->getBody();
            $host = $request->getUri()->getHost();
            if ($host === '') {
                $host = $request->getHeaderLine('Host');
            }

            $subdomain = $host !== '' ? Subdomain::fromHost($host) : '';

            if ($subdomain === '') {
                return new Response(
                    400,
                    ['Content-Type' => 'text/plain; charset=utf-8'],
                    'Missing subdomain.'
                );
            }

            if (!Subdomain::isValid($subdomain)) {
                return new Response(
                    400,
                    ['Content-Type' => 'text/plain; charset=utf-8'],
                    'Invalid subdomain.'
                );
            }

            $rateWindow = (int) config('munitunnel.http_rate_window', 0);
            $rateLimitIp = (int) config('munitunnel.http_rate_limit_per_ip', 0);
            if ($rateLimitIp > 0 && $rateWindow > 0) {
                $ip = IpAccess::extractFromRequest($request);
                $key = $ip !== '' ? $ip : 'unknown';
                if (!RateLimiter::allow("http:ip:{$key}", $rateLimitIp, $rateWindow)) {
                    return new Response(
                        429,
                        ['Content-Type' => 'text/plain; charset=utf-8'],
                        'Too many requests.'
                    );
                }
            }

            $rateLimitSubdomain = (int) config('munitunnel.http_rate_limit_per_subdomain', 0);
            if ($rateLimitSubdomain > 0 && $rateWindow > 0) {
                if (!RateLimiter::allow("http:subdomain:{$subdomain}", $rateLimitSubdomain, $rateWindow)) {
                    return new Response(
                        429,
                        ['Content-Type' => 'text/plain; charset=utf-8'],
                        'Too many requests for subdomain.'
                    );
                }
            }

            if (!ControlWs::hasClient($subdomain) && !ProxyWs::hasProxy($subdomain)) {
                return new Response(
                    404,
                    ['Content-Type' => 'text/plain; charset=utf-8'],
                    'Unknown subdomain.'
                );
            }

            if (!ProxyWs::hasProxy($subdomain)) {
                return new Response(
                    503,
                    ['Content-Type' => 'text/plain; charset=utf-8'],
                    'Proxy not connected.'
                );
            }

            $maxPending = (int) config('munitunnel.max_pending_requests', 0);
            if ($maxPending > 0 && count(self::$pendingRequests) >= $maxPending) {
                return new Response(
                    429,
                    ['Content-Type' => 'text/plain; charset=utf-8'],
                    'Too many pending requests.'
                );
            }

            $maxPendingSubdomain = (int) config('munitunnel.max_pending_per_subdomain', 0);
            $pendingForSubdomain = self::$pendingBySubdomain[$subdomain] ?? 0;
            if ($maxPendingSubdomain > 0 && $pendingForSubdomain >= $maxPendingSubdomain) {
                return new Response(
                    429,
                    ['Content-Type' => 'text/plain; charset=utf-8'],
                    'Too many pending requests for subdomain.'
                );
            }

            $bodyBytes = strlen($body);
            $maxBodyBytes = (int) config('munitunnel.max_body_bytes', 0);
            if ($maxBodyBytes > 0 && $bodyBytes > $maxBodyBytes) {
                return new Response(
                    413,
                    ['Content-Type' => 'text/plain; charset=utf-8'],
                    'Request body too large.'
                );
            }

            $maxHeaderBytes = (int) config('munitunnel.max_header_bytes', 0);
            if ($maxHeaderBytes > 0) {
                $headerBytes = 0;
                foreach ($headers as $name => $values) {
                    $headerBytes += strlen((string) $name);
                    foreach ($values as $value) {
                        $headerBytes += strlen((string) $value);
                    }
                }

                if ($headerBytes > $maxHeaderBytes) {
                    return new Response(
                        431,
                        ['Content-Type' => 'text/plain; charset=utf-8'],
                        'Request headers too large.'
                    );
                }
            }

            $maxPendingBody = (int) config('munitunnel.max_pending_body_bytes', 0);
            if ($maxPendingBody > 0 && (self::$pendingBodyBytes + $bodyBytes) > $maxPendingBody) {
                return new Response(
                    503,
                    ['Content-Type' => 'text/plain; charset=utf-8'],
                    'Server busy.'
                );
            }

            $requestId = uniqid('req_', true);

            $deferred = new Deferred();
            self::$pendingResponses[$requestId] = $deferred;

            self::$pendingRequests[$requestId] = [
                'subdomain' => $subdomain,
                'method' => $method,
                'path' => $path,
                'query' => $query,
                'headers' => $headers,
                'body' => $body,
                'body_bytes' => $bodyBytes,
            ];
            self::$pendingBySubdomain[$subdomain] = $pendingForSubdomain + 1;
            self::$pendingBodyBytes += $bodyBytes;

            self::$pendingTimeouts[$requestId] = Loop::addTimer($timeoutSeconds, function () use ($requestId) {
                $deferred = self::$pendingResponses[$requestId] ?? null;
                if ($deferred) {
                    $deferred->resolve(new Response(
                        504,
                        ['Content-Type' => 'text/plain; charset=utf-8'],
                        'Gateway Timeout.'
                    ));
                }

                self::releasePending($requestId);
                unset(self::$pendingResponses[$requestId], self::$pendingRequests[$requestId], self::$pendingTimeouts[$requestId]);
            });
            ProxyWs::sendRequest($requestId);

            return $deferred->promise();
        });

        $httpSocket = new SocketServer("{$host}:{$port}");
        $server->listen($httpSocket);

        $wsSocket = new SocketServer("{$host}:{$wsPort}");
        $proxySocket = new SocketServer("{$host}:{$proxyPort}");
        new IoServer(
            new \Ratchet\Http\HttpServer(
                new \Ratchet\WebSocket\WsServer(
                    new \App\WS\ControlWs()
                )
            ),
            $wsSocket
        );

        new IoServer(
            new \Ratchet\Http\HttpServer(
                new \Ratchet\WebSocket\WsServer(
                    new \App\WS\ProxyWs()
                )
            ),
            $proxySocket
        );

        $this->info("WS  : ws://{$host}:{$wsPort}  (control channel)");
        $this->info('Test WS with wscat: wscat -c ws://127.0.0.1:8081');

        Loop::run();
        return 0;
    }

    public static function releasePending(string $requestId): void
    {
        $request = self::$pendingRequests[$requestId] ?? null;
        if (!is_array($request)) {
            return;
        }

        $subdomain = (string) ($request['subdomain'] ?? '');
        if ($subdomain !== '' && isset(self::$pendingBySubdomain[$subdomain])) {
            self::$pendingBySubdomain[$subdomain]--;
            if (self::$pendingBySubdomain[$subdomain] <= 0) {
                unset(self::$pendingBySubdomain[$subdomain]);
            }
        }

        $bodyBytes = (int) ($request['body_bytes'] ?? 0);
        if ($bodyBytes > 0) {
            self::$pendingBodyBytes = max(0, self::$pendingBodyBytes - $bodyBytes);
        }
    }
}
