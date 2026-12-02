# 控制流

> 表达式要加`;`结束标识

## if 语句

```php
$a = 10;
$b = 20;

if ($a < $b) {
    println("$a < $b");
} else if ($a > $b) {
    println("{$a} > {$b}");
} else {
    println("$a == $b");
}
```

### if 表达式

```php
$num = 777;

$s = if ($num %2 == 0) { "even" } else { "odd" };
println($s); // "odd"
```

简写

```php
$s = $num %2 == 0 ? "even" : "odd";
println($s); // "odd"
```

每个分支中可以包含多个语句，最后一个表达式将作为整个 if 表达式的值：

```php
$n = 3;
$x = if ($n > 2) {
    println("大于 2");
    42;
} else {
    println("小于等于 2");
    100;
};
println($x); // 42
```

## match 语句

Match 语句是编写一系列 if-else 语句的更简洁方式。当找到匹配的分支时，该分支的语句块将被执行。else 分支在没有其他分支匹配时执行。

```php
$os = "windows";
println("TPHP is running on");
match ($os) {
    "windows" => { println("Windows") },
    "linux" =>  println("Linux") , // 也可以不加花括号
    "macos" => { println("MacOS") },
    else => { println("Unknown") },
}
```

### match 表达式

```php
$os = "windows";
$s = match ($os) {
    "windows" => "Windows",
    "linux" => "Linux",
    "macos" => "MacOS",
    else => "Unknown",
};
println($s); // "Windows"
```

### 作为 if-else 替代

```php
match(true) {
    2 > 4 => println("if"),
    3 == 4 => println("else if"),
    2 == 2 => println("else if2"),
    else => println("else")
}
```

### 使用范围模式

```php
$c = "t";
$typ = match($c) {
    `0`..`9` => "digit",
    `a`..`z` => "lowercase",
    `A`..`Z` => "uppercase",
    else => "other",
};
println($typ); // "lowercase"
```

常量也可以用于范围分支表达式：

```php
START = 1;
END = 10;
$c = 2;
$num = match($c) {
    START..END => 1000,
    else => 0
};
println($num); // 1000
```

### 对象使用模式

```php
class Dog {}
class Cat {}
class Fish {}

$a = new Fish();
match($a) {
    Dog => println("Dog"),
    Cat => println("Cat"),
    Fish => println("Fish"),
    else => println("Unknown"),
}
```

## in 运算符

`in` 允许检查数组或字符串是否包含元素。要进行相反的检查，使用 `!in`。

`in` 只判断**元素值**是否存在，与下标无关。需要按下标安全取值时用 `$arr->get(i)` 配合 `or` 块（数组下标越界会 panic，见 [数组](08.数组arrays.md)）：

```php
if (2 in $nums) {
    println($nums[2]);            // 已确认下标存在
}
$v = $nums->get(10) or { 0 };     // 下标不存在时兜底为 0
```

```php
$num = [1, 2, 3, 4, 5];
println(1 in $num); // true
println(6 !in $num); // false

$str = "hello";
println("e" in $str); // true
println("z" !in $str); // false
```

## for 循环

TPHP 语言只有一个循环关键字 `for`，但它有多种形式。
`break` 和 `continue` 控制最内层的 for 循环。

### 数组循环

```php
$numbers = [1, 2, 3, 4, 5];
for($numbers as $num) {
    println($num);
}

// 使用索引
$names = ["Sam", "Tom", "Bob"];
for($names as $k => $v) {
    println("{$k}: {$v}");
}
// 输出:
// 0: Sam
// 1: Tom
// 2: Bob
```

`as $k => $v` 形式的 `$k` 是**数组中元素的下标**，恒为 `int`；数组只有整数索引，没有字符串键（见 [数组](08.数组arrays.md)）。

**循环变量是副本，不支持取引用。** `for ($arr as &$v)` 是编译错误：循环变量每次得到的是元素的副本，修改它不会写回数组。需要就地修改时按**下标**访问：

```php
$nums = [1, 2, 3];

// 错误：for ($nums as &$v) { $v = $v * 2; }  —— 编译错误

// 正确：按下标改
for (0..$nums->length() - 1 as $i) {
    $nums[$i] = $nums[$i] * 2;   // 真正修改数组
}
```

> 这与 PHP 的 `foreach ($arr as &$v)` 不同，是刻意的取舍：引用会让循环变量与数组元素的生命周期纠缠在一起，是 PHP 里大量隐蔽 bug 的来源。TPHP 用下标遍历保持语义简单，规则详见 [运算符 § 引用](16.运算符operators.md#引用-)。

### 范围循环

```php
// 打印 "01234"
for(0..4 as $i) {
    println($i);
}
```

`low..high` 表示**闭区间** `[low, high]`，即从 `low` 到 `high`（**包含 `high`**）的所有值。`0..4` 依次产生 `0`、`1`、`2`、`3`、`4`。

- `low` 与 `high` 必须同为整数类型。
- `low` 等于 `high` 时，区间只包含一个值，循环体执行一次。
- `low` 大于 `high` 时，区间为空，循环体一次也不执行。
- 区间运算符只有两个点 `..`。三个点 `...` **不是**区间运算符，`0...0` 属于非法写法，编译不通过。

### for 条件循环

```php
$sum = 0;
for ($i = 0; $i <= 100; $i++) {
    $sum += $i;
}
println($sum); // 5050

// 无限循环
$num = 0;
for (true){
    $num += 2;
    if ($num > 10) {
        break;
    }
}
println($num); // 12 —— $num 为 10 时 10 > 10 不成立，再加一轮到 12 才 break
```

**推断声明初始化的作用域**：`for ($i = 0; ...)` 中的 `$i = 0` 是**推断声明**——在循环作用域内**新建**变量并遮蔽外层同名变量；循环结束后该变量销毁，外层同名变量保持进入循环前的值、**不受影响**（与 C 的 `for (int i = 0; ...)` 一致）。循环内对 `$i` 的修改不会写回外层：

```php
$i = 100;
for ($i = 0; $i < 2; $i++) { }
println($i); // 100 —— 外层 $i 未被循环修改
```

### for 表达式

for 可以作为表达式使用，值为循环体**末表达式的最后一次求值**结果（每轮执行到末表达式时写入）；
循环体一次都未执行时取该类型的零值。

```php
$num = 10;
$sum = for ($i = 0; $i < $num; $i++) {
    if ($i % 2 == 0) {
        continue;
    } else if ($i == 5) {
        break;
    }
    $i * 2;
};
println($sum); // 6 —— 末次求值在 $i = 3（$i = 5 时 break，循环终止）
```

## goto 语句

TPHP 语言支持 `goto` 语句，允许无条件跳转到函数内的标签位置。虽然 goto 通常不推荐使用，但在某些特定场景下可以使代码更清晰。

```php
function main(): void {
    $i = 0;
loop:
    println($i);
    $i++;
    if($i < 5) {
        goto loop;
    }
}
// 输出:
// 0
// 1
// 2
// 3
// 4
```

> 注意事项
> - goto 只能跳转到同一函数内的标签
> - **不能跳入更深的块**：标签必须与 goto 位于同一层或更浅层的作用域。跳入内层块会跳过其中堆类型变量（string/数组/对象）的初始化，引用计数无法保证安全（与 Go 语言一致），编译报错
> - 标签名后必须跟冒号 `:`
> - 避免过度使用 goto，以免导致代码难以理解和维护