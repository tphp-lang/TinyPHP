# Os

平台信息与文件操作标准库（`lib/Os/`，安装库——`use function Os\userOs;` 等按命名空间激活）。

**平台信息编译期确定**：`userOs`/`userArch` 结果反映**编译目标**平台（交叉编译随
`-os` 目标一致，非编译主机），零运行期开销。

**全库不 spawn shell**：`mkdir` / `listDir` / `rmDirAll` 走原生 API，shell 只在
`execute` 便捷层出现——路径任意字节安全。

## userOs

- 函数: `Os\userOs`
- 参数: 无
- 返回: `string` —— `"windows"` / `"linux"` / `"darwin"`
- 说明:
  - 编译期确定、运行期常量；交叉编译时随 `-os` 目标变化
  - 常用于平台差异逻辑分支（路径、API 选择）与诊断输出

## userArch

- 函数: `Os\userArch`
- 参数: 无
- 返回: `string` —— `"x86_64"` / `"i386"` / `"arm64"`
- 说明:
  - 同上；未知目标返回 `"unknown"`

## logOs

- 函数: `Os\logOs($msg: string): void`
- 说明: 以固定前缀 `os.log: ` 打印一行日志

## args

- 函数: `Os\args(): string[]`
- 说明:
  - 进程完整参数表，**含 `argv[0]` 程序名**
  - `freestanding` / `--no-main` 无此通道 → **空数组**

```php
use function Os\args;

$a = args();                 // ["./app", "--port", "8080"]
$port = $a->length() > 2 ? $a[2] : "8080";
```

## getenv

- 函数: `Os\getenv($name: string): ?string`
- 说明: 读环境变量；**未设置 → `null`**（预期内，判空即可）

## exit

- 函数: `Os\exit($code: int): void`
- 说明:
  - 立即结束进程：跑清理链（闭包环境/常量数组/静态属性）后以 `$code` 退出
  - **绕过 `tphp_main` 返回路径**——未回收的局部 RC 不再走作用域释放
    （进程由 OS 收尸，但 `--mem-stats` 会计泄漏）。要干净收尾就正常 `return`，
    `exit()` 留给「立刻停」场景

## readFile

- 函数: `Os\readFile($path: string): !string`
- 参数: `$path` 文件路径
- 返回: `!string` 文件全部内容；失败（不存在/不可读/超限）`error()` 抛出
- 说明:
  - **文本语义**：按 NUL 截断，二进制文件用 `readBytes`
  - 大小上限 ~2GB

## readBytes

- 函数: `Os\readBytes($path: string): !u8[]`
- 参数: `$path` 文件路径
- 返回: `!u8[]` 字节数组（二进制安全）；失败 `error()` 抛出
- 说明:
  - 同 `readFile` 的大小限制

## readLines

- 函数: `Os\readLines($path: string): !string[]`
- 参数: `$path` 文件路径
- 返回: `!string[]` 行数组（**不含换行符**，按 `\n` 分割并剥除行尾 `\r`）；空文件返回空数组；失败 `error()` 抛出
- 说明:
  - 单函数逐行读取，句柄不跨函数（`File` 门面同为无状态）
  - 双平台读同一文件行内容一致（行尾 `\r` 自动剥除）
  - 超过 64KB 缓冲的超长行自动拼接续读；与 `readFile` 一致按文本处理
    （含 NUL 截断）
  - 另提供 `Os\stripEol(string): string`——剥行尾 `\n`/`\r`（LF/CRLF 兼容）

## readAt

- 函数: `Os\readAt($path: string, $offset: int, $len: int): !u8[]`
- 参数: `$path` 文件路径；`$offset` 起始偏移（字节，0 起，负数报错）；`$len` 最多读取字节数（负数报错）
- 返回: `!u8[]` 读到的字节数组——**越尾自动截断**（`offset` 已到尾或 `len=0` 返回空数组）；失败 `error()` 抛出
- 说明:
  - **无状态随机访问**：单函数内打开、定位、读取、关闭
  - 返回长度精确（`min(len, size-offset)`，越尾截断）

## eachLine

