<?php

declare(strict_types=1);

use EasySwoole\Socket\AbstractInterface\Controller;
use EasySwoole\Socket\AbstractInterface\ParserInterface;
use EasySwoole\Socket\Bean\Caller;
use EasySwoole\Socket\Bean\Response;
use EasySwoole\Socket\Client\Tcp;
use EasySwoole\Socket\Client\Udp;
use EasySwoole\Socket\Client\WebSocket;
use EasySwoole\Socket\Config;
use EasySwoole\Socket\Dispatcher;
use EasySwoole\Socket\Enum\ResponseStatus;
use EasySwoole\Socket\Enum\WebSocketOpCode;
use EasySwoole\Socket\Exception\InvalidController;
use PHPUnit\Framework\TestCase;
use Swoole\Server;
use Swoole\WebSocket\Frame;

final class UnsafeControllerTarget
{
    public static bool $constructed = false;

    public function __construct()
    {
        self::$constructed = true;
    }
}

final class DispatcherTestController extends Controller
{
    public function handle(): void
    {
        $this->response()->setMessage('ok');
    }

    public function nested(): void
    {
        $fd = $this->client()->fd;
        if ($fd === 10) {
            ($this->caller()->args['dispatchInner'])();
        }
        $this->responseImmediately('direct-'.$fd);
        $this->response()->setMessage('auto-'.$fd);
        $this->response()->setStatus(ResponseStatus::RESPONSE_AND_CLOSE);
    }

    public function webSocketFrame(): void
    {
        $args = $this->caller()->args;
        $this->response()->setWebSocketFrame($args['opCode'], $args['finish']);
        if ($args['immediate']) {
            $this->response()->setStatus(ResponseStatus::WITHOUT_RESPONSE);
            $this->responseImmediately($args['payload']);
        }
    }

    public function fail(): void
    {
        $response = $this->response();
        $response->setMessage(['secret' => 'private business data']);
        $response->setStatus(ResponseStatus::WITHOUT_RESPONSE);
        $response->setWebSocketClose(4001, 'disconnect');
        $response->setWebSocketFrame(WebSocketOpCode::BINARY, false);
        throw $this->caller()->args['error'];
    }
}

final class LocalExceptionController extends Controller
{
    public function sendNow(): void
    {
        $this->response()->setStatus(ResponseStatus::WITHOUT_RESPONSE);
        $this->responseImmediately('already sent');
    }

    public function handle(): void
    {
        throw $this->caller()->args['error'];
    }

    protected function onException(Throwable $throwable): void
    {
        if (!$throwable instanceof DomainException) {
            parent::onException($throwable);
        }
        $this->response()->setMessage('handled locally');
    }

    protected function afterAction(?string $actionName): void
    {
        if (isset($this->caller()->args['afterError'])) {
            throw $this->caller()->args['afterError'];
        }
        $this->response()->setMessage($this->response()->getMessage().' / after');
    }
}

final class DispatcherTestParser implements ParserInterface
{
    public function __construct(
        private readonly Caller $caller,
        private readonly bool $failEncode = false
    ) {
    }

    public function decode(string $raw, Tcp|Udp $client): ?Caller
    {
        return $this->caller;
    }

    public function encode(Response $response, Tcp|Udp $client): ?string
    {
        if ($this->failEncode) {
            throw new \RuntimeException('encode failed');
        }

        return null;
    }
}

final class ExceptionFlowParser implements ParserInterface
{
    public array $encoded = [];
    public ?Throwable $encodeError = null;
    public ?Throwable $decodeError = null;
    public ?Throwable $actionError = null;

    public function decode(string $raw, Tcp|Udp $client): ?Caller
    {
        if ($this->decodeError !== null) {
            throw $this->decodeError;
        }

        return new Caller(
            DispatcherTestController::class,
            $this->actionError === null ? 'handle' : 'fail',
            ['error' => $this->actionError]
        );
    }

    public function encode(Response $response, Tcp|Udp $client): ?string
    {
        $this->encoded[] = $response;
        if ($this->encodeError !== null) {
            throw $this->encodeError;
        }

        return $response->getStatus()->value.'|'.$response->getMessage();
    }
}

final class CapturingParser implements ParserInterface
{
    public Tcp|Udp|null $decodedClient = null;
    public Tcp|Udp|null $encodedClient = null;

    public function decode(string $raw, Tcp|Udp $client): ?Caller
    {
        $this->decodedClient = $client;

        return null;
    }

    public function encode(Response $response, Tcp|Udp $client): ?string
    {
        $this->encodedClient = $client;

        return null;
    }
}

final class ResponseParser implements ParserInterface
{
    public function __construct(private readonly string $encodedData)
    {
    }

    public function decode(string $raw, Tcp|Udp $client): ?Caller
    {
        return null;
    }

