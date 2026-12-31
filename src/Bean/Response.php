<?php
/**
 * Created by PhpStorm.
 * User: yf
 * Date: 2018/8/10
 * Time: 上午11:06
 */

namespace EasySwoole\Socket\Bean;


use EasySwoole\Socket\Enum\ResponseStatus;
use InvalidArgumentException;

class Response
{
    private const WEBSOCKET_OP_CODES = [
        WEBSOCKET_OPCODE_CONTINUATION,
        WEBSOCKET_OPCODE_TEXT,
        WEBSOCKET_OPCODE_BINARY,
        WEBSOCKET_OPCODE_CLOSE,
        WEBSOCKET_OPCODE_PING,
        WEBSOCKET_OPCODE_PONG,
    ];

    private const WEBSOCKET_FLAGS_MASK = SWOOLE_WEBSOCKET_FLAG_FIN
        | SWOOLE_WEBSOCKET_FLAG_COMPRESS
        | SWOOLE_WEBSOCKET_FLAG_RSV1
        | SWOOLE_WEBSOCKET_FLAG_RSV2
        | SWOOLE_WEBSOCKET_FLAG_RSV3
        | SWOOLE_WEBSOCKET_FLAG_MASK;

    private const INVALID_WEBSOCKET_CLOSE_CODES = [1004, 1005, 1006, 1015];

    protected ResponseStatus $status = ResponseStatus::OK;
    protected mixed $message = null;

    // WebSocket 帧与关闭参数
    protected int $opCode = WEBSOCKET_OPCODE_TEXT;
    protected int $flags = SWOOLE_WEBSOCKET_FLAG_FIN;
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

    public function getOpCode(): int
    {
        return $this->opCode;
    }

    public function setOpCode(int $opCode): void
    {
        if (!in_array($opCode, self::WEBSOCKET_OP_CODES, true)) {
            throw new InvalidArgumentException("invalid WebSocket opcode: {$opCode}");
        }

        $this->opCode = $opCode;
    }

    public function getFlags(): int
    {
        return $this->flags;
    }

    public function setFlags(int $flags): void
    {
        if ($flags < 0 || ($flags & ~self::WEBSOCKET_FLAGS_MASK) !== 0) {
            throw new InvalidArgumentException("invalid WebSocket flags: {$flags}");
        }

        $this->flags = $flags;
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
