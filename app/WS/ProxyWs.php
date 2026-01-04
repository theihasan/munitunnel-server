<?php declare(strict_types=1);

namespace App\WS;

use App\Commands\ServeCommand;
use Ratchet\ConnectionInterface;
use Ratchet\MessageComponentInterface;
use React\EventLoop\Loop;
use React\Http\Message\Response;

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

    public function onMessage(ConnectionInterface $from, $msg)
    {
        $data = json_decode((string)$msg, true);
        if (!is_array($data)) return;

        $event = $data['event'] ?? null;

        if ($event === 'httpResponse') {
            $requestId = $data['data']['requestId'] ?? null;
            $status    = $data['data']['status'] ?? 200;
            $body      = $data['data']['body'] ?? '';

            if (!is_string($requestId) || $requestId === '') return;

            $timer = ServeCommand::$pendingTimeouts[$requestId] ?? null;
            if ($timer) {
                Loop::cancelTimer($timer);
                unset(ServeCommand::$pendingTimeouts[$requestId]);
            }

            $deferred = ServeCommand::$pendingResponses[$requestId] ?? null;
            if ($deferred) {
                $deferred->resolve(new Response(
                    (int)$status,
                    ['Content-Type' => 'text/plain; charset=utf-8'],
                    (string)$body
                ));

                unset(ServeCommand::$pendingResponses[$requestId], ServeCommand::$pendingRequests[$requestId], self::$proxies[$requestId]);
            }

            echo "Resolved HTTP response for {$requestId}\n";
            return;
        }

        if ($event !== 'registerProxy') return;

        $requestId = $data['data']['requestId'] ?? null;
        if (!is_string($requestId) || $requestId === '') return;

        self::$proxies[$requestId] = $from;

        Loop::futureTick(function () use ($requestId) {
            self::sendRequest($requestId);
        });

        echo "Registered proxy for requestId: {$requestId}\n";
    }


    public static function sendRequest(string $requestId)
    {
        if (!isset(self::$proxies[$requestId])) {
            return;
        }

        $request = ServeCommand::$pendingRequests[$requestId] ?? null;

        if (! $request) {
            return;
        }

        $proxy = self::$proxies[$requestId];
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

    public static function releaseProxy(string $requestId, bool $close = true): void
    {
        if (!isset(self::$proxies[$requestId])) {
            return;
        }

        $proxy = self::$proxies[$requestId];
        unset(self::$proxies[$requestId]);

        if ($close) {
            $proxy->close();
        }
    }
}
