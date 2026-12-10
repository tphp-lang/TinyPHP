# Os

平台信息与文件操作标准库（`lib/Os/`，安装库——`use function Os\userOs;` 等按命名空间激活，
见 `doc/ops/compiler.md` 安装库自动加载）。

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

```php
use function Os\userOs;
use function Os\readFile;
use function Os\isDir;

function main(): void {
    println("target: " + userOs());
    if (userOs() == "windows") {
        println("win path");
    }
    $text = readFile("README.md");
    println(isDir("lib") ? "lib is dir" : "?");
}
```
