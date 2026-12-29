# TPHP 函数

## 函数声明

函数使用 `function` 关键字声明：

```php
function add($a: int, $b: int): int {
    return $a + $b;
}

function sub($a: int, $b: int): int {
    return $a - $b;
}

function main() {   // 返回类型省略，等价于 : void
    println(add(1, 2));
    println(sub(1, 2));
}
```

结果：

```
3
-1
```

函数不支持重载：同名函数只允许一个定义。需要处理多种输入时，请使用不同的函数名或参数联合类型。

参数类型**必须**写明，不能省略；返回类型**可以省略**，省略等价于 `: void`。

## 返回类型

返回类型写在参数列表之后，用冒号 `:` 分隔。**返回类型可以省略，省略等价于 `: void`。**

```php
function main() {        // 等价于 function main(): void
    println("Hello");
}
```

返回类型为 `void` 的函数不允许 `return 值;`，但可以用裸 `return;` 提前结束。

由于省略返回类型等价于 `: void`，**写了 `return 值;` 却省略返回类型会直接报错**，编译器不会反推返回类型：

```php
function f() {        // 等价于 : void
    return 1;         // Error: void 函数不能返回值
}

function g() {        // 正确写法二选一
    return;           // 裸 return 提前结束，合法
}
```

需要返回值时必须显式声明返回类型：`function f(): int { return 1; }`。匿名函数同样适用。

## 可空类型

参数与返回类型都可以是可空类型 `?T`：

```php
function greet($name: ?string = null): string {
    if ($name == null) {
        return "Hello";
    }
    return "Hello, " + $name;
}

function findDog($name: string): ?Dog {   // 可能找不到
    return null;                          // 显式返回 null
}

function findDog2($name: string): ?Dog {  // 等价写法
    // 函数体末尾无 return，隐式返回 null
}
```

- 省略返回类型等价于 `: void`；`?void` 不成立——`void` 不产生值，无法参与「值或 null」的构造。
- 返回类型为 `?T` 时，函数体末尾可以省略 `return`，隐式返回 `null`；返回类型非空（如 `: int`）则必须显式 `return 值;`，否则编译不通过。
- 返回类型还可以是 `!T`，表示「成功返回值，失败则 panic」。详见 [错误处理](15.错误处理error-handling.md)。
- `!` 不要求有返回值，因此 `: !void` 成立，并可简写为 `: !`；而 `?` 要求有值可空，`: ?void` 与 `: ?` 都不成立。
- 可空参数可用 `= null` 作为默认值，使其可被省略。

`!` 的两种写法（等价）：

```php
function demo(): !void {    // 完整写法
    error("异常情况");
}

function demo(): ! {        // 简写，推荐
    error("异常情况");
}
```

对照：

| 写法                  | 是否成立     | 说明                         |
| :-------------------- | :----------- | :--------------------------- |
| `: !void`             | 成立         | 可能 panic，无返回值         |
| `: !`                 | 成立         | `: !void` 的简写             |
| `: !int`              | 成立         | 可能 panic，成功时返回 `int` |
| `: ?void` / `: ?`     | **语法错误** | 没有值可空                   |
| `: !?int` / `: ?!int` | **语法错误** | 前缀不可组合                 |
- 返回 `?T` 的函数，调用方必须先判空或使用 `?->` 才能访问成员。详见 [可空类型](14.可空类型nullable.md)。

## 匿名函数

可以直接使用匿名函数，无需命名：

```php
function main(): void {
    $greet = function ($name: string): string {
        return "Hello, $name";
    };
    println($greet("World")); // Hello, World

    // 简写
    $add = fn($a: int, $b: int): int => $a + $b;
    println($add(1, 2)); // 3

    // 简写2：块体形式
    $sub = fn($a: int, $b: int): int => {
        println("sub");
        $a - $b; // 不写 return：最后一行表达式的值即为返回值
    };
}
```

`fn` 的块体支持两种写法，二者等价，**不写 `return` 时最后一行表达式的值即为返回值**：

```php
$a = fn($x: int): int => {
    return $x * 2;   // 写法一：显式 return
};

$b = fn($x: int): int => {
    $x * 2;          // 写法二：隐式返回最后一行（末尾不加分号亦可）
};
```

