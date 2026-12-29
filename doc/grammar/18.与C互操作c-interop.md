# 与C互操作

TPHP 的编译产物就是 C 源码，与 C 互操作是「打开舱门」，而不是引入一套运行时 FFI：
本章定义的全部能力在编译期落地为普通的 C 声明与 C 调用，运行期零额外开销。

三条硬边界，贯穿本章全部规则：

1. **C 是不可信边界**——跨边界的值必须显式转换（`cStr` / `strFromC`），不做隐式桥接；
2. **互操作不豁免内存安全模型**——指针是借用，不参与引用计数，生命周期受编译器约束（§6）；
3. **`C_` 是保留前缀**——类、接口、枚举、`struct`、函数、类型与命名空间的声明名
   不得以 `C_` 开头，它只属于本章的互操作标识（局部变量与常量不在此限）。

## 1. extern 函数声明与 `C_` 调用

C 函数通过 `extern fn` 声明：**无函数体、必须以 `;` 结束、只能出现在文件顶层**，
名字带 `C_` 前缀（前缀只存在于 TPHP 侧，C 符号为去掉前缀后的名字，
防止与 TPHP 侧同名函数/方法冲突）：

```php
#include <math.h>
#include <stdio.h>

extern fn C_sqrt($x: f64): f64;
extern fn C_puts($s: voidptr): int;

function main(): void
{
    println(C_sqrt(16.0));            // 4.0 —— `C_` 前缀一眼区分 C 调用
    C_puts(cStr("hello, world"));    // C 侧 puts(char*)
}
```

规则：

- **C 符号名 = 声明名（去掉 `C_` 前缀）**：`extern fn C_sqrt` 对应 C 符号 `sqrt`，
  不做任何重命名；
- **`C_` 名字必须先有 extern 声明**：调用未声明的 `C_foo()` 报编译错
  （`C_foo is not declared as extern`）；
- **调用点无其他特殊语法**：参数个数、类型按声明校验，返回值参与普通类型推导；
  TPHP 侧可有自己的 `function sqrt()`，与 `C_sqrt()` 互不相干；
- **签名类型白名单**（C 侧能理解的类型）：

| 类别 | 允许 | 说明 |
| :--- | :--- | :--- |
| 数值 | `int` `i8`~`i64` `u8`~`u64` `float` `f32` `f64` | 按 §5 映射表直传 |
| 布尔 | `bool` | C `bool`（`<stdbool.h>`） |
| 指针 | `voidptr` `&T` `?voidptr` `?&T` | `?` 可空指针 = C 的 NULL |
| 句柄 | `C_` 开头类型名（如 `C_FILE`） `?C_FILE` | C 结构体不透明句柄（§2） |
| 函数指针 | `cfun(...): R` `?cfun(...): R` | 单字 C 回调（§3） |
| 复合 | `struct` | 按值传递，布局须与 C 头一致（§5） |
| 返回 | `void` | 无返回值 |

- **C 可变参数**：参数表**末尾**可写 `...`，对应 C 的 varargs 原型；
  调用点 `...` 之后的额外实参必须是标量（数值 / `bool` / 指针），由 C 编译器
  按原型完成默认实参提升：

```php
#include <stdio.h>

extern fn C_printf($fmt: voidptr, ...): int;
extern fn C_fprintf($f: ?C_FILE, $fmt: voidptr, ...): int;

function main(): void
{
    C_printf(cStr("%s = %d\n"), cStr("n"), 42);   // C 可变参数直通
}
```

- **禁止出现在 extern 签名**（遇到即编译错）：`string`、`T[]`、类、接口、枚举、
  `fn` 类型、`!T`、引用参数（C 接口中本就不允许，见下）、默认参数；
- **原型由 `#include` 的头文件提供**：编译器只生成调用表达式，不为 extern 重复生成
  C 原型，避免与头文件声明冲突。因此**声明 extern 的文件必须含 `#include` 指令**
  （否则编译错）——gcc 14+ 对隐式声明直接报错，tcc 仅警告，编译器统一拦截。

