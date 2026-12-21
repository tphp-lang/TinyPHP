# Os

平台信息与文件操作标准库（`lib/Os/`，安装库——`use function Os\userOs;` 等按命名空间激活，
见 `doc/ops/compiler.md` 安装库自动加载）。文件分层：`c.tp` 只放 `#include`/`extern fn`
（仿 Http 库），`os.tp` 放纯 TPHP 函数，`File.tp` 放面向对象门面类。

**平台信息零 C 代码**：`userOs`/`userArch` 来自编译期预定义常量 `TPHP_OS` / `TPHP_ARCH`
（规范 07 章，编译器按 CLI `-os`/`-arch` 注入），结果反映**编译目标**平台（交叉编译随
目标一致，非编译主机），零运行期开销。

**文件操作按规范 18 章 extern 直连系统 libc**（stdio / unistd / direct），库零 C payload、
零内核特判。平台差异的落点：头文件差异走 `#if` 指令分支；函数体只能引用两平台**同名**
的 C 符号；无同名交集的系统调用（目录遍历、单级建目录、链接探测）由单头 `os_impl.h`
在 C 侧收敛成同名 `os_*` 原语（static，与 `Process` 的 `process_impl.h` 同一哲学）。
**全库不 spawn shell**：`mkdir` / `listDir` / `rmDirAll` 走原生 API，shell 只在
`execute` 便捷层出现。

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

## args

- 函数: `Os\args(): string[]`
- 说明:
  - 进程完整参数表，**含 `argv[0]` 程序名**（与 Go `os.Args` 同款）
  - 由生成的 `main(int argc, char **argv)` 开头暂存（`prelude.h` 的 `tphp_set_args`）；
    argv 指针由 CRT 持有、进程期有效，读出时拷成 `string`
  - `freestanding` / `--no-main` 无此通道 → **空数组**

```php
use function Os\args;

$a = args();                 // ["./app", "--port", "8080"]
$port = $a->length() > 2 ? $a[2] : "8080";
```

## getenv

- 函数: `Os\getenv(string $name): ?string`
- 说明: 读环境变量；**未设置 → `null`**（预期内，判空即可）。实现为 libc `getenv`（两平台同名）

## exit

- 函数: `Os\exit(int $code): void`
- 说明:
  - 立即结束进程（C `exit`）：跑 `atexit` 清理链（闭包环境/常量数组/静态属性）后以 `$code` 退出
  - **绕过 `tphp_main` 返回路径**——未回收的局部 RC 不再走作用域释放
    （进程由 OS 收尸，但 `--mem-stats` 会计泄漏）。要干净收尾就正常 `return`，
    `exit()` 留给「立刻停」场景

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

## chmod

- 函数: `Os\chmod(string $path, int $mode): !void`
- 参数: `$path` 路径（须已存在）；`$mode` 权限模式
- 返回: `!void`；失败（不存在/无权限）`error()` 抛出
- 说明:
  - **纯透传**：两平台同名同签名 `chmod` 直连（18 章同名约束），但 **mode
    语义不同**——POSIX 为 unix 权限位（如 `420` 即 `0644`），Windows 只认
    `_S_IREAD(256)`=只读 / `_S_IWRITE(128)`=可写；按目标平台解释，
    差异由调用方按 `TPHP_OS` 分支选择（编译期常量）
  - POSIX 下为**全量设置**（无 stat 读不到旧值）——要保留其它位须传完整权限位

## isReadable

- 函数: `Os\isReadable(string $path): bool`
- 返回: `bool` —— 本进程能以读模式打开返回 `true`（不存在返回 `false`）
- 说明: 实现：存在性 + `fopen("rb")` 探测——按**文件**语义判定（目录返回
  `false`），与 `isWritable` 保持同一双平台语义

## isWritable

- 函数: `Os\isWritable(string $path): bool`
- 返回: `bool` —— 本进程能以写模式打开返回 `true`（不存在返回 `false`）
- 说明:
  - 实现：存在性 + `fopen("ab")` 探测（不写入任何内容）
  - **不用 `access(W_OK)`**：Windows 的 `access` 不检查只读属性（实测
    `chmod` 设只读后 `access(W_OK)` 仍返回可写）；`fopen` 写模式打开
    只读文件/无写权限文件在两平台都会失败，语义一致

