<?php
/**
 * Created by PhpStorm.
 * User: yf
 * Date: 2018/8/10
 * Time: 上午11:06
 */

namespace EasySwoole\Socket\Bean;


use EasySwoole\Socket\Enum\ResponseStatus;
use EasySwoole\Socket\Enum\WebSocketOpCode;
use InvalidArgumentException;

class Response
{
    private const INVALID_WEBSOCKET_CLOSE_CODES = [1004, 1005, 1006, 1010, 1015];

    protected ResponseStatus $status = ResponseStatus::OK;
    protected mixed $message = null;

    // WebSocket 帧与关闭参数
    protected WebSocketOpCode $opCode = WebSocketOpCode::TEXT;
    protected bool $finish = true;
    protected int $code = SWOOLE_WEBSOCKET_CLOSE_NORMAL;
    protected string $reason = '';

    public function getStatus(): ResponseStatus
    {
        return $this->status;
    }

    public function setStatus(ResponseStatus $status): void
    {
        $this->status = $status;
    }

    public function getMessage(): mixed
    {
        return $this->message;
    }

    public function setMessage(mixed $message): void
    {
        $this->message = $message;
    }

    public function getOpCode(): WebSocketOpCode
    {
        return $this->opCode;
    }

    public function isFinish(): bool
    {
        return $this->finish;
    }

    public function setWebSocketFrame(WebSocketOpCode $opCode, bool $finish = true): void
    {
        if ($opCode === WebSocketOpCode::CLOSE) {
            throw new InvalidArgumentException('Use ResponseStatus::CLOSE or RESPONSE_AND_CLOSE to close a WebSocket');
        }
        if (!$finish && $opCode->isControl()) {
            throw new InvalidArgumentException('WebSocket control frames require FIN');
        }

        $this->opCode = $opCode;
        $this->finish = $finish;
    }

    public function getCode(): int
    {
        return $this->code;
    }

    public function getReason(): string
    {
        return $this->reason;
    }

    public function setWebSocketClose(int $code, string $reason = ''): void
    {
        if ($code < 1000 || $code > 4999 || in_array($code, self::INVALID_WEBSOCKET_CLOSE_CODES, true)) {
            throw new InvalidArgumentException("invalid WebSocket close code: {$code}");
        }

        // 控制帧最多 125 字节，其中关闭码占 2 字节。
        if (strlen($reason) > 123 || preg_match('//u', $reason) !== 1) {
            throw new InvalidArgumentException('WebSocket close reason must be valid UTF-8 and at most 123 bytes');
        }

        $this->code = $code;
        $this->reason = $reason;
    }
}