## 2. C 结构体句柄（`C_` 前缀类型名）

C 头文件里的结构体类型在 TPHP 侧用 `C_` + 结构体名引用（如 `C_FILE`）——
它是**不透明句柄**：编译器不解析其布局，只能传递、判空，不能解引用访问字段：

```php
#include <stdio.h>

extern fn C_fopen($path: voidptr, $mode: voidptr): ?C_FILE;
extern fn C_fclose($f: ?C_FILE): int;
extern fn C_fputs($s: voidptr, $f: ?C_FILE): int;

function main(): void
{
    $f = C_fopen(cStr("out.txt"), cStr("w"));
    if ($f != null) {
        C_fputs(cStr("hello\n"), $f);
        C_fclose($f);
    }
}
```

- `C_FILE` 与 `voidptr` **表示相同**（都是指针宽度的不透明值）：
  赋值、传参互相直接兼容，无需转换——`C_` 类型名的价值是让签名可读。
  **指针族（`&T` / `voidptr` / `C_` 句柄，含 `?` 形态）之间互赋一律免转换**
  （C 侧 `void*` 与 `T*` 本就隐式互通）；
- `?C_FILE` 遵循 14 章可空规则：`null` 赋值、判空收窄；
- **需要访问字段时**：用 TPHP `struct` 声明与 C 头**布局一致**的结构
  （字段顺序、类型、对齐一致），按值或 `&struct` 传递（§5）——
  编译器不校验 C 头，布局一致性由用户保证。

## 3. 指针类型

本章引入两种指针类型，除解引用与指针强转（见下）外不允许任何指针操作：

- **`voidptr`** —— 对应 C `void *`。不透明句柄：可赋值、可与 `null` 比较、
  可传给 extern，**不能解引用、不能做算术**。`char *` 等未建模指针一律用它桥接；
- **`&T`** —— 对应 C `T *`，指向类型 `T` 的指针（`T` 为白名单类型）。

**逃逸限制（借用生命周期）**：`voidptr` 与 `&T` 是**借用**——只活在局部变量里，
不得存入对象属性 / struct 字段 / 数组元素、不得作为普通函数返回值、不得被闭包
捕获（逃出作用域即悬垂，违者编译错误）。**`C_` 不透明句柄（如 `C_FILE`）不受
此限**：其内存归 C 侧管理（create/destroy 的生命周期），不随 TP 作用域失效，
允许存储、返回与捕获——需要把 C 句柄挂在对象上时用 `C_` 类型而非 `voidptr`。

**null 语义与类类型完全一致**（05 章）：零值为 `null`（零初始化即安全的 NULL）、
`?T` 可空化与判空收窄按 14 章走，不为指针另设规则。

### 取地址

表达式 `&$var` 取变量地址、`&$arr[i]` 取数组元素地址，得到 `&T`——**这是借用**：

```php
function main(): void
{
    $x = 42;
    $p = &$x;          // $p: &int
    *$p = 100;         // 经指针写入
    println($x);       // 100
}
```

- 只允许对**局部变量**与**数组元素**取地址（对象属性、`struct` 字段、
  全局常量取地址为编译错——生命周期/布局不满足借用前提）；
- 指针**按值传递**，不得再作引用参数——`&$x: &int`（引用参数套指针类型）报编译错
  （引用参数是 04 章的调用期借用，与指针是两个层次）。

**与引用参数（04/16 章）的消歧**——同一 `&` 家族、两个层级，按位置区分：

| 位置 | 形态 | 语义 | 调用点 |
| :--- | :--- | :--- | :--- |
| 参数**声明位** | `function f(&$x: int)` | 引用参数，调用期自动借用，**不能存进变量** | 实参**不写** `&`：`f($a)`（04 章） |
| **表达式起始位** | `$p = &$x` | **取地址**得指针 `&T`，可存局部 | 实参**显式**写：`f(&$x)`（本章） |

### 解引用

一元 `*` 解引用，出现在**表达式起始位**（二元位仍是乘法，按位置消歧）：

