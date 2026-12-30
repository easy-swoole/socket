<?php

declare(strict_types=1);

use EasySwoole\Socket\Tools\Client;
use EasySwoole\Socket\Tools\Protocol;
use PHPUnit\Framework\TestCase;
use Swoole\Coroutine\Socket;

final class ProtocolTest extends TestCase
{
    public function testPackAndUnpackRoundTrip(): void
    {
        $payload = 'payload';
        $packet = Protocol::pack($payload);

        self::assertSame(strlen($payload), Protocol::packDataLength(substr($packet, 0, 4)));
        self::assertSame($payload, Protocol::unpack($packet));
    }

    public function testPackDataLengthRejectsShortHeader(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('package header must be exactly 4 bytes');

        Protocol::packDataLength("\0\0\0");
    }

    public function testUnpackRejectsMissingHeader(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('package data must contain a 4-byte header');

        Protocol::unpack('abc');
    }

    public function testUnpackRejectsBodyLengthMismatch(): void
    {
        $this->expectException(LengthException::class);
        $this->expectExceptionMessage('package body length 3 does not match declared length 4');

        Protocol::unpack(pack('N', 4).'abc');
    }

    public function testUnpackAcceptsEmptyBody(): void
    {
        self::assertSame('', Protocol::unpack(Protocol::pack('')));
    }

    public function testSocketReaderRejectsInvalidMaximumLength(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('maximum package length must be greater than zero');

        $this->withPeer(static function (Client $client, Socket $peer): void {
            Protocol::socketReader($peer, 3.0, 0);
        });
    }

    public function testSocketReaderRejectsInvalidTimeout(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('socket read timeout must be greater than zero');

        $this->withPeer(static function (Client $client, Socket $peer): void {
            Protocol::socketReader($peer, 0);
        });
    }

    public function testSocketReaderUsesOneTimeoutForHeaderAndBody(): void
    {
        $result = 'not-run';
        $elapsed = 0.0;

        \Swoole\Coroutine\run(function () use (&$result, &$elapsed): void {
            $server = new Socket(AF_INET, SOCK_STREAM, 0);
            self::assertTrue($server->bind('127.0.0.1', 0));
            self::assertTrue($server->listen());
            $address = $server->getsockname();
            self::assertIsArray($address);

            \Swoole\Coroutine::create(static function () use ($server): void {
                $connection = $server->accept(1.0);
                self::assertInstanceOf(Socket::class, $connection);
                \Swoole\Coroutine::sleep(0.04);
                $connection->sendAll(pack('N', 4));
                \Swoole\Coroutine::sleep(0.04);
                $connection->sendAll('body');
                $connection->close();
            });

            $client = new Socket(AF_INET, SOCK_STREAM, 0);
            try {
                self::assertTrue($client->connect('127.0.0.1', $address['port'], 1.0));
                $startedAt = hrtime(true);
                $result = Protocol::socketReader($client, 0.06);
                $elapsed = (hrtime(true) - $startedAt) / 1_000_000_000;
                self::assertTrue($client->isClosed());
            } finally {
                $client->close();
                $server->close();
            }
        });

        self::assertNull($result);
        self::assertLessThan(0.075, $elapsed);
    }

    public function testSocketReaderReturnsNullWhenReceiveFails(): void
    {
        $result = 'not-run';

        \Swoole\Coroutine\run(function () use (&$result): void {
            $socket = new Socket(AF_INET, SOCK_STREAM, 0);
            try {
                $result = Protocol::socketReader($socket, 0.01);
            } finally {
                $socket->close();
            }
        });

        self::assertNull($result);
    }

    public function testClientRejectsInvalidMaximumLength(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('maximum package length must be greater than zero');

        new Client('/tmp/socket-test.sock', null, 3.0, 0);
    }

