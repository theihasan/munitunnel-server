<?php declare(strict_types=1);

namespace App\WS;

use App\Commands\ServeCommand;
use App\Support\Subdomain;
use App\Support\SubdomainAuth;
use App\Support\SubdomainOwnership;
use App\Support\IpAccess;
use App\Support\RateLimiter;
use Ratchet\ConnectionInterface;
use Ratchet\MessageComponentInterface;
use React\EventLoop\Loop;
use React\Http\Message\Response;

class ProxyWs implements MessageComponentInterface
{
    private static array $proxies = [];
    private static array $proxyMeta = [];
    private static array $connIndex = [];
    private static array $openConnIndex = [];
    private static int $openConnections = 0;

    public function onOpen(ConnectionInterface $conn): void
    {
        if (IpAccess::shouldEnforceWs()) {
            $ip = IpAccess::extractFromConnection($conn);
            if (!IpAccess::allows($ip)) {
                $conn->send(json_encode([
                    'event' => 'error',
                    'data' => ['message' => 'IP not allowed'],
                ]));
                $conn->close();
                return;
            }
        }

        $limit = (int) config('munitunnel.max_proxy_connections', 0);
        if ($limit > 0 && self::$openConnections >= $limit) {
            $conn->send(json_encode([
                'event' => 'error',
                'data' => ['message' => 'Proxy connection limit reached'],
            ]));
            $conn->close();
            return;
        }

        $connId = spl_object_id($conn);
        self::$openConnections++;
        self::$openConnIndex[$connId] = true;

        echo "New Proxy WS connection\n";
    }

    public function onClose(ConnectionInterface $conn): void
    {
        $connId = spl_object_id($conn);
        if (isset(self::$openConnIndex[$connId])) {
            unset(self::$openConnIndex[$connId]);
            self::$openConnections = max(0, self::$openConnections - 1);
        }
        $subdomain = self::$connIndex[$connId] ?? null;
        if ($subdomain === null) {
            return;
        }

        self::releaseProxy($subdomain, false);
        SubdomainOwnership::release($subdomain, 'proxy', $connId);
        echo "Proxy connection closed for subdomain: {$subdomain}\n";
    }

    public function onError(ConnectionInterface $conn, \Exception $e): void
    {
        $conn->close();
    }

    public function onMessage(ConnectionInterface $from, $msg): void
    {
        $data = json_decode((string) $msg, true);
        if (!is_array($data)) {
            return;
        }

        $event = $data['event'] ?? null;
        $subdomain = self::$connIndex[spl_object_id($from)] ?? null;
        if ($subdomain !== null) {
            self::touch($subdomain);
        }

        if ($event === 'pong') {
            return;
        }

        if ($event === 'httpResponse') {
            $requestId = $data['data']['requestId'] ?? null;
            $status    = $data['data']['status'] ?? 200;
            $body      = $data['data']['body'] ?? '';

            if (!is_string($requestId) || $requestId === '') {
                return;
            }

            $bodyString = is_string($body) ? $body : '';
            $maxResponseBytes = (int) config('munitunnel.max_response_bytes', 0);
            if ($maxResponseBytes > 0 && strlen($bodyString) > $maxResponseBytes) {
                $status = 502;
                $bodyString = 'Response body too large.';
            }

            $timer = ServeCommand::$pendingTimeouts[$requestId] ?? null;
            if ($timer) {
                Loop::cancelTimer($timer);
                unset(ServeCommand::$pendingTimeouts[$requestId]);
            }

            $deferred = ServeCommand::$pendingResponses[$requestId] ?? null;
            if ($deferred) {
                $deferred->resolve(new Response(
                    (int) $status,
                    ['Content-Type' => 'text/plain; charset=utf-8'],
                    $bodyString
                ));

                ServeCommand::releasePending($requestId);
                unset(ServeCommand::$pendingResponses[$requestId], ServeCommand::$pendingRequests[$requestId]);
            }

            echo "Resolved HTTP response for {$requestId}\n";
            return;
        }

        if ($event !== 'registerProxy') {
            return;
        }

        $rateLimit = (int) config('munitunnel.ws_register_rate_limit', 0);
        $rateWindow = (int) config('munitunnel.ws_register_rate_window', 0);
        if ($rateLimit > 0 && $rateWindow > 0) {
            $ip = IpAccess::extractFromConnection($from);
            $key = $ip !== '' ? $ip : 'unknown';
            if (!RateLimiter::allow("ws:register:{$key}", $rateLimit, $rateWindow)) {
                $from->send(json_encode([
                    'event' => 'error',
                    'data' => ['message' => 'Too many registration attempts'],
                ]));
                $from->close();
                return;
            }
        }

        $subdomain = $data['data']['subdomain'] ?? null;
        if (!is_string($subdomain) || $subdomain === '') {
            return;
        }

        $subdomain = Subdomain::normalize($subdomain);
        if (!Subdomain::isValid($subdomain)) {
            $from->send(json_encode([
                'event' => 'error',
                'data' => ['message' => 'Invalid subdomain'],
            ]));
            return;
        }

        $token = (string) ($data['data']['token'] ?? '');
        if (!SubdomainAuth::allows($subdomain, $token)) {
            $from->send(json_encode([
                'event' => 'error',
                'data' => ['message' => 'Unauthorized'],
            ]));
            $from->close();
            return;
        }

        $connId = spl_object_id($from);
        $claim = SubdomainOwnership::claim($subdomain, $token, 'proxy', $connId);
        if (!($claim['allowed'] ?? false)) {
            $from->send(json_encode([
                'event' => 'error',
                'data' => ['message' => $claim['reason'] ?? 'Subdomain already claimed'],
            ]));
            return;
        }

        $replaceId = $claim['replace'] ?? null;
        if (is_int($replaceId) && isset(self::$proxies[$subdomain])) {
            $existing = self::$proxies[$subdomain];
            if ($existing !== $from && spl_object_id($existing) === $replaceId) {
                $existing->close();
            }
        }

        self::$proxies[$subdomain] = $from;
        self::$connIndex[$connId] = $subdomain;
        self::$proxyMeta[$subdomain]['lastSeen'] = microtime(true);

        self::ensureHeartbeat($subdomain);

        echo "Registered proxy for subdomain: {$subdomain}\n";
    }

