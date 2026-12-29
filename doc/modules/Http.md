# Http

Web 服务器 / 路由 / Request / Response / 出站客户端基础库（纯 HTTP）。
使用前按需激活安装库：
`use Http\Web;` / `use Http\Request;` / `use Http\Response;` / `use Http\Client;`

## Web 类

### 构造

- 构造器属性提升（均可选）：

| 参数 | 默认 | 说明 |
| ---- | ---- | ---- |
| `$port: int` | `8080` | 监听端口 |
| `$root: string` | `"."` | 静态文件根目录 |
| `$thread: int` | `50` | 工作线程数 |
| `$timeout: int` | `30` | 请求超时（秒） |
| `$request_max_size: int` | `65536` | 请求体大小上界 |
| `$error_log_file: ?string` | `null` | 错误日志文件（不设则默认） |
| `$access_log_file: ?string` | `null` | 访问日志文件 |

### route

- 方法: `route($path: string, $handler: fn(Request): Response): !self`
- 路径模式 `$path`：
  - 精确路径（如 `/hello`）
  - 段参数：`/user/:id` —— `:id` 捕获一个非空段，`Request::param("id")` 取值
  - 尾通配：`/static/*` —— 前缀匹配（`/static/` 及其下全部路径）
- 处理器为普通闭包（可捕获）；链式注册（返回 `!self`）
- **必须在 `start()`/`run()` 之前注册**：工作线程并发读路由表，启动后注册
  直接软 raise（未写 `or` 时 panic）；`stop()` 后可重新注册再启动
- 未命中路由落回静态文件 / 404

### run

- 方法: `run(): !void`
- **启动并阻塞保持服务**（常规服务器程序形态）：start() 成功后主线程周期休眠
  （不空转烧 CPU），工作线程继续处理请求
- 无报错时**不返回**；失败（重复启动 / 启动失败）软 raise——
  调用方可 `or { ... }` 兜底，不写 `or` 时失败即 panic
- 进程由 Ctrl+C / kill 终止（OS 回收资源，不走析构）
- 需要启动后主线程继续工作（测试回环 / 嵌入式）用 start()

### start

- 方法: `start(): !void`
- 仅启动不阻塞：工作线程常驻处理请求，进程存活由调用方负责
- 重复启动软 raise；`$w` 离开作用域触发 `__destruct`（委托 `stop()`）

### stop

- 方法: `stop(): void`
- 确定性停止服务：清理工作线程、路由表与运行标记（幂等）
- `stop()` 后可重新注册路由并再次 `start()`；`__destruct` 委托本方法

### version

- 方法: `version(): string` —— 服务器版本号

```php
use Http\Web;
use Http\Request;
use Http\Response;

function main(): void {
    $w = new Web(18925);
    $w->route("/", function ($req: Request): Response {
        return new Response(200, "home " + $req->uri());
    })->route("/user/:id", function ($req: Request): Response {
        return Response::json("{\"id\":\"" + $req->param("id") + "\"}");
    });
    println("listening on http://127.0.0.1:18925");
    $w->run();   // 启动并阻塞保持服务（Ctrl+C 终止进程）
}
```

## Request 类

`Web::dispatch` 构造传入处理器；方法如下：

| 方法 | 返回 | 说明 |
| ---- | ---- | ---- |
| `method()` | `string` | 请求方法（GET/POST/…） |
| `uri()` | `string` | 请求路径（URL-decoded） |
| `query()` | `string` | `?` 之后的原始查询串（无则空串） |
| `body()` | `string` | 完整请求体（按 Content-Length 循环读满；无体为空串） |
| `header($name: string)` | `?string` | 请求头值（HTTP 语义不分大小写；未出现为 null） |
| `param($name: string)` | `?string` | 路由 `:id` 段捕获值（未出现为 null） |
| `queryParam($name: string)` | `?string` | 查询参数值：`+` 还原空格、`%XX` 解码可打印 ASCII；裸 key（`?flag`）为空串；未出现为 null |

## Response 类

- 构造器属性提升：`int $status = 200`、`string $body = ""`、
  `string $content_type = "text/plain; charset=utf-8"`、`string[] $headers`（额外响应头，
  `"Name: value"` 原样行；无则传 `[]`）
- 静态便捷方法：
  - `static json($body: string): Response` —— `Content-Type: application/json`
  - `static redirect($location: string): Response` —— 302 + `Location` 头，体为空

## Client 类

出站 HTTP 客户端（单次往返，仅 `http://`）：

- `static request($method: string, $url: string, $body: string = "", $contentType: ?string = null, $headers: ?string[] = null): !Response`
  - `$url` 形如 `http://host[:port]/path`（缺省端口 80）
  - 返回 `Response`（状态码 + 响应体；响应头不解析，体假定文本）
  - 连接失败 → `error(...)`（`!T` 语义：可被调用方 `or {}` 捕获，否则 panic）
- `static get($url: string): !Response` —— GET 便捷方法
- `static post($url: string, $body: string, $contentType: string = "application/x-www-form-urlencoded"): !Response` —— POST 便捷方法

```php
use Http\Client;

function main(): void {
    $resp = Client::get("http://127.0.0.1:18925/");
    println($resp->status);
    println($resp->body);
}
```

## 稳定性

- 压测回归：`tests/cases/http_stress.tp`——同进程回环 150 次混合请求
  （GET ×100 + 4KB POST ×50），leaks=0 断言
- 外部并发实测（4 路并行 curl）：600 请求响应全对、泄漏精确配平
  （arrays/objects/strings alloc=free）、畸形请求后服务不中断
- 吞吐参考（本机 loopback，简单路由）：单连接 keep-alive ≈ 4500–5000 rps，
  双连接并发 ≈ 9500 rps；稳态单请求延迟 ≈ 0.15–0.2ms

## 限制与注意事项

- **单服务进程模型**：每进程一个 `Web` 服务实例，路由表与运行态为静态成员
- **路由注册时机由编译器强制**：`route(): !self` —— `start()`/`run()` 之后注册
  直接软 raise（工作线程并发读路由表，启动后写路由表属数据竞争）
- **工作线程回调中的共享状态**：路由处理器修改静态成员或引用捕获变量时，
  并发写为数据竞争——**用 `Threads\Mutex::with` 保护、计数器用 `Threads\AtomicInt`
  （见 `Threads.md` 使用须知）**；
  只读共享（启动后不变的路由表/常量）免锁
- **chunked / 缺 Content-Length 的请求体 → 411**：`POST/PUT/PATCH` 无
  Content-Length（含 `Transfer-Encoding: chunked`）时框架层直接回 411
  （请求体按定长 Content-Length 读取）
- **body 超限 → 413**：超过 `request_max_size` 的请求体框架层直接回 413，
  不经处理器（超限请求在进入处理器前直接拒绝）
- **响应头 CRLF 注入防御**：`Response.headers` 头值内的 `\r`/`\n` 写出前
  替换为空格（帧界不被破坏；调用方回显用户输入到响应头是安全的）
- **Client 与 IPv6**：URL 支持 `[IPv6]` / `[IPv6]:port` 括号形式解析；
  当前构建未启用 IPv6 连接——失败经 `error` 给出可读信息
- **Client 不解析 IPv6 以外的裸主机冒号**（如 `user:pass@host`）