```php
function main(): void
{
    $x = 1;
    $p = &$x;
    $v = *$p;          // 读
    *$p = 5;           // 写
    $a = *$p + 1;      // 起始位 * 解引用，其后 + 是加法
    $b = 2 * *$p;      // 二元 * 是乘法，右操作数起始位 * 继续解引用
}
```

struct 指针解引用后按 17 章规则用 `->` 访问字段：

```php
function shift($pt: & Point, $dx: f64): void
{
    (*$pt)->x = (*$pt)->x + $dx;
}

function main(): void
{
    $p = Point{x: 1.0, y: 2.0};
    shift(&$p, 0.5);
    println($p->x);     // 1.5
}
```

- `*$p = v` 直接写入的 `v` 限**非引用类型**（标量 / `string` / 指针）——
  数组、类、`struct` 经指针整体写入的引用计数语义未定义，暂不支持（编译错）；
  struct 字段写走 `(*$pt)->field = ...`（字段级通路，不受此限）。

### 可空指针

`?voidptr` 与 `?&T` 遵循 14 章全部规则（`null` 赋值、判空收窄）；
指针没有成员，解引用前必须先判空或非空收窄：

```php
extern fn C_fopen($path: voidptr, $mode: voidptr): ?voidptr;

function main(): void
{
    $f = C_fopen(cStr("a.txt"), cStr("r"));
    if ($f != null) {
        // 收窄后 $f 为 voidptr，可传给其他 extern
    }
}
```

### C 函数指针 cfun

`cfun(T, U): R` 是**单字 C 函数指针**——与 `fn(T): R`（双字 `Callable{fn, env}`、
带捕获环境）严格区分：C 的回调没有 env 位置。参数与返回限 extern 白名单类型
（C ABI）；`?cfun` 可空判空按 14 章；cfun 值可存局部变量、对象属性与
`struct` 字段（指向代码段、永不悬垂，**不受 §6 借用约束**）。

```php
#include <stdlib.h>

extern fn C_qsort($base: voidptr, $n: int, $sz: int, $cmp: cfun(voidptr, voidptr): int): void;
extern fn C_atexit($handler: cfun(): void): int;
```

**方向 A：把 TPHP 回调交给 C**

实参必须是**无捕获闭包**（回调函数），签名与 cfun 形参逐一同型（参数、返回全等）——
TPHP 侧的函数值就是闭包，裸具名函数不作函数指针用（须用 `fn(...)` 包装）：

```php
#include <stdlib.h>

extern fn C_qsort($base: voidptr, $n: int, $sz: int, $cmp: cfun(voidptr, voidptr): int): void;

function main(): void
{
    $arr = [3, 1, 2];
    // 比较器签名必须与 C 原型一致（voidptr 而非 &i32——C 编译器按 #include 的原型校验）
    C_qsort(&$arr[0], 3, 4, function ($a: voidptr, $b: voidptr): int {
        $x = *(&i32)$a;               // 指针强转后解引用（见下）
        $y = *(&i32)$b;
        return $x - $y;
    });
    printf("%d %d %d\n", $arr[0], $arr[1], $arr[2]);   // 1 2 3
}
```

- **零捕获闭包**生成与 cfun 同 ABI 的零 env 转发 thunk，直接取址（零开销）；
- **带捕获闭包**走 **cfun+ctx 自动配对**（方向 A'，见下）；既无 ctx 通道又带
  捕获（如 `qsort` 形态）编译错——C 单字函数指针没有 env 位置；
- **裸具名函数不能直接作 cfun 实参**（编译错）：用 `fn(...) => name(...)` 包装即可，
  无捕获包装同样零开销；
- 普通函数可以声明 cfun 形参/返回（TPHP 内部传递）。

**方向 A'：cfun+ctx 自动配对（V lang 同款上下文传递）**