    public function testSafeSendIsOptionalAndDisabledByDefault(): void
    {
        $parameters = (new ReflectionMethod(Client::class, 'send'))->getParameters();
        $safeSend = $parameters[1];
        $timeout = $parameters[2];

        self::assertSame('safeSend', $safeSend->getName());
        self::assertSame('bool', (string) $safeSend->getType());
        self::assertTrue($safeSend->isDefaultValueAvailable());
        self::assertFalse($safeSend->getDefaultValue());
        self::assertSame('timeout', $timeout->getName());
        self::assertSame('float', (string) $timeout->getType());
        self::assertSame(3.0, $timeout->getDefaultValue());
    }

    public function testSafeSendRejectsInvalidTimeout(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('safe send timeout must be greater than zero');

        $this->withPeer(static function (Client $client): void {
            $client->send('payload', true, 0);
        });
    }

    public function testClientThrowsWhenConnectionFails(): void
    {
        \Swoole\Coroutine\run(function (): void {
            $path = sprintf('/tmp/easyswoole-socket-missing-%d.sock', getmypid());

            try {
                new Client($path, null, 0.01);
                self::fail('connection failure did not throw an exception');
            } catch (\RuntimeException $exception) {
                self::assertStringStartsWith('connection failed: [', $exception->getMessage());
            }
        });
    }

    public function testClientPreservesFrameBoundariesAndAcceptsMaximumBody(): void
    {
        $this->withPeer(function (Client $client, Socket $peer): void {
            $body = str_repeat("a\0", 32);
            self::assertSame(68, $client->send($body));
            self::assertSame(4, $client->send('', safeSend: true));
            self::assertSame($body, Protocol::socketReader($peer, 1, 64));
            self::assertSame('', Protocol::socketReader($peer, 1, 64));
            self::assertSame(68, Protocol::socketWriter($peer, $body));
            self::assertSame($body, $client->recv(1));
        });
    }

    public function testClientUsesNativeSocketAndConfiguredReadTimeout(): void
    {
        $this->withPeer(function (Client $client, Socket $peer): void {
            self::assertInstanceOf(Socket::class, $client->client());
            \Swoole\Coroutine::create(static function () use ($peer): void {
                \Swoole\Coroutine::sleep(0.15);
                Protocol::socketWriter($peer, 'delayed');
            });
            self::assertSame('delayed', $client->recv());
            self::assertTrue($client->isConnected());
            self::assertSame(0, $client->getErrCode());
        });
    }

    public function testUnixSocketClientExchangesFramesAndClosesOnTimeout(): void
    {
        $this->withPeer(function (Client $client, Socket $peer): void {
            self::assertSame(8, $client->send('ping'));
            self::assertSame('ping', Protocol::socketReader($peer));
            Protocol::socketWriter($peer, 'pong');
            self::assertSame('pong', $client->recv());
            self::assertNull($client->recv(0.02));
            self::assertFalse($client->isConnected());
            self::assertSame($client->client()->errCode, $client->getErrCode());
            self::assertNotSame('', $client->getErrMsg());
            self::assertSame('', $peer->recv(1, 1));
        }, unix: true);
    }

    public function testShortWriteClosesClientInBothTimeoutModes(): void
    {
        foreach ([false, true] as $safeSend) {
            $this->withPeer(function (Client $client, Socket $peer) use ($safeSend): void {
                $socket = $client->client();
                self::assertTrue($socket->setOption(SOL_SOCKET, SO_SNDBUF, 8192));
                self::assertTrue($peer->setOption(SOL_SOCKET, SO_RCVBUF, 8192));
                // The peer waits until the write times out before reading.
                $body = str_repeat('a', 2 * 1024 * 1024);
                self::assertFalse($client->send($body, safeSend: $safeSend, timeout: 0.02));
                self::assertTrue($socket->isClosed());
                self::assertFalse($client->isConnected());
                self::assertNotSame(0, $client->getErrCode());
                self::assertFalse($client->send('next'));
                self::assertSame(pack('N', strlen($body)), $peer->recvAll(4, 1));
            }, 0.1);
        }
    }

