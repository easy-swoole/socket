<?php
/**
 * Created by PhpStorm.
 * User: yf
 * Date: 2018/5/25
 * Time: 下午3:22
 */

namespace EasySwoole\Socket\Client;

class Tcp
{
    public function __construct(
        public readonly int $fd,
        public readonly ?int $reactorId = null
    ) {
    }
}
