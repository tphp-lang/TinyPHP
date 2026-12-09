# Http

Web 服务器 / 路由 / Request / Response / 出站客户端基础库（底层 **civetweb 1.17**，
`-DNO_SSL` 编译期裁剪，纯 HTTP）。使用前按需激活安装库：
`use Http\Web;` / `use Http\Request;` / `use Http\Response;` / `use Http\Client;`
（加载与 C payload 链接属编译器架构行为，见 `doc/ops/compiler.md`；
civetweb 与适配层由库内 `#include`/`#flag` 显式声明，规范 18 章）。

## Web 类

### 构造

- 构造器属性提升（均可选）：

| 参数 | 默认 | 说明 |
| ---- | ---- | ---- |
| `int $port` | `8080` | 监听端口 |
| `string $root` | `"."` | 静态文件根目录 |
| `int $thread` | `50` | 工作线程数 |
| `int $timeout` | `30` | 请求超时（秒） |
| `int $request_max_size` | `65536` | 请求体大小上界（civetweb max_request_size） |
| `?string $error_log_file` | `null` | 错误日志文件（不设则 civetweb 默认） |
| `?string $access_log_file` | `null` | 访问日志文件 |

### route

- 方法: `route(string $path, fn(Request):Response $handler): self`
- 路径模式 `$path`：
  - 精确路径（如 `/hello`）
  - 段参数：`/user/:id` —— `:id` 捕获一个非空段，`Request::param("id")` 取值
  - 尾通配：`/static/*` —— 前缀匹配（`/static/` 及其下全部路径）
- 处理器为普通闭包（可捕获）；链式注册（返回 `self`）
- 未命中路由落回 civetweb 静态文件 / 404

### run

- 方法: `run(): !void`（规范 15 章：启动失败属「无法继续的环境错误」）
- **启动并阻塞保持服务**（常规服务器程序形态）：start() 成功后主线程周期休眠
  （Sleep 标准库，不空转烧 CPU），civetweb 工作线程继续处理请求
- 无报错时**不返回**；失败（重复启动 / mg_start 失败）软 raise——
  调用方可 `or { ... }` 兜底，不写 `or` 时失败即 panic
- 进程由 Ctrl+C / kill 终止（OS 回收资源，不走析构）
- 需要启动后主线程继续工作（测试回环 / 嵌入式）用 start()

### start

- 方法: `start(): !void`
- 仅启动不阻塞：工作线程常驻处理请求，进程存活由调用方负责
- 重复启动软 raise；`$w` 离开作用域触发 `__destruct`（mg_stop + mg_exit_library + 路由表归零）
- 适合测试回环自测、服务器 + 主线程周期任务等嵌入式形态

### version

- 方法: `version(): string` —— civetweb 版本号

```php
use Http\Web;
use Http\Request;
use Http\Response;

function main(): void {
    $w = new Web(18925);
    $w->route("/", function (Request $req): Response {
        return new Response(200, "home " + $req->uri());
    })->route("/user/:id", function (Request $req): Response {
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
| `header(string $name)` | `?string` | 请求头值（HTTP 语义不分大小写；未出现为 null） |
| `param(string $name)` | `?string` | 路由 `:id` 段捕获值（未出现为 null） |
| `queryParam(string $name)` | `?string` | 查询参数值：`+` 还原空格、`%XX` 解码可打印 ASCII；裸 key（`?flag`）为空串；未出现为 null |

## Response 类

- 构造器属性提升：`int $status = 200`、`string $body = ""`、
  `string $content_type = "text/plain; charset=utf-8"`、`string[] $headers`（额外响应头，
  `"Name: value"` 原样行；无则传 `[]`）
- 静态便捷方法：
  - `static json(string $body): Response` —— `Content-Type: application/json`
  - `static redirect(string $location): Response` —— 302 + `Location` 头，体为空

## Client 类

出站 HTTP 客户端（civetweb client API 封装；`Connection: close` 单次往返，仅 `http://`）：

- `static request(string $method, string $url, string $body = "", ?string $contentType = null, ?string[] $headers = null): !Response`
  - `$url` 形如 `http://host[:port]/path`（缺省端口 80）
  - 返回 `Response`（状态码 + 响应体；响应头不解析，体假定文本）
  - 连接失败 → `error(...)`（`!T` 语义：可被调用方 `or {}` 捕获，否则 panic）
- `static get(string $url): !Response` —— GET 便捷方法
- `static post(string $url, string $body, string $contentType = "application/x-www-form-urlencoded"): !Response` —— POST 便捷方法

```php
use Http\Client;

function main(): void {
    $resp = Client::get("http://127.0.0.1:18925/");
    println($resp->status);
    println($resp->body);
}
```

## 实现注记

- 底层 civetweb 1.17（`lib/Http/civetweb/`，`-DNO_SSL` 裁剪 TLS）+ 自写 C 适配层
  `http_opt.c/h`（options 数组构造、cfun 处理器注册、`mg_context` 由 C 侧全局持有）
- 互操作遵循规范 18 章：连接指针只活在局部变量不入属性（§6）、
  `RequestInfo`/`ResponseInfo` 结构体镜像按字段顺序前缀声明（§5）、
  请求体缓冲走 `cAlloc`/`cFree`（计入 `--mem-stats` 泄漏统计）
- 单服务进程模型：路由表与运行态为 `Web` 静态成员；进程退出前析构归零

## 稳定性

- 压测回归：`tests/cases/http_stress.tp`——同进程回环 150 次混合请求
  （GET ×100 + 4KB POST ×50），leaks=0 断言
- 外部并发实测（4 路并行 curl）：600 请求响应全对、泄漏精确配平
  （arrays/objects/strings alloc=free）、畸形请求后服务不中断
- 吞吐参考（本机 loopback，简单路由）：单连接 keep-alive ≈ 4500–5000 rps，
  双连接并发 ≈ 9500 rps；稳态单请求延迟 ≈ 0.15–0.2ms

## 限制与注意事项

- **路由注册时机**：`route()` 必须在 `start()`/`run()` **之前**完成——
  工作线程并发读取路由表，启动后写路由表属数据竞争
- **工作线程回调中的共享状态**：路由处理器修改静态成员或引用捕获变量时，
  并发下为数据竞争（TPHP 无锁原语）——计数器类用途建议只在主线程聚合，
  或接受近似值
- **chunked 请求体**：`Transfer-Encoding: chunked` 的 body 不读取
  （按 Content-Length 工作；chunked 请求 body 视为空）
- **`max_request_size` 超限行为**：实测 2MB body 超过 1MB 上限未触发 413
  （服务不崩溃，body 处理上限依赖 `mg_read` 循环）——待与 civetweb 行为核对
- **响应头为原样行**：`Response.headers` 内容由调用方保证合法（无 CRLF 校验）
- **Client 不解析 IPv6 字面量**：URL host 含 `:` 会被按端口切分
