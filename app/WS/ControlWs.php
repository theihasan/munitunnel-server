<?php declare(strict_types=1);

namespace App\WS;

use App\Support\Subdomain;
use App\Support\SubdomainAuth;
use App\Support\SubdomainOwnership;
use Ratchet\ConnectionInterface;
use Ratchet\MessageComponentInterface;

class ControlWs implements MessageComponentInterface
{
    private static array $clients = [];
    private static array $connIndex = [];

    public function onOpen(ConnectionInterface $conn): void
    {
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