当 extern 形参表为 `..., $fn: cfun(...), $ctx: ?voidptr`（ctx 是**最后一个形参**，
即 C API 的 user_data 通道）且**调用点省略 ctx 实参**时，带捕获闭包可直接作
C 回调——编译器自动装箱 `{fn, env}` 填入 ctx 位，回调 thunk 从 ctx 解出环境
转调闭包（webview_bind 形态零样板）：

```php
extern fn C_webview_bind(
    $w: ?C_webview_t,
    $name: voidptr,
    $fn: cfun(voidptr, voidptr, voidptr): void,
    $ctx: ?voidptr
): int;

// ctx 实参省略——捕获的 $cb/$w 经自动装箱随回调过桥：
C_webview_bind($w, cStr("double"), function ($id: voidptr, $req: voidptr) use ($cb, $w): void {
    // ...
});
```

- 闭包参数两种形态：**少末位**（`fn(id, req)`——ctx 由语言接管，推荐）或
  **全参**（`fn(id, req, ctx)`——闭包自收 ctx 位，值为内部装箱指针，一般不用）；
- **ctx 实参不可显式传入**（协议要求省略——装箱由调用点生成）；零捕获闭包
  省略 ctx 时 ctx 位填 NULL；
- 约定 C API 的 user_data 同时是绑定时的末参与回调时的末参（webview 等绝大多
  数如此）；不满足该约定的 C API 用零捕获 + 手动 voidptr 传借用（原路径）；
- 装箱走 `tphp_env_alloc` 进程级登记（与闭包环境同链，atexit 统一回收），
  不计入泄漏门禁，生命周期与程序一致——绑定无须显式释放。

**方向 B：调用 C 返回的回调**

```php
#include <signal.h>

extern fn C_signal($sig: int, $handler: cfun(int): void): ?cfun(int): void;

function main(): void
{
    $old = C_signal(14, function ($sig: int): void {   // 回调同样是闭包
        println("signal " + strval($sig));
    });
    if ($old != null) {
        // $old 判空收窄后可直接调用：$old(14)
    }
}
```

`$f(...)` 对 cfun 值的调用与 fn 类型同形，编译期按 cfun 签名校验实参。

### 指针强转

`(T)$p` 在**数据指针族**（`&T` / `voidptr` / `C_` 句柄）之间显式互转——
对应 C 的 `(int *)p` 习惯用法（qsort 比较器里 `voidptr` 还原为 `&i32` 即靠它）：

```php
#include <stdio.h>

extern fn C_fopen($path: voidptr, $mode: voidptr): ?C_FILE;
extern fn C_fclose($f: ?C_FILE): int;

function main(): void
{
    $v = C_fopen(cStr("a.txt"), cStr("r"));
    if ($v != null) {
        $p = (&C_FILE)$v;      // ?voidptr 判空后 → C_ 句柄
        C_fclose($p);
    }
}
```

- 源为 `?` 形态时**先判空收窄**再强转（强转不消可空）；
- **指针 ↔ 整数转换仍禁止**（`(int)$p` 报错）；`cfun` 不参与指针强转。

### 禁止（编译错）

- **指针算术**：`$p + 1`、`$p - $q`、`$p++` 一律不支持；
- **指针 ↔ 整数转换**：`(int)$p` 不支持；
- **`voidptr` / `C_` 句柄解引用**：不透明，无底类型（先强转为 `&T`）；
- **cfun 实参的裸具名函数 / 带捕获闭包**：见上（只收无捕获闭包；带捕获走 user_data 模式）。

## 4. 预处理指令

`#` 开头的指令只开放 `#include` / `#flag` / `#if` / `#elseif` / `#else` /
`#pkgconfig`（另有 `#[export]` 注解见 §7），其余 `#` 开头仍报
`unknown character '#'`。指令**只能出现在文件顶层**。
指令行**行尾 `;` 可选**（PHP 习惯写法）：解析时剥离，不并入 flag 词。

### #include —— 透传 C 头文件

```php
#include <stdio.h>       // 系统头文件
#include <math.h>
#include "my_header.h"   // 本地头文件（相对生成的 C 源码位置）
```

