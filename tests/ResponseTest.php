<?php

declare(strict_types=1);

use EasySwoole\Socket\Bean\Response;
use EasySwoole\Socket\Enum\ResponseStatus;
use EasySwoole\Socket\Enum\WebSocketOpCode;
use PHPUnit\Framework\TestCase;

final class ResponseTest extends TestCase
{
    public function testStatusDefaultsToOk(): void
    {
        self::assertSame(ResponseStatus::OK, (new Response())->getStatus());
    }

    public function testStatusCanBeChanged(): void
    {
        $response = new Response();
        $response->setStatus(ResponseStatus::RESPONSE_AND_CLOSE);

        self::assertSame(ResponseStatus::RESPONSE_AND_CLOSE, $response->getStatus());
    }

    public function testStatusCanDisableResponse(): void
    {
        $response = new Response();
        $response->setStatus(ResponseStatus::WITHOUT_RESPONSE);

        self::assertSame(ResponseStatus::WITHOUT_RESPONSE, $response->getStatus());
    }

    public function testWebSocketCloseReasonDefaultsToEmptyString(): void
    {
        self::assertSame('', (new Response())->getReason());
    }

    public function testWebSocketCloseReasonCanBeSet(): void
    {
        $response = new Response();
        $response->setWebSocketClose(SWOOLE_WEBSOCKET_CLOSE_NORMAL, 'normal closure');

        self::assertSame('normal closure', $response->getReason());
    }

    public function testWebSocketCloseReasonUsesBytesAndUpdatesAtomically(): void
    {
        $response = new Response();
        $reason = str_repeat('关', 41);
        $response->setWebSocketClose(4000, $reason);

        foreach ([$reason.'a', "\xff"] as $invalid) {
            try {
                $response->setWebSocketClose(4001, $invalid);
                self::fail('Invalid close reason accepted');
            } catch (InvalidArgumentException $error) {
                self::assertSame(4000, $response->getCode());
                self::assertSame($reason, $response->getReason());
            }
        }

        $response->setWebSocketClose(4002);
        self::assertSame('', $response->getReason());
        self::assertSame(ResponseStatus::OK, $response->getStatus());
    }

    public function testWebSocketDefaultsToCompleteTextMessage(): void
    {
        $response = new Response();
        self::assertSame(WebSocketOpCode::TEXT, $response->getOpCode());
        self::assertTrue($response->isFinish());
    }

    public function testWebSocketFrameUpdatesOpCodeAndFinishTogether(): void
    {
        $response = new Response();
        $response->setWebSocketFrame(WebSocketOpCode::BINARY, false);
        self::assertSame(WebSocketOpCode::BINARY, $response->getOpCode());
        self::assertFalse($response->isFinish());

        $response->setWebSocketFrame(WebSocketOpCode::CONTINUATION);
        self::assertSame(WebSocketOpCode::CONTINUATION, $response->getOpCode());
        self::assertTrue($response->isFinish());
    }

    public function testWebSocketRejectsFragmentedControlFramesWithoutChangingFrame(): void
    {
        $response = new Response();
        foreach ([WebSocketOpCode::PING, WebSocketOpCode::PONG] as $opCode) {
            try {
                $response->setWebSocketFrame($opCode, false);
                self::fail('Fragmented control frame accepted');
            } catch (InvalidArgumentException $error) {
                self::assertSame(WebSocketOpCode::TEXT, $response->getOpCode());
                self::assertTrue($response->isFinish());
            }
        }
    }

    public function testWebSocketCloseCannotBeSentAsData(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new Response())->setWebSocketFrame(WebSocketOpCode::CLOSE);
    }

    public function testWebSocketRejectsClientOnlyCloseCode(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new Response())->setWebSocketClose(1010);
    }

    public function testWebSocketCloseCodeCanBeSet(): void
    {
        $response = new Response();
        $response->setWebSocketClose(4000);

        self::assertSame(4000, $response->getCode());
    }

    public function testWebSocketRejectsOutOfRangeCloseCode(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid WebSocket close code: 999');

        (new Response())->setWebSocketClose(999);
    }

    public function testWebSocketRejectsReservedCloseCode(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid WebSocket close code: 1005');

        (new Response())->setWebSocketClose(1005);
    }
}
