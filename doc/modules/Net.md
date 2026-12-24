# Net

TCP/UDP 网络原语（`lib/Net/`，安装库——`use Net\TcpListener;`）。

阻塞式 **IPv4** 传输层，对应 Go `net` 的核心子集；应用层 HTTP 见 [Http](Http.md)
（civetweb 自管连接，两库独立演进）。**C 岛最小**：`net_impl.h` 平台 socket 桥
（winsock / BSD），socket 句柄 `i64` 过桥（规范 18 章：指针不入属性），
TP 侧纯封装。Windows 额外链接 `-lws2_32`，POSIX 零额外依赖。

## 用法

```php
use Net\TcpListener;
use Net\TcpStream;
use function Net\portOf;

// 服务端：port 0 = 系统分配，addr() + portOf() 取回实际端口
$ln = TcpListener::bind("127.0.0.1", 0) or { println(ERR); return; };
$port = portOf($ln->addr() or { "" });

$c = TcpStream::connect("127.0.0.1", $port) or { println(ERR); return; };
$s = $ln->accept() or { println(ERR); return; };

$buf: u8[] = [0, 0, 0, 0];
$n = $s->read($buf) or { println(ERR); return; };   // 0 = 对端关闭（EOF）
$s->write($data) or { println(ERR); return; };      // 写完全部字节

$c->close();
$s->close();
$ln->close();                                       // close 均幂等
```

## API

### class TcpListener

| 方法 | 签名 | 说明 |
| --- | --- | --- |
| `bind` | `static (string $host, int $port, int $backlog = 512): !TcpListener` | 绑定并监听；`$host` 空串 = 通配，`$port` 0 = 系统分配 |
| `accept` | `(): !TcpStream` | 等待并接受连接（阻塞） |
| `addr` | `(): !string` | 本地地址 `"ip:port"` |
| `close` | `(): void` | 关闭监听（幂等） |

### class TcpStream

| 方法 | 签名 | 说明 |
| --- | --- | --- |
| `connect` | `static (string $host, int $port): !TcpStream` | 连接服务端（阻塞）；`$host` 支持点分/主机名 |
| `read` | `(u8[] $buf): !int` | 读至多 `$buf` 容量；返回实际字节数，**0 = EOF** |
| `write` | `(u8[] $data): !int` | 循环写完全部字节；空输入返回 0 |
| `addr` | `(): !string` | 本地地址 `"ip:port"` |
| `peerAddr` | `(): !string` | 对端地址 `"ip:port"` |
| `close` | `(): void` | 关闭连接（幂等） |

### class UdpSocket

| 方法 | 签名 | 说明 |
| --- | --- | --- |
| `bind` | `static (string $host, int $port): !UdpSocket` | 绑定 UDP 端口（`$port` 0 = 系统分配） |
| `sendTo` | `(string $ip, int $port, u8[] $data): !int` | 发一个数据报（原子）；返回字节数 |
| `recvFrom` | `(u8[] $buf): !UdpPacket` | 收一个数据报（阻塞）；见返回值 |
| `addr` | `(): !string` | 本地地址 `"ip:port"` |
| `close` | `(): void` | 关闭套接字（幂等） |

### 自由函数

| 函数 | 签名 | 说明 |
| --- | --- | --- |
| `splitAddr` | `(string): ?Addr` | 拆 `"ip:port"`；非法形态 → null |
| `portOf` | `(string): int` | 取端口；非法 → -1 |

```php
use function Net\splitAddr;
use function Net\portOf;

$a = splitAddr("127.0.0.1:8080") or { return; };   // $a->ip = "127.0.0.1", $a->port = 8080
$p = portOf("127.0.0.1:8080");                     // 8080
```

## 类型说明

- `struct Addr { string $ip; int $port; }` —— `splitAddr` 返回值。
- `struct UdpPacket { int $len; string $ip; int $port; }` —— `recvFrom` 返回值：
  `len` 为实际收到字节数，`ip`/`port` 为发送方地址。

## 限制

- **IPv4 only**（地址形态 `"a.b.c.d:port"`）；IPv6 后置；
- **阻塞无超时**：`accept/read/recvFrom/connect` 无限等（超时后置）；
  读写**无缓冲**（对应 Go 裸 `Conn`——行协议缓冲等上层自理）；
- TCP 单次 `read` 可能少于请求数（无消息边界），定长读取需循环累计；
- `sendTo` 不支持空数据报；目标 IP 每次经解析（数字 IP 最快）；
- 未提供套接字选项调节（`TCP_NODELAY`、超时、组播等）——有需求再议。

## 稳定性

用例：`tests/cases/lib_net.tp`（回环 TCP echo/EOF、UDP 往返、幂等 close、
拒绝连接 error 兜底；`leaks=0`）。