- **原文透传**进生成 C 源码的头部区域，按声明顺序排列；
- 不解析头文件内容——头文件只服务于 C 编译器与 extern 原型。

### #flag —— 透传 C 编译/链接标志

```php
#flag -lm                          // 无条件生效
#flag -I/opt/local/include         // 头文件搜索路径
#flag -L/usr/local/lib -lmylib     // 库路径与库名（整行为一组透传）
```

- 值按空白拆分为独立参数传给 C 编译器（编译与链接阶段都传）；
- **带引号的词按路径处理**：相对路径以**声明文件所在目录**解析为绝对路径
  （`\` 与 `/` 均可，编译器归一为 `/`）；其中 `.c` 文件不作为编译器选项，
  而是收集为**附加编译源**参与编译链接——库携带 C 实现的统一方式：

```php
#flag "Json\yyjson.c"   // 相对本 .tp 所在目录 → 绝对路径，作为源文件参与编译
#flag "libs/foo.a"      // 引号内的非 .c 路径 → 绝对路径透传
```

- **路径占位符**：flag 词中的 `{TPHP_ROOT}` / `{TPHP_LIB}` / `{TPHP_USE}` / `{TPHP_VENDOR}`
  在编译期替换为对应**绝对路径**（`/` 归一）——安装根动态、静态文本写不了，
  库内跨目录引用头文件优先用它而非 `./` / `../` 相对路径：

| 占位符 | 含义 |
| :--- | :--- |
| `{TPHP_ROOT}` | 安装根（`tphp` 可执行文件所在目录） |
| `{TPHP_LIB}` | 安装库根（`{TPHP_ROOT}/lib`） |
| `{TPHP_USE}` | 入口文件所在目录（07 章同语义） |
| `{TPHP_VENDOR}` | 本文件所属包根（07 章 `TPHP_VENDOR` 同语义；应用/标准库文件 = 应用根） |

```php
#flag -I{TPHP_LIB}/Http/civetweb/include   // → -I<安装根>/lib/Http/civetweb/include
#flag -I{TPHP_VENDOR}/include              // → -I<包根>/include（包内自含头文件）
```

  未知 `{TPHP_*}` 占位符**显式报错**，不静默透传给 C 编译器。
  （预定义常量 `TPHP_ROOT` / `TPHP_LIB` / `TPHP_USE` / `TPHP_VENDOR` 的程序侧语义见 07 章。）

- **平台/编译器限定形式**：首词是目标平台名或 C 编译器名时，仅当匹配才生效
  （平台 = `-os` 参数、编译器 = `--cc` 参数，缺省为本机 + tcc）：

```php
#flag windows -lws2_32   // 仅目标为 windows 时透传
#flag linux -lpthread    // 仅目标为 linux 时透传
#flag clang -lwinpthread // 仅 --cc clang 时透传
```

### #if —— 条件编译块

按**编译期条件**选择性包含预处理指令，支持 `#if` / `#elseif` / `#else`，
条件在编译期求值（平台 = `-os`、架构 = `-arch`、C 编译器 = `--cc`，缺省为本机探测 + tcc）：

```php
#if windows {
    #include <windows.h>
    #flag -lws2_32
} #elseif linux {
    #flag -lpthread
} #else {
    #flag -framework CoreFoundation
}
```

条件语法（全部编译期常量）：

- **平台**：`windows` `linux` `darwin`
- **架构**：`x86_64` `i386` `arm64`
- **C 编译器**：`tcc` `gcc` `clang`（= `--cc` 选定的后端，缺省 `tcc`）
- **布尔组合**：`!` 取反、`&&` 与、`||` 或、括号分组，如
  `#if linux && arm64 { ... }`、`#if !(windows || darwin) { ... }`、
  `#if windows && clang { ... }`

规则：

- **块内允许预处理指令**（`#include` `#flag` `#pkgconfig` `#if`，可嵌套）与
  **`extern fn` 声明**——条件版声明带所属分支条件，假分支**不注册**
  （平台专有 C 符号只在自己平台的分支里声明）；写其它 TPHP 声明或语句报编译错；
