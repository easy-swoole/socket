<?php
/**
 * Created by PhpStorm.
 * User: yf
 * Date: 2018/8/10
 * Time: 上午10:57
 */

namespace EasySwoole\Socket\Bean;

class Caller
{
    public function __construct(
        public ?string $controllerClass = null,
        public ?string $action = null,
        public array $args = []
    ) {
    }

    public function getAction(): ?string
    {
        return $this->action;
    }
}