## mkdir

- 函数: `Os\mkdir(string $path): !void`
- 参数: `$path` 目录路径
- 返回: `!void`；失败（父目录不存在/无权限/同名文件已存在）`error()` 抛出
- 说明:
  - **幂等**：已存在视为成功（返回 `void` 不报错）
  - **只建一级**，父目录须已存在（要建整棵树用 `mkdirAll`）——两平台语义一致
  - 实现：原生 `_mkdir` / `mkdir(path, 0777)`（`os_impl.h` 的 `os_mkdir_one`：
    `mkdir` 两平台同名但签名不同——POSIX 2 参带 mode / Windows 1 参——函数体
    只能一份且不能进 `#if`，extern 无法直连）
  - 行为变更（此前经 cmd `mkdir`）：Windows 不再隐式递归创建中间目录（旧版
    等效 `mkdirAll`），路径含 `%` 不再被拒绝——全程不经 shell

## mkdirAll

- 函数: `Os\mkdirAll(string $path): !void`
- 参数: `$path` 目录路径（父目录可不存在）
- 返回: `!void`；失败（无权限/路径含非法字符/中途某级是文件）抛出异常
- 说明: 幂等同 `mkdir`；沿 `dirname` 逐级向上先建父目录再建本级，两平台
  同一份实现；路径含 `%`、引号、空格等字符均安全（不经 shell）

## cwd

- 函数: `Os\cwd(): !string`
- 返回: `!string` 当前工作目录绝对路径；失败 `error()` 抛出
- 说明: `getcwd` 直连（两平台同名：Windows 在 `direct.h`，POSIX 在
  `unistd.h`）；缓冲 4096 覆盖常规路径

## chdir

- 函数: `Os\chdir(string $path): !void`
- 参数: `$path` 目标目录（须存在）
- 返回: `!void`；失败 `error()` 抛出
- 说明: `chdir` 直连；**影响整个进程**——调用后所有相对路径基于新目录

## listDir

- 函数: `Os\listDir(string $path): !string[]`
- 参数: `$path` 目录路径
- 返回: `!string[]` 名字数组（不含路径前缀、不含 `.` 与 `..`；空目录返回
  空数组）；失败（不存在/不是目录/无权限）`error()` 抛出
- 说明:
  - 实现：原生目录遍历（`os_impl.h`：Windows `FindFirstFileA` / POSIX
    `opendir` + `readdir`；遍历 API 两平台无同名符号，故经单头收敛）
  - **按名字字节序排序**（`strcmp`），两平台输出顺序确定一致；**含点开头
    的隐藏项**（此前 POSIX 经 `ls -1` 不含隐藏项、Windows 经 `dir /b` 含，
    排序规则也随平台不同）
  - 路径含 `%`、引号等字符安全（不经 shell，无需转义）
  - 条目名超过 64KB 缓冲 → `error()`（不静默截断）
  - **已知限制**：非 UTF-8 环境下本地编码的文件名可能失真（Windows 走 ANSI
    接口，名字按系统代码页的字节透传，与库内其它 `fopen` 路径同一口径）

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
- 返回: `!void`；失败（不存在/不是目录/中途某项删不掉）`error()` 抛出
- 说明:
  - **原生实现**：`listDir` + 逐项 `rmFile` / `rmDir` 递归，不再经 `system()`
    调 `rm -rf` / `rmdir /s /q`——零 shell，路径任意字节安全（Windows 下不再
    拒绝含 `%` 的路径）
  - **不跟随符号链接 / 目录联接**（`os_impl.h` 的 `os_path_is_link`，`lstat` /
    重解析点属性，不跟随）：树内或顶层路径是链接时只删链接本身，目标目录
    内容不动（与 `rm -rf` 同语义）
  - 每次调用不再 spawn shell；递归深度 = 目录树深度

## 路径处理（纯字符串，零系统调用）

分隔符按字节判断：`'/'(47)` 与 `'\'(92)` 都认——路径在双平台上常混用，
纯字符规则与平台无关，无需分支。

### join