    public function encode(Response $response, Tcp|Udp $client): ?string
    {
        return $this->encodedData;
    }
}

final class WithoutResponseController extends Controller
{
    public function handle(): void
    {
        $this->response()->setStatus(ResponseStatus::WITHOUT_RESPONSE);
    }
}

final class WithoutResponseParser implements ParserInterface
{
    public int $encodeCalls = 0;

    public function decode(string $raw, Tcp|Udp $client): ?Caller
    {
        return new Caller(WithoutResponseController::class, 'handle');
    }

    public function encode(Response $response, Tcp|Udp $client): ?string
    {
        ++$this->encodeCalls;

        return 'unexpected-response';
    }
}

final class CloseResponseController extends Controller
{
    public function handle(): void
    {
        $args = $this->caller()->args;
        $response = $this->response();
        $response->setStatus($args['status']);
        $response->setWebSocketClose($args['code'] ?? SWOOLE_WEBSOCKET_CLOSE_NORMAL, $args['reason'] ?? '');
    }
}

final class CloseResponseParser implements ParserInterface
{
    public int $encodeCalls = 0;

    public function __construct(private readonly array $responseOptions)
    {
    }

    public function decode(string $raw, Tcp|Udp $client): ?Caller
    {
        return new Caller(CloseResponseController::class, 'handle', $this->responseOptions);
    }

    public function encode(Response $response, Tcp|Udp $client): ?string
    {
        ++$this->encodeCalls;

        return 'encoded-response';
    }
}

final class RecordingServer extends \Swoole\WebSocket\Server
{
    public array $sent = [];
    public array $sentTo = [];
    public array $pushed = [];
    public array $closed = [];
    public array $disconnected = [];

    public function __construct(
        private readonly bool $sendResult = true,
        private readonly bool $exists = true,
        private readonly bool $closeResult = true
    ) {
    }

    public function exist(int $fd): bool
    {
        return $this->exists;
    }

    public function send(string|int $fd, string $sendData, int $serverSocket = -1): bool
    {
        $this->sent[] = [$fd, $sendData, $serverSocket];

        return $this->sendResult;
    }

    public function sendto(string $ip, int $port, string $sendData, int $serverSocket = -1): bool
    {
        $this->sentTo[] = [$ip, $port, $sendData, $serverSocket];

        return $this->sendResult;
    }

    public function push(
        int $fd,
        Frame|string $data,
        int $opcode = WEBSOCKET_OPCODE_TEXT,
        int $flags = SWOOLE_WEBSOCKET_FLAG_FIN
    ): bool {
        $this->pushed[] = [$fd, $data, $opcode, $flags];

        return $this->sendResult;
    }

    public function close(int $fd, bool $reset = false): bool
    {
        $this->closed[] = [$fd, $reset];

        return $this->closeResult;
    }

    public function disconnect(
        int $fd,
        int $code = SWOOLE_WEBSOCKET_CLOSE_NORMAL,
        string $reason = ''
    ): bool {
        $this->disconnected[] = [$fd, $code, $reason];

        return $this->closeResult;
    }
}

final class DispatcherTest extends TestCase
{
    protected function setUp(): void
    {
        UnsafeControllerTarget::$constructed = false;
    }

    public function testRejectsInvalidControllerBeforeConstruction(): void
    {
        $caller = new Caller();
        $caller->controllerClass = UnsafeControllerTarget::class;
        $handled = [];

        $this->dispatcher($caller, false, $handled)->dispatchTcp(new RecordingServer(), 'request', 1, 0);

        self::assertFalse(UnsafeControllerTarget::$constructed);
        self::assertCount(1, $handled);
        self::assertInstanceOf(InvalidController::class, $handled[0]);
    }

    public function testRoutesEncodeExceptionToExceptionHandler(): void
    {
        $caller = new Caller(DispatcherTestController::class, 'handle');
        $handled = [];

        $this->dispatcher($caller, true, $handled)->dispatchTcp(new RecordingServer(), 'request', 1, 0);

        self::assertCount(1, $handled);
        self::assertSame('encode failed', $handled[0]->getMessage());
    }

    public function testOnlyUnhandledControllerExceptionsReachDispatcher(): void
    {
        $request = new Caller(LocalExceptionController::class, 'handle');
        $parser = $this->createStub(ParserInterface::class);
        $parser->method('decode')->willReturn($request);
        $parser->method('encode')->willReturnCallback(static fn(Response $r) => $r->getMessage());
        $config = new Config($parser);
        $errors = [];
        $config->setOnException(static function (Throwable $e, ?Caller $caller, Response $response) use (&$errors) {
            $errors[] = [$e, $caller];
            $response->setMessage('handled globally');
        });
        $dispatcher = new Dispatcher($config);
        $server = new RecordingServer();

        $request->args = ['error' => new DomainException()];
        $dispatcher->dispatchTcp($server, 'local', 1, 0);
        self::assertSame([], $errors);
        self::assertSame([[1, 'handled locally / after', -1]], $server->sent);
        self::assertSame([], $server->closed);

        $error = new RuntimeException();
        $request->args = ['error' => $error];
        $dispatcher->dispatchTcp($server, 'global', 1, 0);
        self::assertSame([[$error, $request]], $errors);
        self::assertCount(2, $server->sent);
        self::assertSame([1, 'handled globally', -1], $server->sent[1]);
    }

