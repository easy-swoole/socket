<?php
/**
 * Created by PhpStorm.
 * User: yf
 * Date: 2018/5/25
 * Time: 下午4:10
 */

namespace EasySwoole\Socket\AbstractInterface;


use EasySwoole\Socket\Bean\Caller;
use EasySwoole\Socket\Bean\Response;
use EasySwoole\Socket\Client\Tcp;
use EasySwoole\Socket\Client\WebSocket;
use Swoole\Server;
use Swoole\WebSocket\Server as WebSocketServer;

abstract class Controller
{
    private Response $response;
    private Caller $caller;
    private Server $server;

    private const MAGIC_METHODS = [
        '__construct', '__destruct', '__call', '__callstatic', '__get', '__set',
        '__isset', '__unset', '__sleep', '__wakeup', '__serialize', '__unserialize',
        '__tostring', '__invoke', '__set_state', '__clone', '__debuginfo',
    ];

    private static function isAction(?string $actionName): bool
    {
        if ($actionName === null) {
            return false;
        }

        /** @var array<class-string, array<string, true>> $actions */
        static $actions = [];
        $class = static::class;
        if (!isset($actions[$class])) {
            $actions[$class] = [];
            $reflection = new \ReflectionClass($class);
            foreach ($reflection->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
                $name = $method->getName();
                // 按基类方法名排除内部方法，包括被子类改为 public 的生命周期方法。
                if ($method->isStatic() || method_exists(self::class, $name)
                    || in_array(strtolower($name), self::MAGIC_METHODS, true)) {
                    continue;
                }
                $actions[$class][$name] = true;
            }
        }

        return isset($actions[$class][$actionName]);
    }

    protected function actionNotFound(?string $actionName): void
    {

    }

    protected function afterAction(?string $actionName): void
    {

    }

    protected function onException(\Throwable $throwable):void
    {
        throw $throwable;
    }

    /*
     * 返回false的时候为拦截
     */
    protected function onRequest(?string $actionName):bool
    {
        return true;
    }

    protected function response():Response
    {
        return $this->response;
    }

    protected function responseImmediately(string $string): bool
    {
        $client = $this->caller->getClient();
        if ($client instanceof WebSocket) {
            /** @var WebSocketServer $server */
            $server = $this->server;
            return $server->push($client->getFd(), $string);
        }
        if ($client instanceof Tcp) {
            return $this->server->send($client->getFd(), $string);
        }

        return $this->server->sendto(
            $client->getAddress(),
            $client->getPort(),
            $string,
            $client->getServerSocket()
        );
    }

    protected function caller():Caller
    {
        return $this->caller;
    }

    final public function __setContext(Server $server, Caller $request, Response $response): void
    {
        $this->caller = $request;
        $this->response = $response;
        $this->server = $server;
    }

    final public function __hook(): void
    {
        $action = $this->caller->getAction();
        try {
            $this->__executeAction($action);
        } catch (\Throwable $error) {
            $this->onException($error);
        } finally {
            try {
                $this->afterAction($action);
            } catch (\Throwable $error) {
                $this->onException($error);
            }
        }
    }

    private function __executeAction(?string $action): void
    {
        if (!$this->onRequest($action)) {
            return;
        }

        if (self::isAction($action)) {
            $this->$action();
        } else {
            $this->actionNotFound($action);
        }
    }
}