- 条件为假的分支**整块跳过**：不透传、不校验其中指令的平台存在性；
- `#elseif` 可多条；`#else` 至多一个且在末尾。

### #pkgconfig —— pkg-config 标志

```php
#pkgconfig libssl            // → pkg-config --cflags --libs libssl
#pkgconfig --static zlib     // 附加参数原样传给 pkg-config
```

- 编译期执行 `pkg-config --cflags --libs <args...>`，输出按空白拆分后
  与 `#flag` 合并参与编译/链接；
- **找不到 `pkg-config` 可执行文件时显式报错**（提示安装或改用 `#flag`/`--cflag`）；
- **不支持反引号执行任意 shell**（`` #flag `...` `` 报编译错）——
  需要动态求值的标志用 `#pkgconfig`，其余用 `#flag` 或 CLI `--cflag`。

## 5. 类型映射与桥接

### 数值与指针映射表

| TPHP 类型 | C 类型 | 说明 |
| :--- | :--- | :--- |
| `bool` | `bool` | `<stdbool.h>` |
| `int` / `i32` | `int32_t` | 同一类型的别名 |
| `i8` `i16` `i64` | `int8_t` `int16_t` `int64_t` | 定宽有符号 |
| `u8` `u16` `u32` `u64` | `uint8_t` `uint16_t` `uint32_t` `uint64_t` | 定宽无符号；C `size_t` 按目标取 `u64`（x86_64/arm64）或 `u32`（i386） |
| `float` / `f32` | `float` | 同一类型的别名 |
| `f64` | `double` | |
| `voidptr` | `void *` | 不透明句柄 |
| `&T` | `T *` | |
| `C_` 开头类型名（如 `C_FILE`） | `struct FILE *`（不透明） | 句柄，与 `voidptr` 表示相同 |
| `cfun(T): R` | `R (*)(T)` | 单字 C 函数指针（§3）；`?cfun` = 可空函数指针 |
| `?voidptr` `?&T` `?C_FILE` | 指针（NULL 判别） | 引用型可空，同 14 章 |
| `struct` | 同名 C `struct` | **按值**传递/返回 |
| `void` | `void` | 返回值 |

> 无 `char` 类型：C 的 `char *` 一律以 `voidptr` 桥接（见下）。

### 字符串桥接

TPHP 字符串是 `String` 结构（SSO），**不能直接传给 C**。两个内置函数：

```php
extern fn C_puts($s: voidptr): int;
extern fn C_getenv($name: voidptr): ?voidptr;

function main(): void
{
    // string → C：借用内部缓冲（借出期 = 该字符串值存活期）
    C_puts(cStr("hello"));

    // C → string：从 C 的 NUL 结尾 char * 拷贝构造，遇到 \0 截断
    $path = strFromC(C_getenv(cStr("PATH")));
    println($path);
}
```

- `cStr(string $s): voidptr` —— **借用**：结果受 §6 借用规则约束
  （只许局部中转，不得存堆/闭包）；
- **实参限字符串字面量或变量**（`$var` / `$arr[i]` / `$obj->prop`）——
  表达式结果（拼接、插值）必须先赋给变量再传入（SSO 内联缓冲不能借
  临时拷贝的地址）；
- **借出的缓冲对 C 侧只读**——字符串不可变、堆缓冲可能被多个副本共享，
  C 侧写入会污染共享副本（字面量在 `.rodata`，写入直接段错误）。
  需要 C 写入的目标用 `&$buf[0]` 借数组（可写），或由 C 分配、`strFromC` 拷回；
- `strFromC(voidptr $p): string` / `strFromC(voidptr $p, int $len): string` ——
  **拷贝**：返回后与 `$p` 的生命周期无关；`$p` 为 `null` 时 panic。给出
  `$len` 时按显式字节数拷贝（二进制安全，保留嵌入 `\0`），省略时按 NUL
  结尾遇到 `\0` 截断。

### 数组桥接

TPHP 数组底层是连续内存块，取**首元素地址**即得到 C 数组指针，长度单独传：

