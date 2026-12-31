<?php

declare(strict_types=1);

namespace EasySwoole\Socket\Internal;

use EasySwoole\Socket\Bean\Response;
use EasySwoole\Socket\Client\Tcp;
use EasySwoole\Socket\Client\Udp;
use EasySwoole\Socket\Client\WebSocket;
use InvalidArgumentException;
use Swoole\Server;
use Swoole\WebSocket\Server as WebSocketServer;

/** @internal */
final class Sender
{
    public static function send(Server $server, Tcp|Udp $client, Response $response, string $data): bool
    {
        if ($client instanceof WebSocket) {
            $opCode = $response->getOpCode();
            $flags = $response->getFlags();
            if ($opCode === WEBSOCKET_OPCODE_PING || $opCode === WEBSOCKET_OPCODE_PONG) {
                if (strlen($data) > 125 || ($flags & SWOOLE_WEBSOCKET_FLAG_FIN) === 0) {
                    throw new InvalidArgumentException('WebSocket Ping and Pong require FIN and at most 125 bytes');
                }
            }

            /** @var WebSocketServer $server */
            return $server->push($client->fd, $data, $opCode, $flags);
        }

        if ($client instanceof Tcp) {
            return $server->send($client->fd, $data);
        }

        return $server->sendto($client->address, $client->port, $data, $client->serverSocket);
    }
}