    public function testImmediateResponseIsNotRepeatedWhenAfterActionThrows(): void
    {
        $request = new Caller(LocalExceptionController::class, 'sendNow');
        $error = new RuntimeException('after');
        $request->args = ['afterError' => $error];
        $parser = $this->createMock(ParserInterface::class);
        $parser->method('decode')->willReturn($request);
        $parser->expects(self::never())->method('encode');
        $config = new Config($parser);
        $errors = [];
        $config->setOnException(static function (Throwable $e) use (&$errors) {
            $errors[] = $e;
        });

        $server = new RecordingServer();
        (new Dispatcher($config))->dispatchTcp($server, 'request', 42, 0);

        self::assertSame([$error], $errors);
        self::assertSame([[42, 'already sent', -1]], $server->sent);
        self::assertSame([], $server->closed);
    }

    public function testOnlyFinalControllerFailureReachesGlobalHandler(): void
    {
        $request = new Caller(LocalExceptionController::class, 'handle');
        $actionError = new RuntimeException('action');
        $afterError = new Error('after');
        $request->args = ['error' => $actionError, 'afterError' => $afterError];
        $handled = [];
        $this->dispatcher($request, false, $handled)->dispatchTcp(new RecordingServer(), 'request', 1, 0);

        self::assertSame([$afterError], $handled);
        self::assertSame($actionError, $afterError->getPrevious());
    }

    public function testDecodeFailureProvidesRawContextAndSendsCustomizedResponseOnce(): void
    {
        $parser = new ExceptionFlowParser();
        $parser->decodeError = new JsonException('private decoder details');
        $config = new Config($parser);
        $received = [];
        $config->setOnException(static function (
            Throwable $e,
            ?Caller $request,
            Response $response,
            Server $server,
            Tcp|Udp $client,
            string $raw
        ) use (&$received) {
            $received[] = [$e, $request, $response, $response->getMessage(), $server, $client->fd, $raw];
            $response->setMessage('invalid request');
        });

        $server = new RecordingServer();
        (new Dispatcher($config))->dispatchTcp($server, 'bad json', 15, 0);

        self::assertCount(1, $parser->encoded);
        self::assertSame([
            [$parser->decodeError, null, $parser->encoded[0], null, $server, 15, 'bad json'],
        ], $received);
        self::assertSame([[15, 'OK|invalid request', -1]], $server->sent);
        self::assertSame([], $server->closed);
    }

    public function testUnhandledActionFailureClosesWithoutRespondingAndRethrowsOriginal(): void
    {
        $parser = new ExceptionFlowParser();
        $parser->actionError = new TypeError('action');
        $server = new RecordingServer(closeResult: false);
        try {
            $this->transportDispatcher($parser)->dispatchTcp($server, 'request', 16, 0);
            self::fail('missing original exception');
        } catch (TypeError $error) {
            self::assertSame($parser->actionError, $error);
        }
        self::assertSame([], $parser->encoded);
        self::assertSame([], $server->sent);
        self::assertSame([[16, false]], $server->closed);
    }

    public function testUnhandledDecodeFailureClosesWithoutResponding(): void
    {
        $parser = new ExceptionFlowParser();
        $parser->decodeError = new JsonException('decode failed');
        $server = new RecordingServer();
        try {
            $this->transportDispatcher($parser)->dispatchTcp($server, 'request', 16, 0);
            self::fail('missing original exception');
        } catch (JsonException $e) {
            self::assertSame($parser->decodeError, $e);
        }

        self::assertSame([], $parser->encoded);
        self::assertSame([], $server->sent);
        self::assertSame([[16, false]], $server->closed);
    }

    public function testNestedDispatchKeepsOriginalConnectionEvenWithSharedCaller(): void
    {
        $shared = new Caller(DispatcherTestController::class, 'nested');
        $parser = $this->createStub(ParserInterface::class);
        $parser->method('decode')->willReturn($shared);
        $parser->method('encode')->willReturnCallback(static fn(Response $r) => $r->getMessage());
        $dispatcher = $this->transportDispatcher($parser);
        $server = new RecordingServer();
        $shared->args['dispatchInner'] = static fn() => $dispatcher->dispatchTcp($server, 'inner', 20, 0);

        $dispatcher->dispatchTcp($server, 'outer', 10, 0);

        self::assertSame([
            [20, 'direct-20', -1], [20, 'auto-20', -1],
            [10, 'direct-10', -1], [10, 'auto-10', -1],
        ], $server->sent);
        self::assertSame([[20, false], [10, false]], $server->closed);
    }