    public function testReaderAllowsIdleTimeoutButClosesOnIncompleteHeader(): void
    {
        $this->withPeer(function (Client $client, Socket $peer): void {
            self::assertNull(Protocol::socketReader($peer, 0.02));
            self::assertFalse($peer->isClosed());
            $client->client()->sendAll("\0\0");
            try {
                Protocol::socketReader($peer, 0.02);
                self::fail('short header accepted');
            } catch (UnexpectedValueException $e) {
                self::assertSame('incomplete package header', $e->getMessage());
                self::assertTrue($peer->isClosed());
            }
        });
    }

    public function testClientClosesWhenResponseTimesOutBeforeHeader(): void
    {
        $this->withPeer(function (Client $client, Socket $peer): void {
            self::assertSame(5, $client->send('A'));
            self::assertSame('A', Protocol::socketReader($peer, 1));

            // The peer has received A but has not sent its reply yet.
            self::assertNull($client->recv(0.02));
            self::assertFalse($client->isConnected());
            self::assertNotSame(0, $client->getErrCode());
            self::assertNotSame('', $client->getErrMsg());
            self::assertTrue($client->client()->isClosed());
            self::assertSame('', $peer->recv(1, 1));
        });
    }

    public function testClientClosesOnIdleTimeoutWithoutPendingRequest(): void
    {
        $this->withPeer(function (Client $client, Socket $peer): void {
            self::assertNull($client->recv(0.02));
            self::assertFalse($client->isConnected());
            self::assertSame('', $peer->recv(1, 1));
        });
    }

    public function testClientReusesConnectionAfterCompleteFramesButClosesOnBodyTimeout(): void
    {
        $this->withPeer(function (Client $client, Socket $peer): void {
            $peer->sendAll(Protocol::pack('').Protocol::pack('second').pack('N', 4));
            self::assertSame('', $client->recv(0));
            self::assertTrue($client->isConnected());
            self::assertSame('second', $client->recv(-1));
            self::assertNull($client->recv(0.02));
            self::assertFalse($client->isConnected());
            self::assertNotSame(0, $client->getErrCode());
        });
    }

    public function testClientClosesOnOversizeOrIncompleteBody(): void
    {
        foreach ([pack('N', 65), pack('N', 4).'a'] as $data) {
            $this->withPeer(function (Client $client, Socket $peer) use ($data): void {
                $peer->sendAll($data);
                $peer->close();
                self::assertNull($client->recv(1));
                self::assertFalse($client->isConnected());
                self::assertNotSame(0, $client->getErrCode());
            });
        }
    }

    private function withPeer(callable $check, float $timeout = 1.0, bool $unix = false): void
    {
        $error = null;
        \Swoole\Coroutine\run(function () use ($check, $timeout, $unix, &$error): void {
            $address = $unix ? sys_get_temp_dir().'/socket-'.bin2hex(random_bytes(6)).'.sock' : '127.0.0.1';
            $server = new Socket($unix ? AF_UNIX : AF_INET, SOCK_STREAM);
            try {
                self::assertTrue($server->bind($address, 0));
                self::assertTrue($server->listen());
                $client = new Client($address, $unix ? null : $server->getsockname()['port'], $timeout, 64);
                $peer = $server->accept(1);
                self::assertInstanceOf(Socket::class, $peer);
                $check($client, $peer);
            } catch (Throwable $e) {
                $error = $e;
            } finally {
                if (isset($peer) && $peer instanceof Socket && !$peer->isClosed()) {
                    $peer->close();
                }
                if (isset($client) && $client->isConnected()) {
                    $client->close();
                }
                $server->close();
                if ($unix && file_exists($address)) {
                    unlink($address);
                }
            }
        });
        if ($error !== null) {
            throw $error;
        }
    }
}