```php
extern fn C_process($arr: & i32, $n: int): void;

function main(): void
{
    $nums = [1, 2, 3, 4, 5];
    C_process(&$nums[0], $nums->length());   // C 侧按 int32_t* + 长度处理
}
```

- `&$arr[i]` 对空数组取首地址触发越界 panic（05 章下标规则）；
- 元素类型 `T` 即 C 侧元素类型（按上表映射）。

### C 侧内存分配（cAlloc/cFree）

C 的 `malloc`/`free` 在 TPHP 侧收敛为两个内置函数——**分配进 `--mem-stats`
泄漏统计**：忘了归还的程序在测试基线（`php tests/run.php` 断言 leaks=0）直接失败，
内存安全从「自觉」变成「门禁」：

```php
function main(): void
{
    $p = cAlloc(64);        // 64 字节，零初始化
    $v = (&i64)$p;          // 指针强转后逐元素读写（§3）
    *$v = 42;
    cFree($p);              // 归还
}
```

- `cAlloc(int $bytes): voidptr` —— `bytes > 0` 否则 panic；**零初始化**（calloc）；
- `cFree(voidptr $p): void` —— `null` 归还为 no-op（C `free(NULL)` 惯例）；
  **非 cAlloc 产物或双重 free → 运行时 panic**（头部魔数拦截，不做静默 UB）；
- **泄漏检测**：`--mem-stats` 报告新增 `c <alloc>/<free>` 组，未配对 `cFree`
  计入 `leaks`；
- 返回值是 `voidptr`，**§6 借用规则照常适用**（局部中转，不得存属性/数组/闭包）；
- 多字节视角：强转 `&T` 逐元素访问，或经 `extern`（如 `<string.h>` 的 `memcpy`）
  批量搬运。

### struct 按值传递

`struct` 是值语义纯字段结构（17 章），按值传给 C 时**逐字节拷贝**：

```php
#include <math.h>

struct V2
{
    public $x: f64;
    public $y: f64;
}

extern fn C_v2len($v: V2): f64;    // C: double v2len(struct V2 v);

function main(): void
{
    $v = V2{x: 3.0, y: 4.0};
    println(C_v2len($v));          // 5.0 —— 按值拷贝给 C
}
```

> **布局兼容性由用户保证**：C 头中的结构体字段顺序、类型、对齐必须与
> TPHP `struct` 声明一致，否则是未定义行为——编译器不校验 C 头。
> C 头结构体不透明时改用 `C_` 前缀句柄（如 `C_FILE`，§2）。

## 6. 内存安全规则

指针与句柄不参与引用计数，因此对 `&T` / `voidptr` / `C_` 句柄
（含 `cStr` 结果）施加**借用生命周期约束**——违反即编译错。
全部规则都在合法的声明/函数结构上演示（TPHP 顶层只允许声明，无游离代码）：

```php
// ✗ 编译错：借出的指针存入对象属性
class Conn
{
    public $handle: ?voidptr = null;

    function open(): void
    {
        $this->handle = C_fopen(cStr("a"), cStr("r"));   // 悬垂风险
    }
}

// ✗ 编译错：借出的指针存入数组
function bad_push(): void
{
    $bufs = [];
    $bufs->push(cStr("tmp"));        // 字符串值可能先于数组元素消亡
}

// ✗ 编译错：指针被闭包捕获
function bad_capture(): void
{
    $x = 1;
    $p = &$x;
    $fn = fn (): int => *$p;         // 闭包逃逸后 $x 已离开作用域
}

// ✗ 编译错：借用作为返回值离开作用域
function bad_return(): &int
{
    $x = 1;
    return &$x;                      // $x 离开作用域即悬垂
}

// ✓ 正确：局部中转、立即使用 / 以参数传递
function main(): void
{
    C_puts(cStr("hello"));      // 内联借用
    $x = 42;
    show(&$x);                   // 调用期借用
}

function show($p: & int): void
{
    println(*$p);
}
```

规则要点：

