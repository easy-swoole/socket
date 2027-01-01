<?php

declare(strict_types=1);

namespace EasySwoole\Socket\Enum;

enum WebSocketOpCode: int
{
    case CONTINUATION = 0;
    case TEXT = 1;
    case BINARY = 2;
    case CLOSE = 8;
    case PING = 9;
    case PONG = 10;

    public function isControl(): bool
    {
        return $this === self::CLOSE || $this === self::PING || $this === self::PONG;
    }
}
