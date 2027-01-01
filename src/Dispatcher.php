<?php
/**
 * Created by PhpStorm.
 * User: yf
 * Date: 2018/5/25
 * Time: 下午3:16
 */

namespace EasySwoole\Socket;


use EasySwoole\Socket\AbstractInterface\Controller;
use EasySwoole\Socket\Bean\Caller;
use EasySwoole\Socket\Bean\Response;
use EasySwoole\Socket\Client\Tcp;
use EasySwoole\Socket\Client\Udp;
use EasySwoole\Socket\Client\WebSocket;
use EasySwoole\Socket\Enum\WebSocketOpCode;
use EasySwoole\Socket\Exception\InvalidController;
use EasySwoole\Socket\Internal\Sender;
use Swoole\Server;
use Swoole\WebSocket\Frame;
use Swoole\WebSocket\Server as WebSocketServer;
use Throwable;

class Dispatcher
{
    private Config $config;

    public function __construct(Config $config)
    {
        $this->config = $config;
    }

    public function dispatchTcp(Server $server, string $data, int $fd, int $reactorId): void
    {
        $this->dispatchClient($server, $data, new Tcp($fd, $reactorId));
    }

    public function dispatchUdp(
        Server $server,
        string $data,
        int $serverSocket,
        string $address,
        int $port
    ): void {
        $this->dispatchClient($server, $data, new Udp($serverSocket, $address, $port));
    }

    public function dispatchWebSocket(WebSocketServer $server, Frame $frame): void
    {
        // 客户端发起的关闭握手由 Swoole 应答。
        if ($frame->opcode === WebSocketOpCode::CLOSE->value) {
            return;
        }

        $this->dispatchClient($server, $frame->data, new WebSocket($frame));
    }

    private function dispatchClient(Server $server, string $data, Tcp|Udp $client): void
    {
        $caller = null;
        $response = new Response();
        $parser = $this->config->getParser();
        $onException = $this->config->getOnException();
        $close = true;

        try {
            // 请求阶段，异常回调可以修改即将发送的响应。
            try {
                $caller = $parser->decode($data, $client);
                if ($caller !== null) {
                    $controller = $this->createController($caller);
                    $controller->__setContext($server, $client, $caller, $response);
                    $controller->__hook();
                }
            } catch (Throwable $exception) {
                if ($onException === null) {
                    throw $exception;
                }

                $response->setMessage(null);
                $onException($exception, $caller, $response, $server, $client, $data);
                $onException = null;
            }

            // 响应阶段只执行一次，编码或发送失败后不再回包。
            $status = $response->getStatus();
            try {
                if ($status->shouldSend()) {
                    $payload = $parser->encode($response, $client);
                    if ($payload !== null) {
                        $this->send($server, $client, $response, $payload);
                    }
                }
            } catch (Throwable $exception) {
                if ($onException === null) {
                    throw $exception;
                }

                $onException($exception, $caller, $response, $server, $client, $data);
            }

            $close = $status->shouldClose() || $response->getStatus()->shouldClose();
        } finally {
            if ($close) {
                $this->close($server, $client, $response);
            }
        }
    }

    private function createController(Caller $caller): Controller
    {
        $class = $caller->controllerClass;
        if ($class === null || !is_a($class, Controller::class, true)) {
            throw new InvalidController('invalid controller class: '.var_export($class, true));
        }

        return new $class();
    }

    private function send(Server $server, Tcp|Udp $client, Response $response, string $data): void
    {
        if ($client instanceof Tcp && !$server->exist($client->fd)) {
            return;
        }

        if (!Sender::send($server, $client, $response, $data)) {
            $operation = match (true) {
                $client instanceof WebSocket => 'push',
                $client instanceof Tcp => 'send',
                default => 'sendto',
            };
            throw new \RuntimeException("Swoole server {$operation} failed", swoole_last_error());
        }
    }

    private function close(Server $server, Tcp|Udp $client, Response $response): void
    {
        if ($client instanceof Udp || !$server->exist($client->fd)) {
            return;
        }

        if ($client instanceof WebSocket) {
            /** @var WebSocketServer $server */
            $server->disconnect(
                $client->fd, $response->getCode(), $response->getReason()
            );
        } else {
            $server->close($client->fd);
        }
    }
}
