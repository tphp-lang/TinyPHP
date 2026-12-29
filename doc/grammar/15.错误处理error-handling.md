# 错误处理(error handling)

TPHP 把「可能失败」编码进类型系统，用两种返回类型标记失败方式，再用 `or` 块在调用点显式处理。没有异常，没有隐式传播。

## 两种失败标记

| 返回类型 | 含义 | 失败时的表现 | 不处理会怎样 |
| :--- | :--- | :--- | :--- |
| `?T` | 「有」或「没有」 | 返回 `null` | 编译器禁止直接使用，必须判空 |
| `!T` | 「成功」或「崩溃」 | **panic，程序终止** | 程序在该语句处终止，堆栈指向出错点 |

```php
function findUser($id: int): ?User {
    // 找不到时返回 null —— 属于正常业务状态
}

function connectDb($dsn: string): !Db {
    // 连接失败时 panic —— 属于无法继续的环境错误
}
```

### `?T` 与 `!T` 怎么选

判断标准是**失败是否属于预期内的正常情况**：

| 情形 | 用哪个 | 理由 |
| :--- | :--- | :--- |
| 按名字查用户，查不到 | `?T` | 查不到是常态，业务要处理 |
| 解析用户输入的 JSON，格式非法 | `?T` | 输入非法是常态 |
| 打开配置文件失败 | `!T` | 程序无法运行，必须终止 |
| 数据库连接失败 | `!T` | 同上 |
| 数组下标越界 | panic（无需 `!T` 标记） | 编程错误，见下 |

> `!T` 只是**声明**「这个函数可能 panic」，它不强制调用方处理——不写 `or` 时 panic 就直接终止程序。这是有意设计的：**只有需要兜底时才写 `or`**，不需要时保持调用点干净。

## `or` 块语法

```php
表达式 or { ... }
```

`or` 左侧是一个**可能失败**的表达式，右侧是兜底块。左侧成功时取左侧的值，右侧块**整块不求值**；左侧失败时执行右侧块，用块的结果继续。

### 块的内容

块内可以是**任意语句序列**，不限于单个表达式：

```php
$user = findUser(1) or {
    println("用户不存在，使用默认用户");
    $fallback = makeGuestUser();
    $fallback               // 最后一条表达式作为兜底值
};
```

**取值规则：块内最后一个表达式就是兜底值。** 前面的语句用于副作用（打日志、初始化等）。

### 形式一：可空值兜底

```php
$user = findUser(1) or { 默认用户 };
println($user->name);        // $user 已收窄，安全访问
```

`?T` 配合 `or { v }` 后，结果类型收窄为 `T`，后续无需判空。

兜底值可以是变量、常量、字面量或任意表达式，**类型必须是左侧成功时的类型 `T`**：

```php
$a = 11;
const DEFAULT_ID = 0;

demo() or { $a };              // 变量
demo() or { DEFAULT_ID };      // 常量
demo() or { 11 + 1 };          // 表达式
demo() or { -1 };              // 字面量

// 多语句：最后一条表达式作为兜底值
demo() or {
    println("回退到默认值");
    $a
};
```

### 形式二：panic 兜底

```php
$db = connectDb($dsn) or { error("数据库连接失败") };
```

`!T` 配合 `or` 块，有两种写法：

| 写法 | 含义 |
| :--- | :--- |
| `or { v }` | 失败时用值 `v` 继续执行，`v` 可以是任意变量、常量或表达式 |
| `or { error("msg") }` | 失败时改为 panic 并输出自定义信息 |
| `or { stmt; ...; v }` | 失败时先执行若干语句，最后一条表达式作为兜底值 |

失败时块内可以读取常量 **`ERR`**（`string`）——左侧本次失败的错误消息：

```php
$data = fetch() or { println(ERR); "默认值" };   // ERR = fetch() 的 error 消息
```

`ERR` **仅在形式二（`!T` 失败兜底）块内**提供；形式一（`?T` 空值兜底）的左侧不是错误（只是 null），块内没有 `ERR`。

### 形式三：`or` 之后不能再接 `->`

`or { }` **不是**「放行」标记，它表示「失败时用兜底值继续」。因此 `or` 块之后**不允许**再接 `->`、`::` 等成员访问：

```php
$name = findUser(1) or { 默认用户 }->name;    // Error: or 块之后不能再接 ->
```

