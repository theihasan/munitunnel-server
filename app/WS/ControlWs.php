<?php declare(strict_types=1);

namespace App\WS;

use App\Support\Subdomain;
use Ratchet\ConnectionInterface;
use Ratchet\MessageComponentInterface;

class ControlWs implements MessageComponentInterface
{
    private static array $clients = [];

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

        $tokenRequired = (string) config('munitunnel.auth_token', '');
        if ($tokenRequired !== '') {
            $token = (string) ($data['data']['token'] ?? '');
            if (!hash_equals($tokenRequired, $token)) {
                $from->send(json_encode([
                    'event' => 'error',
                    'data' => ['message' => 'Unauthorized'],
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

        self::$clients[$subdomain] = $from;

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
        foreach (self::$clients as $subdomain => $client) {
            if ($client === $conn) {
                unset(self::$clients[$subdomain]);
                echo "Connection closed for {$subdomain}\n";
            }
        }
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