    public function testNestedDispatchDoesNotShareRequestOrResponse(): void
    {
        $parser = new ExceptionFlowParser();
        $parser->actionError = new LogicException('outer');
        $config = new Config($parser);
        $server = new RecordingServer();
        $dispatcher = new Dispatcher($config);
        $config->setOnException(static function (
            Throwable $e, ?Caller $request, Response $response, Server $server, Tcp|Udp $client
        ) use ($parser, $dispatcher): void {
            $parser->actionError = null;
            $dispatcher->dispatchTcp($server, 'inner', 22, 0);
            $response->setStatus(ResponseStatus::RESPONSE_AND_CLOSE);
            $response->setMessage('outer-'.$client->fd);
        });
        $dispatcher->dispatchTcp($server, 'outer', 21, 0);
        self::assertSame([[22, 'OK|ok', -1], [21, 'RESPONSE_AND_CLOSE|outer-21', -1]], $server->sent);
        self::assertNotSame($parser->encoded[0], $parser->encoded[1]);
        self::assertSame([[21, false]], $server->closed);
    }

    public function testActionErrorClearsOnlyMessageAndPreservesWebSocketOptions(): void
    {
        $parser = new ExceptionFlowParser();
        $parser->actionError = new RuntimeException('private failure');
        $config = new Config($parser);
        $calls = [];
        $config->setOnException(static function (
            Throwable $e, ?Caller $request, Response $response, Server $server, Tcp|Udp $client
        ) use (&$calls) {
            $calls[] = [$e, $request->action, $client->fd, $response->getMessage(),
                $response->getStatus(), $response->getCode(), $response->getReason(),
                $response->getOpCode(), $response->isFinish()];
            $response->setStatus(ResponseStatus::RESPONSE_AND_CLOSE);
            $response->setWebSocketFrame(WebSocketOpCode::TEXT);
            $response->setMessage('request failed');
        });
        $frame = new Frame();
        $frame->fd = 17;
        $frame->data = 'data';
        $server = new RecordingServer();
        (new Dispatcher($config))->dispatchWebSocket($server, $frame);

        self::assertSame([[$parser->actionError, 'fail', 17, null,
            ResponseStatus::WITHOUT_RESPONSE, 4001, 'disconnect', WebSocketOpCode::BINARY, false]], $calls);
        self::assertSame([
            [17, 'RESPONSE_AND_CLOSE|request failed', WEBSOCKET_OPCODE_TEXT, SWOOLE_WEBSOCKET_FLAG_FIN],
        ], $server->pushed);
        self::assertSame([[17, 4001, 'disconnect']], $server->disconnected);
    }

    public function testEncodeFailureRetainsContextWithoutEncodingOrSendingAgain(): void
    {
        $parser = new ExceptionFlowParser();
        $parser->encodeError = new JsonException('invalid utf8');
        $config = new Config($parser);
        $calls = [];
        $config->setOnException(static function (
            Throwable $e, ?Caller $request, Response $response, Server $server, Tcp|Udp $client, string $raw
        ) use (&$calls) {
            $calls[] = [$e, $request->action, $response->getMessage(), $server, $client->port, $raw];
            self::assertInstanceOf(Udp::class, $client);
            $response->setMessage('encoding failed');
        });
        $server = new RecordingServer();
        (new Dispatcher($config))->dispatchUdp($server, 'request', 2, '127.0.0.1', 9200);
        self::assertSame([[$parser->encodeError, 'handle', 'ok', $server, 9200, 'request']], $calls);
        self::assertCount(1, $parser->encoded);
        self::assertSame([], $server->sentTo);
        self::assertSame([], $server->closed);
    }

    public function testUnhandledEncodeFailureClosesWithoutSendingOrRetrying(): void
    {
        $parser = new ExceptionFlowParser();
        $parser->encodeError = new JsonException('encode');
        $server = new RecordingServer();

        try {
            $this->transportDispatcher($parser)->dispatchTcp($server, 'request', 23, 0);
            self::fail('missing encoding exception');
        } catch (JsonException $error) {
            self::assertSame($parser->encodeError, $error);
        }

        self::assertCount(1, $parser->encoded);
        self::assertSame([], $server->sent);
        self::assertSame([[23, false]], $server->closed);
    }