原因是兜底块的结果可能是任意类型的值，编译器无法在 `or` 之后继续推断成员的类型；强行接 `->` 会让「兜底」变成「穿透」，语义混乱。

需要沿可空链继续访问时，使用**可选链** `?->`。若左侧是 `!T`，直接用普通 `->` 即可——失败时程序已经终止，能走到下一行说明值必然有效：

```php
$user  = findUser(1) or { 默认用户 };
println($user->name);          // 正确：or 已折回 User，可直接用 ->

$maybe = findUser(1);          // ?User
println($maybe?->name);        // 正确：可选链，结果为 ?string
```

## 块内跳转

`or` 块允许 `return`、`break`、`continue`，用于失败时直接终止当前流程，而**不产生兜底值**：

```php
function findName($id: int): string {
    $user = findUser($id) or {
        return "匿名";        // 失败时直接返回，不再求值兜底表达式
    };
    return $user->name;
}
```

```php
for ($list as $id) {
    $user = findUser($id) or {
        continue;             // 跳过本次循环
    };
    println($user->name);
}
```

| 跳转语句 | 效果 |
| :--- | :--- |
| `return v;` / `return;` | 终止当前函数，整个 `or` 表达式不再产生值 |
| `break;` | 跳出最内层 `for` 循环 |
| `continue;` | 进入最内层 `for` 循环的下一轮 |

跳转语句一旦执行，`or` 块后面的代码以及外层剩余表达式都不会求值。若块内既有跳转又有兜底值，编译器按控制流判断可达性，**不可达的兜底值会被告警**。

## 结合数组边界

数组下标越界是 panic，无法用 `or` 捕获——`$arr[10]` 不是「可能失败」的表达式，它是**确定的编程错误**。需要安全取值时用提供 `?T` 的方法：

```php
$arr = [10, 20, 30];

println($arr[10]);              // panic: index out of bounds

// 安全取值：get 返回 ?T
$v = $arr->get(10) or { -1 };   // 越界时得到 -1
println($v);                    // -1

// 或者用 error 把越界转成带信息的 panic
$v2 = $arr->get(10) or { error("越界了") };
```

| 写法 | 返回类型 | 越界时 |
| :--- | :--- | :--- |
| `$arr[i]` | `T` | panic |
| `$arr->get(i)` | `?T` | 返回 `null` |
| `$arr->get(i) or { v }` | `T` | 得到 `v` |
| `$arr->get(i) or { error("...") }` | `T` | panic（带自定义信息） |

## `or` 块的求值规则

1. **左侧只求值一次。** 成功时右侧完全跳过，不产生副作用。
2. **`or` 必须紧跟在可能失败的表达式之后**，不能跨语句。
3. **兜底值类型必须兼容**：`T = ?T or { v }` 中，`v` 必须是 `T` 类型；类型不符编译不通过。
4. **`or` 不是逻辑运算符。** TPHP 的逻辑或写作 `||`，`or` 仅用于错误兜底，两者不通用。
5. **不允许嵌套在表达式中部**：`$a + demo() or { 0 }` 非法，需改写为 `$a + (demo() or { 0 })`。
6. **块内允许 `return` / `break` / `continue`**，用于直接跳出外层，不再求兜底值，见下。

## `error` 内建

```php
function error($msg: string): void
```

`error(msg)` 立即以 `msg` 为信息 panic，终止程序。声明返回 `void`，因为它**永不正常返回**。

```php
function checkAge($age: int): !void {
    if ($age < 0) {
        error("年龄不能为负数: $age");
    }
}
```

- `error` 之后同一作用域内的代码**不可达**，编译器会提示。
- 虽然签名是 `void`，`error(...)` 可以作为**兜底块的最后一条表达式**使用；此时块的结果类型为「永不返回」，可以与任何 `T` 兼容：

```php
$v = $arr->get(10) or { error("越界了") };   // 合法，error 永不返回
```

- `error` 是**唯一**能主动触发失败的内建函数；未被 `or` 捕获的失败最终在顶层以 panic 终止。
- **error() 只允许出现在 `!T` / `!void` 函数体内**——它是失败通道（软 raise），
  「可能失败」必须写在签名上；在其他上下文（非 `!T` 函数、闭包体）直接调用
  `error()` 为**编译错误**。`or { error("msg") }` 兜底块内的 `error()` 不受此限：
  它是「失败转 panic」转换器（`!T` 函数内 = 换消息重新失败向上传播；顶层未捕获
  时以该消息 panic，exit 1）。
