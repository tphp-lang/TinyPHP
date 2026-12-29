# Net

TCP/UDP 网络原语（`lib/Net/`，安装库——`use Net\TcpListener;`）。

阻塞式 **IPv4** 传输层；应用层 HTTP 见 [Http](Http.md)。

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
| `bind` | `static ($host: string, $port: int, $backlog: int = 512): !TcpListener` | 绑定并监听；`$host` 空串 = 通配，`$port` 0 = 系统分配 |
| `accept` | `(): !TcpStream` | 等待并接受连接（阻塞） |
| `addr` | `(): !string` | 本地地址 `"ip:port"` |
| `close` | `(): void` | 关闭监听（幂等） |

### class TcpStream

| 方法 | 签名 | 说明 |
| --- | --- | --- |
| `connect` | `static ($host: string, $port: int): !TcpStream` | 连接服务端（阻塞）；`$host` 支持点分/主机名 |
| `connectTimeout` | `static ($host: string, $port: int, $timeoutMs: int): !TcpStream` | 带连接超时；`$timeoutMs <= 0` = 无限阻塞 |
| `setReadTimeoutMs` | `($ms: int): !void` | 读超时（SO_RCVTIMEO）；`$ms <= 0` = 清除（无限） |
| `setWriteTimeoutMs` | `($ms: int): !void` | 写超时（SO_SNDTIMEO）；`$ms <= 0` = 清除（无限） |
| `read` | `($buf: u8[]): !int` | 读至多 `$buf` 容量；返回实际字节数，**0 = EOF** |
| `write` | `($data: u8[]): !int` | 循环写完全部字节；空输入返回 0 |
| `addr` | `(): !string` | 本地地址 `"ip:port"` |
| `peerAddr` | `(): !string` | 对端地址 `"ip:port"` |
| `close` | `(): void` | 关闭连接（幂等） |

### class UdpSocket

| 方法 | 签名 | 说明 |
| --- | --- | --- |
| `bind` | `static ($host: string, $port: int): !UdpSocket` | 绑定 UDP 端口（`$port` 0 = 系统分配） |
| `setReadTimeoutMs` | `($ms: int): !void` | 接收超时；`$ms <= 0` = 清除（无限） |
| `sendTo` | `($ip: string, $port: int, $data: u8[]): !int` | 发一个数据报（原子）；返回字节数 |
| `recvFrom` | `($buf: u8[]): !UdpPacket` | 收一个数据报（阻塞）；见返回值 |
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

## 超时

阻塞模型下的可设超时（其余操作仍无限阻塞；`$ms <= 0` 均为清除/无限）：

```php
use Net\TcpStream;

// 连接超时：非阻塞 connect + select 等待 + SO_ERROR 校验（平台差异在 net_impl.h）。
// 真实失败（refused/不可达）照常报平台错误，不伪装成超时。
$c = TcpStream::connectTimeout("10.0.0.5", 8080, 3000) or { error(ERR); };

// 读/写超时：SO_RCVTIMEO / SO_SNDTIMEO，之后 read/write 超时 → error（"read timeout" /
// "write timeout"）。写超时可能已部分写出（TCP 缓冲未知量），连接状态不可靠——
// 建议 close 后重建连接。
$c->setReadTimeoutMs(5000) or { error(ERR); };
$c->setWriteTimeoutMs(5000) or { error(ERR); };

// UDP 接收超时：等不到数据报 → error
$u->setReadTimeoutMs(1000) or { error(ERR); };
```

## 限制

- **IPv4 only**（地址形态 `"a.b.c.d:port"`）；IPv6 后置；
- **阻塞模型**：`connect/读写/recvFrom` 可设超时（见超时节）；`accept` 仍无限等；
  读写**无缓冲**（对应 Go 裸 `Conn`——行协议缓冲等上层自理）；
- TCP 单次 `read` 可能少于请求数（无消息边界），定长读取需循环累计；
- `sendTo` 不支持空数据报；目标 IP 每次经解析（数字 IP 最快）；
- 未提供套接字选项调节（`TCP_NODELAY`、组播等）——有需求再议。

## 稳定性

用例：`tests/cases/lib_net.tp`（回环 TCP echo/EOF、UDP 往返、幂等 close、
拒绝连接 error 兜底；`leaks=0`）与 `tests/cases/lib_net_timeout.tp`
（连接/读/UDP 接收超时、0 = 清除、写超时设置后写路径正常；`leaks=0`）。
