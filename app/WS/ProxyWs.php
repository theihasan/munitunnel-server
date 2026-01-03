<?php declare(strict_types=1);

namespace App\WS;

use Ratchet\ConnectionInterface;
use Ratchet\MessageComponentInterface;

class ProxyWs implements MessageComponentInterface
{
    private static  array $proxies = [];
    function onOpen(ConnectionInterface $conn)
    {
        echo "New Proxy WS connection\n";
    }

    function onClose(ConnectionInterface $conn)
    {
        foreach (self::$proxies as $requestId => $proxy) {
            if ($proxy === $conn) {
                unset(self::$proxies[$requestId]);
                echo "Proxy connection closed for requestId: {$requestId}\n";
            }
        }
    }

    function onError(ConnectionInterface $conn, \Exception $e)
    {
        $conn->close();
    }

    function onMessage(ConnectionInterface $from, $msg)
    {
        $data = json_decode((string)$msg, true);
        if (!is_array($data)) {
            return;
        }

        $event = $data['event'] ?? null;

        if($event !== 'registerProxy'){
            return;
        }

        $requestId = $data['data']['requestId'] ?? null;

        if (!is_string($requestId) || $requestId === '') {
            return;
        }

        self::$proxies[$requestId] = $from;
        echo "Registered proxy for requestId: {$requestId}\n";
    }
}
