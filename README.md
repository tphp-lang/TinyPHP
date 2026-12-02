# TinyPHP

> 强类型 PHP 子集 → 人类可读 C 代码 → 原生可执行文件。
> 语法严格按 [doc/grammar](doc/grammar) 17 章（17 章 = 唯一规范准绳）。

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

要求：PHP >= 8.4（运行编译器）、项目自带 TCC（作为 C 后端）。
编译指令详见 [doc/ops/compiler.md](doc/ops/compiler.md)。

```bash
php main.php run examples/01_hello.tp            # 编译并立即运行
php main.php build examples/04_class.tp          # 只编译（默认命令，可省略）
php main.php build examples/04_class.tp --emit-c # 只生成 C 源码（build/ 目录，可直接阅读）
php tests/run.php                                # 全量测试（95 个用例，断言 leaks=0）
php tests/cross.php                              # 交叉编译测试
php tests/dot.php                                # 目录输入测试（子目录文件收集 / vendor 跳过等）
```

产物位置：可执行文件默认输出到当前目录，C 源码默认输出到当前目录的
`build/`；用 `-o` 显式指定输出路径时，C 源码与产物同目录。

## 语言概览

强类型 PHP 子集，语义按 C 设计（语法细则以 [doc/grammar](doc/grammar) 17 章为准）：

- **类型**（规范 03/05 章）：`bool`、不可变 `string`、`int`（= `i32`）、`float`（= `f32`）、
  `f64` 与定宽整数 `i8`~`i64` / `u8`~`u64`；引用类型：`T[]` 数组、`class`、接口
  （Go itab 风格胖指针）、`fn(T): R` 函数类型；`struct` 为值语义复合类型（规范 17 章）；
  任意类型可空化 `?T`（`?int[]` = 数组本身可空、`(?int)[]` = 元素可空，规范 14 章）
- **变量**（规范 03 章）：后置类型声明 `$x:Type = v`（`var` 前缀等价）；省略类型按首赋值推导；
  数值仅宽化隐转，收窄须 `(T)` 强转
- **常量**（规范 07/12/13 章）：顶层 `const`（类型可省、首字母必须大写）、类/接口/枚举常量
  （实现类/子类可覆盖，类型必须相同；经接口名访问恒为接口值）、数组常量（只读冻结）
- **运算符**（规范 16 章）：算术 `+ - * / %`（`int / int` 整除）、字符串 `+` 拼接、
  逻辑、三元 `a ? b : c`、成员判断 `in` / `!in`（数组按元素、字符串按子串）、
  空安全 `?->`（接收者须为可空对象类型）、整型溢出 panic（`++/--` 与复合赋值）、
  管道 `|>` 左结合链式 + `##` 占位符（规范 16 章：`3 |> power(2, ##)`）
- **控制流**（规范 09 章）：`if / elseif / else`（兼表达式）；`for` 六式——经典三段、
  仅条件 `for (true)`、范围 `for (0..4 as $i)`、数组 `for ($arr as $v)`、
  键值 `for ($arr as $k => $v)`、**for 表达式**（块尾表达式为值）；
  `match` 语句/表达式（模式穷尽、范围模式、对象使用模式）；`goto`（禁跳入更深层块）
- **函数**（规范 04 章）：显式参数/返回类型、默认参数、可变参数 `...`、引用参数 `int &$x`
  （借用语义，禁 `?T`/string）、`!T` panic 标记与 `: !` 简写
- **闭包**（规范 04 章）：`fn (int $v): int => ...` 箭头糖自动按值捕获；
  `function (int $v) use ($a, &$b) { }` 按值/按引用捕获（引用经堆盒子，逃逸安全）；
  管道直传 `4 |> apply(##, $add)`
- **类与接口**（规范 12/13 章）：单继承 + `implements` 多接口（itab 动态分发）、
  `public/private/protected`、静态成员、构造器属性提升、`__construct` / `__destruct`、
  `parent::` / `self::` / `static::`（延迟静态绑定）、`: self` 链式返回、
  接口静态方法与接口 `: self` 延迟绑定（self 指实现类）、接口属性契约与常量覆盖、
  `instanceof`（类/接口/枚举，静态可判定时编译期折叠）+ 流敏感类型收窄
- **枚举**（规范 11 章）：`enum Name: int|string`（backed）或纯枚举、case 单例恒等、
  `->name` / `->value`、`values()` 遍历、枚举方法与枚举常量
