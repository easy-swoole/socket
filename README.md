# EasySwoole Socket

把 Swoole 收到的 TCP 数据包、WebSocket 消息和 UDP 数据报交给 PHP 控制器。你定义消息格式和业务方法，`Dispatcher` 负责路由、回包和按需关闭连接。

| 想做什么 | 从哪里开始 | 示例中客户端发送的内容 |
| --- | --- | --- |
| 内部服务调用、设备长连接，一条连接多次请求 | [TCP 快速开始](#tcp-快速开始) | 4 字节长度头 + JSON，内置客户端自动封包 |
| 浏览器聊天、实时看板、双向交互 | [WebSocket 接入](#websocket-接入) | 一个文本帧中的 JSON |
| 设备上报、局域网发现、单次问答 | [UDP 接入](#udp-接入) | 一个数据报中的 JSON |
| 本机进程间通信 | [Unix Socket 与超时](#unix-socket-与超时) | 与 TCP 示例相同的长度协议 |

已有 Swoole 服务可以直接看[接入现有服务](#接入现有服务)。排查执行顺序、异常传播和关闭行为，请看 [设计与流程图](design.md)。

## 安装

使用 PHP CLI 8.1 及以上版本、Swoole 扩展和 Composer。先在启动服务的终端检查环境。

```bash
php -v
php --ri swoole
```

**从源码试跑**请在仓库根目录执行 `composer install`，然后直接进入 [TCP 快速开始](#tcp-快速开始)。

**引入已有项目**可用 Composer 安装远端 `2.x` 开发分支。

```bash
composer require "easyswoole/socket:2.x-dev"
```

以下文件均放在含 `vendor/` 的项目根目录。

## TCP 快速开始

用一个客户端连续发送 `greet` 和 `bye`。第一次收到问候后继续使用同一条连接，第二次收到告别后由服务端关闭。下面是请求包体。其他语言接入 TCP 时，在 JSON 前加 4 字节大端无符号整数，值为 JSON 的字节数。

```json
{"action":"greet","args":{"name":"Ada"}}
```

### 1. 定义业务和协议

保存为 `app.php`。三个服务端示例都复用这个文件。`decode()` 把请求映射到固定控制器，action 把结果写入 `Response`，`encode()` 把结果变成要发送的字节。

```php
<?php
declare(strict_types=1);

require __DIR__.'/vendor/autoload.php';

use EasySwoole\Socket\AbstractInterface\Controller;
use EasySwoole\Socket\AbstractInterface\ParserInterface;
use EasySwoole\Socket\Bean\Caller;
use EasySwoole\Socket\Bean\Response;
use EasySwoole\Socket\Client\Tcp;
use EasySwoole\Socket\Client\Udp;
use EasySwoole\Socket\Client\WebSocket;
use EasySwoole\Socket\Config;
use EasySwoole\Socket\Enum\ResponseStatus;
use EasySwoole\Socket\Tools\Protocol;

final class GreetingController extends Controller
{
    public function greet(): void
    {
        $name = $this->caller()->args['name'] ?? 'world';
        $this->response()->setMessage("Hello, $name");
    }

    public function bye(): void
    {
        $this->response()->setMessage('Bye');
        $this->response()->setStatus(ResponseStatus::RESPONSE_AND_CLOSE);
    }

    protected function actionNotFound(?string $actionName): void
    {
        $this->response()->setMessage('unknown action');
    }
}

final class PacketParser implements ParserInterface
{
    public const MAX_BODY_LENGTH = 1024 * 1024;

    public function decode(string $raw, Tcp|Udp $client): ?Caller
    {
        if ($client instanceof Tcp && !$client instanceof WebSocket) {
            $raw = Protocol::unpack($raw, self::MAX_BODY_LENGTH);
        }

        $data = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        return new Caller(GreetingController::class, $data['action'] ?? null, $data['args'] ?? []);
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

return new Config(new PacketParser());
```

示例约定 `action` 是方法名，`args` 是参数对象。对外提供服务时，请在 Parser 中校验请求字段并由服务端决定允许访问的控制器。`WebSocket` 继承 `Tcp`，所以编解码两处都显式排除了 WebSocket。

### 2. 启动服务

保存为 `tcp.php`。TCP 是字节流，`serverSettings()` 让 Swoole 按长度拆包后再触发 `receive`。传给 Dispatcher 的数据仍包含长度头。

```php
<?php
use EasySwoole\Socket\Dispatcher;
use EasySwoole\Socket\Tools\Protocol;
use Swoole\Server;

$config = require __DIR__.'/app.php';
$dispatcher = new Dispatcher($config);
$server = new Server('127.0.0.1', 9501);
$server->set([
    'worker_num' => 1,
    ...Protocol::serverSettings(PacketParser::MAX_BODY_LENGTH),
]);
$server->on('receive', static function (Server $server, int $fd, int $reactorId, string $data) use ($dispatcher): void {
    $dispatcher->dispatchTcp($server, $data, $fd, $reactorId);
});
$server->start();
```

在终端 A 启动服务，保持进程运行。按 `Ctrl+C` 停止。

```bash
php tcp.php
```

### 3. 在同一条连接上发两次请求

保存为 `client.php`。`Tools\Client` 在协程内使用，`send()` 自动添加长度头，`recv()` 返回去掉长度头的包体。直接传入 JSON 即可。

```php
<?php
require __DIR__.'/vendor/autoload.php';

use EasySwoole\Socket\Tools\Client;
use Swoole\Coroutine;

Coroutine\run(static function (): void {
    $client = new Client('127.0.0.1', 9501, timeout: 3.0);
    try {
        foreach (['greet', 'bye'] as $action) {
            $body = json_encode(['action' => $action, 'args' => ['name' => 'Ada']], JSON_THROW_ON_ERROR);
            if ($client->send($body) === false) {
                throw new RuntimeException('send failed: '.$client->getErrMsg(), $client->getErrCode());
            }
            $reply = $client->recv();
            if ($reply === null) {
                throw new RuntimeException('recv failed: '.$client->getErrMsg(), $client->getErrCode());
            }
            echo $reply, PHP_EOL;
        }
    } finally {
        $client->close();
    }
});
```

在终端 B 执行 `php client.php`，应依次看到两行输出。

```text
{"message":"Hello, Ada"}
{"message":"Bye"}
```

要实现短连接，把 `greet()` 的状态也设为 `RESPONSE_AND_CLOSE`，并让客户端每次新建连接、只发送一个请求。要保持长连接，使用默认的 `OK`，不要发送本例的 `bye`。

## WebSocket 接入

复用 [app.php](#1-定义业务和协议)，保存下列代码为 `ws.php`，执行 `php ws.php`。消息边界由 WebSocket 提供，直接发送 JSON 文本。

```php
<?php
use EasySwoole\Socket\Dispatcher;
use Swoole\WebSocket\Server;

$config = require __DIR__.'/app.php';
$dispatcher = new Dispatcher($config);
$server = new Server('127.0.0.1', 9503);
$server->set(['worker_num' => 1]);
$server->on('message', [$dispatcher, 'dispatchWebSocket']);
$server->start();
```

在允许连接本机 WebSocket 的浏览器控制台执行以下代码。收到 `Hello, Ada` 后，再执行 `ws.send('{"action":"bye"}')`，可依次观察最后一条消息和关闭事件。

```js
const ws = new WebSocket('ws://127.0.0.1:9503/');
ws.onopen = () => ws.send(JSON.stringify({ action: 'greet', args: { name: 'Ada' } }));
ws.onmessage = event => console.log(JSON.parse(event.data).message);
ws.onclose = event => console.log(event.code, event.reason);
```

默认发送完整文本帧。需要二进制、分片或自定义关闭原因时，见 [WebSocket 帧与关闭握手](design.md#websocket-帧与关闭握手)。

## UDP 接入

复用 [app.php](#1-定义业务和协议)，保存为 `udp.php`，执行 `php udp.php`。一个数据报对应一次分发。保留 `server_socket`，让回复从收到请求的监听端口发出。

```php
<?php
use EasySwoole\Socket\Dispatcher;
use Swoole\Server;

$config = require __DIR__.'/app.php';
$dispatcher = new Dispatcher($config);
$server = new Server('127.0.0.1', 9502, SWOOLE_PROCESS, SWOOLE_SOCK_UDP);
$server->set(['worker_num' => 1]);
$server->on('packet', static function (Server $server, string $data, array $peer) use ($dispatcher): void {
    $dispatcher->dispatchUdp($server, $data, $peer['server_socket'], $peer['address'], $peer['port']);
});
$server->start();
```

在另一个终端发送一个数据报，应收到 `{"message":"Hello, Ada"}`。

```bash
php -r '
$s = stream_socket_client("udp://127.0.0.1:9502");
stream_set_timeout($s, 2);
fwrite($s, json_encode(["action" => "greet", "args" => ["name" => "Ada"]]));
echo fread($s, 4096), PHP_EOL;
fclose($s);
'
```

只需上报的设备可以在 action 内设置 `ResponseStatus::WITHOUT_RESPONSE`。UDP 没有可关闭的会话，业务需要确认送达时应自行约定应答和请求标识。

## 接入现有服务

在启动前构造一次 `new Dispatcher(new Config($parser))`，把相应事件转交给它。监听地址、端口和 Swoole 配置由应用管理。同一个 Dispatcher 可以处理多种传输方式，也可以为不同的业务协议各建一个实例。

| Swoole 事件 | Dispatcher 调用 | Parser 和控制器可读的连接信息 |
| --- | --- | --- |
| `receive` | `dispatchTcp($server, $data, $fd, $reactorId)` | `Tcp` 的 `fd`、`reactorId` |
| `message` | `dispatchWebSocket($server, $frame)` | `WebSocket` 的 `fd`、`data`、`opCode`、`flags`、`isFinish()` |
| `packet` | `dispatchUdp($server, $data, $serverSocket, $address, $port)` | `Udp` 的 `serverSocket`、`address`、`port` |

1. **确定消息边界。** 已有 TCP 协议可沿用自己的长度字段、结束符等拆包配置。只有采用示例中的长度协议时才使用 `Protocol::serverSettings()` 和 `Tools\Client`。
2. **实现 [ParserInterface](src/AbstractInterface/ParserInterface.php)。** 每次解码创建独立的 `Caller`。Parser 会被复用，把当前请求的数据放在局部变量里。`decode()` 返回 `null` 只跳过控制器，仍可能执行 `encode()`。`encode()` 返回 `null` 才会跳过这次自动发送。
3. **继承 [Controller](src/AbstractInterface/Controller.php)。** 控制器无参构造，action 也是无参调用。用 `$this->caller()->args` 取参数，`$this->client()` 取只读连接信息，`$this->response()->setMessage($result)` 写入结果。action 的返回值不会自动发给客户端。
4. **限定可调用方法。** action 名称按声明的大小写匹配。公开的非静态业务方法，包括继承或通过 Trait 引入的方法，默认都可访问。请把辅助方法声明为 `protected` 或 `private`。详见 [控制器执行顺序](design.md#控制器执行顺序)。

### 选择回包和关闭方式

在 action 中调用 `$this->response()->setStatus(...)`。下表描述正常执行时的自动行为。编码返回 `null` 时跳过发送，仍执行已选的关闭操作。

| `ResponseStatus` | 自动编码和发送 | TCP / WebSocket | 常见用途 |
| --- | --- | --- | --- |
| `OK`（默认） | 是 | 保持连接 | 普通请求、长连接问答 |
| `WITHOUT_RESPONSE` | 否 | 保持连接 | 单向上报、已经立即回包 |
| `RESPONSE_AND_CLOSE` | 是 | 发送后关闭 | 短连接、退出确认 |
| `CLOSE` | 否 | 直接关闭 | 终止会话、立即回包后断开 |

UDP 只看是否发送。控制器中 `onRequest()` 返回 `false` 会拦截 action，`afterAction()` 仍然执行。拦截时如果也要禁止回包，记得设置状态。

**立即回包**适合需要提前发送一条消息的场景。`responseImmediately()` 直接发送字节，返回底层发送结果，跳过 Parser，也不会修改状态。下面的 action 可直接加入示例中的 `GreetingController`。

```php
public function ack(): void
{
    $this->response()->setStatus(ResponseStatus::WITHOUT_RESPONSE);
    $client = $this->client();
    $body = '{"message":"accepted"}';
    if ($client instanceof Tcp && !$client instanceof WebSocket) {
        $body = Protocol::pack($body);
    }
    if (!$this->responseImmediately($body)) {
        $this->response()->setStatus(ResponseStatus::CLOSE);
    }
}
```

普通应答优先交给 `encode()` 统一编码。只有需要控制发送时机或发送多帧时，才需要自己组装字节。

### 处理异常

控制器可覆盖 `protected function onException(Throwable $throwable): void` 处理本地业务异常。正常返回表示已处理，需由业务写好响应或禁止回包。默认实现原样抛出，交给 Dispatcher。

全局回调通过 `Config::setOnException()` 注册。下面示例替换 `app.php` 末尾的 `return new Config(...)`，仅把本示例的 JSON 解码错误转换成公开消息。

```php
$config = new Config(new PacketParser());
$config->setOnException(static function (Throwable $error, ?Caller $caller, Response $response): void {
    if ($caller === null && $error instanceof JsonException) {
        $response->setMessage('invalid JSON');
        return;
    }
    throw $error;
});
return $config;
```

- **请求阶段**进入全局回调前会清空 `message`，保留状态和帧参数。回调正常返回后，按修改后的响应继续执行。
- **响应阶段**编码或发送失败后不会再回包。回调可以要求关闭连接。每次分发最多调用一次全局回调。
- **异常未处理**时，组件尝试关闭仍存在的 TCP 或 WebSocket 连接并向外抛出异常，不自动生成错误包。完整签名和异常链见 [异常如何传播](design.md#异常如何传播)。

## Unix Socket 与超时

`Tools\Client` 是 TCP 和 Unix Stream 的协程客户端。连接本机进程时，服务端需监听对应的 Unix Socket 路径并使用相同的长度协议。在 `client.php` 的协程内可这样创建连接。

```php
$client = new Client('/tmp/example.sock', timeout: 3.0);
```

| 调用 | 正常结果 | 出错时如何处理 |
| --- | --- | --- |
| `new Client($address, $port)` | 已连接，省略端口或传 `0` 时使用 Unix Socket | 连接失败抛出 `RuntimeException` |
| `send($body)` | 写入字节数，包含 4 字节包头 | 短写或写入失败返回 `false` 并关闭 |
| `recv()` | 包体字符串，合法空包为 `''` | 接收失败或超时返回 `null` 并关闭 |
| `isClosed()` | 本地 Socket 是否已关闭 | 无法据此判断对端是否仍在线 |

默认超时 3 秒。`send()` 和 `recv()` 可单独指定 `timeout: 1.5`，省略或传 `null` 沿用构造值。`-1` 表示无限等待。`0`、其他负数和非有限数会抛出 `InvalidArgumentException`。

**收到 `null` 后请新建客户端。** 失败后可立即读取 `getErrCode()` 和 `getErrMsg()`。长度协议没有请求 ID，同一连接应当先收完上次响应，再发下一条请求。超时后直接重发可能导致对端重复处理。需要在空闲超时后继续等待服务端推送时，见 [长度协议与协程客户端](design.md#长度协议与协程客户端)。

## 常见问题

| 现象 | 先检查 |
| --- | --- |
| TCP 一直等不到响应 | 服务端是否开启拆包，Parser 是否给响应加了长度头，客户端是否重复调用 `pack()` |
| 一次请求收到了两次回复 | `responseImmediately()` 后是否仍使用 `OK` |
| 跳过 action 仍然有回复 | `decode()` 返回 `null` 或 `onRequest()` 返回 `false` 都不会自动禁止编码 |
| WebSocket 报 JSON 解码错误 | 检查有没有误加 TCP 长度头，或把二进制帧、心跳帧交给 JSON 解析 |
| 连接关闭前收不到完整分片 | 最后一帧应为 `CONTINUATION` 且 FIN 为真，发送中途不要插入另一条数据消息 |

## 运行测试

在源码仓库运行 `composer test` 可执行单元测试和本机网络测试。更多实现细节和测试入口见 [design.md](design.md)。
