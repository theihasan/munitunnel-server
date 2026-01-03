<?php

namespace App\Commands;

use Illuminate\Console\Command;
use Psr\Http\Message\ServerRequestInterface;
use React\EventLoop\Loop;
use React\Http\HttpServer;
use React\Http\Message\Response;
use React\Socket\SocketServer;

class ServeCommand extends Command
{
    protected $signature = 'serve {--host=127.0.0.1} {--port=8080}';
    protected $description = 'Start the local ReactPHP HTTP server';

    public function handle(): int
    {
        $host  = (string) $this->option('host');
        $port  = (int) $this->option('port');

        $this->info("Starting server at http://{$host}:{$port}");

        $server = new HttpServer(function(ServerRequestInterface $request) {
            $path = $request->getUri()->getPath();

            if ($path === '/health') {
                return new Response(200, ['Content-Type' => 'application/json'], json_encode(['status' => 'ok']));
            }

            return new Response(404, ['Content-Type' => 'text/plain'], 'Not Found');
        });

        $socket = new SocketServer("{$host}:{$port}");
        $server->listen($socket);
        Loop::run();
        return 0;
    }
}