- **struct**（规范 17 章）：值语义复合类型、字面量 `Point{x: 1.0, y: 2.0}`、
  裸调用 `Point(...) ≡ new`、可实现接口（赋值时装箱）
- **错误处理**（规范 15 章）：`error("msg")` 在 `!T` 函数内为软 raise（被调用方 `or {}` 捕获）、
  其余上下文为硬 panic；`or {}` 两种形式——`?T` 空值兜底 / `!T` 错误兜底，
  块尾表达式为兜底值；判空收窄（`!= null` 分支收窄、`== null` 守卫子句）
- **字符串/数组方法**（规范 06/08 章）：字符串 25 个（`length/substr/split/trim/...`，
  UTF-8 字符语义）、数组 32 个（`push/pop/map/filter/sortBy/join/...`）；
  `printf`（格式串编译期校验）、`dump(depth)`、`clone`
- **内置函数**：`println` / `print` / `printf`、`strval` / `intval` / `floatval` / `boolval`、
  `sqrt` / `error` / `clone`；`TPHP_VERSION` 常量

**明确不做**（评估结论见 [doc/plan/not-doing.md](doc/plan/not-doing.md)）：动态类型、`eval`、
运行时 include、`object` 类型、匿名类、`while` / `do-while` / `switch` / `foreach`、
`echo` / `var_dump`、`.` 拼接、位运算、`**`、`?:`、`===`、`callable`、`map`、
`abstract` / `final` / `trait`、`throw` / `unset`、PHP 标签（`<?php`）、
phpc C 互操作、包管理。

## 多文件与命名空间

多文件：入口 = 含 `function main` 的文件，其余 `.tp` 直接列在命令行（或传目录，
递归收集，跳过 `vendor/`、`build/`、`.` 开头的隐藏目录），所有文件合并编译为同一程序，
符号免 import：

```console
$ php main.php run main.tp lib/geometry.tp lib/units.tp
```

命名空间（规范 10 章）：每文件最多一个 `namespace` 声明，须为文件第一条声明；
**多文件编译时 namespace 必须与相对公共根目录的路径一致**（`math/geometry.tp` → `namespace math;`）。
入口文件用 `use` 导入（支持 `as` 别名、`function` / `const` 前缀与分组语法），
也可直接写全限定名：

```php
// math/geometry.tp
namespace math;

struct Point
{
    public f64 $x = 0.0;
    public f64 $y = 0.0;
}

function dist(Point $a, Point $b): f64
{
    $dx = $a->x - $b->x;
    $dy = $a->y - $b->y;
    return sqrt($dx * $dx + $dy * $dy);
}
```

```php
// main.tp —— 入口 = 含 function main 的文件
use math\Point;

function main(): void
{
    $a = Point{x: 0.0, y: 0.0};
    $b = Point{x: 3.0, y: 4.0};
    println(math\dist($a, $b)); // 5
}
```

规则要点：

- `.tp` 后缀强制；无 PHP 标签，文件即语句流
- 同命名空间跨文件即同一作用域，重复定义报编译错
- 命名空间内裸名先解析当前命名空间；函数/常量再回退全局（PHP 语义），类不回退
- 生成 C 的符号内联命名空间：`math\Point` → `tphp_class_math_Point`、
  `math\K` → `TPHP_CONST_MATH_K`

更多示例见 `examples/`，语法规范见 [doc/grammar](doc/grammar)，
类型系统详见 [doc/guide/type.md](doc/guide/type.md) 与 [doc/guide/grammar.md](doc/guide/grammar.md)。

## 交叉编译

自带 TCC 是按目标划分的独立二进制，交叉开箱即用（Linux 产物为 musl
静态链接，不依赖目标机 libc，可直接放到目标板运行）：

```bash
php main.php build main.tp -os linux -arch arm64    # → Linux arm64 静态 ELF
php main.php build main.tp -os linux -arch x86_64   # → Linux x86_64 静态 ELF
php main.php build main.tp -os windows -arch i386   # → 32 位 Windows exe
```

库模式（嵌入式固件 / 宿主程序调用）：`--no-main` 不生成 `main()`，只输出 C 源码，
用户函数为非 static 的 C 符号，宿主程序可直接声明并调用；`--cc gcc` / `--cflag`
透传自定义编译参数。

## 打包分发

CI（`.github/workflows/package.yml`）自动打包，产物上传 **Actions Artifacts**：

