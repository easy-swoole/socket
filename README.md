# EasySwoole Socket

基于 Swoole Server 的 TCP、UDP 和 WebSocket 请求分发组件。它负责把原始数据解析为控制器调用、执行控制器 action，并按照响应状态完成编码、发送或关闭连接。

## 环境要求

- PHP 8.1 或更高版本
- Swoole 扩展
- Composer

安装：

```bash
composer require easyswoole/socket
```

## 核心流程

Dispatcher 为每次分发创建独立的 `Response`，按两个阶段执行。

1. **请求阶段**　根据入口创建 TCP、UDP 或 WebSocket 客户端信息对象。Parser 的 `decode()` 返回 `Caller` 时，Dispatcher 创建控制器，注入上下文并执行 `__hook()`。返回 `null` 时跳过控制器，仍进入响应阶段。
2. **响应阶段**　根据 `ResponseStatus` 决定是否调用 Parser 的 `encode()`。编码结果为 `null` 时跳过发送。每次分发最多自动编码一次、发送一次。

Dispatcher 最后在 `finally` 中按需关闭连接。业务通过 `responseImmediately()` 直接发送的消息独立于自动响应。

这两个阶段的顺序只针对单次分发。开启协程后，同一条长连接上的多个请求可能并发执行，后到的请求可能先回包。如果其中一个请求关闭连接，其他尚未完成的请求可能无法回包。需要按序响应时，客户端应收到完整响应后再发下一条请求。允许并发时，业务协议应提供请求 ID 并约定何时可以关闭连接。

## Parser

Parser 负责协议解析和响应编码：

```php
<?php

use EasySwoole\Socket\AbstractInterface\ParserInterface;
use EasySwoole\Socket\Bean\Caller;
use EasySwoole\Socket\Bean\Response;
use EasySwoole\Socket\Client\Tcp;
use EasySwoole\Socket\Client\Udp;

final class JsonParser implements ParserInterface
{
    public function decode(string $raw, Tcp|Udp $client): ?Caller
    {
        $payload = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);

        return new Caller(
            controllerClass: EchoController::class,
            action: $payload['action'] ?? null,
            args: $payload['args'] ?? []
        );
    }

    public function encode(Response $response, Tcp|Udp $client): ?string
    {
        return json_encode(
            ['message' => $response->getMessage()],
            JSON_THROW_ON_ERROR
        );
    }
}
```

`decode()` 返回 `null` 时不会执行控制器。`encode()` 返回 `null` 时，本次响应不会发送数据。

同一 Dispatcher 会复用 Config 中的 Parser 实例。每次解码时请创建独立的 `Caller`，避免并发请求覆盖彼此的业务数据。`controllerClass`、`action` 和 `args` 是可写的公共属性，可以在构造时传入，也可以分步赋值。

连接信息由 Dispatcher 单独传入，控制器通过 `$this->client()` 访问。连接属性只读。`WebSocket` 继承自 `Tcp`，区分传输方式时先判断 `instanceof WebSocket`。接收帧的 `opCode` 是 `WebSocketOpCode` 枚举，`flags` 保留 Swoole 原始标志，`isFinish()` 根据 FIN 位判断。

## Controller

Controller 按黑名单规则识别 action。静态方法、`protected` 和 `private` 方法、PHP 魔术方法以及 `Controller` 基类定义的内部方法均不可作为 action。即使子类将 `onRequest()` 等内部方法改为 `public`，也只会在对应的生命周期阶段调用。

其余 `public` 实例方法均可作为 action，包括从业务父类继承的方法和 Trait 提供的方法。分发时按方法声明的大小写匹配名称，不检查参数个数。框架仍然无参调用 action，业务参数可从 `$this->caller()->args` 读取。若方法声明了必填参数，PHP 抛出的 `ArgumentCountError` 会先交给控制器的 `onException()`，不会触发 `actionNotFound()`。