    public function testNullEncodingStillClosesWhenRequestedByCallback(): void
    {
        $parser = $this->createMock(ParserInterface::class);
        $parser->expects(self::once())->method('decode')->willThrowException(new JsonException());
        $parser->expects(self::once())->method('encode')->willReturn(null);
        $config = new Config($parser);
        $config->setOnException(static function (Throwable $e, ?Caller $caller, Response $response) {
            $response->setStatus(ResponseStatus::RESPONSE_AND_CLOSE);
        });

        $server = new RecordingServer();
        (new Dispatcher($config))->dispatchTcp($server, 'request', 24, 0);
        self::assertSame([], $server->sent);
        self::assertSame([[24, false]], $server->closed);
    }

    public function testCallbackFailureEscapesWithoutSendingAndClosesEvenAfterStatusChange(): void
    {
        $parser = new ExceptionFlowParser();
        $parser->actionError = new LogicException('action');
        $config = new Config($parser);
        $failure = new Error('callback');
        $calls = [];
        $config->setOnException(static function (Throwable $e, ?Caller $request, Response $response) use (&$calls, $failure) {
            $calls[] = $e;
            $response->setStatus(ResponseStatus::OK);
            throw $failure;
        });
        $server = new RecordingServer(closeResult: false);
        try {
            (new Dispatcher($config))->dispatchTcp($server, 'request', 18, 0);
            self::fail('callback exception was swallowed');
        } catch (Error $e) {
            self::assertSame($failure, $e);
        }
        self::assertSame([$parser->actionError], $calls);
        self::assertSame([], $parser->encoded);
        self::assertSame([], $server->sent);
        self::assertSame([[18, false]], $server->closed);
    }

    public function testResponseFailureAfterRequestCallbackPropagatesWithoutAnotherCallback(): void
    {
        foreach (['encode', 'send'] as $failure) {
            $parser = new ExceptionFlowParser();
            $parser->decodeError = new RuntimeException('decode');
            if ($failure === 'encode') {
                $parser->encodeError = new JsonException('encode');
            }
            $config = new Config($parser);
            $calls = [];
            $config->setOnException(static function (Throwable $e, ?Caller $caller, Response $response) use (&$calls) {
                $calls[] = $e;
                $response->setMessage('invalid request');
            });
            $server = new RecordingServer(sendResult: false);
            try {
                (new Dispatcher($config))->dispatchTcp($server, 'request', 19, 0);
                self::fail('response failure was swallowed');
            } catch (JsonException|RuntimeException $e) {
                if ($failure === 'encode') {
                    self::assertSame($parser->encodeError, $e);
                } else {
                    self::assertSame('Swoole server send failed', $e->getMessage());
                }
            }
            self::assertSame([$parser->decodeError], $calls);
            self::assertCount(1, $parser->encoded);
            self::assertCount($failure === 'encode' ? 0 : 1, $server->sent);
            self::assertSame([[19, false]], $server->closed);
        }
    }

    public function testDispatchCreatesTcpClient(): void
    {
        $parser = new CapturingParser();

        $this->transportDispatcher($parser)->dispatchTcp(testServer(), 'request', 12, 3);

        self::assertInstanceOf(Tcp::class, $parser->decodedClient);
        self::assertNotInstanceOf(WebSocket::class, $parser->decodedClient);
        self::assertSame(12, $parser->decodedClient->fd);
        self::assertSame(3, $parser->decodedClient->reactorId);
        self::assertSame($parser->decodedClient, $parser->encodedClient);
    }

    public function testDispatchCreatesUdpClient(): void
    {
        $parser = new CapturingParser();

        $this->transportDispatcher($parser)->dispatchUdp(
            testServer(),
            'request',
            7,
            '127.0.0.1',
            9501
        );

        self::assertInstanceOf(Udp::class, $parser->decodedClient);
        self::assertSame(7, $parser->decodedClient->serverSocket);
        self::assertSame('127.0.0.1', $parser->decodedClient->address);
        self::assertSame(9501, $parser->decodedClient->port);
        self::assertSame($parser->decodedClient, $parser->encodedClient);
    }

    public function testDispatchCreatesWebSocketClient(): void
    {
        $frame = new Frame();
        $frame->fd = 15;
        $frame->data = 'message';
        $frame->opcode = WEBSOCKET_OPCODE_TEXT;
        $frame->flags = SWOOLE_WEBSOCKET_FLAG_FIN;
        $parser = new CapturingParser();

        $this->transportDispatcher($parser)
            ->dispatchWebSocket(new RecordingServer(), $frame);

        self::assertInstanceOf(WebSocket::class, $parser->decodedClient);
        self::assertSame(15, $parser->decodedClient->fd);
        self::assertSame('message', $parser->decodedClient->data);
        self::assertSame(WebSocketOpCode::TEXT, $parser->decodedClient->opCode);
        self::assertTrue($parser->decodedClient->isFinish());
        self::assertSame($parser->decodedClient, $parser->encodedClient);
    }

