# Os

平台信息与文件操作标准库（`lib/Os/`，安装库——`use function Os\userOs;` 等按命名空间激活，
见 `doc/ops/compiler.md` 安装库自动加载）。文件分层：`c.tp` 只放 `#include`/`extern fn`
（仿 Http 库），`os.tp` 放纯 TPHP 函数，`File.tp` 放面向对象门面类。

**平台信息零 C 代码**：`userOs`/`userArch` 来自编译期预定义常量 `TPHP_OS` / `TPHP_ARCH`
（规范 07 章，编译器按 CLI `-os`/`-arch` 注入），结果反映**编译目标**平台（交叉编译随
目标一致，非编译主机），零运行期开销。

**文件操作按规范 18 章 extern 直连系统 libc**（stdio / unistd / direct），库零 C payload、
零内核特判。平台差异的落点：头文件差异走 `#if` 指令分支；函数体只能引用两平台**同名**
的 C 符号；`rmDirAll` 的命令差异走运行时 `TPHP_OS` 字符串分支。

## userOs

- 函数: `Os\userOs`
- 参数: 无
- 返回: `string` —— `"windows"` / `"linux"` / `"darwin"`（规范 18 章 §4 平台名）
- 说明:
  - 编译期确定、运行期常量；交叉编译时随 `-os` 目标变化
  - 常用于平台差异逻辑分支（路径、API 选择）与诊断输出

## userArch

- 函数: `Os\userArch`
- 参数: 无
- 返回: `string` —— `"x86_64"` / `"i386"` / `"arm64"`（规范 18 章 §4 架构名）
- 说明:
  - 同上；未知目标返回 `"unknown"`

## logOs

- 函数: `Os\logOs(string $msg): void`
- 说明: 以固定前缀 `os.log: ` 打印一行日志

## readFile

- 函数: `Os\readFile(string $path): !string`
- 参数: `$path` 文件路径
- 返回: `!string` 文件全部内容；失败（不存在/不可读/超限）`error()` 抛出
- 说明:
  - **文本语义**：按 NUL 截断（`strFromC` 拷贝），二进制文件用 `readBytes`
  - 大小上限 ~2GB（i32 边界；`fseek`/`ftell` 的 C `long` 语义在 Windows 亦为 32 位）
  - 实现 `fopen` + `fseek(END)` + `ftell` + `fread`，失败路径先 `fclose` 再 `error`

## readBytes

- 函数: `Os\readBytes(string $path): !u8[]`
- 参数: `$path` 文件路径
- 返回: `!u8[]` 字节数组（二进制安全）；失败 `error()` 抛出
- 说明:
  - 同 `readFile` 的大小限制
  - 实现：预构造定长数组后 `fread` 直读数据区（规范 18 章 §5 数组桥接
    `&$arr[0]` 即元素连续区）

## readLines

- 函数: `Os\readLines(string $path): !string[]`
- 参数: `$path` 文件路径
- 返回: `!string[]` 行数组（**不含换行符**，按 `\n` 分割并剥除行尾 `\r`）；空文件返回空数组；失败 `error()` 抛出
- 说明:
  - **单函数局部句柄的逐行读取**——句柄不跨函数：规范 18 章 §6 借出指针
    不得存对象属性/作返回值，故有状态流对象不可表达（`File` 门面同理无状态）
  - `"r"` 文本模式：Windows 的 CRLF→LF 由 libc 完成；POSIX 上的 CRLF 由
    `stripEol` 剥 `\r` 兜底 → 双平台读同一文件行内容一致
  - 超过 64KB 缓冲的超长行自动拼接续读；与 `readFile` 一致按文本处理
    （含 NUL 截断）
  - 另提供 `Os\stripEol(string): string`——剥行尾 `\n`/`\r`（LF/CRLF 兼容）

## readAt

- 函数: `Os\readAt(string $path, int $offset, int $len): !u8[]`
- 参数: `$path` 文件路径；`$offset` 起始偏移（字节，0 起，负数报错）；`$len` 最多读取字节数（负数报错）
- 返回: `!u8[]` 读到的字节数组——**越尾自动截断**（`offset` 已到尾或 `len=0` 返回空数组）；失败 `error()` 抛出
- 说明:
  - **无状态随机访问**：`fopen` → 定位 → `fread` → `fclose` 单函数局部句柄
  - 先 `ftell` 量尺寸算出实际可读字节数（`min(len, size-offset)`），返回长度精确

