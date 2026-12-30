<?php

declare(strict_types=1);

namespace EasySwoole\Socket\Enum;

enum ResponseStatus: string
{
    case OK = 'OK';
    case WITHOUT_RESPONSE = 'WITHOUT_RESPONSE';
    case RESPONSE_AND_CLOSE = 'RESPONSE_AND_CLOSE';
    case CLOSE = 'CLOSE';

    public function shouldSend(): bool
    {
        return $this === self::OK || $this === self::RESPONSE_AND_CLOSE;
    }

    public function shouldClose(): bool
    {
        return $this === self::CLOSE || $this === self::RESPONSE_AND_CLOSE;
    }
}
