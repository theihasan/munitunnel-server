<?php declare(strict_types=1);

namespace App\WS;

use Ratchet\ConnectionInterface;
use Ratchet\MessageComponentInterface;

class ControlWs implements MessageComponentInterface
{
    public function onOpen(ConnectionInterface $conn)
    {
        echo "New connection!\n";
    }

    public function onMessage(ConnectionInterface $from, $msg)
    {
       $data = json_decode((string) $msg, true);
       if (! is_array($data)) {
          $from->send(json_encode([
                'error' => 'Invalid message format',
                'data' => [
                    'message' => 'Expected JSON object'
                ]
          ]));
            return;
       }
       $event = $data['event'] ?? null;

       if (! is_string($event)) {
            $from->send(json_encode([
                    'error' => 'Invalid event',
                    'data' => [
                        'message' => 'Event must be a string'
                    ]
            ]));
                return;
       }

       match ($event) {
            'register' => $from->send(json_encode([
                'event' => 'registered',
                'data' => [
                    'publicUrl' => 'http://abc.localtest.me:8080!'
                ]
            ])),
            default => $from->send(json_encode([
                'error' => 'Unknown event',
                'data' => [
                    'message' => "Event '{$event}' is not recognized"
                ]
            ])),
       };
    }

    function onClose(ConnectionInterface $conn): void
    {
        echo "Connection closed!\n";
    }

    function onError(ConnectionInterface $conn, \Exception $e)
    {
        $conn->close();
    }
}