- **只允许局部变量中转**：不得存入对象属性、`struct` 字段、数组元素、
  全局常量，不得被闭包捕获（按值或按引用都禁止），不得作为普通函数返回值；
- **借出有效期 = 被借对象存活期**：`cStr($s)` 在 `$s` 不再可达后失效，
  `&$x` 在 `$x` 离开作用域后失效；
- **C 侧内存不归引用计数管**：`malloc`/`free` 成对由调用方负责，
  TPHP 不会替你释放（`strFromC` 拷贝出的 string 则正常走 TPHP 内存模型）；
- C 拿不到 TPHP 对象指针（extern 签名禁 class/接口/数组/字符串），
  因此不存在「C 长期持有 TPHP 堆对象」的方向——这是签名白名单的副作用红利。

## 7. 库模式：TPHP 导出给 C（`-shared`）

「C 调 TPHP」的正确姿势是把 TPHP 代码编译成**无依赖动态库**导出：
运行时（纯头文件实现）全部编译进产物，宿主只需链接该库 + libc，
无需安装 TPHP 运行时。

**`#[export("符号名")]` 注解**标注要导出的顶层函数（参数为 C 符号名，
可省，缺省 = TPHP 函数名）：

```php
#[export("tphp_demo")]
function add($a: int, $b: int): int
{
    return $a + $b;
}

#[export]                    // 符号名 = 函数名 "now_ms"
function now_ms(): i64
{
    return 1234567890;
}
```

**构建动态库**（`-shared`，产物后缀按平台）：

```bash
tphp build lib.tp -shared -o libdemo.so     # linux
tphp build lib.tp -shared -o libdemo.dll    # windows
tphp build lib.tp -shared -o libdemo.dylib  # macOS
```

**宿主 C 程序直接调用**：

```c
#include <stdio.h>
#include <stdint.h>

extern int32_t tphp_demo(int32_t a, int32_t b);   /* 原型按导出签名手写 */

int main(void)
{
    printf("%d\n", tphp_demo(2, 3));   /* 5 */
    return 0;
}
```

```bash
cc host.c -L. -ldemo -Wl,-rpath,.      # 链接导出的动态库
```

规则：

- `#[export]` 只能标注**顶层普通函数**（不得标注 `extern`、方法、闭包）；
- 导出签名受与 §1 相同的**类型白名单约束**（`string`/数组/类不可导出，
  字节数据经 `voidptr` 边界传递）；
- `#[export]` 隐含库模式：**不要求 `function main` 入口**；
- `-shared` 与 `--no-main` 的分工：
  - `-shared` —— 产出**动态库**（`.so` / `.dll` / `.dylib`），供宿主链接；
  - `--no-main` —— **只出 C 源码**、不调用 C 编译器（嵌入既有构建系统 /
    静态链接进宿主）；二者都不要求入口；
- 库内 TPHP 侧仍可正常调用 C（`extern` + `#include` + `#flag` 全部可用）。

## 8. 明确不支持（编译错或能力范围外）

| 能力 | 说明 |
| :--- | :--- |
| C 头文件解析 | 签名必须手写 `extern fn C_...`；tphp 侧类型由编译器校验，C 侧由 C 编译器负责 |
| 指针算术 / 指针整数互转 | 破坏内存安全模型，永不考虑 |
| 带捕获闭包作 C 回调 | C 单字函数指针无 env 位置，编译错；user_data 模式（`cfun` + `voidptr $ctx`）与「全局当前闭包槽」单线程特化另行评估（无捕获闭包已支持，零 env 转发 thunk 直接取址） |
| `cfun` ↔ 数据指针强转 | 函数指针与对象指针是两个世界（C 也需显式 cast 且易错），后续按需评估 |
| 反引号执行任意 shell | 用 `#pkgconfig` / `#flag` / CLI `--cflag` |
| C `union` / 位域 / 头文件枚举 | 未建模；需要时在 C 侧封装为标量接口 |
| C 侧操作 TPHP 对象 | extern 签名与导出签名均禁 class/接口/数组/字符串 |
