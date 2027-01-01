<?php

declare(strict_types=1);

use EasySwoole\Socket\AbstractInterface\Controller;
use EasySwoole\Socket\AbstractInterface\ParserInterface;
use EasySwoole\Socket\Bean\Caller;
use EasySwoole\Socket\Bean\Response;
use EasySwoole\Socket\Client\Tcp;
use EasySwoole\Socket\Client\Udp;
use EasySwoole\Socket\Config;
use EasySwoole\Socket\Dispatcher;
use EasySwoole\Socket\Enum\ResponseStatus;
use EasySwoole\Socket\Enum\WebSocketOpCode;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Swoole\Coroutine\Http\Client;
use Swoole\WebSocket\CloseFrame;
use Swoole\WebSocket\Frame;
use Swoole\WebSocket\Server;

final class WebSocketIntegrationController extends Controller
{
    public function split(): void
    {
        $this->response()->setWebSocketFrame(WebSocketOpCode::BINARY, false);
        $this->responseImmediately("\xff");
        $this->response()->setWebSocketFrame(WebSocketOpCode::CONTINUATION);
        $this->response()->setMessage("\xaa");
    }

    public function fail(): void
    {
        $this->response()->setWebSocketFrame(WebSocketOpCode::BINARY, false);
        throw new RuntimeException('before sending');
    }

    public function abort(): void
    {
        $this->response()->setWebSocketFrame(WebSocketOpCode::BINARY, false);
        $this->responseImmediately('incomplete');
        throw new RuntimeException('after first fragment');
    }
}

final class WebSocketIntegrationTest extends TestCase
{
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testClientInitiatedCloseIsAcknowledgedOnlyBySwoole(): void
    {
        $parser = $this->createMock(ParserInterface::class);
        $parser->expects(self::never())->method('decode');
        $parser->expects(self::never())->method('encode');
        $dispatcher = new Dispatcher(new Config($parser));
        $server = new Server('127.0.0.1', 0, SWOOLE_BASE);
        $server->set(['worker_num' => 1, 'open_websocket_close_frame' => true]);
        $received = [];
        $server->on('message', static function (Server $server, Frame $frame) use ($dispatcher, &$received): void {
            $received[] = $frame->opcode;
            $dispatcher->dispatchWebSocket($server, $frame);
        });
        $error = null;
        $server->on('workerStart', static function (Server $server) use (&$error): void {
            $client = new Client('127.0.0.1', $server->port);
            $client->set(['timeout' => 2.0, 'open_websocket_close_frame' => true]);
            try {
                self::assertTrue($client->upgrade('/'));
                $request = new CloseFrame();
                $request->code = 4003;
                $request->reason = 'leaving';
                self::assertTrue($client->push($request));

                $reply = $client->recv();
                self::assertInstanceOf(CloseFrame::class, $reply);
                self::assertSame($request->code, $reply->code);
                self::assertSame($request->reason, $reply->reason);
                self::assertSame('', $client->recv());
            } catch (Throwable $e) {
                $error = $e;
            } finally {
                $client->close();
                $server->shutdown();
            }
        });
        $server->start();
        if ($error !== null) {
            throw $error;
        }
        self::assertSame([WEBSOCKET_OPCODE_CLOSE], $received);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testFragmentedMessageAndFailureBeforeOrAfterFirstFragment(): void
    {
        $config = new Config(new class implements ParserInterface {
            public function decode(string $raw, Tcp|Udp $client): Caller
            {
                return new Caller(WebSocketIntegrationController::class, $raw);
            }

            public function encode(Response $response, Tcp|Udp $client): ?string
            {
                return $response->getMessage();
            }
        });
        $config->setOnException(static function (Throwable $error, ?Caller $caller, Response $response): void {
            $response->setWebSocketClose(1011, 'server error');
            if ($caller->action === 'abort') {
                $response->setStatus(ResponseStatus::CLOSE);
                return;
            }

            $response->setWebSocketFrame(WebSocketOpCode::TEXT);
            $response->setMessage('request failed');
            $response->setStatus(ResponseStatus::RESPONSE_AND_CLOSE);
        });

        $dispatcher = new Dispatcher($config);
        $server = new Server('127.0.0.1', 0, SWOOLE_BASE);
        $compression = defined('SWOOLE_HAVE_ZLIB') && SWOOLE_HAVE_ZLIB;
        $server->set(['worker_num' => 1, 'websocket_compression' => $compression]);
        $server->on('message', [$dispatcher, 'dispatchWebSocket']);
        $error = null;
        $server->on('workerStart', function (Server $server) use (&$error, $compression): void {
            try {
                $this->checkConnection($server->port, false, 'fail');
                $this->checkConnection($server->port, false, 'abort');
                if ($compression) {
                    $this->checkConnection($server->port, true, 'fail');
                    $this->checkConnection($server->port, true, 'abort');
                }
            } catch (Throwable $e) {
                $error = $e;
            } finally {
                $server->shutdown();
            }
        });
        $server->start();
        if ($error !== null) {
            throw $error;
        }
    }

    private function checkConnection(int $port, bool $compression, string $action): void
    {
        $client = new Client('127.0.0.1', $port);
        $client->set([
            'timeout' => 2.0,
            'websocket_compression' => $compression,
            'open_websocket_close_frame' => true,
        ]);
        try {
            self::assertTrue($client->upgrade('/'));
            self::assertSame($compression, isset($client->headers['sec-websocket-extensions']));
            self::assertTrue($client->push('split'));
            $reply = $client->recv();
            self::assertInstanceOf(Frame::class, $reply);
            self::assertSame(WEBSOCKET_OPCODE_BINARY, $reply->opcode);
            self::assertSame("\xff\xaa", $reply->data);

            self::assertTrue($client->push($action));
            if ($action === 'fail') {
                $reply = $client->recv();
                self::assertInstanceOf(Frame::class, $reply);
                self::assertSame(WEBSOCKET_OPCODE_TEXT, $reply->opcode);
                self::assertSame('request failed', $reply->data);
            }

            $close = $client->recv();
            self::assertInstanceOf(CloseFrame::class, $close);
            self::assertSame(1011, $close->code);
            self::assertSame('server error', $close->reason);
        } finally {
            $client->close();
        }
    }
}
