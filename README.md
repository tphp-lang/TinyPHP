# TinyPHP

> 类 PHP 语法的强类型语言：编译型、静态强类型、无异常、内存安全——
> 转译为人类可读 C 代码，再编译为原生可执行文件。
> 语法严格按 [doc/grammar](doc/grammar) 18 章（唯一规范准绳）。

```php
interface Greeter
{
    public function greet(): string;
}

class World implements Greeter
{
    public function greet(): string
    {
        return "hello, world!";
    }
}

function main(): void
{
    $g:Greeter = new World();
    println($g->greet());

    $n = parse() or { 3 }; // 出错时取默认值
    println("n = " + strval($n));
}

// !int：成功返回 int，失败 error() 会被调用方的 or{} 捕获
function parse(): !int
{
    error("not ready");
}
```

```console
$ tphp run hello.tp
生成 C 源码: build/hello.c
> tcc -o hello.exe -I runtime build/hello.c
编译完成: hello.exe
hello, world!
n = 3
```

## 快速开始

下载 CI 打包的 `tphp[.exe]` 即用（内嵌 PHP 运行时 + 随包 TCC，运行期零依赖；
获取方式见 [doc/ops/release.md](doc/ops/release.md)）。从源码运行编译器才需要
PHP >= 8.4：

```bash
tphp run examples/01_hello.tp            # 编译并立即运行
tphp build examples/04_class.tp --emit-c # 只生成 C 源码（build/）
tphp pkg init && tphp pkg add ...        # 项目包管理（git 源 / file:// · HTTP(S) registry）
php tests/run.php                        # 全量测试（断言 leaks=0）
php tests/pkg.php                        # 包管理端到端测试
```

更多指令见 [doc/ops/compiler.md](doc/ops/compiler.md)；项目包管理（git 源 + registry 双管道）见
[doc/ops/packages.md](doc/ops/packages.md)。

## 文档导航

| 位置 | 内容 |
| ---- | ---- |
| [doc/grammar/](doc/grammar/) | **语法规范 18 章**（唯一准绳） |
| [doc/guide/grammar.md](doc/guide/grammar.md) | 语法速查（EBNF 概览） |
| [doc/guide/type.md](doc/guide/type.md) | 类型系统与 C 层映射 |
| [doc/guide/closure.md](doc/guide/closure.md) / [function.md](doc/guide/function.md) | 闭包语义 / 内置函数 |
| [doc/guide/memory.md](doc/guide/memory.md) | 内存安全模型 |
| [doc/modules/](doc/modules/) | 标准库与图形/并发库（Os / Http / Json / Db / Ui / Threads / Crypto / Semver / Testing …） |
| [doc/ops/android-target.md](doc/ops/android-target.md) | Android 目标（`-os android` → APK）与真机验收 |
| [doc/ops/compiler.md](doc/ops/compiler.md) / [release.md](doc/ops/release.md) | CLI 指令 / 打包分发 |
| [doc/ops/packages.md](doc/ops/packages.md) | 项目包管理（git 源 + registry，`tphp pkg`） |

## 交叉编译

```bash
tphp build main.tp -os linux -arch arm64   # → Linux arm64 静态 ELF（musl 静态，可直接上板）
tphp build main.tp -os windows -arch i386  # → 32 位 Windows exe
tphp build app.tp -os android -arch arm64  # → 签名 APK（NativeActivity 自绘 UI，需 ANDROID_NDK/SDK；--config android.json 自定义包名/应用名/版本/图标/签名/权限）
```

`--no-main` 库模式（只出 C，宿主直接调用）；`--cc` / `--cflag` 透传编译参数。

## 打包分发

CI 自动打包 `tphp[.exe]` + `runtime/` + `lib/` + `tcc/`（真文件随包、运行期零解压）：
push `main` / PR / `v*` tag / 手动触发上传 Actions Artifacts；GitHub Release 需在 Actions →
`Package` → Run workflow 手动触发（运行 ref 选择对应 `v*` tag），不随 tag push 自动发布。
本地一键打包见 [doc/ops/release.md](doc/ops/release.md)。

## 架构

```
Pref → Scanner+Parser → Checker(两遍) → Gen → .c → TCC/GCC/Clang → 可执行文件
```

Checker 标注类型、Gen 纯消费；类型单一事实来源在 `Table`；分节生成 + `#line` 回源。

## 测试

```bash
php tests/run.php        # 全量（254 用例，断言 leaks=0；单用例超时保护）
php tests/cross.php      # 交叉编译
php tests/dot.php        # 目录输入
php tests/pkg.php        # 包管理端到端
php tests/android.php    # android.json 打包配置校验
php tests/toolchain.php  # 入口识别 / 安装根 / 外部进程执行器边界
php tests/docs.php       # 文档代码块卫生与模块 API 表漂移检查
sh tests/native.sh       # 以上七套一次跑完（CI 原生 tcc 格同款；PHP_BIN 可指定 php）
```

用例在 `tests/cases/`，文件头 `// expect:` / `// expect-error:` / `// expect-panic:` /
`// expect-warning:` 声明预期。编译器自身的静态分析用 PHPStan（`phpstan.neon.dist`，
level 5 全量清零并已接入 CI 的 `phpstan` job）：

```bash
composer install && vendor/bin/phpstan analyse
```

CI 矩阵、canary 与各套件的覆盖范围见 [doc/ops/compiler.md](doc/ops/compiler.md)「测试与静态分析」。