- 函数: `Os\join(string ...$parts): string`
- 参数: `...$parts` 路径段（可变参数，编译期展开为数组）
- 返回: `string` —— 段间以 `/` 连接，空段跳过；段自带的首尾分隔符去重
  不叠加（`join("a/", "/b")` → `"a/b"`）；无有效段返回 `""`

### dirname

- 函数: `Os\dirname(string $path): string`
- 返回: `string` —— 最后一个分隔符之前的部分；无分隔符返回 `"."`，
  根返回分隔符本身（`dirname("/x")` → `"/"`）；尾部分隔符先剥除
  （`dirname("a/b/")` → `"a"`）

### basename

- 函数: `Os\basename(string $path): string`
- 返回: `string` —— 最后一段（文件名/目录名）；尾部分隔符先剥除
  （`basename("a/b/")` → `"b"`）

### ext

- 函数: `Os\ext(string $path): string`
- 返回: `string` —— 扩展名**不含**点（`"a.tar.gz"` → `"gz"`）；无扩展
  返回 `""`；前导点不算扩展（`".gitignore"` → `""`），末尾点不算（`"a."` → `""`）

### isAbs

- 函数: `Os\isAbs(string $path): bool`
- 返回: `bool` —— 首字符 `/` 或 `\`（含 UNC `"\\server\share"`），或
  `"X:"` 盘符形式返回 `true`；空路径为 `false`
- 说明: 盘符按 Windows 语义判定（纯字符规则，双平台返回一致）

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

## Process（进程执行，两层结构）

### `execute(cmd): !ProcessResult`——shell 便捷层

`use function Os\execute;` 整串交平台 shell（Windows cmd / POSIX sh，支持
`&&`、管道、引号），捕获 stdout/stderr/退出码。**命令来自可信来源**——不做
注入防护（防注入用 `Process` 实体）；无超时（超时用 `Process` 的
`timeoutMs`）；输出全量载入内存。`ProcessResult{exitCode, out, err}` 两层共用。

### `Process` 类——实体层（无 shell 直执行）

`use Os\Process;` 参数数组逐个直传（`execvp` / `CreateProcess`，PATH 查找、
不经 shell——**参数含空格/引号由平台命令行规则处理，这是防注入的正确姿势**）。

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
| `__construct` | `(string $file, string[] $args = [], string $workDir = "", int $timeoutMs = 0)` | 仅记配置；`""`=继承 cwd，`0`=不超时 |
| `start()` | `!void` | 启动（非阻塞）；重复启动 / 未收割实例达上限 → error |
| `wait()` | `!ProcessResult` | 等待收割；未 start 隐式 start；**幂等**；超时 → 终止子进程 + error |
| `run()` | `!ProcessResult` | `start` + `wait` 一步到位 |
| `kill()` | `void` | SIGTERM / TerminateProcess；未启动或已收割为 no-op |
| `pid()` | `i64` | 子进程号（未启动 0） |
| `isRunning()` | `bool` | start 后、wait 收割前有效；已收割恒 false |

语义与限制（诚实标注）：

- **退出码**：正常 = 平台退出码；被 kill = `128+signal`（shell 惯例）；
  找不到命令：POSIX 子进程 `127`、Windows 直接 error；
- **输出捕获**：与 `execute` 同一临时文件路径（`.osproc-<seq>.out/.err`，
  seq = 进程号 + 进程内计数），`wait()` 读取后清理——同进程多实例、同目录
  多进程均不碰撞；
- **多实例共存**：未收割的 `Process` 可同时存在（`start` A、`start` B、
  `wait` A、`wait` B——管道并行），Windows 上限 8 个（超出 → `start` 软 raise）；
  `start()` 本身不是线程安全（多线程并发 `start` 需调用方串行化）；POSIX
  `fork` 要求调用方单线程；
- **Windows 实测注**：输出走管道捕获（父创建文件句柄供子继承的写入在部分
  安全策略环境下失败——popen 同款机制不受影响）；等待期自动排空管道，
  输出超过管道缓冲（约 64KB）不阻塞；
- `wait()` 隐式 start、`kill()` 后必须 `wait()`（POSIX 防僵尸）。
