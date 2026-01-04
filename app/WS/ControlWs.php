<?php declare(strict_types=1);

namespace App\WS;

use App\Support\Subdomain;
use App\Support\SubdomainAuth;
use App\Support\SubdomainOwnership;
use App\Support\IpAccess;
use App\Support\RateLimiter;
use Ratchet\ConnectionInterface;
use Ratchet\MessageComponentInterface;

class ControlWs implements MessageComponentInterface
{
    private static array $clients = [];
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

        $limit = (int) config('munitunnel.max_control_connections', 0);
        if ($limit > 0 && self::$openConnections >= $limit) {
            $conn->send(json_encode([
                'event' => 'error',
                'data' => ['message' => 'Control connection limit reached'],
            ]));
            $conn->close();
            return;
        }

        $connId = spl_object_id($conn);
        self::$openConnections++;
        self::$openConnIndex[$connId] = true;

        echo "New WS connection\n";
    }

    public function onMessage(ConnectionInterface $from, $msg): void
    {
        $data = json_decode((string) $msg, true);
        if (!is_array($data)) {
            return;
        }

        $event = $data['event'] ?? null;

        if ($event !== 'register') {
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
        $claim = SubdomainOwnership::claim($subdomain, $token, 'control', $connId);
        if (!($claim['allowed'] ?? false)) {
            $from->send(json_encode([
                'event' => 'error',
                'data' => ['message' => $claim['reason'] ?? 'Subdomain already claimed'],
            ]));
            return;
        }

        $replaceId = $claim['replace'] ?? null;
        if (is_int($replaceId) && isset(self::$clients[$subdomain])) {
            $existing = self::$clients[$subdomain];
            if ($existing !== $from && spl_object_id($existing) === $replaceId) {
                $existing->close();
            }
        }

        self::$clients[$subdomain] = $from;
        self::$connIndex[$connId] = $subdomain;

        echo "Registered subdomain: {$subdomain}\n";

        $publicTemplate = (string) config('munitunnel.public_url_template', 'http://{subdomain}.localtest.me:8080');
        $publicUrl = str_replace('{subdomain}', $subdomain, $publicTemplate);

        $from->send(json_encode([
            'event' => 'registered',
            'data' => [
                'publicUrl' => $publicUrl
            ]
        ]));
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

        unset(self::$connIndex[$connId], self::$clients[$subdomain]);
        SubdomainOwnership::release($subdomain, 'control', $connId);
        echo "Connection closed for {$subdomain}\n";
    }

    public function onError(ConnectionInterface $conn, \Exception $e): void
    {
        $conn->close();
    }

    public static function notify(string $subdomain, array $payload): void
    {
        if (!isset(self::$clients[$subdomain])) {
            echo "No client registered for {$subdomain}\n";
            return;
        }

        self::$clients[$subdomain]->send(json_encode($payload));
    }

    public static function hasClient(string $subdomain): bool
    {
        return isset(self::$clients[$subdomain]);
    }
}