```php
<?php

use EasySwoole\Socket\AbstractInterface\Controller;
use EasySwoole\Socket\Client\Tcp;
use EasySwoole\Socket\Client\WebSocket;
use EasySwoole\Socket\Enum\ResponseStatus;

final class EchoController extends Controller
{
    protected function onRequest(?string $actionName): bool
    {
        return true;
    }

    public function echo(): void
    {
        $this->response()->setMessage([
            'args' => $this->caller()->args,
            'client' => $this->clientInformation(),
        ]);
    }

    public function notify(): void
    {
        $this->response()->setStatus(ResponseStatus::WITHOUT_RESPONSE);
        $sent = $this->responseImmediately('notification');
        if (!$sent) {
            // 由业务层决定记录、重试或忽略。
        }
    }

    protected function actionNotFound(?string $actionName): void
    {
        $this->response()->setMessage(['error' => 'action not found']);
    }

    protected function afterAction(?string $actionName): void
    {
        // action 成功、失败或被拦截后都会执行。
    }

    private function clientInformation(): array
    {
        $client = $this->client();

        if ($client instanceof WebSocket) {
            return [
                'type' => 'websocket',
                'fd' => $client->fd,
                'data' => $client->data,
                'opcode' => $client->opCode->value,
                'flags' => $client->flags,
                'finish' => $client->isFinish(),
            ];
        }

        if ($client instanceof Tcp) {
            return [
                'type' => 'tcp',
                'fd' => $client->fd,
                'reactorId' => $client->reactorId,
            ];
        }

        return [
            'type' => 'udp',
            'serverSocket' => $client->serverSocket,
            'address' => $client->address,
            'port' => $client->port,
        ];
    }
}
```

`responseImmediately()` 发送原始字节，不经过 Parser。使用下面的 TCP 长度协议时，应传入已经封包的字节串，例如 `$this->responseImmediately(Protocol::pack($body))`。需要统一编码时，可设置 `Response` 交给 Dispatcher 自动发送。

`responseImmediately()` 直接返回 Swoole `send()`、`sendto()` 或 `push()` 的布尔结果。它不检查连接是否存在，也不会改变响应状态。只需立即回包时，业务应设置 `WITHOUT_RESPONSE`，以免随后再自动响应。WebSocket 的立即回包和自动响应都使用发送时 `Response` 上的帧类型和 FIN 设置。

## Config

构造 `Config` 时只需传入一个 Parser 实例。Parser 引用在构造后固定，切换 Parser 时请新建 Config。传输方式由 `dispatchTcp()`、`dispatchUdp()` 或 `dispatchWebSocket()` 决定。同一个 Dispatcher 可以处理三种传输方式。

```php
use EasySwoole\Socket\Config;

$config = new Config(new JsonParser());
```

### 控制器异常

Dispatcher 先调用 `__setContext($server, $client, $caller, $response)`，再调用无参的 `__hook()`。控制器在入口记录本次 action 名称。`onRequest()` 返回 `false` 时跳过 action 和 `actionNotFound()`。`afterAction()` 在 `finally` 中执行一次，即使请求被拦截或控制器抛出异常也会执行。

请求处理和 `afterAction()` 抛出的异常分别交给控制器的 `onException(\Throwable $throwable): void`。该方法可以通过 `$this->response()` 写入业务响应，正常返回表示已处理当前异常。基类默认原样抛出。若两次异常都向外抛出，Dispatcher 收到的是后一次异常，前一次异常保留在异常链中。

### 全局异常回调

通过 `Config::setOnException(callable $callback)` 注册全局异常回调。该方法返回当前 Config。`getOnException()` 原样返回注册的 callable，未配置时返回 `null`。

```php
use EasySwoole\Socket\Bean\Caller;
use EasySwoole\Socket\Bean\Response;
use EasySwoole\Socket\Client\Tcp;
use EasySwoole\Socket\Client\Udp;
use EasySwoole\Socket\Exception\InvalidController;
use Swoole\Server;

$config->setOnException(static function (
    Throwable $exception,
    ?Caller $caller,
    Response $response,
    Server $server,
    Tcp|Udp $client,
    string $raw
): void {
    if ($exception instanceof InvalidController) {
        $response->setMessage(['error' => 'invalid request']);
        return;
    }

    throw $exception;
});
```

回调依次收到原始异常、已解析的请求、当前响应、Swoole Server、客户端信息和原始报文。解码失败时 `$caller` 为 `null`，仍可读取 `$client` 和 `$raw`。只需前三个参数时，业务函数可以省略末尾三个形参。