    public function testWebSocketOnlySkipsCloseAmongControlFrames(): void
    {
        $server = new RecordingServer();
        $frame = new Frame();
        $frame->fd = 12;
        foreach ([WebSocketOpCode::CLOSE, WebSocketOpCode::PING, WebSocketOpCode::PONG] as $opCode) {
            $parser = new CapturingParser();
            $frame->opcode = $opCode->value;
            $this->transportDispatcher($parser)->dispatchWebSocket($server, $frame);
            if ($opCode === WebSocketOpCode::CLOSE) {
                self::assertNull($parser->decodedClient);
                self::assertNull($parser->encodedClient);
            } else {
                self::assertSame($opCode, $parser->decodedClient->opCode);
                self::assertSame($parser->decodedClient, $parser->encodedClient);
            }
        }
        self::assertSame([], $server->pushed);
        self::assertSame([], $server->disconnected);
    }

    public static function webSocketFrames(): iterable
    {
        yield 'binary fragment' => [WebSocketOpCode::BINARY, false, "\xff\xaa", true];
        yield 'last fragment' => [WebSocketOpCode::CONTINUATION, true, 'end', true];
        foreach ([WebSocketOpCode::PING, WebSocketOpCode::PONG] as $opCode) {
            yield "{$opCode->name} at limit" => [$opCode, true, str_repeat('a', 125), true];
            yield "{$opCode->name} oversized" => [$opCode, true, str_repeat('关', 42), false];
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('webSocketFrames')]
    public function testImmediateAndEncodedFramesUseSameWebSocketRules(
        WebSocketOpCode $opCode, bool $finish, string $payload, bool $valid
    ): void {
        foreach ([true, false] as $immediate) {
            $caller = new Caller(DispatcherTestController::class, 'webSocketFrame', compact(
                'opCode', 'finish', 'payload', 'immediate'
            ));
            $parser = $this->createMock(ParserInterface::class);
            $parser->method('decode')->willReturn($caller);
            $parser->expects($immediate ? self::never() : self::once())->method('encode')->willReturn($payload);
            $server = new RecordingServer();
            $frame = new Frame();
            $frame->fd = 42;

            try {
                $this->transportDispatcher($parser)->dispatchWebSocket($server, $frame);
                self::assertTrue($valid);
                $flags = $finish ? SWOOLE_WEBSOCKET_FLAG_FIN : 0;
                self::assertSame([[42, $payload, $opCode->value, $flags]], $server->pushed);
            } catch (InvalidArgumentException $e) {
                self::assertFalse($valid);
                self::assertSame([], $server->pushed);
                self::assertSame([[42, SWOOLE_WEBSOCKET_CLOSE_NORMAL, '']], $server->disconnected);
            }
        }
    }

    public function testOneDispatcherCanUseAllThreeTransports(): void
    {
        $server = new RecordingServer();
        $dispatcher = $this->transportDispatcher(new ResponseParser('reply'));
        $frame = new Frame();
        $frame->fd = 15;
        $frame->data = 'request';

        $dispatcher->dispatchTcp($server, 'request', 12, 3);
        $dispatcher->dispatchUdp($server, 'request', 9, '127.0.0.1', 9501);
        $dispatcher->dispatchWebSocket($server, $frame);

        self::assertSame([[12, 'reply', -1]], $server->sent);
        self::assertSame([['127.0.0.1', 9501, 'reply', 9]], $server->sentTo);
        self::assertSame([[15, 'reply', WEBSOCKET_OPCODE_TEXT, SWOOLE_WEBSOCKET_FLAG_FIN]], $server->pushed);
    }

    public function testWebSocketDispatchRejectsPlainServer(): void
    {
        $frame = new Frame();
        $frame->fd = 16;
        $frame->data = 'message';
        $dispatcher = $this->transportDispatcher(new CapturingParser());

        $this->expectException(TypeError::class);

        $dispatcher->dispatchWebSocket(testServer(), $frame);
    }

    public function testSendsEncodedTcpResponse(): void
    {
        $server = new RecordingServer();

        $this->transportDispatcher(new ResponseParser('tcp-response'))
            ->dispatchTcp($server, 'request', 21, 4);

        self::assertSame([[21, 'tcp-response', -1]], $server->sent);
        self::assertSame([], $server->sentTo);
        self::assertSame([], $server->pushed);
    }

    public function testSendsEncodedUdpResponse(): void
    {
        $server = new RecordingServer();

        $this->transportDispatcher(new ResponseParser('udp-response'))
            ->dispatchUdp($server, 'request', 9, '127.0.0.1', 9601);

        self::assertSame([['127.0.0.1', 9601, 'udp-response', 9]], $server->sentTo);
        self::assertSame([], $server->sent);
        self::assertSame([], $server->pushed);
    }

    public function testPushesEncodedWebSocketResponse(): void
    {
        $frame = new Frame();
        $frame->fd = 22;
        $frame->data = 'request';
        $frame->opcode = WEBSOCKET_OPCODE_TEXT;
        $frame->flags = SWOOLE_WEBSOCKET_FLAG_FIN;
        $server = new RecordingServer();

        $this->transportDispatcher(new ResponseParser('ws-response'))
            ->dispatchWebSocket($server, $frame);

        self::assertSame([
            [22, 'ws-response', WEBSOCKET_OPCODE_TEXT, SWOOLE_WEBSOCKET_FLAG_FIN],
        ], $server->pushed);
        self::assertSame([], $server->sent);
        self::assertSame([], $server->sentTo);
    }

    public function testWithoutResponseSkipsEncodingAndSending(): void
    {
        $parser = new WithoutResponseParser();
        $server = new RecordingServer();

        $this->transportDispatcher($parser)
            ->dispatchTcp($server, 'request', 23, 5);

        self::assertSame(0, $parser->encodeCalls);
        self::assertSame([], $server->sent);
        self::assertSame([], $server->sentTo);
        self::assertSame([], $server->pushed);
    }

    public function testTcpCloseWithoutResponse(): void
    {
        $parser = new CloseResponseParser([
            'status' => ResponseStatus::CLOSE,
        ]);
        $server = new RecordingServer();

        $this->transportDispatcher($parser)
            ->dispatchTcp($server, 'request', 24, 5);

        self::assertSame(0, $parser->encodeCalls);
        self::assertSame([], $server->sent);
        self::assertSame([[24, false]], $server->closed);
    }

    public function testTcpResponseAndClose(): void
    {
        $parser = new CloseResponseParser([
            'status' => ResponseStatus::RESPONSE_AND_CLOSE,
        ]);
        $server = new RecordingServer();

        $this->transportDispatcher($parser)
            ->dispatchTcp($server, 'request', 25, 5);

        self::assertSame(1, $parser->encodeCalls);
        self::assertSame([[25, 'encoded-response', -1]], $server->sent);
        self::assertSame([[25, false]], $server->closed);
    }

    public function testWebSocketCloseWithoutResponse(): void
    {
        $parser = new CloseResponseParser([
            'status' => ResponseStatus::CLOSE,
            'code' => SWOOLE_WEBSOCKET_CLOSE_GOING_AWAY,
            'reason' => 'server shutdown',
        ]);
        $server = new RecordingServer();
        $frame = new Frame();
        $frame->fd = 26;
        $frame->data = 'request';

        $this->transportDispatcher($parser)
            ->dispatchWebSocket($server, $frame);

        self::assertSame(0, $parser->encodeCalls);
        self::assertSame([], $server->pushed);
        self::assertSame([
            [26, SWOOLE_WEBSOCKET_CLOSE_GOING_AWAY, 'server shutdown'],
        ], $server->disconnected);
    }

    public function testWebSocketResponseAndClose(): void
    {
        $parser = new CloseResponseParser([
            'status' => ResponseStatus::RESPONSE_AND_CLOSE,
            'reason' => 'complete',
        ]);
        $server = new RecordingServer();
        $frame = new Frame();
        $frame->fd = 27;
        $frame->data = 'request';

        $this->transportDispatcher($parser)
            ->dispatchWebSocket($server, $frame);

        self::assertSame(1, $parser->encodeCalls);
        self::assertSame([
            [27, 'encoded-response', WEBSOCKET_OPCODE_TEXT, SWOOLE_WEBSOCKET_FLAG_FIN],
        ], $server->pushed);
        self::assertSame([
            [27, SWOOLE_WEBSOCKET_CLOSE_NORMAL, 'complete'],
        ], $server->disconnected);
    }

    public function testUdpCloseIsNoOp(): void
    {
        $parser = new CloseResponseParser([
            'status' => ResponseStatus::CLOSE,
        ]);
        $server = new RecordingServer();

        $this->transportDispatcher($parser)
            ->dispatchUdp($server, 'request', 14, '127.0.0.1', 9901);

        self::assertSame(0, $parser->encodeCalls);
        self::assertSame([], $server->sentTo);
        self::assertSame([], $server->closed);
        self::assertSame([], $server->disconnected);
    }

    public function testUdpResponseAndCloseOnlySendsResponse(): void
    {
        $parser = new CloseResponseParser([
            'status' => ResponseStatus::RESPONSE_AND_CLOSE,
        ]);
        $server = new RecordingServer();

        $this->transportDispatcher($parser)
            ->dispatchUdp($server, 'request', 15, '127.0.0.1', 9902);

        self::assertSame(1, $parser->encodeCalls);
        self::assertSame([
            ['127.0.0.1', 9902, 'encoded-response', 15],
        ], $server->sentTo);
        self::assertSame([], $server->closed);
        self::assertSame([], $server->disconnected);
    }

    public function testEncodeFailureHonorsHandlerCloseWithoutResending(): void
    {
        $caller = new Caller(DispatcherTestController::class, 'handle');
        $config = new Config(new DispatcherTestParser($caller, true));
        $errors = [];
        $config->setOnException(static function (Throwable $e, ?Caller $request, Response $response) use (&$errors) {
            $errors[] = $e->getMessage();
            $response->setStatus(ResponseStatus::CLOSE);
        });
        $server = new RecordingServer();
        (new Dispatcher($config))->dispatchTcp($server, 'request', 25, 5);
        self::assertSame(['encode failed'], $errors);
        self::assertSame([[25, false]], $server->closed);
        self::assertSame([], $server->sent);
    }

    public function testFailedSendsAreReportedOnceAndPreserveClose(): void
    {
        $server = new RecordingServer(false);
        $errors = [];
        $parser = new CloseResponseParser(['status' => ResponseStatus::RESPONSE_AND_CLOSE]);
        $config = new Config($parser);
        $config->setOnException(static function (Throwable $e, ?Caller $caller, Response $response) use (&$errors) {
            $response->setStatus(ResponseStatus::OK);
            $errors[] = $e->getMessage();
        });
        $dispatcher = new Dispatcher($config);
        $frame = new Frame();
        $frame->fd = 26;
        $frame->data = 'request';
        $dispatcher->dispatchTcp($server, 'request', 25, 5);
        $dispatcher->dispatchUdp($server, 'request', 9, '127.0.0.1', 9501);
        $dispatcher->dispatchWebSocket($server, $frame);

        self::assertSame(3, $parser->encodeCalls);
        self::assertSame([
            'Swoole server send failed',
            'Swoole server sendto failed',
            'Swoole server push failed',
        ], $errors);
        self::assertCount(1, $server->sent);
        self::assertCount(1, $server->sentTo);
        self::assertCount(1, $server->pushed);
        self::assertSame([[25, false]], $server->closed);
        self::assertSame([[26, SWOOLE_WEBSOCKET_CLOSE_NORMAL, '']], $server->disconnected);
    }

    public function testMissingConnectionSkipsAutomaticSend(): void
    {
        $server = new RecordingServer(exists: false);
        $this->transportDispatcher(new ResponseParser('reply'))
            ->dispatchTcp($server, 'request', 25, 5);
        self::assertSame([], $server->sent);
    }

    public function testFalseCloseResultsDoNotTriggerOnExceptionOrRetry(): void
    {
        $server = new RecordingServer(closeResult: false);
        $errors = [];
        $parser = new CloseResponseParser(['status' => ResponseStatus::CLOSE]);
        $config = new Config($parser);
        $config->setOnException(static function (Throwable $e) use (&$errors): void {
            $errors[] = $e->getMessage();
        });
        $dispatcher = new Dispatcher($config);
        $frame = new Frame();
        $frame->fd = 26;
        $frame->data = 'request';
        $dispatcher->dispatchTcp($server, 'request', 25, 5);
        $dispatcher->dispatchWebSocket($server, $frame);

        self::assertSame(0, $parser->encodeCalls);
        self::assertSame([], $errors);
        self::assertCount(1, $server->closed);
        self::assertCount(1, $server->disconnected);
    }

    public function testFalseCloseResultNeedsNoHandler(): void
    {
        $server = new RecordingServer(closeResult: false);
        $parser = new CloseResponseParser(['status' => ResponseStatus::CLOSE]);
        $this->transportDispatcher($parser)->dispatchTcp($server, 'request', 25, 5);
        self::assertCount(1, $server->closed);
    }

    public function testUnhandledSendFailureClosesExactlyOnceAndThrows(): void
    {
        $server = new RecordingServer(sendResult: false, closeResult: false);
        $parser = new CloseResponseParser(['status' => ResponseStatus::RESPONSE_AND_CLOSE]);
        try {
            $this->transportDispatcher($parser)->dispatchTcp($server, 'request', 25, 5);
            self::fail('send failure was ignored');
        } catch (RuntimeException $e) {
            self::assertSame('Swoole server send failed', $e->getMessage());
            self::assertCount(1, $server->sent);
            self::assertSame([[25, false]], $server->closed);
        }
    }

    private function dispatcher(Caller $caller, bool $failEncode, array &$handled): Dispatcher
    {
        $config = new Config(new DispatcherTestParser($caller, $failEncode));
        $config->setOnException(
            static function (Throwable $throwable) use (&$handled): void {
                $handled[] = $throwable;
            }
        );

        return new Dispatcher($config);
    }

    private function transportDispatcher(ParserInterface $parser): Dispatcher
    {
        $config = new Config($parser);

        return new Dispatcher($config);
    }
}