- **宿主环境可经 `TPHP_PANIC_HANDLER` 接管 panic**（编译期注入，规范 18 章机制；
  默认行为不变）：嵌入式/RTOS 宿主定义该宏后，`tphp_panic` 与 `tphp_panic_str`
  均改走宿主 handler（记日志/复位/喂狗，不得返回——违约返回进兜底死循环），
  不再 `fprintf + exit`。见 `doc/ops/embedded.md` §2.2。
- **提示**：在非 `!T` 函数体内直接调用 `error()`（不在 `or` 兜底块内）时，编译器
  给出警告——该失败是硬 panic，调用方无法用 `or` 兜底。若这个失败是预期内、
  希望调用方可处理的，应把返回类型标记为 `!T`（见「`?T` 与 `!T` 怎么选」）。

## `panic` 内建

```php
function panic($msg: string): void
```

`panic(msg)` 立即以 `msg` 为信息终止程序，**任何上下文可用**（`void` 函数、构造函数、
`if` 防御分支），**不可被 `or` 捕获**——它是断言，不是失败通道。

与 `error` 的分工（对应 Rust 的 `panic` vs `Result`）：

| | `error(msg)` | `panic(msg)` |
| :--- | :--- | :--- |
| 语义 | **可恢复失败**（soft raise） | **不变量破坏**（断言） |
| 上下文 | 仅 `!T` 函数体或 `or {}` 块 | 任何地方 |
| 调用方处理 | `or {}` 兜底 | 不可处理，直接终止 |
| 典型场景 | 文件读不到、连接失败 | 构造参数非法、内部状态被破坏 |

```php
class Buffer {
    private $size: int = 0;

    public function __construct($n: int) {
        if ($n <= 0) {
            panic("Buffer: size must be positive");  // 构造失败：签名无处安放 !T
        }
        $this->size = $n;
    }
}
```

- `panic` 之后的代码不可达；宿主 `TPHP_PANIC_HANDLER` 接管规则与 `error` 一致（见上节）。
- 选择原则：**这个失败调用方能做什么？** 能兜底重试/降级 → `error` 写进 `!T` 签名；
  什么都做不了（数据坏了、不变量破了）→ `panic`，让程序带着清晰信息死掉。

## 错误处理示例

```php
function loadConfig($path: string): !Config {
    $text = readFile($path) or { error("无法读取配置: $path") };
    $cfg  = parseJson($text) or { error("配置格式错误: $path") };
    return $cfg;
}

function main(): void {
    // 需要兜底时
    $cfg = loadConfig("app.json") or { Config::default() };
    println($cfg->port);
}
```

## 与其他语言的设计差异

TPHP 不引入 `try/catch`，理由是**异常把控制流藏在调用链里**：一个函数可能在任何一行抛出任何异常，调用方只能靠阅读被调函数才知道要 catch 什么，编译器也无法检查。

TPHP 的做法是让失败**出现在签名上**：

| 机制 | 失败信息在哪 | 编译器能检查吗 |
| :--- | :--- | :--- |
| 异常 `try/catch` | 隐藏在被调函数体内 | 不能 |
| 返回 Result | 类型签名 | 能 |
| **TPHP 的 `?T` / `!T` + `or`** | 类型签名 | 能 |

`?T` 强制处理，`!T` 允许忽略，两者分工明确。

## panic 输出格式

panic 发生时向 stderr 输出一行并以**退出码 1** 终止程序：

```
panic: <消息>
```

`error("msg")` 未被 `or` 捕获（uncaught）与各类运行时 panic（整型溢出、下标越界、除零等）统一使用该格式：

```php
println($arr[10]);   // stderr: panic: array index out of bounds，exit 1
error("boom");       // !T 函数内 raise 未被捕获 → stderr: panic: boom，exit 1
```

## 待定事项

- panic 发生时的**堆栈信息**样式（输出格式与退出码已定稿，见上节）。
- `?->` 在长链中的求值顺序与短路细节。
- `.tp` 中 panic 的默认行为是否需要 `--verbose` 之类的开关。