| 场景 | Dispatcher 行为 |
| --- | --- |
| 请求阶段抛出异常 | 调用全局回调前只清空 `message`，保留响应状态、帧参数和关闭参数。回调正常返回后进入响应阶段 |
| 响应阶段编码或发送失败 | 若本次尚未调用全局回调，交给回调处理。回调可要求关闭连接，不能撤销已决定的关闭，也不会重新编码或发送 |
| 请求阶段已调用全局回调，响应阶段再次失败 | 直接传播响应阶段的异常 |
| 未配置回调 | 直接传播原始异常，不生成默认错误包 |
| 回调自身抛出异常 | 直接传播该异常，不再回调或发送 |

每次分发最多调用一次全局回调。发送返回 `false` 视为发送失败。未处理的异常离开 Dispatcher 前会关闭 TCP 或 WebSocket 连接。关闭操作忽略返回值，不重试。UDP 没有连接关闭操作。

若请求阶段的回调只记录日志且状态仍为 `OK`，Parser 将收到 `message` 为 `null` 的响应。业务可以设置 `WITHOUT_RESPONSE` 来跳过自动响应。错误码、公开消息和线上格式由业务协议决定。

**接口迁移**　移除 `SocketType` 参数和 `setParser()` 调用，将 `setOnExceptionHandler()` 改为 `setOnException()`，并按上面的顺序调整回调参数。控制器基类已移除空构造函数，子类直接继承它时应移除 `parent::__construct()` 调用。

- 控制器中的 `$this->caller()->getClient()` 改为 `$this->client()`。全局异常回调直接使用第五个参数 `$client`。原有名为 `client` 的 action 需要改名。
- `Caller` 统一使用公开属性。将 `$caller->getAction()` 改为 `$caller->action`，通过 `$caller->controllerClass` 和 `$caller->args` 读取控制器类名和业务参数。连接字段改用只读属性，例如 `$client->fd`。移除绑定或修改连接的 setter 调用。

## Response 状态

`ResponseStatus` 提供四种传输行为。

| 状态 | 编码并发送 | TCP/WebSocket 关闭 | UDP 行为 |
| --- | --- | --- | --- |
| `OK` | 是 | 否 | 发送响应 |
| `WITHOUT_RESPONSE` | 否 | 否 | 不发送 |
| `RESPONSE_AND_CLOSE` | 是 | 是 | 仅发送响应 |
| `CLOSE` | 否 | 是 | 不发送 |

```php
$response->setStatus(ResponseStatus::WITHOUT_RESPONSE);
```

TCP 统一使用普通关闭，避免强制重置时丢弃待发送的数据。要在自动回包后关闭连接，使用 `RESPONSE_AND_CLOSE`。若已经通过 `responseImmediately()` 回包，可直接要求关闭，避免重复发送。

```php
$response->setStatus(ResponseStatus::CLOSE);
```

WebSocket 使用 `setWebSocketClose()` 一次设置关闭码和原因。原因须为有效 UTF-8，最长 123 **字节**，省略时为空字符串。校验失败会抛出 `InvalidArgumentException`，并保留原来的关闭参数。是否关闭仍由 `ResponseStatus` 决定。

```php
$response->setWebSocketClose(SWOOLE_WEBSOCKET_CLOSE_NORMAL, 'normal closure');
$response->setStatus(ResponseStatus::RESPONSE_AND_CLOSE);
```

服务端不能使用客户端专用关闭码 `1010`。`WebSocketOpCode::CLOSE` 用于识别收到的关闭帧。发送端通过 `ResponseStatus::CLOSE` 或 `RESPONSE_AND_CLOSE` 关闭连接，直接设置 CLOSE 帧会抛出 `InvalidArgumentException`。

### WebSocket 帧

`setWebSocketFrame(WebSocketOpCode $opCode, bool $finish = true)` 同时设置帧类型和 FIN。默认发送完整文本消息。每次省略 `$finish` 都会将 FIN 设为 true。

```php
use EasySwoole\Socket\Enum\WebSocketOpCode;

// 完整二进制消息
$response->setWebSocketFrame(WebSocketOpCode::BINARY);
```

控制器可以立即发送首个分片，再由 Parser 编码并自动发送最后一个分片。下面假设 Parser 原样返回 `message` 中的字节。

