<?php

namespace App\Commands;

use App\WS\ControlWs;
use Illuminate\Console\Command;
use Psr\Http\Message\ServerRequestInterface;
use Ratchet\Server\IoServer;
use React\EventLoop\Loop;
use React\Http\HttpServer;
use React\Http\Message\Response;
use React\Promise\Deferred;
use React\Socket\SocketServer;
use Ramsey\Uuid\Uuid;

class ServeCommand extends Command
{
    public static array $pendingRequests = [];
    public static array $pendingResponses = [];
    protected $signature = 'serve {--host=127.0.0.1} {--port=8080} {--ws-port=8081}';
    protected $description = 'Start the local ReactPHP HTTP server';

    public function handle(): int
    {
        $host  = (string) $this->option('host');
        $port  = (int) $this->option('port');
        $wsPort = (int) $this->option('ws-port');
        $proxyPort = $wsPort + 1;

        $this->info("Starting server at http://{$host}:{$port}");

        $server = new HttpServer(function(ServerRequestInterface $request) {
            $path = $request->getUri()->getPath();
            $host = $request->getUri()->getHost();
            if ($host === '') {
                $host = $request->getHeaderLine('Host');
            }

            $subdomain = $host !== '' ? explode('.', $host)[0] : '';

            if ($subdomain === '') {
                return new Response(
                    400,
                    ['Content-Type' => 'text/plain; charset=utf-8'],
                    'Missing subdomain.'
                );
            }

            if (!ControlWs::hasClient($subdomain)) {
                return new Response(
                    404,
                    ['Content-Type' => 'text/plain; charset=utf-8'],
                    'Unknown subdomain.'
                );
            }
            $requestId = uniqid('req_', true);

            $deferred = new Deferred();
            self::$pendingResponses[$requestId] = $deferred;

            self::$pendingRequests[$requestId] = [
                'subdomain' => $subdomain,
                'path' => $path,
            ];

            ControlWs::notify($subdomain, [
                'event' => 'createProxy',
                'data' => [
                    'requestId' => $requestId,
                ]
            ]);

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
}
