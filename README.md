# TinyPHP

> 强类型 → 人类可读 C 代码 → 原生可执行文件。
> 语法严格按 [doc/grammar](doc/grammar) 17 章（唯一规范准绳）。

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
$ php main.php run hello.tp
生成 C 源码: build/hello.c
> tcc -o hello.exe -I runtime build/hello.c
编译完成: hello.exe
hello, world!
n = 3
```

## 快速开始

要求：PHP >= 8.4（运行编译器）、项目自带 TCC（C 后端）。

```bash
php main.php run examples/01_hello.tp            # 编译并立即运行
php main.php build examples/04_class.tp --emit-c # 只生成 C 源码（build/）
php tests/run.php                                # 全量测试（断言 leaks=0）
```

更多指令见 [doc/ops/compiler.md](doc/ops/compiler.md)。

## 语言概览

- **类型**：`bool` / `string` / `int` / `float` / 定宽整数 `i8`~`u64`、`T[]` 数组、
  类与接口（itab 胖指针）、`fn(T): R`、值语义 `struct`、任意 `?T` 可空化（规范 03/05/14/17 章）
- **变量/常量**：`$x:Type = v`（省略按首赋值推导）；顶层 `const`、类/接口/枚举常量（规范 03/07/12 章）
- **控制流**：`if`（兼表达式）、`for` 六式（含范围与 for 表达式）、`match`、`goto`（规范 09 章）
- **函数/闭包**：显式类型、默认与可变参数、引用参数、`!T` 错误标记；`fn` 箭头捕获、
  `use ($a, &$b)` 按值/按引用捕获（规范 04 章）
- **类与接口**：单继承 + 多接口、构造器属性提升、`static::` 延迟绑定、`instanceof` 收窄（规范 12/13 章）
- **枚举/struct**：backed 枚举单例与 `->value`；`Point{x: 1, y: 2}` 字面量（规范 11/17 章）
- **错误处理**：`error()` 软 raise + `or {}` 兜底、`?T` 判空收窄（规范 15 章）
- **标准库**：字符串 25 / 数组 32 个方法、`printf`、`dump`（规范 06/08 章）

## 多文件与命名空间

入口 = 含 `function main` 的文件，其余 `.tp` 列在命令行（或传目录，递归收集、
跳过 `vendor/`），合并编译为同一程序；命名空间须与相对公共根目录的路径一致
（`math/geometry.tp` → `namespace math;`），`use` 导入或写全限定名（规范 10 章）。

```console
$ php main.php run main.tp lib/geometry.tp lib/units.tp
```

## 交叉编译

自带 TCC 按目标独立分发，开箱即用（Linux 产物 musl 静态链接，可直接上板）：

```bash
php main.php build main.tp -os linux -arch arm64   # → Linux arm64 静态 ELF
php main.php build main.tp -os windows -arch i386  # → 32 位 Windows exe
```

`--no-main` 为库模式（只出 C，宿主直接调用）；`--cc` / `--cflag` 透传编译参数。

## 打包分发

CI（`package.yml`）打包 `tphp[.exe]` + `runtime/` + `tcc/`（真文件随包、运行期零解压）
上传 Actions Artifacts；本地一键打包：

```bash
php -d phar.readonly=0 build.php --dist build/dist/tphp-win-x86_64 \
  --micro build/micro-win.zip --tcc-zip build/tcc-win.zip
```

详见 [doc/ops/release.md](doc/ops/release.md)。

## 架构

```
Pref → Scanner+Parser → Checker(两遍) → Gen → .c → TCC/GCC/Clang → 可执行文件
```

```
src/
  Pref/ Scanner/ Token/   CLI 选项、字符→Token
  Ast/ Parser/ Checker/   节点、递归下降、两遍检查（标注类型）
  Type/ Table/            类型编码、全局符号表（单一事实来源）
  Gen/ Builder/           分节 C 输出、流水线串联 + TCC 调用
runtime/                  生成 C 的运行时（纯头文件）
```

Checker 标注类型、Gen 纯消费；分节生成 + `#line` 回源。
类型映射见 [doc/guide/type.md](doc/guide/type.md)、内存模型见 [doc/guide/memory.md](doc/guide/memory.md)。

## 测试

```bash
php tests/run.php    # 全量（108 用例，断言 leaks=0）
php tests/cross.php  # 交叉编译
php tests/dot.php    # 目录输入
```

用例在 `tests/cases/`，文件头 `// expect:` / `// expect-error:` / `// expect-panic:`
声明预期；明确不做清单见 [doc/plan/not-doing.md](doc/plan/not-doing.md)。
