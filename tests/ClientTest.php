<?php

declare(strict_types=1);

use EasySwoole\Socket\Client\Tcp;
use EasySwoole\Socket\Client\Udp;
use EasySwoole\Socket\Client\WebSocket;
use PHPUnit\Framework\TestCase;
use Swoole\WebSocket\Frame;

final class ClientTest extends TestCase
{
    public function testTcpConnectionCannotBeRedirected(): void
    {
        $client = new Tcp(10, 2);
        self::assertSame(10, $client->fd);
        self::assertSame(2, $client->reactorId);

        $this->expectException(Error::class);
        $client->fd = 11;
    }

    public function testUdpPeerCannotBeRedirected(): void
    {
        $client = new Udp(7, '127.0.0.1', 9501);
        self::assertSame(7, $client->serverSocket);
        self::assertSame('127.0.0.1', $client->address);
        self::assertSame(9501, $client->port);

        $this->expectException(Error::class);
        $client->port = 9502;
    }

    public function testWebSocketKeepsSnapshotOfFrame(): void
    {
        $frame = new Frame();
        $frame->fd = 12;
        $frame->data = 'message';
        $frame->opcode = WEBSOCKET_OPCODE_BINARY;
        $frame->flags = SWOOLE_WEBSOCKET_FLAG_FIN | SWOOLE_WEBSOCKET_FLAG_COMPRESS;

        $client = new WebSocket($frame);
        $frame->fd = 13;
        $frame->data = 'changed';
        $frame->flags = 0;

        self::assertSame(12, $client->fd);
        self::assertNull($client->reactorId);
        self::assertSame('message', $client->data);
        self::assertSame(WEBSOCKET_OPCODE_BINARY, $client->opCode);
        self::assertSame(SWOOLE_WEBSOCKET_FLAG_FIN | SWOOLE_WEBSOCKET_FLAG_COMPRESS, $client->flags);
        self::assertTrue($client->isFinish());
        self::assertFalse((new WebSocket($frame))->isFinish());
    }

    public function testWebSocketFlagsAreReadOnly(): void
    {
        $client = new WebSocket(new Frame());

        $this->expectException(Error::class);
        $client->flags = 0;
    }
}
