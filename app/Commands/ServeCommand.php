<?php

namespace App\Commands;

use App\WS\ControlWs;
use App\WS\ProxyWs;
use Illuminate\Console\Command;
use Psr\Http\Message\ServerRequestInterface;
use Ratchet\Server\IoServer;
use React\EventLoop\Loop;
use React\Http\HttpServer;
use React\Http\Message\Response;
use React\Promise\Deferred;
use React\Socket\SocketServer;

class ServeCommand extends Command
{
    public static array $pendingRequests = [];
    public static array $pendingResponses = [];
    public static array $pendingTimeouts = [];
    protected $signature = 'serve {--host=127.0.0.1} {--port=8080} {--ws-port=8081} {--timeout=}';
    protected $description = 'Start the local ReactPHP HTTP server';

    public function handle(): int
    {
        $host  = (string) $this->option('host');
        $port  = (int) $this->option('port');
        $wsPort = (int) $this->option('ws-port');
        $timeoutOption = $this->option('timeout');
        $timeoutSeconds = is_numeric($timeoutOption) ? (int) $timeoutOption : 0;
        if ($timeoutSeconds <= 0) {
            $timeoutSeconds = (int) config('munitunnel.request_timeout', 15);
        }
        if ($timeoutSeconds <= 0) {
            $timeoutSeconds = 15;
        }
        $proxyPort = $wsPort + 1;

        $this->info("Starting server at http://{$host}:{$port}");

        $server = new HttpServer(function(ServerRequestInterface $request) use ($timeoutSeconds) {
            $path = $request->getUri()->getPath();
            $query = $request->getUri()->getQuery();
            $method = $request->getMethod();
            $headers = $request->getHeaders();
            $body = (string) $request->getBody();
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

            if (!ControlWs::hasClient($subdomain) && !ProxyWs::hasProxy($subdomain)) {
                return new Response(
                    404,
                    ['Content-Type' => 'text/plain; charset=utf-8'],
                    'Unknown subdomain.'
                );
            }

            if (!ProxyWs::hasProxy($subdomain)) {
                return new Response(
                    503,
                    ['Content-Type' => 'text/plain; charset=utf-8'],
                    'Proxy not connected.'
                );
            }
            $requestId = uniqid('req_', true);

            $deferred = new Deferred();
            self::$pendingResponses[$requestId] = $deferred;

            self::$pendingRequests[$requestId] = [
                'subdomain' => $subdomain,
                'method' => $method,
                'path' => $path,
                'query' => $query,
                'headers' => $headers,
                'body' => $body,
            ];

            self::$pendingTimeouts[$requestId] = Loop::addTimer($timeoutSeconds, function () use ($requestId) {
                $deferred = self::$pendingResponses[$requestId] ?? null;
                if ($deferred) {
                    $deferred->resolve(new Response(
                        504,
                        ['Content-Type' => 'text/plain; charset=utf-8'],
                        'Gateway Timeout.'
                    ));
                }

                unset(self::$pendingResponses[$requestId], self::$pendingRequests[$requestId], self::$pendingTimeouts[$requestId]);
            });
            ProxyWs::sendRequest($requestId);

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