```php
$this->response()->setWebSocketFrame(WebSocketOpCode::BINARY, false);
if (!$this->responseImmediately($first)) {
    $this->response()->setStatus(ResponseStatus::CLOSE);
    return;
}
$this->response()->setWebSocketFrame(WebSocketOpCode::CONTINUATION);
$this->response()->setMessage($last);
```

业务负责同一连接上的分片顺序。Dispatcher 在调用请求阶段的全局异常回调前会保留帧设置。尚未发送分片时，回调可以用 `setWebSocketFrame(WebSocketOpCode::TEXT)` 设置完整文本帧，再写入错误消息并设置 `ResponseStatus::OK` 或 `ResponseStatus::RESPONSE_AND_CLOSE`。已经发出首个分片且无法完成消息时，可调用 `setWebSocketClose(1011, 'server error')` 并设置 `ResponseStatus::CLOSE`，避免在分片中插入另一条数据消息。

`PING` 和 `PONG` 必须设置 FIN，载荷最多 125 字节。自动响应按 Parser 编码后的字节数检查，立即回包按传入的原始字节数检查。违反约束会抛出 `InvalidArgumentException`。压缩通过 Swoole 服务端的 `websocket_compression` 配置与客户端协商。

**接口迁移**　原 `setOpCode()` 和 `setFlags()` 合并为 `setWebSocketFrame()`，读取 FIN 使用 `isFinish()` 代替 `getFlags()`。`Response::getOpCode()` 和 `WebSocket::$opCode` 均返回 `WebSocketOpCode`，需要整数时读取枚举的 `value` 属性。

## TCP 服务

```php
<?php

use EasySwoole\Socket\Config;
use EasySwoole\Socket\Dispatcher;
use Swoole\Server;

$server = new Server('127.0.0.1', 9501);
$server->set(['worker_num' => 1]);

$dispatcher = new Dispatcher(
    new Config(new JsonParser())
);

$server->on(
    'receive',
    function (Server $server, int $fd, int $reactorId, string $data) use ($dispatcher): void {
        $dispatcher->dispatchTcp($server, $data, $fd, $reactorId);
    }
);

$server->start();
```

### TCP 粘包与拆包

TCP 是字节流协议，本身没有消息边界。一次 `receive` 可能只包含半个业务包，也可能同时包含多个业务包。项目不会替业务协议自动决定如何拆包，服务端必须根据实际协议选择固定长度、结束符或长度字段等方案。

使用 `Tools\Client` 时，在上面的 TCP 服务示例中用以下配置替换 `$server->set(...)`，将 `new JsonParser()` 换为 `new PacketParser()`。`Protocol::serverSettings()` 启用 Swoole 长度检查，使用 4 字节网络字节序无符号整数表示包体字节数。

```php
use EasySwoole\Socket\Tools\Protocol;

$server->set([
    'worker_num' => 1,
    ...Protocol::serverSettings(PacketParser::MAX_BODY_LENGTH),
]);
```

`serverSettings()` 默认允许 1 MiB 包体，生成的 `package_max_length` 会额外计入 4 字节包头。Swoole 可能调高过小的配置值。需要严格限制包体时，请在 `unpack()` 中传入同一上限。

以下 Parser 对 TCP 请求解包，对 TCP 响应加上长度头。WebSocket 和 UDP 直接收发 JSON。由于 `WebSocket` 继承自 `Tcp`，收发两端都要排除 WebSocket。

```php
use EasySwoole\Socket\AbstractInterface\ParserInterface;
use EasySwoole\Socket\Bean\Caller;
use EasySwoole\Socket\Bean\Response;
use EasySwoole\Socket\Client\Tcp;
use EasySwoole\Socket\Client\Udp;
use EasySwoole\Socket\Client\WebSocket;
use EasySwoole\Socket\Tools\Protocol;

final class PacketParser implements ParserInterface
{
    public const MAX_BODY_LENGTH = 4 * 1024 * 1024;

    public function decode(string $raw, Tcp|Udp $client): ?Caller
    {
        if ($client instanceof Tcp && !$client instanceof WebSocket) {
            $raw = Protocol::unpack($raw, self::MAX_BODY_LENGTH);
        }

        $payload = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        return new Caller(EchoController::class, $payload['action'] ?? null, $payload['args'] ?? []);
    }

    public function encode(Response $response, Tcp|Udp $client): ?string
    {
        $body = json_encode(['message' => $response->getMessage()], JSON_THROW_ON_ERROR);
        if ($client instanceof Tcp && !$client instanceof WebSocket) {
            return Protocol::pack($body);
        }

        return $body;
    }
}
```