    private static function ensureHeartbeat(string $subdomain): void
    {
        if (isset(self::$proxyMeta[$subdomain]['timer'])) {
            return;
        }

        $interval = (int) config('munitunnel.proxy_ping_interval', 10);
        $staleTimeout = (int) config('munitunnel.proxy_stale_timeout', 30);

        if ($interval <= 0) {
            return;
        }

        $timer = null;
        $timer = Loop::addPeriodicTimer($interval, function () use ($subdomain, $staleTimeout, &$timer) {
            if (!isset(self::$proxies[$subdomain])) {
                if ($timer) {
                    Loop::cancelTimer($timer);
                }
                return;
            }

            $lastSeen = self::$proxyMeta[$subdomain]['lastSeen'] ?? 0.0;
            $now = microtime(true);

            if ($staleTimeout > 0 && ($now - $lastSeen) > $staleTimeout) {
                echo "Proxy stale for {$subdomain}, closing\n";
                self::releaseProxy($subdomain, true);
                if ($timer) {
                    Loop::cancelTimer($timer);
                }
                return;
            }

            self::$proxies[$subdomain]->send(json_encode([
                'event' => 'ping',
                'data' => ['ts' => time()],
            ]));
        });

        self::$proxyMeta[$subdomain]['timer'] = $timer;
    }

    private static function touch(string $subdomain): void
    {
        self::$proxyMeta[$subdomain]['lastSeen'] = microtime(true);
    }

    public static function hasProxy(string $subdomain): bool
    {
        return isset(self::$proxies[$subdomain]);
    }

    public static function sendRequest(string $requestId): void
    {
        $request = ServeCommand::$pendingRequests[$requestId] ?? null;
        if (! $request) {
            return;
        }

        $subdomain = $request['subdomain'] ?? '';
        if ($subdomain === '' || !isset(self::$proxies[$subdomain])) {
            return;
        }

        $proxy = self::$proxies[$subdomain];
        $proxy->send(json_encode([
            'event' => 'httpRequest',
            'data' => [
                'requestId' => $requestId,
                'method' => $request['method'] ?? 'GET',
                'path' => $request['path'] ?? '/',
                'query' => $request['query'] ?? '',
                'headers' => $request['headers'] ?? [],
                'body' => $request['body'] ?? '',
            ],
        ]));
    }

    public static function releaseProxy(string $subdomain, bool $close = true): void
    {
        if (!isset(self::$proxies[$subdomain])) {
            return;
        }

        $proxy = self::$proxies[$subdomain];
        unset(self::$proxies[$subdomain]);

        $timer = self::$proxyMeta[$subdomain]['timer'] ?? null;
        if ($timer) {
            Loop::cancelTimer($timer);
        }
        unset(self::$proxyMeta[$subdomain]);

        $connId = spl_object_id($proxy);
        unset(self::$connIndex[$connId]);

        if ($close) {
            $proxy->close();
        }
    }
}
