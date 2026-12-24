# Io

缓冲流式 IO 标准库（`lib/Io/`，安装库——`use Io\Reader;`）。

**常开句柄 + 缓冲**：大文件逐行/逐块消费不整体进内存，缓冲写合并小写入。
与 `Os` 的分工：`Os` = 「开-读-关」单函数全量形态（`readFile`/`readLines`/
`eachChunk`）；本库 = 流式（对齐 Go `bufio` 的使用场景）。

## 用法

```php
use Io\Reader;
use Io\Writer;

// 逐行消费（回调形态，行不含换行符，\r\n 自动去 \r）
$r = Reader::open("big.log") or { error("open"); };
$r->eachLine(fn (string $line): bool => {
    process($line);
    return true;              // false = 提前停止
}) or { error("read"); };
$r->close() or { error("close"); };

// 缓冲写（8 KiB 合并小写入；close 隐含 flush）
$w = Writer::open("out.txt") or { error("open"); };
$w->write("hello\n") or { error("write"); };
$w->close() or { error("close"); };
```

## API

### Reader

| 成员 | 签名 | 说明 |
| --- | --- | --- |
| `open($path)` | `(string): !Reader` | 打开只读流（`"rb"`）；失败 error |
| `eachLine($fn)` | `(fn(string): bool): !void` | 逐行回调；返回 false 提前停（流保持打开，后续 `readInto` 从停点续读） |
| `readInto($out, $max)` | `(u8[], int): !int` | 读至多 `$max` 字节**追加**进 `$out`；返回实际字节数（0 = EOF）；二进制安全 |
| `readChunk($max)` | `(int): !int` | 读至多 `$max` 字节，返回字节数（0 = EOF） |
| `readAll()` | `: !u8[]` | 读余下全部（大文件请用 `eachLine`/`readInto` 控内存） |
| `close()` | `: !void` | 关闭；**幂等**；失败 error |

### Writer

| 成员 | 签名 | 说明 |
| --- | --- | --- |
| `open($path)` | `(string): !Writer` | 打开写流（`"wb"` 覆盖写；追加用 `Os\append`） |
| `write($s)` | `(string): !void` | 写字符串（缓冲） |
| `writeBytes($b)` | `(u8[]): !void` | 写字节（二进制安全） |
| `flush()` | `: !void` | 冲缓冲 + **fflush**（其他打开方立即可读；close 隐含） |
| `close()` | `: !void` | 先冲缓冲再关闭；**幂等** |

## 语义与限制

- **closed 后操作 → error**（`or{}` 捕获或未捕获即 panic）——编程错误显式暴露；
  `close` 本身幂等。
- **fread 短读视同 EOF**：本地文件读取中途失败几乎不存在，不区分 I/O 错误
  与文件结束。
- **`eachLine` 文本行按 NUL 截断**（`strFromC` 语义）——行内容含 NUL 用
  `readInto`/`readChunk`（二进制路径）。
- **`flush` 双层含义**：冲 TP 缓冲到 stdio + `fflush` 到 OS——`flush` 后
  其他进程/另开的句方能立即读到（`close` 前的中间可见性）。
- 缓冲 8 KiB；`write` 累计满 8 KiB 自动冲刷；单次大写入直写直读不二次拷贝。
- 句柄以 i64 整数化过桥（规范 18 章借出规则：指针不可存字段）——`bridge`
  见 `lib/Io/io_impl.h` 单头。

## 稳定性

用例：`tests/cases/lib_io.tp`（逐行/`\r\n`/空行/无尾换行、8 KiB 直写路径、
NUL 二进制保留、flush 中途可见性、close 幂等与 closed 后 error、readInto
限块读），`--mem-stats` 断言 `leaks=0`。

## 已知坑（实现注记）

- **回调结果先赋局部再判断**（对齐 `Os\eachLine` 形态）：`if (!fn(新鲜串))`
  条件内嵌时实参 hoist 临时无语句尾释放点（编译器已知缺口，2026-12-24 实测
  每行泄漏 1 个 heap string）——本库已规避；新代码同形态注意。
- **`!void` 私有助手跨函数 raise**（如 `ensureOpen()` 内 error、调用方未
  `or{}`）会被语句位调用 panic 规则截断——本库已内联 closed 检查（单层
  error 直达 `or{}`）。
