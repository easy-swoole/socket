# EasySwoole Socket 设计与执行流程

[快速接入](README.md) · [分发入口](#分发入口) · [请求阶段](#请求阶段) · [控制器](#控制器执行顺序) · [响应阶段](#响应阶段) · [异常](#异常如何传播) · [WebSocket](#websocket-帧与关闭握手) · [客户端](#长度协议与协程客户端)

一次分发处理一条消息。**请求阶段决定要回复什么，响应阶段决定是否编码、发送和关闭。** 同一个 TCP 或 WebSocket 连接可以经历多次分发。两次分发之间没有共享的 `Response`。

例如 [README 中的 TCP 客户端](README.md#tcp-快速开始) 先发 `greet`，再发 `bye`。两次调用的 fd 相同，控制器和响应对象各自独立。第一次以 `OK` 结束，第二次以 `RESPONSE_AND_CLOSE` 结束。

## 分发入口

[Dispatcher](src/Dispatcher.php) 接收 Swoole 事件提供的参数。调用方负责启动服务、注册监听事件并配置 TCP 拆包。Dispatcher 在进入公共流程前将连接信息保存为只读对象。

```mermaid
flowchart TD
    T["receive · dispatchTcp"] --> TC["Tcp<br/>fd / reactorId"]
    U["packet · dispatchUdp"] --> UC["Udp<br/>serverSocket / address / port"]
    W["message · dispatchWebSocket"] --> C{"opcode 是 CLOSE？"}
    C -->|是| Stop["直接返回<br/>Swoole 完成握手"]
    C -->|否| WC["WebSocket<br/>fd / data / opCode / flags"]
    TC --> D["dispatchClient<br/>Server + 原始数据 + 连接对象"]
    UC --> D
    WC --> D
    D --> A["阶段一 · 解码并执行控制器"]
    A -->|正常完成或请求异常已处理| B["阶段二 · 按状态自动响应"]
    B -->|正常结束或异常传出| F["finally · 按需关闭"]
    A -.->|未处理| F
    classDef main fill:#e1f4ef,stroke:#27806e,color:#104c43
    classDef edgeCase fill:#fff0dc,stroke:#b46a1d,color:#723d11
    class A,B main
    class Stop,F edgeCase
```

[WebSocket](src/Client/WebSocket.php) 继承 [Tcp](src/Client/Tcp.php)，所以 `Tcp|Udp` 能表示三种连接。区分传输方式时先判断 `WebSocket`。UDP 使用原数据报的来源地址、端口和本地监听 socket 回复，见 [Udp](src/Client/Udp.php)。

### 对象的生命周期

| 范围 | 对象 | 约束 |
| --- | --- | --- |
| 可跨请求复用 | `Dispatcher`、[Config](src/Config.php)、[ParserInterface](src/AbstractInterface/ParserInterface.php) 实例 | Config 构造时固定 Parser。每次分发开始时读取 Parser 和全局异常回调 |
| 每次进入 `dispatchClient()` | 连接快照、原始报文、[Response](src/Bean/Response.php)、局部异常与关闭决策 | 初始 `caller = null`，响应为 `OK`、`message = null`，关闭标记初始为真 |
| 解码得到调用目标后 | [Caller](src/Bean/Caller.php)、控制器 | Parser 创建 Caller。Dispatcher 按类名无参实例化控制器，注入本次上下文 |
| 每个控制器类 | 可调用方法名集合 | 首次查找时反射并缓存，不缓存控制器对象 |

共享 Parser 中不要存放当前请求、fd 或中间响应。连接信息独立于 Caller，修改 `$caller->args` 不会改变回包目标。并发请求可能乱序完成。一个请求关闭连接时，其他请求可能仍在执行。业务允许并发时应约定请求 ID、响应顺序和关闭时机。

## 请求阶段

入口见 [Dispatcher::dispatchClient() 和 createController()](src/Dispatcher.php)。Parser 的 `decode($raw, $client)` 将协议数据转换为 `Caller(controllerClass, action, args)`。应用选择的类必须是 `Controller` 或其子类。Dispatcher 用 `__setContext($server, $client, $caller, $response)` 注入上下文，再调用无参的 `__hook()`。

```mermaid
flowchart TD
    Start["新建 Response"] --> Decode["Parser 解码"]
    Decode --> Result{"返回 Caller？"}
    Result -->|null| Next["进入响应阶段"]
    Result -->|是| Check{"控制器类合法？"}
    Check -->|否| Invalid["抛出 InvalidController"]
    Check -->|是| Create["无参创建控制器"]
    Create --> Context["__setContext 注入上下文"]
    Context --> Hook["__hook()"]
    Hook -->|正常返回| Next
    Invalid --> Error["请求阶段异常处理"]
    Decode -.->|抛出| Error
    Create -.->|抛出| Error
    Context -.->|抛出| Error
    Hook -.->|异常传出| Error
    Error -->|全局回调正常返回| Next
    Error -->|未处理| Exit["执行 finally 后向外传播"]
    classDef main fill:#e1f4ef,stroke:#27806e,color:#104c43
    classDef edgeCase fill:#fff0dc,stroke:#b46a1d,color:#723d11
    class Next main
    class Error,Exit,Invalid edgeCase
```

`decode()` 抛出异常时赋值尚未完成，回调收到的 `$caller` 为 `null`。控制器类无效、构造失败或控制器异常传出时，回调可以读取已解析的 Caller。类名检查发生在调用构造函数之前。

**`decode()` 返回 `null` 与抛出异常有不同含义。** 前者跳过控制器，使用初始响应进入第二阶段。Parser 仍可在 `encode()` 中返回消息，例如给无需调用 action 的请求返回固定内容。若无需发送，`encode()` 应返回 `null`。

## 控制器执行顺序

[Controller::__hook()](src/AbstractInterface/Controller.php) 在入口读取一次 `$this->caller->action`。`onRequest()`、action 查找和 `afterAction()` 使用这个名称。即使前置钩子后来修改了 Caller，本次调用目标也不会重新计算。

```mermaid
flowchart TD
    Name["保存本次 action 名称"] --> Before{"onRequest(action)"}
    Before -->|false| After["finally · afterAction(action)"]
    Before -->|true| Found{"可调用？"}
    Found -->|是| Run["无参执行 action"]
    Found -->|否| Miss["actionNotFound(action)"]
    Run -->|返回| After
    Miss -->|返回| After
    Before -.->|抛出| Local["控制器 onException(error)"]
    Run -.->|抛出| Local
    Miss -.->|抛出| Local
    Local -->|返回或抛出| After
    After -->|返回| Pending{"异常待传播？"}
    After -.->|抛出| Second["控制器 onException(error)"]
    Second -->|返回| Pending
    Second -->|抛出| Raise["向 Dispatcher 传播"]
    Pending -->|是| Raise
    Pending -->|否| Done["控制器执行完成"]
    classDef main fill:#e1f4ef,stroke:#27806e,color:#104c43
    classDef edgeCase fill:#fff0dc,stroke:#b46a1d,color:#723d11
    class After,Done main
    class Local,Second,Raise edgeCase
```

- `onRequest()` 默认返回 `true`。返回 `false` 会跳过 action 和 `actionNotFound()`。如果没有修改状态，仍进入正常响应流程。
- `actionNotFound()` 默认不做处理。需要明确的业务错误时，覆盖它并写入 `Response`。
- `afterAction()` 在 `finally` 中执行一次。它可以修改响应，这些修改会影响随后编码的内容。
- 控制器的 `onException()` 默认原样抛出。覆盖后正常返回即处理了当前异常。此路径不会自动清空 `message`，业务需要明确覆盖已有数据或禁止自动发送。

图中的“待传播的异常”表示 PHP 的 `try/finally` 语义。若第一次 `onException()` 向外抛出，`afterAction()` 仍会执行。若后置钩子也出错，第二次 `onException()` 正常返回时，前一个异常继续传播。第二次也抛出时，后一个异常传给 Dispatcher，前一个保留在异常链中。

### action 如何匹配

`isAction()` 从当前类的公开方法中排除静态方法、控制器基类定义的方法名以及 PHP 魔术方法。子类即使将基类钩子提升为公开方法，也不会使它们成为 action。业务父类和 Trait 提供的其他公开实例方法可被调用。

名称按声明的大小写精确匹配，`null` 会进入 `actionNotFound()`。方法签名不参与筛选。若 action 声明了必填形参，无参调用时的 `ArgumentCountError` 交给控制器 `onException()`。业务参数通过 `$this->caller()->args` 读取。

## 响应阶段

[ResponseStatus](src/Enum/ResponseStatus.php) 用 `shouldSend()` 和 `shouldClose()` 表达两个独立决定。进入响应阶段时先保存状态。发送条件只判断一次，最终关闭条件还会考虑响应阶段对状态的修改。

```mermaid
flowchart TD
    S["保存响应阶段入口状态"] --> Send{"需要发送？"}
    Send -->|否| Close{"任一状态要求关闭？"}
    Send -->|是| Encode["Parser 编码"]
    Encode -->|null| Close
    Encode -->|字符串| Exists{"UDP 或 fd 仍存在？"}
    Exists -->|否| Close
    Exists -->|是| Write["Sender 发送"]
    Write -->|true| Close
    Write -.->|false 或抛出| Error["响应阶段异常处理"]
    Encode -.->|抛出| Error
    Error -->|已处理，不重发| Close
    Error -->|未处理| Fail["保留默认关闭决定<br/>异常继续传播"]
    Close -->|是| Release["finally · 尝试关闭"]
    Close -->|否| Keep["finally · 不关闭"]
    Fail --> Release
    classDef main fill:#e1f4ef,stroke:#27806e,color:#104c43
    classDef edgeCase fill:#fff0dc,stroke:#b46a1d,color:#723d11
    class Write,Keep main
    class Fail,Error,Release edgeCase
```

| 入口状态 | 调用 `encode()` | 入口已决定关闭 |
| --- | --- | --- |
| `OK` | 是 | 否 |
| `WITHOUT_RESPONSE` | 否 | 否 |
| `RESPONSE_AND_CLOSE` | 是 | 是 |
| `CLOSE` | 否 | 是 |

因此，`RESPONSE_AND_CLOSE` 遇到 `encode() === null` 依旧关闭。若编码失败时回调把 `OK` 改为 `CLOSE`，会关闭且不重发。若回调把 `RESPONSE_AND_CLOSE` 改回 `OK`，仍然关闭。

`finally` 只执行清理。UDP 和已不存在的 fd 直接跳过。TCP 调用普通 `close(fd)`，WebSocket 调用 `disconnect(fd, code, reason)`。忽略关闭操作的布尔返回值，不重试，也不为 `false` 再调用异常回调。

### 自动响应与立即回包

两条路径共用 [Internal\Sender](src/Internal/Sender.php)。WebSocket 使用 `push`，TCP 使用 `send`，UDP 使用 `sendto`。

| 行为 | Dispatcher 自动响应 | 控制器 `responseImmediately($bytes)` |
| --- | --- | --- |
| 发送时机 | 请求阶段结束后，最多一次 | 业务主动调用时，每调用一次就尝试一次 |
| 数据来源 | `encode()` 返回的字符串，只有 `null` 跳过 | 直接使用传入的字节，TCP 长度头由调用方添加 |
| TCP / WebSocket 连接检查 | 发送前检查 `exist(fd)`，不存在时跳过 | 直接调用底层方法 |
| 底层返回 `false` | 抛出含操作名和 `swoole_last_error()` 的 `RuntimeException` | 向调用方返回 `false` |
| 对状态的影响 | 按已保存的状态决策 | 不修改状态，不阻止后续自动响应 |

立即回包时抛出的异常沿当前控制器调用栈传播。已经发出的字节无法撤回。只打算立即回复一次时，先设置 `WITHOUT_RESPONSE`，避免 `afterAction()` 或异常处理之后重复回包。

## 异常如何传播

控制器处理本地异常，[Config](src/Config.php) 注册可选的全局回调。`setOnException(callable $callback): self` 原样保存 callable，`getOnException(): ?callable` 在未配置时返回 `null`。回调的完整签名如下。

```php
use EasySwoole\Socket\Bean\Caller;
use EasySwoole\Socket\Bean\Response;
use EasySwoole\Socket\Client\Tcp;
use EasySwoole\Socket\Client\Udp;
use Swoole\Server;

$config->setOnException(static function (
    Throwable $exception,
    ?Caller $caller,
    Response $response,
    Server $server,
    Tcp|Udp $client,
    string $raw
): void {
    // 仅把控制器配置错误转换为公开消息，其余异常交由外层处理。
    if ($exception instanceof \EasySwoole\Socket\Exception\InvalidController) {
        $response->setMessage('invalid request');
        return;
    }

    throw $exception;
});
```

回调拿到的是原始异常对象和本次分发的上下文。`$raw` 是分发入口交给 Parser 的字节，可能包含 TCP 长度头。无需后面的参数时，业务函数可省略尾部形参。日志、告警、公开消息与重试策略由业务决定。

```mermaid
flowchart TD
    Req["请求阶段捕获 Throwable"] --> Configured{"配置了全局回调？"}
    Configured -->|是| Clear["仅清空 message"]
    Clear --> Call["调用全局回调"]
    Call -->|正常返回| Used["本次不再调用全局回调"]
    Used --> Next["继续响应阶段"]
    Res["响应阶段捕获 Throwable"] --> Available{"已配置且本次还未调用？"}
    Available -->|是| Notify["保留响应内容，调用全局回调"]
    Notify -->|正常返回| Finish["计算关闭决定，不再发送"]
    Configured -->|否| Original["原异常向外传播"]
    Available -->|否| Original
    Call -.->|抛出| New["回调异常向外传播"]
    Notify -.->|抛出| New
    Original --> Cleanup["finally · 尝试关闭连接"]
    New --> Cleanup
    classDef main fill:#e1f4ef,stroke:#27806e,color:#104c43
    classDef edgeCase fill:#fff0dc,stroke:#b46a1d,color:#723d11
    class Next,Finish main
    class Original,New,Cleanup edgeCase
```

**全局回调每次分发最多调用一次。** 请求阶段的回调正常结束后，Dispatcher 只清除本次调用持有的回调引用，Config 仍然保留注册。下一条请求可以再次调用它。

| 发生了什么 | 回调能看到什么 | 随后发生什么 |
| --- | --- | --- |
| `decode()` 抛出异常 | `$caller === null`、原始报文、空消息 | 回调正常返回后进入响应阶段 |
| action 先写入数据再抛出，控制器未处理 | 已解析的 Caller，`message` 已清空，响应状态、帧参数和关闭参数保留 | 回调需要明确设置想发送的内容与状态 |
| 编码或自动发送失败，本次尚未回调 | 当前响应及原始异常，`message` 不清空 | 回调可要求关闭，修改消息不会触发第二次编码 |
| 请求阶段已回调，错误响应编码又失败 | 不再调用全局回调 | 编码异常向外传播 |
| 未配置回调，或回调自身抛出 | 不生成默认错误包 | 尝试关闭后向外传播原异常或回调抛出的异常 |

`$caller === null` 也可能是 `decode()` 正常返回 `null` 后编码失败。只有在业务 Parser 确保成功解码必定返回 Caller 时，才能用该条件辅助区分 JSON 解码和编码错误。

## WebSocket 帧与关闭握手

入站帧与出站帧各有独立的设置。收到二进制帧后，默认响应仍为完整文本帧。要返回二进制内容，业务同时需要指定帧类型，并让 Parser 返回相应的字节。

```mermaid
flowchart TD
    In["收到 WebSocket 帧"] --> IsClose{"CLOSE？"}
    IsClose -->|是| Peer["Swoole 应答关闭握手<br/>跳过 Parser 与控制器"]
    IsClose -->|否| Handle["按普通分发流程处理"]
    Handle --> State{"正常结束时的业务选择"}
    State -->|仅回复| Send["push，保持连接"]
    State -->|回复后关闭| Both["有编码结果时先 push"]
    State -->|仅关闭| Disconnect["finally · disconnect"]
    Both --> Disconnect
    State -->|不回复也不关闭| Wait["等待下一帧"]
    classDef main fill:#e1f4ef,stroke:#27806e,color:#104c43
    classDef edgeCase fill:#fff0dc,stroke:#b46a1d,color:#723d11
    class Send,Wait main
    class Peer,Disconnect edgeCase
```

客户端主动关闭时，若服务端开启 `open_websocket_close_frame`，可以在 Swoole 的 `message` 事件中读取原始 `CloseFrame` 的 `code` 与 `reason`。Dispatcher 根据 opcode 跳过 `CLOSE`。Swoole 若把 `PING`、`PONG` 传给应用，Dispatcher 仍然分发，业务 Parser 应根据帧类型处理。

| 接口 | 行为 |
| --- | --- |
| `$client->opCode`、`$client->flags`、`$client->isFinish()` | 入站 [WebSocketOpCode](src/Enum/WebSocketOpCode.php) 枚举、原始标志、FIN 位 |
| `$response->setWebSocketFrame($opCode, $finish = true)` | 一次设置类型和 FIN，省略第二个参数时恢复完整帧。出站使用 FIN 或 0，压缩由 Swoole 配置与握手协商 |
| `$response->getOpCode()`、`$response->isFinish()` | 当前出站帧设置，立即回包和自动响应都在发送时读取 |
| `$response->setWebSocketClose($code, $reason = '')` | 同时设置关闭码和原因。仅设置参数不会关闭，仍需选择关闭状态 |

`TEXT`、`BINARY` 和 `CONTINUATION` 可用于分片。`PING` 和 `PONG` 必须带 FIN，发送时载荷最多 125 字节。`setWebSocketFrame()` 拒绝 `CLOSE`。关闭码接受 1000 到 4999，排除 1004、1005、1006、1010、1015。原因必须是有效 UTF-8，最多 123 字节。校验失败抛出 `InvalidArgumentException`，保留此前设置。

下面的控制器方法先立即发送二进制首片，再把尾片交给自动响应。仅适用于 WebSocket，且 `encode()` 需原样返回 `message` 中的字节。

```php
use EasySwoole\Socket\Enum\ResponseStatus;
use EasySwoole\Socket\Enum\WebSocketOpCode;

// 在控制器类中定义
public function download(): void
{
    $response = $this->response();
    $response->setWebSocketFrame(WebSocketOpCode::BINARY, false);
    if (!$this->responseImmediately('first-')) {
        $response->setStatus(ResponseStatus::CLOSE);
        return;
    }

    $response->setWebSocketFrame(WebSocketOpCode::CONTINUATION);
    $response->setMessage('last');
}
```

客户端应收到一条完整的 `first-last`。业务需要保证同一连接上的分片顺序。首片尚未发送时，异常回调可选择完整文本帧并写入错误消息。若首片已发且无法完成消息，可设置 `setWebSocketClose(1011, 'server error')` 和 `ResponseStatus::CLOSE`，避免再插入一条独立数据消息。

## 长度协议与协程客户端

[Protocol](src/Tools/Protocol.php) 和 [Tools\Client](src/Tools/Client.php) 适用于 TCP 与 Unix Stream。线上的包由 4 字节网络字节序无符号整数和包体组成，整数只记录包体字节数。例如 `Protocol::pack('abc')` 的十六进制结果为 `00 00 00 03 61 62 63`。

| 位置 | 谁负责长度头 | 长度限制 |
| --- | --- | --- |
| Swoole 服务端收包 | `Protocol::serverSettings($max)` 配置拆包，保留包头 | `package_max_length` 为 `$max + 4`。严格上限需在 Parser 中再次检查 |
| Parser 解码 | `Protocol::unpack($packet, $max)` 先校验再截取 | 默认 `null`，仅校验帧完整性。指定上限后，超限抛出 `LengthException` |
| Parser 编码或立即回包 | 业务调用 `Protocol::pack($body)` 添加长度头 | 按对端约定控制包体大小 |
| 协程客户端发送 | `Client::send()` 调用 `socketWriter()` 自动封包 | `sendAll()` 必须写满包含长度头的字节数，失败或短写时关闭并返回 `false` |
| 协程客户端接收 | `Client::recv()` 调用 `socketReader()` 分别读取包头和包体 | 默认最大包体 1 MiB。读完包头即检查上限 |

`serverSettings()`、`socketReader()` 和 Client 构造函数默认使用 `Protocol::MAX_PACKAGE_LENGTH`。配置的包体上限必须为正数，合法空包仍然可以传输。`packDataLength()` 只接受恰好 4 字节的头部。`unpack()` 遇到不足 4 字节的输入抛出 `InvalidArgumentException`，声明长度与实际长度不符时抛出 `LengthException`。

### 为什么空闲超时有两种结果

```mermaid
flowchart TD
    Read["recvAll 读 4 字节"] --> Head{"包头读取结果"}
    Head -->|false| Idle["返回 null<br/>不主动关闭"]
    Head -->|空串| EOF["关闭，返回 null"]
    Head -->|部分包头| Short["关闭并抛异常<br/>帧不完整"]
    Head -->|完整| Len{"包体长度"}
    Len -->|超过上限| Large["关闭并抛异常<br/>包体超限"]
    Len -->|等于零| Empty["返回空字符串"]
    Len -->|正常正数| Time{"有剩余时间？"}
    Time -->|否| Expired["关闭并标记超时<br/>返回 null"]
    Time -->|是或不限时| Body["recvAll 读包体"]
    Body -->|false| EOF
    Body -->|长度不足| Short
    Body -->|完整| OK["返回包体"]
    classDef main fill:#e1f4ef,stroke:#27806e,color:#104c43
    classDef edgeCase fill:#fff0dc,stroke:#b46a1d,color:#723d11
    class Empty,OK main
    class Short,Large,Expired,EOF edgeCase
```

`socketReader()` 的包头和包体共用一个截止时间。读完头时若已耗尽预算，设置 `SWOOLE_ERROR_CO_TIMEDOUT`。底层读取超时则保留原始 Socket 错误。读取包头返回 `false` 也可能有其他原因，应结合 `errCode` 诊断。包体超限抛 `LengthException`，帧不完整抛 `UnexpectedValueException`。

- **等待推送。** 直接使用 `Protocol::socketReader()` 时，尚未收到包头的空闲超时可以保留连接。收到半帧后不能从中间重新开始解析。
- **请求与响应。** `Client::recv()` 对所有接收失败都返回 `null` 并关闭，包括空闲超时。长度头无法区分请求，复用连接可能把迟到的上一条回复当作下一条回复。
- **诊断。** 超长帧映射为 `SWOOLE_ERROR_PACKAGE_LENGTH_TOO_LARGE`。不完整帧没有底层错误时使用 `SWOOLE_ERROR_PACKAGE_MALFORMED_DATA`，有底层错误时保留错误码并在消息中追加帧详情。正常 EOF 可能没有错误码。
- **超时参数。** `Client` 默认 3 秒，`send()` 和 `recv()` 各自计算超时。传 `null` 沿用构造值，正数表示秒，`-1` 表示无限等待。连接失败由构造函数抛出 `RuntimeException`。

`$client->client()` 可以取得底层 `Swoole\Coroutine\Socket`。直接读写该对象时由调用方维护协议边界。本地写入完成无法确认对端已执行业务，重试前应结合请求标识和幂等策略判断。

## 验证入口

在仓库根目录运行 `composer test`。单独排查可以使用 `vendor/bin/phpunit tests/DispatcherTest.php`。

| 要核对的行为 | 对应测试 |
| --- | --- |
| 三类入口、上下文隔离、全局异常次数、发送与关闭决策 | [DispatcherTest](tests/DispatcherTest.php) |
| 方法筛选、被拦截后的后置钩子、两次异常与异常链 | [ControllerTest](tests/ControllerTest.php) |
| 连接快照、回调注册和响应帧约束 | [ClientTest](tests/ClientTest.php)、[ConfigTest](tests/ConfigTest.php)、[ResponseTest](tests/ResponseTest.php) |
| 分片合并、异常响应、客户端主动关闭只收到一次应答 | [WebSocketIntegrationTest](tests/WebSocketIntegrationTest.php) |
| TCP 与 Unix Socket、边界长度、短写、超时和 EOF | [ProtocolTest](tests/ProtocolTest.php) |
