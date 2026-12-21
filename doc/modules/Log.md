# Log

分级日志标准库（`lib/Log/`，安装库——`use function Log\info;`）。

**纯 TP、println 底座、零 C**。对齐 Go `log` / Zig `std.log` 的克制形态：
四级 + 阈值 + 时间戳开关，不带 handler/格式器全家桶。

命名注记：`error` 是内建（软 raise）——级别名用 **`err`**（Zig `std.log.err` 同款），
避免 `use function Log\error` 遮蔽内建。`Log\err` 只打日志，**不**抛错、**不**终止。

## 用法

```php
use function Log\info;
use function Log\err;
use function Log\setLevel;
use const Log\LEVEL_DEBUG;

setLevel(LEVEL_DEBUG);          // 默认 LEVEL_INFO（压掉 debug）
info("started on port " + strval($port));
err("db failed");               // 级别 ERROR，不是 error()
```

输出（stdout）：

```
2026-12-21T15:21:54Z [INFO ] started on port 8080
2026-12-21T15:21:54Z [ERROR] db failed
```

关时间戳后（测试友好）：`[INFO ] started on port 8080`

## 级别与配置

| 常量 | 值 | 标签 |
| --- | --- | --- |
| `LEVEL_DEBUG` | 0 | `DEBUG` |
| `LEVEL_INFO` | 1 | `INFO ` |
| `LEVEL_WARN` | 2 | `WARN ` |
| `LEVEL_ERROR` | 3 | `ERROR` |

| 函数 | 签名 | 说明 |
| --- | --- | --- |
| `debug/info/warn/err(string)` | `void` | 打一行；低于阈值静默跳过 |
| `log(int $level, string $msg)` | `void` | 按值分发到对应级别 |
| `setLevel(int $minLevel)` | `void` | 最低输出级别（含） |
| `setTimestamp(bool $on)` | `void` | 行首 ISO 时间戳（UTC 秒精度）；默认开 |

## 限制

- **stdout only**：`println` 底座；切 stderr 需 C 侧 `FILE*` 桥（P2）；
- **单实例全局配置**：无 logger 对象、无多路 handler（Go `log` 同款）；
- **时间戳秒精度**：跟 `Time\nowMs`（P0 秒分辨率）；
- **无格式器/采样/轮转**：应用层或 P2。

## 稳定性

用例：`tests/cases/lib_log.tp`（阈值过滤、`log()` 分发、时间戳开关不崩）。
测试里 `setTimestamp(false)` 保证 `expect:` 稳定。
