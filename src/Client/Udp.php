<?php
/**
 * Created by PhpStorm.
 * User: yf
 * Date: 2018/5/25
 * Time: 下午3:23
 */

namespace EasySwoole\Socket\Client;

class Udp
{
    public function __construct(
        public readonly int $serverSocket,
        public readonly string $address,
        public readonly int $port
    ) {
    }
}
