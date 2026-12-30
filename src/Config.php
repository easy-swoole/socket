<?php
/**
 * Created by PhpStorm.
 * User: yf
 * Date: 2018/8/8
 * Time: 下午12:13
 */

namespace EasySwoole\Socket;


use EasySwoole\Socket\AbstractInterface\ParserInterface;
use EasySwoole\Socket\Bean\Caller;
use EasySwoole\Socket\Bean\Response;
use EasySwoole\Socket\Client\Tcp;
use EasySwoole\Socket\Client\Udp;
use EasySwoole\Socket\Enum\SocketType;
use Swoole\Server;
use Throwable;

class Config
{
    protected SocketType $type;
    protected ParserInterface $parser;

    /** @var (callable(Throwable, ?Caller, Response, Server, Tcp|Udp, string): void)|null */
    private mixed $onException = null;

    public function __construct(SocketType $type, ParserInterface $parser)
    {
        $this->type = $type;
        $this->setParser($parser);
    }

    public function getType(): SocketType
    {
        return $this->type;
    }

    public function setType(SocketType $type): void
    {
        $this->type = $type;
    }

    /** @return (callable(Throwable, ?Caller, Response, Server, Tcp|Udp, string): void)|null */
    public function getOnException(): ?callable
    {
        return $this->onException;
    }

    /** @param callable(Throwable, ?Caller, Response, Server, Tcp|Udp, string): void $callback */
    public function setOnException(callable $callback): self
    {
        $this->onException = $callback;
        return $this;
    }

    public function getParser(): ParserInterface
    {
        return $this->parser;
    }

    public function setParser(ParserInterface $parser): void
    {
        $this->parser = $parser;
    }
}
