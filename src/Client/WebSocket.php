<?php
/**
 * Created by PhpStorm.
 * User: yf
 * Date: 2018/5/25
 * Time: 下午3:23
 */

namespace EasySwoole\Socket\Client;

use Swoole\WebSocket\Frame;

class WebSocket extends Tcp
{
    public readonly string $data;
    public readonly int $opCode;
    public readonly int $flags;

    public function __construct(Frame $frame)
    {
        parent::__construct($frame->fd);
        $this->data = $frame->data;
        $this->opCode = $frame->opcode;
        $this->flags = $frame->flags;
    }

    public function isFinish(): bool
    {
        return ($this->flags & SWOOLE_WEBSOCKET_FLAG_FIN) !== 0;
    }
}