客户端发送和接收示例：

```php
use EasySwoole\Socket\Tools\Client;
use Swoole\Coroutine;

Coroutine\run(function (): void {
    $client = new Client(
        address: '127.0.0.1',
        port: 9501,
        timeout: 3.0,
        maxPackageLength: 4 * 1024 * 1024
    );

    // send() 会自动使用 Protocol::pack() 添加 4 字节长度头。
    $sentBytes = $client->send(
        json_encode([
            'action' => 'echo',
            'args' => ['message' => 'hello'],
        ], JSON_THROW_ON_ERROR),
        timeout: 3.0
    );

    if ($sentBytes === false) {
        throw new RuntimeException('send failed: '.$client->getErrMsg(), $client->getErrCode());
    }

    // recv() 会等待完整数据包并自动移除 4 字节长度头。
    $rawResponse = $client->recv(timeout: 3.0);
    if ($rawResponse === null) {
        throw new RuntimeException('receive failed: '.$client->getErrMsg(), $client->getErrCode());
    }
    $response = json_decode($rawResponse, true, flags: JSON_THROW_ON_ERROR);
    var_dump($response);

    $client->close();
});
```

客户端与服务端须采用相同的封包规则。`Tools\Client::send()` 和 `Protocol::socketWriter()` 会添加 4 字节长度头，使用协程 Socket 的 `sendAll()` 写入并检查字节数。请直接传入包体，避免重复封包。

- 成功返回包含长度头的完整字节数。写入失败或仅写入部分数据时，返回 `false` 并关闭连接，下一次请求需要重新建立连接。
- `send(string $rawData, ?float $timeout = null)` 和 `recv(?float $timeout = null)` 省略超时或传 `null` 时使用构造参数，默认 3 秒。正数指定本次操作的秒数，`-1` 表示无限等待。传 `0`、其他负数或非有限数会抛出 `InvalidArgumentException`。
- 写入成功只说明本地写入完成。业务上要确认对端已处理请求，需使用请求标识和应用层应答。超时后直接重发可能导致重复处理。
- `Client::recv()` 成功时返回包体，空包返回空字符串。接收失败时返回 `null` 并关闭连接，即使超时时还没收到包头也一样。请用 `=== null` 判断失败，下一次请求需新建客户端。可在失败后立即读取 `$client->getErrCode()` 和 `$client->getErrMsg()`。
- 若业务使用结束符或其他自定义协议，请选择相应的 Swoole 配置和 Parser 实现。

## UDP 服务

```php
<?php

use EasySwoole\Socket\Config;
use EasySwoole\Socket\Dispatcher;
use Swoole\Server;

$server = new Server('127.0.0.1', 9502, SWOOLE_PROCESS, SWOOLE_SOCK_UDP);
$dispatcher = new Dispatcher(
    new Config(new JsonParser())
);

$server->on(
    'packet',
    function (Server $server, string $data, array $clientInfo) use ($dispatcher): void {
        $dispatcher->dispatchUdp(
            $server,
            $data,
            $clientInfo['server_socket'],
            $clientInfo['address'],
            $clientInfo['port']
        );
    }
);

$server->start();
```

## WebSocket 服务

开启 `open_websocket_close_frame` 后，`dispatchWebSocket()` 会直接跳过客户端发来的 `CLOSE` 帧，关闭握手由 Swoole 完成。若需记录关闭码和原因，可在 `message` 回调中读取原始 `CloseFrame`。Swoole 传入的 `PING` 和 `PONG` 仍会进入 Parser。

```php
<?php

use EasySwoole\Socket\Config;
use EasySwoole\Socket\Dispatcher;
use Swoole\WebSocket\Frame;
use Swoole\WebSocket\Server;

$server = new Server('127.0.0.1', 9503);
$dispatcher = new Dispatcher(
    new Config(new JsonParser())
);

$server->on(
    'message',
    function (Server $server, Frame $frame) use ($dispatcher): void {
        $dispatcher->dispatchWebSocket($server, $frame);
    }
);

$server->start();
```

## 长度协议工具

`Protocol` 使用 4 字节网络字节序无符号整数作为包体长度：