## eachLine

- 函数: `Os\eachLine(string $path, fn(string, int): bool $fn): !void`
- 参数: `$path` 文件路径；`$fn` 回调——`(行内容不含换行符, 行号 0 起)`，**返回 `false` 提前停止**
- 返回: `!void`；失败（不存在/不可读）`error()` 抛出
- 说明:
  - **回调式有界流**：句柄只活在包装函数栈上——`fopen` 于 `eachLine` 局部，
    读出一行交给回调，返回前必 `fclose`，句柄从不逃逸（规范 18 章 §6 借出指针
    不得存属性/作返回值，故有状态流对象不可表达）
  - 行边界与 `stripEol` 规则同 `readLines`（超长行自动拼接；CRLF 双平台一致），
    区别仅在消费方式：`readLines` 收集成数组，`eachLine` 逐行回调——
    大文件按行处理**零全量驻留**

## eachChunk

- 函数: `Os\eachChunk(string $path, int $chunkSize, fn(u8[], int): bool $fn): !void`
- 参数: `$path` 文件路径；`$chunkSize` 每块字节数（必须 > 0）；`$fn` 回调——`(缓冲区, 本块有效字节数)`，**返回 `false` 提前停止**
- 返回: `!void`；失败（不存在/不可读/块大小非法）`error()` 抛出
- 说明:
  - 按固定字节数分块——二进制大文件/定长记录逐块处理，与 `eachLine`
    （按 `\n` 分块的特例）互补
  - `$buf` 长度恒为 `$chunkSize`（一次分配复用），**仅前 `$n` 字节有效**
    （末块 `$n < $chunkSize`）；空文件不触发回调
  - 读错误（`ferror`）与 EOF 区分：前者 `error()` 抛出，后者正常结束

## write

- 函数: `Os\write(string $path, string $content): !void`
- 参数: `$path` 文件路径（父目录须已存在）；`$content` 内容
- 返回: `!void`；失败（不可创建/不可写）`error()` 抛出
- 说明: C `fopen("wb")` 语义——不存在则创建，已存在则**截断覆盖**

## append

- 函数: `Os\append(string $path, string $content): !void`
- 参数: `$path` 文件路径；`$content` 追加内容
- 返回: `!void`；失败 `error()` 抛出
- 说明: C `fopen("ab")` 语义——定位到末尾追加，不存在则创建

## writeBytes

- 函数: `Os\writeBytes(string $path, u8[] $data): !void`
- 参数: `$path` 文件路径；`$data` 字节内容
- 返回: `!void`；失败 `error()` 抛出
- 说明: 同 `write` 的覆盖语义；实现 `fwrite` 直读数组数据区（18 章 §5 数组桥接）

## writeAt

- 函数: `Os\writeAt(string $path, int $offset, u8[] $data): !void`
- 参数: `$path` 文件路径（**须已存在**，`r+b` 打开）；`$offset` 起始偏移（字节，0 起，负数报错）；`$data` 要写入的字节
- 返回: `!void`；失败 `error()` 抛出
- 说明:
  - **部分写入**：不覆盖写到的区域原样保留，`offset+data` 不截断尾部既有内容
  - `offset` 超出现有文件尾时先**补零扩展**（二进制模式越界写为实现定义，
    主动补齐保证两平台结果一致）

## copyFile

- 函数: `Os\copyFile(string $src, string $dst): !void`
- 参数: `$src` 源路径；`$dst` 目标路径（不存在则创建、已存在则截断覆盖）
- 返回: `!void`；失败（源不可读/目标不可写）`error()` 抛出
- 说明:
  - 单缓冲循环 `fread→fwrite`，内存恒为 64KB——**文件大小无关**
  - **不支持自复制**（源=目标时 `fopen(dst,"wb")` 已截断源，属调用方误用）

## fileSize

- 函数: `Os\fileSize(string $path): !i64`
- 返回: `!i64` 文件大小（字节）；失败（不存在/超限）`error()` 抛出
- 说明: 同 `readFile` 的 ~2GB 上限

## isFile