- 函数: `Os\eachLine($path: string, $fn: fn(string, int): bool): !void`
- 参数: `$path` 文件路径；`$fn` 回调——`(行内容不含换行符, 行号 0 起)`，**返回 `false` 提前停止**
- 返回: `!void`；失败（不存在/不可读）`error()` 抛出
- 说明:
  - **回调式有界流**：句柄只活在回调期间，从不逃逸
  - 行边界与 `stripEol` 规则同 `readLines`（超长行自动拼接；CRLF 双平台一致），
    区别仅在消费方式：`readLines` 收集成数组，`eachLine` 逐行回调——
    大文件按行处理**零全量驻留**

## eachChunk

- 函数: `Os\eachChunk($path: string, $chunkSize: int, $fn: fn(u8[], int): bool): !void`
- 参数: `$path` 文件路径；`$chunkSize` 每块字节数（必须 > 0）；`$fn` 回调——`(缓冲区, 本块有效字节数)`，**返回 `false` 提前停止**
- 返回: `!void`；失败（不存在/不可读/块大小非法）`error()` 抛出
- 说明:
  - 按固定字节数分块——二进制大文件/定长记录逐块处理，与 `eachLine`
    （按 `\n` 分块的特例）互补
  - `$buf` 长度恒为 `$chunkSize`（一次分配复用），**仅前 `$n` 字节有效**
    （末块 `$n < $chunkSize`）；空文件不触发回调
  - 读错误与 EOF 区分：前者 `error()` 抛出，后者正常结束

## write

- 函数: `Os\write($path: string, $content: string): !void`
- 参数: `$path` 文件路径（父目录须已存在）；`$content` 内容
- 返回: `!void`；失败（不可创建/不可写）`error()` 抛出
- 说明: 不存在则创建，已存在则**截断覆盖**

## append

- 函数: `Os\append($path: string, $content: string): !void`
- 参数: `$path` 文件路径；`$content` 追加内容
- 返回: `!void`；失败 `error()` 抛出
- 说明: 定位到末尾追加，不存在则创建

## writeBytes

- 函数: `Os\writeBytes($path: string, $data: u8[]): !void`
- 参数: `$path` 文件路径；`$data` 字节内容
- 返回: `!void`；失败 `error()` 抛出
- 说明: 同 `write` 的覆盖语义

## writeAt

- 函数: `Os\writeAt($path: string, $offset: int, $data: u8[]): !void`
- 参数: `$path` 文件路径（**须已存在**，`r+b` 打开）；`$offset` 起始偏移（字节，0 起，负数报错）；`$data` 要写入的字节
- 返回: `!void`；失败 `error()` 抛出
- 说明:
  - **部分写入**：不覆盖写到的区域原样保留，`offset+data` 不截断尾部既有内容
  - `offset` 超出现有文件尾时先**补零扩展**（保证两平台结果一致）

## copyFile

- 函数: `Os\copyFile($src: string, $dst: string): !void`
- 参数: `$src` 源路径；`$dst` 目标路径（不存在则创建、已存在则截断覆盖）
- 返回: `!void`；失败（源不可读/目标不可写）`error()` 抛出
- 说明:
  - 内存恒为 64KB——**文件大小无关**
  - **不支持自复制**（源=目标时目标先被截断，属调用方误用）

## fileSize

- 函数: `Os\fileSize($path: string): !i64`
- 返回: `!i64` 文件大小（字节）；失败（不存在/超限）`error()` 抛出
- 说明: 同 `readFile` 的 ~2GB 上限

## isFile

- 函数: `Os\isFile($path: string): bool`
- 返回: `bool` —— 路径是可读文件返回 `true`
- 说明:
  - 按**文件**语义判定（目录返回 `false`）
  - 边缘语义：**无法打开的文件按否处理**（无读权限的文件返回 `false`）

## isDir

- 函数: `Os\isDir($path: string): bool`
- 返回: `bool` —— 路径是目录返回 `true`
- 说明: 按**文件**语义判定（目录返回 `false`），同 `isFile`

## chmod

- 函数: `Os\chmod($path: string, $mode: int): !void`
- 参数: `$path` 路径（须已存在）；`$mode` 权限模式
- 返回: `!void`；失败（不存在/无权限）`error()` 抛出
- 说明:
  - **mode 语义按平台不同**——POSIX 为 unix 权限位（如 `420` 即 `0644`），Windows 只认
    `256`=只读 / `128`=可写；差异由调用方按 `userOs()` 分支选择
  - POSIX 下为**全量设置**——要保留其它位须传完整权限位

## isReadable

- 函数: `Os\isReadable($path: string): bool`
- 返回: `bool` —— 本进程能以读模式打开返回 `true`（不存在返回 `false`）
- 说明: 按**文件**语义判定（目录返回 `false`），与 `isWritable` 语义一致