```text
+--------------------+-------------------+
| 4-byte body length | body              |
+--------------------+-------------------+
```

```php
use EasySwoole\Socket\Tools\Protocol;

$packet = Protocol::pack('payload');
$payload = Protocol::unpack($packet);
```

`Protocol::unpack($packet)` 校验包头和实际包体长度是否一致。第二个参数 `maxPackageLength` 默认为 `null`，省略时不会限制包体大小。指定正整数上限后，超限会在截取包体前抛出 `LengthException`。

`socketReader()` 的包体上限默认为 1 MiB，可以为单次读取指定上限。

```php
$payload = Protocol::socketReader(
    $socket,
    timeout: 3.0,
    maxPackageLength: 4 * 1024 * 1024
);
```

`maxPackageLength` 限制接收的包体字节数，Swoole 的 `package_max_length` 还要计入 4 字节长度头。

`socketReader()` 的包头和包体共用一个超时时间，传入 `-1` 表示无限等待。空闲超时返回 `null` 并保留连接。未收到任何包头字节就遇到对端关闭时，返回 `null` 并关闭本地连接。读完包头后，若总时限已耗尽，关闭连接并设置 `SWOOLE_ERROR_CO_TIMEDOUT`。底层读操作超时保留原始 Socket 错误码。

包头声明长度为零时返回空字符串。对端在包头或包体未收全时断开，`socketReader()` 会关闭连接并抛出 `UnexpectedValueException`，包括非零长度的包头后未收到任何包体的情况。`Client::recv()` 将不完整帧转换为 `null`，无底层错误码时设置 `SWOOLE_ERROR_PACKAGE_MALFORMED_DATA`。若收到部分包头或包体后超时，`getErrCode()` 保留底层错误码，`getErrMsg()` 在原错误消息后附加不完整帧的详情。包体长度超限时，`socketReader()` 关闭连接并抛出 `LengthException`。

## 协程客户端

`Tools\Client` 同时支持 Unix Socket 和 TCP，并自动使用上述长度协议。协议只标记消息长度，没有请求 ID。请求响应模式下，同一连接应先收到上一次的完整响应，再发下一次请求。超时关闭连接可以避免把迟到的响应交给下一个请求。需要空闲超时后继续轮询的推送场景可直接使用 `Protocol::socketReader()`。

### 客户端接口变更

- `$client->client()` 现在直接返回 `Swoole\Coroutine\Socket`。原先的 `$client->client()->exportSocket()` 改用 `$client->client()`。通过底层 Socket 读写时需自行处理消息边界。
- 构造函数的命名参数 `unixSock:` 改为 `address:`。
- 判断本地 Socket 是否仍打开时，将 `$client->isConnected()` 改为 `!$client->isClosed()`。该方法不探测对端。使用 `$client->close()` 主动关闭。关闭后不会自动重连或重发。
- 移除 `safeSend` 参数。单次指定写超时可用 `$client->send($body, timeout: 1.5)`。原先用 `0` 表示沿用默认超时的调用，请省略该参数或改传 `null`。

### Unix Socket

```php
use EasySwoole\Socket\Tools\Client;
use Swoole\Coroutine;

Coroutine\run(function (): void {
    $client = new Client('/tmp/example.sock');
    if ($client->send('request') === false) {
        throw new RuntimeException('send failed: '.$client->getErrMsg(), $client->getErrCode());
    }
    $response = $client->recv();
    if ($response === null) {
        throw new RuntimeException('receive failed: '.$client->getErrMsg(), $client->getErrCode());
    }
    $client->close();
});
```

### TCP

```php
use EasySwoole\Socket\Tools\Client;
use Swoole\Coroutine;

Coroutine\run(function (): void {
    $client = new Client(
        address: '127.0.0.1',
        port: 9501,
        timeout: 3.0,
        maxPackageLength: 4 * 1024 * 1024
    );
});
```

连接失败时构造函数会抛出 `RuntimeException`，其中包含 Swoole 错误码和错误信息。

## 测试

```bash
composer install
composer test
```

测试覆盖 TCP、UDP、WebSocket 请求分发与异常处理，以及本机 TCP 和 Unix Socket 的完整读写、短写、超时断开和包体长度边界。WebSocket 集成测试使用本机临时端口验证分片合并、异常回包和双向发起的关闭握手。