```
tphp-<os>-<arch>/
  tphp[.exe]     编译器本体（micro.sfx + tphp.phar）
  runtime/       C 运行时头文件
  tcc/           对应平台 TCC 包（含交叉编译器，见 TCC.md）
  README.md / LICENSE
```

**运行期零解压** —— `runtime/`、`tcc/` 以真文件随包分发，编译器按可执行文件
所在目录定位它们（与 CWD 无关）。本地手动打包（一条命令，纯 PHP）：

```bash
php -d phar.readonly=0 build.php --dist build/dist/tphp-win-x86_64 \
  --micro build/micro-win.zip --tcc-zip build/tcc-win.zip
```

详见 [doc/ops/release.md](doc/ops/release.md)。

## 架构

```
src/
  Pref/       CLI 选项（目标平台默认本机探测）
  Errors/     统一诊断收集：file:line:col，多错误累积（用户可见输出全部英文）
  Token/      单一枚举 Kind + 平铺 Token
  Scanner/    字符 → Token
  Ast/        每节点一类一文件（expr/ stmt/ decl/）
  Type/       Type = int 编码 + 内置表（单一事实来源）
  Table/      全局符号表：类型/类/接口/常量/函数/作用域
  Parser/     递归下降：主类 + Expr/Stmt/Decl 三个 trait
  Checker/    两遍式：收集符号 → 标注类型（三个 trait）
  Gen/        分节 C 输出：head/consts/typedefs/globals/protos/helpers/funcs/main
  Builder/    流水线串联 + TCC 调用
runtime/      生成 C 的运行时（纯头文件：String SSO / Array / 对象 / 接口 itab / builtin）
```

流水线（各阶段只消费上一阶段的显式产物）：

```
Pref → Scanner+Parser → Checker(两遍) → Gen → .c → TCC/GCC/Clang → 可执行文件
```

关键设计：

- **Checker 标注、Gen 纯消费**——类型只在 Checker 推断一次，节点回填 `type` 字段，
  代码生成器不做任何类型判断
- **类型单一事实来源**——编译期编码、C 类型名、运行时布局全部由 `Table` 一处持有
- **内置函数走符号表**——词法层只认识语言关键字，绝不认识库函数
- **分节生成 + `#line` 回源**——生成的 C 分节清晰、可读，C 报错能映射回 .tp 源码
- **编译器即库**——Scanner/Parser/Checker/Gen 相互独立，可单独驱动（tests/smoke 类工具）

## 生成的 C 长什么样

```c
#line 4 "examples/01_hello.tp"
    ({ tphp_echo_str(tphp_str_lit("hello world", 11)); putchar('\n'); });
#line 6 "examples/01_hello.tp"
    int32_t n = ((6) * (7));
#line 8 "examples/01_hello.tp"
    ({ tphp_echo_int(n); putchar('\n'); });
```

类单态化为 struct（继承字段平铺、前缀布局），接口值是 `TphpIface{obj, itab}` 胖指针：

```c
struct tphp_class_Dog {
    TPHP_OBJECT_HEAD
    String name;   /* 继承自 Animal */
};
```

用 `php main.php build examples/04_class.tp --emit-c` 自行查看完整产物。

## 内存安全

三层模型（详见 [doc/guide/memory.md](doc/guide/memory.md)）：

- **安全核心**：无手动 free；引用计数自动回收数组/对象/接口（对象析构递归释放堆字段）；
  字符串池 + 值语义；struct 值语义；越界/空指针 → panic；变量零初始化
- **自动回收**：编译器按精确类型插桩引用计数，语句尾释放临时、作用域退出释放堆局部、
  break/continue/return 全覆盖
- **可验证**：`--mem-stats` 退出打印 `mem: arrays A/F objects O/F leaks=N`；
  测试架对所有用例断言 `leaks=0`
- **已知例外**：引用循环不回收（文档化；直接自引用 `$o->f = $o` / `$this->f = $this`
  编译期告警）

## 测试

```bash
php tests/run.php             # 全部用例
php tests/run.php 05_closure  # 按名字过滤
php tests/cross.php           # 交叉编译（多目标 + 无入口）
php tests/dot.php             # 目录输入行为
```

用例在 `tests/cases/`，文件头注释声明预期：
`// expect:` 块为预期输出（逐行比对 + 断言 `leaks=0`）、
`// expect-error: <子串>` 为期望编译失败、`// expect-panic: <子串>` 为期望运行时 panic（退出码 1）；
多文件用例放子目录（入口 `main.tp`，expect 块写在 `main.tp` 头部）。