## isWritable

- 函数: `Os\isWritable($path: string): bool`
- 返回: `bool` —— 本进程能以写模式打开返回 `true`（不存在返回 `false`）
- 说明:
  - 按**文件**语义判定（目录返回 `false`）；只读文件/无写权限文件返回 `false`（双平台一致）

## mkdir

- 函数: `Os\mkdir($path: string): !void`
- 参数: `$path` 目录路径
- 返回: `!void`；失败（父目录不存在/无权限/同名文件已存在）`error()` 抛出
- 说明:
  - **幂等**：已存在视为成功（返回 `void` 不报错）
  - **只建一级**，父目录须已存在（要建整棵树用 `mkdirAll`）——两平台语义一致
  - 全程不经 shell，路径含 `%` 等字符安全

## mkdirAll

- 函数: `Os\mkdirAll($path: string): !void`
- 参数: `$path` 目录路径（父目录可不存在）
- 返回: `!void`；失败（无权限/路径含非法字符/中途某级是文件）抛出异常
- 说明: 幂等同 `mkdir`；沿 `dirname` 逐级向上先建父目录再建本级；路径含 `%`、引号、空格等字符均安全（不经 shell）

## cwd

- 函数: `Os\cwd(): !string`
- 返回: `!string` 当前工作目录绝对路径；失败 `error()` 抛出
- 说明: 缓冲 4096 覆盖常规路径

## chdir

- 函数: `Os\chdir($path: string): !void`
- 参数: `$path` 目标目录（须存在）
- 返回: `!void`；失败 `error()` 抛出
- 说明: **影响整个进程**——调用后所有相对路径基于新目录

## listDir

- 函数: `Os\listDir($path: string): !string[]`
- 参数: `$path` 目录路径
- 返回: `!string[]` 名字数组（不含路径前缀、不含 `.` 与 `..`；空目录返回
  空数组）；失败（不存在/不是目录/无权限）`error()` 抛出
- 说明:
  - **按名字字节序排序**，两平台输出顺序确定一致；**含点开头的隐藏项**
  - 路径含 `%`、引号等字符安全（不经 shell，无需转义）
  - 条目名超过 64KB 缓冲 → `error()`（不静默截断）
  - **已知限制**：非 UTF-8 环境下本地编码的文件名可能失真（Windows 走 ANSI
    接口，名字按系统代码页的字节透传，与库内其它文件接口同一口径）

## rename

- 函数: `Os\rename($src: string, $dst: string): !void`
- 参数: `$src` 原路径；`$dst` 目标路径
- 返回: `!void`；失败 `error()` 抛出
- 说明:
  - **Windows 下目标已存在时失败，POSIX 覆盖**

## rmFile

- 函数: `Os\rmFile($path: string): !void`
- 返回: `!void`；失败（不存在/是目录）`error()` 抛出
- 说明: 删除文件

## rmDir

- 函数: `Os\rmDir($path: string): !void`
- 返回: `!void`；失败（不存在/非空）`error()` 抛出
- 说明: 只删**空目录**，递归删除用 `rmDirAll`

## rmDirAll

- 函数: `Os\rmDirAll($path: string): !void`
- 返回: `!void`；失败（不存在/不是目录/中途某项删不掉）`error()` 抛出
- 说明:
  - `listDir` + 逐项 `rmFile` / `rmDir` 递归——零 shell，路径任意字节安全
    （含 `%` 路径可用）
  - **不跟随符号链接 / 目录联接**：树内或顶层路径是链接时只删链接本身，
    目标目录内容不动（与 `rm -rf` 同语义）
  - 递归深度 = 目录树深度

## 路径处理

分隔符按字节判断：`'/'(47)` 与 `'\'(92)` 都认——路径在双平台上常混用，
纯字符规则与平台无关，无需分支。

### join

- 函数: `Os\join(...$parts: string): string`
- 参数: `...$parts` 路径段（可变参数，编译期展开为数组）
- 返回: `string` —— 段间以 `/` 连接，空段跳过；段自带的首尾分隔符去重
  不叠加（`join("a/", "/b")` → `"a/b"`）；无有效段返回 `""`

### dirname

- 函数: `Os\dirname($path: string): string`
- 返回: `string` —— 最后一个分隔符之前的部分；无分隔符返回 `"."`，
  根返回分隔符本身（`dirname("/x")` → `"/"`）；尾部分隔符先剥除
  （`dirname("a/b/")` → `"a"`）

