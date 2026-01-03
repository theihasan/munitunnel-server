<?php

namespace App\Commands;

use Illuminate\Console\Command;
use Psr\Http\Message\ServerRequestInterface;
use Ratchet\Server\IoServer;
use React\EventLoop\Loop;
use React\Http\HttpServer;
use React\Http\Message\Response;
use React\Socket\SocketServer;

class ServeCommand extends Command
{
    protected $signature = 'serve {--host=127.0.0.1} {--port=8080} {--ws-port=8081}';
    protected $description = 'Start the local ReactPHP HTTP server';

    public function handle(): int
    {
        $host  = (string) $this->option('host');
        $port  = (int) $this->option('port');
        $wsPort = (int) $this->option('ws-port');

        $this->info("Starting server at http://{$host}:{$port}");

        $server = new HttpServer(function(ServerRequestInterface $request) {
            $path = $request->getUri()->getPath();

            if ($path === '/health') {
                return new Response(200, ['Content-Type' => 'application/json'], json_encode(['status' => 'ok']));
            }

            return new Response(404, ['Content-Type' => 'text/plain'], 'Not Found');
        });

        $httpSocket = new SocketServer("{$host}:{$port}");
        $server->listen($httpSocket);

        $wsSocket = new SocketServer("{$host}:{$wsPort}");
        new IoServer(
            new \Ratchet\Http\HttpServer(
                new \Ratchet\WebSocket\WsServer(
                    new \App\WS\ControlWs()
                )
            ),
            $wsSocket
        );

        $this->info("WS  : ws://{$host}:{$wsPort}  (control channel)");
        $this->info('Test WS with wscat: wscat -c ws://127.0.0.1:8081');

        Loop::run();
        return 0;
    }
}