- 函数: `Os\isFile(string $path): bool`
- 返回: `bool` —— 路径是可读文件返回 `true`
- 说明:
  - **探测实现**：`fopen` + `fread` 1 字节 + `ferror`——POSIX 目录可 `fopen`
    但 `fread` 报 `EISDIR`，Windows 目录 `fopen` 直接失败，两平台一份函数体
    即可区分（不用 `stat`：struct 布局随平台/libc 变化，struct 声明无法进 `#if`；
    不用 `opendir`：Windows tcc 的 msvcrt 无该符号）
  - 边缘语义：**无法打开的文件按否处理**（无读权限的文件返回 `false`）

## isDir

- 函数: `Os\isDir(string $path): bool`
- 返回: `bool` —— 路径是目录返回 `true`
- 说明: 实现 `access(F_OK)` 存在性 + `fopen`/`fread` 探测，同上

## rename

- 函数: `Os\rename(string $src, string $dst): !void`
- 参数: `$src` 原路径；`$dst` 目标路径
- 返回: `!void`；失败 `error()` 抛出
- 说明:
  - C `rename()` 语义：**Windows 下目标已存在时失败，POSIX 覆盖**

## rmFile

- 函数: `Os\rmFile(string $path): !void`
- 返回: `!void`；失败（不存在/是目录）`error()` 抛出
- 说明: C `remove()` 语义

## rmDir

- 函数: `Os\rmDir(string $path): !void`
- 返回: `!void`；失败（不存在/非空）`error()` 抛出
- 说明: C `rmdir()` 语义——只删**空目录**，递归删除用 `rmDirAll`

## rmDirAll

- 函数: `Os\rmDirAll(string $path): !void`
- 返回: `!void`；失败（不存在/不是目录/命令失败）`error()` 抛出
- 说明:
  - **实现经 `system()` 调系统命令**：POSIX `rm -rf -- '<path>'`（单引号包裹
    + `'\''` 转义，路径任意字节安全）、Windows `rmdir /s /q "<path>"`
    （正斜杠归一为反斜杠）
  - 为什么不用目录遍历 API：规范 18 章要求函数体只能引用两平台同名符号，
    而 `opendir`（POSIX）/`_findfirst`（Windows）无同名交集，且函数体不能进 `#if`
  - **Windows 下拒绝含 `%` 的路径**（cmd 环境变量展开风险）
  - 每次调用 spawn 一个 shell（~几 ms），非热路径

## File 类（面向对象门面）

- 类: `Os\File`（`use Os\File;` 后 `new File($path)`）
- 形态: **无状态路径对象**——属性只有 `path: string`，方法委托上述自由函数
- 为什么不开句柄对象: 规范 18 章 §6 禁止 C 借出指针（`fopen` 的 `FILE*`）存
  对象属性（借用违规编译报错；Http 库连接指针不入属性同理）。因此 `File`
  每个方法内部局部打开/关闭，无跨方法状态

| 方法 | 委托 | 返回 |
| --- | --- | --- |
| `read()` | `readFile` | `!string` |
| `readBytes()` | `readBytes` | `!u8[]` |
| `readLines()` | `readLines` | `!string[]` |
| `readAt(int, int)` | `readAt` | `!u8[]` |
| `eachLine(fn)` | `eachLine` | `!void` |
| `eachChunk(int, fn)` | `eachChunk` | `!void` |
| `write(string)` | `write` | `!void` |
| `append(string)` | `append` | `!void` |
| `writeBytes(u8[])` | `writeBytes` | `!void` |
| `writeAt(int, u8[])` | `writeAt` | `!void` |
| `copyTo(string)` | `copyFile` | `!void` |
| `exists()` | `isFile \|\| isDir` | `bool` |
| `isFile()` | `isFile` | `bool` |
| `isDir()` | `isDir` | `bool` |
| `size()` | `fileSize` | `!i64` |
| `remove()` | `rmFile` | `!void` |
| `renameTo(string)` | `rename` | `!void` |

分工: 自由函数是底层原语（脚本式 `readFile($p)` 更轻），`File` 是聚合常用
操作的面向对象门面——两层零逻辑重复（门面纯委托）。

```php
use function Os\userOs;
use function Os\readFile;
use function Os\isDir;
use Os\File;

function main(): void {
    println("target: " + userOs());
    $text = readFile("README.md");
    println(isDir("lib") ? "lib is dir" : "?");

    $f = new File("config.json");
    $f->write("{\"k\":1}");
    println($f->read());
    $f->remove();
}
```