### basename

- 函数: `Os\basename($path: string): string`
- 返回: `string` —— 最后一段（文件名/目录名）；尾部分隔符先剥除
  （`basename("a/b/")` → `"b"`）

### ext

- 函数: `Os\ext($path: string): string`
- 返回: `string` —— 扩展名**不含**点（`"a.tar.gz"` → `"gz"`）；无扩展
  返回 `""`；前导点不算扩展（`".gitignore"` → `""`），末尾点不算（`"a."` → `""`）

### isAbs

- 函数: `Os\isAbs($path: string): bool`
- 返回: `bool` —— 首字符 `/` 或 `\`（含 UNC `"\\server\share"`），或
  `"X:"` 盘符形式返回 `true`；空路径为 `false`
- 说明: 盘符按 Windows 语义判定（纯字符规则，双平台返回一致）

## File 类（面向对象门面）

- 类: `Os\File`（`use Os\File;` 后 `new File($path)`）
- 形态: **无状态路径对象**——属性只有 `path: string`，方法委托上述自由函数；
  每个方法内部打开/关闭，无跨方法状态（需要常开流对象用 `Io` 库）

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

分工: 自由函数形态更轻（脚本式 `readFile($p)`），`File` 是聚合常用操作的
面向对象门面——两层零逻辑重复。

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

## Process（进程执行，两层结构）

### `execute(cmd): !ProcessResult`——shell 便捷层

`use function Os\execute;` 整串交平台 shell（Windows cmd / POSIX sh，支持
`&&`、管道、引号），捕获 stdout/stderr/退出码。**命令来自可信来源**——不做
注入防护（防注入用 `Process` 实体）；无超时（超时用 `Process` 的
`timeoutMs`）；输出全量载入内存。`ProcessResult{exitCode, out, err}` 两层共用。

### `Process` 类——实体层（无 shell 直执行）

`use Os\Process;` 参数数组逐个直传（不经 shell、PATH 查找——**参数含空格/引号由平台命令行规则处理，这是防注入的正确姿势**）。

```php
$p = new Process("git", ["status", "--short"]);  // 构造仅记配置，无 OS 动作
$r = $p->run() or { error(ERR); };               // start + wait 一步到位

// 分步：start 后可 kill；wait 未 start 时隐式 start（V 同款）
$p2 = new Process("sleep", ["30"], "", 500);     // file, args, workDir, timeoutMs
$p2->start() or { error(ERR); };
$p2->kill();
$r2 = $p2->wait() or { error(ERR); };            // 幂等；kill 后务必 wait 收割
```

| 成员 | 签名 | 语义 |
| --- | --- | --- |
| `__construct` | `($file: string, $args: string[] = [], $workDir: string = "", $timeoutMs: int = 0)` | 仅记配置；`""`=继承 cwd，`0`=不超时 |
| `start()` | `!void` | 启动（非阻塞）；重复启动 / 未收割实例达上限 → error |
| `wait()` | `!ProcessResult` | 等待收割；未 start 隐式 start；**幂等**；超时 → 终止子进程 + error |
| `run()` | `!ProcessResult` | `start` + `wait` 一步到位 |
| `kill()` | `void` | SIGTERM / TerminateProcess；未启动或已收割为 no-op |
| `pid()` | `i64` | 子进程号（未启动 0） |
| `isRunning()` | `bool` | start 后、wait 收割前有效；已收割恒 false |

语义与限制（诚实标注）：

- **退出码**：正常 = 平台退出码；被 kill = `128+signal`（shell 惯例）；
  找不到命令：POSIX 子进程 `127`、Windows 直接 error；
- **输出捕获**：`wait()` 读取后清理——同进程多实例、同目录
  多进程均不碰撞；
- **多实例共存**：未收割的 `Process` 可同时存在（`start` A、`start` B、
  `wait` A、`wait` B——管道并行），Windows 上限 8 个（超出 → `start` 软 raise）；
  `start()` 本身不是线程安全（多线程并发 `start` 需调用方串行化）；POSIX
  `fork` 要求调用方单线程；
- **Windows**：等待期自动排空管道，输出超过管道缓冲（约 64KB）不阻塞；
- `wait()` 隐式 start、`kill()` 后必须 `wait()`（POSIX 防僵尸）。