这条规则**仅适用于 `fn` 块体**；`function` 声明的具名函数与 `function` 匿名函数仍必须显式 `return`，否则按 [返回类型](#返回类型) 中的规则报错。

匿名函数可以继承父作用域的变量或者常量，使用 `use` 关键字：

```php
function main(): void {
    $msg = "hello";
    // use 可以捕获外部变量或者常量
    $example = function () use ($msg):void {
        println($msg);
    }
    $example(); // hello
    // 简写同理
}
```

## 函数参数

函数参数**必须标注类型**，形式为名字在前、类型写在冒号后。参数的完整形式：

```php
function f($a: Type, &$ref: Type, ...$rest: Type): ReturnType
```

| 形式                | 说明                                   |
| :------------------ | :------------------------------------- |
| `$a: type`          | 必填参数（`$` 后直接写参数名）         |
| `$b: type = default`| 带默认值，可省略                       |
| `...$rest: type`    | **可变参数**，接收任意多个该类型的实参 |
| `&$a: type`         | **引用参数**，修改会反映到调用方变量   |

参数类型写在冒号之后（指针类型参数写 `$p: &T`，与引用参数 `&$a: T` 区分开：`&` 在 `$` 前是引用参数，`&` 在类型前是指针类型）。

三种修饰**互斥**：`&` 与 `...` 不能组合，带 `&` 的参数也不能带默认值；写在同一参数上均为编译错误。

```php
function ok(&$x: int): void { }         // 合法：引用参数
function ok2($x: int = 0): void { }     // 合法：默认值
function ok3(...$xs: int): void { }     // 合法：可变参数

function bad1(&$x: int = 0): void { }   // Error: 引用不能带默认值
function bad2(...$xs: & : int): void { }     // Error: 引用与可变参数不能组合
function bad3(&$x: ?int): void { }      // Error: 引用不能是可空类型
```

> 兼容期旧式参数（`int $x` 类型在前）仍可解析，但会发出弃用警告；请统一写为 `$x: int`。

### 默认值

带默认值的参数必须**位于必填参数之后**：

```php
function greet($name: string, $suffix: string = "!"): string {
    return "Hello, $name" + $suffix;
}

greet("Bob");        // "Hello, Bob!"
greet("Bob", "?");   // "Hello, Bob?"
```

```php
function bad($a: string = "x", $b: string): void { }
// Error: 带默认值的参数不能出现在必填参数之前
```

默认值必须是**编译期字面量**：标量（数值 / `bool` / `string`）、`null`，或**数组字面量**
（元素须全为字面量，支持嵌套数组；类型按参数声明的元素类型核对）。数组类型参数可省略：

```php
function query($sql: string, $params: (?string)[] = []): void { }

query("SELECT 1");               // 省略 $params → 内联默认空数组
query("SELECT 1", ["a", null]);  // 数组字面量实参按形参元素类型定型（元素可空合法）

function batch($ids: int[] = [1, 2, 3]): void { }
batch();                         // 省略 → 内联默认非空数组
```

**数组字面量上下文定型**：数组字面量出现在目标类型已知的位置（声明 / 赋值 / 实参 /
`return` / 三元分支 / `if`-`match` 表达式分支 / `or` 兜底 / 结构体字面量字段）时，
借目标数组的元素类型逐元素核对并定型（含可空数组 `?T[]` 与嵌套字面量）：

```php
$xs: int[] = [];                 // 定型为 int[]（空字面量不推断出裸 array）
$flags: (?string)[] = [];
$flags->pushAll(["a", null]);    // 内建方法实参同样按元素类型定型

function make(): int[] { return []; }
$f = fn(): int[] => [];          // 箭头闭包末表达式按声明返回类型定型
```

数组类型**不变型**：`string[]` 不能直接当 `(?string)[]` 用（元素布局不同），
须显式构造（或直接用字面量，由上下文定型）。

### 可变参数

在类型前加 `...` 表示接收任意多个该类型的实参，函数内按**数组**访问：

```php
function sum(...$nums: int): int {
    $total = 0;
    for ($nums as $n) {
        $total += $n;
    }
    return $total;
}

println(sum(1, 2, 3));        // 6
println(sum(1, 2, 3, 4, 5));  // 15
println(sum());               // 0  —— 可以为空
```

约束：

| 约束                   | 说明                                    |
| :--------------------- | :-------------------------------------- |
| 必须是**最后一个**参数 | 后面不能再有其它参数                    |
| 只能有**一个**可变参数 | 两个即编译错误                          |
| **类型必须标注**       | `...$nums` 缺少类型，编译错误           |
| 实参类型必须匹配       | 声明 `...$nums: int` 时传 `"a"` 编译错误 |

> 可变参数在编译期展开为数组，**没有运行期装箱开销**。因此 `printf` 这类需要可变参数的函数不必走 `mixed` 或类型擦除。

### 引用参数

在类型与变量名之间加 `&`，函数拿到的是实参本身而非副本，修改会反映到调用方：

```php
function demo(&$num: int): int {
    $num++;
    return $num;
}

function main(): void {
    $a = 1;
    demo($a);
    println($a);   // 2
}
```

要点：

| 规则                       | 说明                         |
| :------------------------- | :--------------------------- |
| 调用处**不写** `&`         | `demo(&$a)` 是编译错误（本条针对**引用参数**；**指针参数** `&T $p` 的实参才是取地址表达式 `&$a`，见 [与C互操作](18.与C互操作c-interop.md)） |
| 实参必须是**变量**         | 字面量、表达式不能取引用     |
| `string` 不能取引用        | 不可变，修改必然产生新串     |
| 数组和对象**不需要** `&`   | 它们已是引用语义             |
| 不能返回引用、不能存进变量 | 保证**引用值**生命周期只在调用期间（`&$x` **取地址**成指针 `&T` 可存局部变量，是另一套规则，见 [与C互操作](18.与C互操作c-interop.md)） |

完整规则见 [运算符 § 引用](16.运算符operators.md#引用-) 。

### 函数作为参数

函数类型可以作为参数，实现高阶函数：

> `fn(T): R` 是双字 `Callable{fn, env}`（可捕获）。**单字 C 函数指针**
> `cfun(T): R`（交给 C 的回调 / 持有 C 返回的回调）是另一类型，规则见
> [与C互操作 § C 函数指针](18.与C互操作c-interop.md)。

```php
function apply($a: int, $b: int, $op: fn(int, int): int): int {
    return $op($a, $b);
}

function sub($a: int, $b: int): int {
    return $a - $b;
}

function main(): void {
    $res1 = apply(1, 2, fn($a: int, $b: int): int => $a + $b);
    println($res1); // 3
    $res2 = apply(1, 2, sub);
    println($res2); // -1
}
```

## 函数返回值

函数可以返回另一个函数

```php
function createMultiplier($factor: int): fn(int): int {
    return fn($n: int): int => $n * $factor;
}

function main(): void {
    $double = createMultiplier(2);
    println($double(5)); // 10
}
```

> **不支持对调用/括号表达式的结果立即再调用**：`(createMultiplier(2))(5)` 是编译错误
> （fn 类型的值必须先赋给变量，再用 `变量(参数)` 调用，如上例）。

## 内置函数

内置函数由语言直接提供，无需导入，也不能被用户定义的同名函数覆盖。

### `print`

输出值，不换行

- 参数：
- - `T $v` **任意类型**,无需 `strval`
- 返回：`void`

```php
print("Hello");       // 输出 Hello，不换行
```

#### 输出格式

| 类型                 | 输出形式                                | 示例                              |
| :------------------- | :-------------------------------------- | :-------------------------------- |
| `string`             | 原样输出                                | `abc`                             |
| 整型 / 浮点 / `bool` | 字面量                                  | `18`、`1.5`、`true`               |
| 枚举                 | `枚举名::成员名`                        | `Color::Red`                      |
| 数组                 | `[元素, 元素, ...]`，元素按本表递归展开 | `[10, 5, 30]`、`[[0, 0], [0, 5]]` |
| 对象                 | **类名**（运行时真实类型）              | `Dog`                             |

**数组**按 `[...]` 递归展开，多维数组即嵌套方括号，空数组打印为 `[]`；

**对象**只打印**类名**，不展开字段。

#### 对象的字符串表示

| 调用            | 输出                        | 说明                                         |
| :-------------- | :-------------------------- | :------------------------------------------- |
| `println($dog)` | `Dog`                       | 类名。静态类型为接口时打印**运行时真实类名** |
| `$dog->dump()`  | `Dog{name: "旺财", age: 3}` | 结构转储，默认深度 1                         |
| `$dog->dump(3)` | 同上，嵌套展开到 3 层       | 深度由调用点决定                             |

`dump()` 由编译器为每个 `class` 自动生成，规则见 [类与对象 § 对象的字符串表示](12.类&对象class.md#对象的字符串表示)。

> **为什么对象不展开而数组展开**：数组没有名字，内容就是它的全部信息；对象有名字（类名即身份），而字段展开会带来三个不可控成本——递归成环、私有状态进入日志、代价随数据量变化，与「性能可预测」冲突。需要看字段时用 `->dump()`，把代价显式写在调用点。

### `println`

输出值并换行

- 参数：
- - `T $v` **任意类型**,无需 `strval`
- 返回：`void`

```php
println("Hello");     // 输出 Hello 并换行
```

与``print`相同，只是多了一个换行。


### `printf`

按格式串输出，支持可变参数

- 参数：
- - `string $fmt` 格式串，支持 `printf` 语法
- - `...` 可变参数，按格式串中的占位符顺序展开
- 返回：`void`

用于需要精确控制输出格式的场景（对齐、补零、指定小数位）。

```php
printf("Hello, %s!\n", "World");        // Hello, World!
printf("%d items, total %d\n", 3, 99);  // 3 items, total 99
printf("pi = %.2f\n", 3.14159);         // pi = 3.14
printf("[%5d]\n", 42);                  // [   42]
printf("[%-5d]\n", 42);                 // [42   ]
printf("[%05d]\n", 42);                 // [00042]
```

#### 支持的转换符

| 转换符      | 适用类型 | 说明                    |
| :---------- | :------- | :---------------------- |
| `%d`        | 整型     | 十进制整数              |
| `%s`        | `string` | 字符串                  |
| `%f`        | 浮点     | 定点小数，默认 6 位     |
| `%e`        | 浮点     | 科学计数法              |
| `%x` / `%X` | 整型     | 十六进制（小写/大写）   |
| `%o`        | 整型     | 八进制                  |
| `%c`        | 整型     | 按 Unicode 码点输出字符 |
| `%%`        | —        | 输出字面量 `%`          |

#### 宽度与精度修饰`（写在转换符之前）`

| 写法    | 含义                     | 示例         |
| :------ | :----------------------- | :----------- |
| `%5d`   | 最小宽度 5，右对齐补空格 | `[   42]`    |
| `%-5d`  | 最小宽度 5，左对齐       | `[42   ]`    |
| `%05d`  | 宽度 5，补零             | `[00042]`    |
| `%.2f`  | 保留 2 位小数            | `3.14`       |
| `%8.2f` | 宽度 8 且保留 2 位小数   | `[    3.14]` |

#### 类型检查

`printf` 的转换符与参数类型在**编译期**检查：

```php
printf("%d\n", "abc");   // Error: %d 需要整型，传入 string
printf("%s\n", 42);      // Error: %s 需要 string，传入 int
printf("%d %d\n", 1);    // Error: 参数个数少于转换符个数
```

这与 C 的 `printf` 不同——C 中格式串与参数不匹配是未定义行为，TPHP 在编译期报错。

> **`printf` 与字符串插值的取舍**：日常输出优先用插值 `"Hello, $name"`，可读性更好且自动转换类型；`printf` 只用于需要**格式控制**的场景（对齐、补零、固定小数位）。

### `error`

输出`panic`信息并且终止程序

- 参数：
- - `string $msg` **错误信息**
- 返回：`void`

```php
function checkAge($age: int): void {
    if ($age < 0) {
        error("年龄不能为负数: $age");
    }
}
```

`error` 永不正常返回，因此可作为 `or` 兜底块的最后一条表达式。详见 [错误处理](15.错误处理error-handling.md)。

### `panic`

立即以给定信息终止程序——**断言语义**：任何上下文可用（`void` 函数、构造函数、防御分支），不可被 `or` 捕获。

- 参数：
- - `string $msg` **错误信息**
- 返回：`void`（永不返回）

```php
function requirePositive($n: int): void {
    if ($n <= 0) {
        panic("assertion failed: n must be positive");
    }
}
```

与 `error` 的分工：**可恢复失败**用 `error`（写在 `!T` 签名上，调用方 `or` 处理）；**不变量破坏 / 构造失败 / 程序员 bug** 用 `panic`（不提供处理通道，直接终止）。详见 [错误处理 § `panic` 内建](15.错误处理error-handling.md#panic-内建)。

### 类型转换

四个转换函数是强制转换运算符 `(类型)表达式` 的函数形式，二者语义完全相同，选哪个只影响可读性。运算符形式见 [基本类型 § 强制类型转换](05.基本类型basic-types.md#强制类型转换)，运算符细节见 [运算符 § 类型转换](16.运算符operators.md#类型转换-类型)。

#### `strval`

把值转换为字符串，等价于 `(string)$v`。

- 参数：
- - `T $v` **任意类型**
- 返回：`string`

```php
$age = 18;
println("age = " + strval($age)); // "age = 18"
```

#### `intval`

把值转换为 `int`，等价于 `(int)$v`。超范围时 panic。

- 参数：
- - `T $v` **任意类型**
- 返回：`int`

```php
println(intval(3.99));  // 3
println(intval(-3.99)); // -3  —— 向零截断
```

#### `floatval`

把值转换为 `f64`，等价于 `(f64)$v`。

- 参数：
- - `T $v` **任意类型**
- 返回：`f64`

```php
$n = 7;
println(floatval($n)); // 7.0
```

#### `boolval`

把值转换为 `bool`，等价于 `(bool)$v`。

- 参数：
- - `T $v` **任意类型**
- 返回：`bool`

```php
$n = 1;
println(boolval($n)); // true
```

> **各类型转 `bool` 的判定规则尚未定稿**：`(bool)` 目前只说明「转为布尔」，非 `bool` 值究竟按零值、空值还是其它标准判定，需在后续版本补充。在此之前建议在业务代码里显式比较（`$n != 0`、`$s->isEmpty()`），而不是依赖 `boolval` 的隐式判定。

> `strval` 与字符串插值的分工：日常拼接优先用插值 `"age = {$age}"`，可读性更好且不产生额外函数调用；需要把转换结果单独存下来或作为实参传递时才用 `strval`。

### C 互操作桥接

跨 C 边界的字符串转换，仅在 [与C互操作](18.与C互操作c-interop.md) 场景使用。

#### `cStr`

借用字符串的内部缓冲，得到可传给 C 函数的 `voidptr`（C 侧 `char *`）。

- 参数：
- - `string $s` **TPHP 字符串**
- 返回：`voidptr`

```php
extern fn C_puts($s: voidptr): int;

function main(): void
{
    C_puts(cStr("hello"));   // 借用，结果只许局部中转（见 18 章借用规则）
}
```

> **借出的缓冲对 C 侧只读**——字符串不可变且堆缓冲可能被多个副本共享，
> C 侧写入会污染共享副本（字面量更在 `.rodata`，写入直接段错误）。
> 需要 C 写入的目标用 `&$buf[0]` 借数组，或由 C 分配、`strFromC` 拷回。
> **实参限字符串字面量或变量**（表达式结果先赋给变量再传入，SSO 内联缓冲
> 不能借临时拷贝的地址，规范 18 章 §5）。

#### `strFromC`

从 C 的 `char *`（`voidptr`）拷贝构造 TPHP 字符串。

- 参数：
  - `voidptr $p` **C 字符串指针**（`null` 时 panic）
  - 可选 `int $len`：按显式字节长度拷贝（**二进制安全**，保留嵌入 `\0`）；
    省略时按 NUL 结尾，遇到 `\0` 截断；`$len` 为负运行时 panic
- 返回：`string`

```php
extern fn C_getenv($name: voidptr): ?voidptr;

function main(): void
{
    $path = strFromC(C_getenv(cStr("PATH")));   // 拷贝，之后与源指针生命周期无关
}
```

### 契约

| 规则           | 说明                                     |
| :------------- | :--------------------------------------- |
| 不可重定义     | 用户定义同名函数是编译错误               |
| 不可作为值传递 | `$f = println;` 编译错误                 |
| 无需导入       | 在所有文件中直接可用                     |
| 数量有限       | 语言只提供最基本的几个，其余能力走标准库 |

> 内置函数保持最小集是有意的：每一个内置函数都会成为永久兼容负担。字符串操作、数组操作等是**方法**（如 `$s->trim()`、`$arr->map(...)`），不是全局函数。
