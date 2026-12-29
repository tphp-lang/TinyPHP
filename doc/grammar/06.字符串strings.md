# 字符串(Strings)

```php
function main(): void{
    // 空字符串
    $str:string; // 或者 $str = "";

    $name = "Bob";
    println("Hello, $name"); // Hello, Bob
    println($name->length()); // 3

    $bobby = $name + "by"; // 用于连接字符串，相当于字符串拼接
    println($bobby); // Bobby

    println($name->substr(1, 3)); // obb（按字符，超出长度自动截断）
    println($name->substr(1, 2)); // ob
}
```

在 TPHP 语言中，字符串是**不可变**的字节序列。字符串数据使用 UTF-8 编码。

字符串字面量支持**单引号**与**双引号**两种写法（PHP 同款）：

| 写法 | 插值 | 转义 |
| :--- | :--- | :--- |
| `'...'` | 不插值 | 只认 `\'` 与 `\\`，其余反斜杠按字面保留 |
| `"..."` | 支持，见[字符串插值](#字符串插值) | 解释 `\n`、`\t` 等，见[字符串转义](#字符串转义) |

```php
$a = 'hello';      // 单引号：不插值、不解释转义
$b = "hi $a";      // 双引号：插值 → hi hello
$c = 'it\'s';      // 单引号串内嵌单引号需转义 → it's
$d = 'a\nb';       // \n 不解释：字面 a、\、n、b 四个字符
```

## 不可变性

字符串一旦创建，**内容永远不变**。任何「看起来在修改字符串」的操作，实际都返回一个新字符串，原字符串保持不变。

### 不能按下标修改字符

```php
$a = "123";
$a[0] = "9";     // Error: 字符串不可变，不能修改其中字符
```

这与数组不同（数组是引用类型且可变），字符串不提供任何写入接口：`$s[i] = x` 一律编译错误。

### 需要「修改」时：拼接出新串

```php
$a = "123";
$b = "456";

$c = $a + $b;      // 新字符串 "123456"，$a 与 $b 都不变
$d = "9" + $a[1];  // 新字符串 "92"，$a 仍是 "123"（下标按字符取）
```

### 不可变性带来的好处

| 好处            | 说明                                                         |
| :-------------- | :----------------------------------------------------------- |
| `substr` 零拷贝 | 子串是**视图**，只记录偏移与长度，共享父字符串的缓冲         |
| 安全的共享      | 传给函数、赋给多个变量都无需防御性复制，内容不可能被对方改动 |
| 可安全作哈希键  | 内容不会变，哈希值可以缓存                                   |

### 代价：拼接会分配新内存

`+` 拼接**必然产生新字符串**（分配新缓冲并复制两侧内容）。因此循环内大量拼接的代价是 O(n²)：

```php
// 低效：每次迭代都复制整个字符串
$s = "";
for (0..999 as $i) {
    $s = $s + strval($i);
}
```

需要大量拼接时，应使用可变的缓冲区（如标准库的 `StringBuilder`），最后一次性转成字符串：

```php
$sb = new StringBuilder();
for (0..999 as $i) {
    $sb->append(strval($i));   // 原地追加，均摊 O(1)
}
$s = $sb->toString();
```

### 与 `+` 的类型约束

连接运算符 `+` 要求**两边都是字符串**。若一侧是数值，编译不通过：

```php
println("age = " + $age);          // Error: string + int
println("age = " + strval($age));  // 正确
```

## 字符串插值

双引号字符串支持两种插值写法，**单引号字符串不插值**：

| 写法        | 适用对象                 | 示例                             |
| :---------- | :----------------------- | :------------------------------- |
| `$名字`     | 简单变量                 | `"Hello, $name"`                 |
| `{$表达式}` | 变量、成员、下标、表达式 | `"{$this->name}"`、`"{$arr[0]}"` |

```php
$name = "Bob";
println("Hello, $name");        // Hello, Bob

$arr = ["Bob", "Kingbes"];
println("Hello, {$arr[0]}");   // Hello, Bob

class Dog { public $name: string = "旺财"; }
$d = new Dog();
println("hello {$d->name}");    // hello 旺财
```

### 必须使用花括号的情形

**花括号不能省略**：当插值对象不是简单变量时，一律要写 `{}`。花括号内是完整表达式，支持成员访问、下标、方法调用：

| 想写     | 正确写法              | 错误写法        | 原因                                       |
| :------- | :-------------------- | :-------------- | :----------------------------------------- |
| 属性     | `"{$this->name}"`     | `"$this->name"` | 裸写会被解析为 `$this` 后接字面量 `->name` |
| 数组成员 | `"{$arr[0]}"`         | `"$arr[0]"`     | 裸写只插值 `$arr`，`[0]` 变成字面量        |
| 方法结果 | `"{$obj->getName()}"` | —               | 表达式中含 `()`                            |
| 表达式   | `"{$a + $b}"`         | —               | 非单一变量                                 |

```php
println("hello $this->name");    // 错误：{$this} 无法插值，得到 "hello ->name"
println("hello {$this->name}");  // 正确
```

### 插值的类型限制

只有能转成字符串的类型可以插值：`string`、整型、浮点、`bool`、枚举。**数组、对象不可直接插值**，会编译报错：

```php
$arr = [1, 2, 3];
println("arr = $arr");           // Error: 数组不能直接插值
println("arr = {$arr[0]}");      // 正确：插值元素
```

### 花括号的转义

需要在字符串中出现字面量 `{` 时，用 `\{` 转义：

```php
println("JSON: \{");             // 输出 JSON: {
println("{$name}");              // 插值
```

## 长度与索引：字节与字符的边界

字符串内部按 **UTF-8 字节** 存储，但对外提供的接口分为**字节视图**和**字符视图两套**，两者不共用下标。是否发生复制由实现决定，语义上二者都是只读的。

| 接口                      | 单位                   | 下标含义               | `"Bob"`      | `"中文"`        |
| :------------------------ | :--------------------- | :--------------------- | :----------- | :-------------- |
| `$s[i]`                   | **字符**               | 0 ≤ i < `charLength()` | `"B"`        | `"中"`          |
| `length()`                | 字节                   | —                      | `3`          | `6`             |
| `charLength()`            | 字符（Unicode 标量值） | —                      | `3`          | `2`             |
| `byteAt(i)`               | 字节                   | 0 ≤ i < `length()`     | `"B"` 的字节 | 单个 UTF-8 字节 |
| `charAt(i)`               | 字符                   | 0 ≤ i < `charLength()` | `"o"`        | `"文"`          |
| `substr(start, len)`      | **字符**               | 起始字符 + 字符个数    | 见下         | `"中文"`        |
| `substrBytes(start, len)` | **字节**               | 起始字节 + 字节长度    | —            | —               |

```php
$s = "中文abc";
println($s->length());              // 9  （UTF-8 字节数）
println($s->charLength());          // 5  （Unicode 字符数）
println($s[0]);                     // 中  （按字符取）
println($s->charAt(0));             // 中  （等价写法）
println($s->substr(0, 2));          // 中文（按字符）
println($s->substrBytes(0, 3));     // 中  （按字节）
```

### 下标 `$s[i]` 按字符计

`$s[i]` 是 `$s->charAt(i)` 的语法糖，**下标单位是字符**，不是字节：

| 写法            | 等价于          | 返回类型             |
| :-------------- | :-------------- | :------------------- |
| `$s[i]`         | `$s->charAt(i)` | `string`（单个字符） |
| `$s->byteAt(i)` | —               | `u8`（单个字节）     |

```php
$s = "中文abc";
println($s[0]);          // 中     —— 字符下标
println($s[2]);          // a      —— 字符下标
println($s[5]);          // panic: 越界（charLength 为 5，合法下标 0..4）
println($s->byteAt(0));  // 228     —— 字节下标，返回 u8
```

**为什么默认按字符**：用户的直觉是「第几个字」而不是「第几个字节」。按字节取一个多字节字符会得到半个字符，对业务代码毫无用处。需要逐字节处理（编码转换、哈希）时显式调用 `byteAt`。

> 代价：`$s[i]` 需要扫描 UTF-8 前缀定位字符边界，复杂度 **O(n)**。按下标频繁随机访问时，应先用 `$s->chars()` 转成字符数组。

> 字符串不可变，因此 `$s[i] = "x"` **编译错误**，见 [不可变性](#不可变性)。

### 命名规则：默认字符，字节带 `Bytes` 后缀

为避免「同一个下标指第几个字还是第几个字节」的歧义，TPHP 的命名遵循一条规则：

| 默认（按字符）       | 显式字节版本              |
| :------------------- | :------------------------ |
| `$s[i]`              | `$s->byteAt(i)`           |
| `charAt(i)`          | `byteAt(i)`               |
| `charLength()`       | `length()`                |
| `substr(start, len)` | `substrBytes(start, len)` |

```php
$s = "中文abc";

// 按字符（默认）
println($s[0]);                  // 中
println($s->substr(0, 2));       // 中文
println($s->charLength());       // 5

// 按字节（显式）
println($s->substrBytes(0, 3));  // 中  （3 个字节恰好是 1 个汉字）
println($s->length());           // 9
```

> 只有 `length()` 是唯一的例外：它是底层字节数，直接暴露给需要精确控制内存的场景。日常业务代码用 `charLength()`。

### 边界规则

1. **一个中文字符不一定是 3 个字节。** UTF-8 中常用汉字是 3 字节，但基本拉丁字母 1 字节、希腊/西里尔/阿拉伯文 2 字节、多数 emoji 与生僻汉字 4 字节。因此不能用固定“3 字节 = 1 个中文”换算。
2. **`substr` 不会切碎字符。** 若 `start` 或 `start + len` 落在某个字符的字节中间，TPHP 会**回退到该字符的起始字节**再截取，必要时自动延长或缩短 1–3 个字节。结果始终是合法 UTF-8，不会出现乱码或半截字符。
3. **下标访问越界 panic，切片越界钳制。** 二者是有意区分的：
   - `byteAt(i)` / `charAt(i)` 是**下标访问**，语义等同于数组下标，`i` 越界一律 panic。
   - `substr(start, len)` / `substrBytes(start, len)` 是**切片操作**，越界自动钳制：`start` 为负或超出长度时返回 `""`，`len` 为负数时返回 `""`，`start + len` 超过末尾时截到末尾。

   区分依据：**下标访问是在问「第 i 个是什么」，问一个不存在的位置属于编程错误；切片是在描述「取一段」，越界截断是自然的边界行为**，与数组/切片在其他语言中的通行做法一致。
4. **默认按字符，字节操作必须显式。** `$s[i]`、`substr`、`charLength`、`charAt` 全部以**字符**为单位；需要逐字节处理（编码转换、哈希）时显式使用 `byteAt` / `substrBytes` / `length`。
5. **字符语义的开销。** `charLength()` / `charAt()` / `substr()` 需要扫描 UTF-8 前缀，复杂度为 O(n)。以字符为单位频繁随机访问时应先转为字符数组 `$chars = $s->chars();`。

> 如果之后引入 `str[]` 之类的字符数组类型，`chars()` 的返回值应与其对齐。

> **实现约束**：为使 `substr` 真正零拷贝，子串是**视图**而非副本——它共享父字符串的底层缓冲，只记录偏移与长度。因此只要子串还被引用，父缓冲就不能被释放。

## 字符串转义

双引号字符串解释转义（`\n`、`\t`、`\\`、`\"`、`\'`、`\{` 等）；**单引号字符串只认 `\'` 与 `\\`**，
其余反斜杠按字面保留（PHP 同款）：

```php
println("Hello, \"Bob\""); // Hello, "Bob"
println("Hello, \'Bob\'"); // Hello, 'Bob'
println("Hello, \\Bob"); // Hello, \Bob
println('it\'s');           // it's
println('a\nb');            // a\nb（\n 不解释，逐字输出）
```

## EOF(heredoc) 使用

跨行字符串字面量：`<<<` 开始标识后接一个标签名，体为后续若干行，直到一行
**顶格**出现相同标签收尾。

```php
$name = "Tiny";
$str = <<<EOF
hello $name
say "hi" to 'me'
EOF;
println($str);   // hello Tiny（换行）say "hi" to 'me'
```

规则：

1. **开始标识**：`<<<标签名`、`<<<"标签名"`、`<<<'标签名'` 三种形态；标签名由
   字母 / 数字 / 下划线组成。开标签行其余内容忽略（可直接换行）。
2. **体的语义由开始标识的引号决定**：
   - 不带引号或带**双引号**：与双引号字符串同语义——解释 `$var` / `{$expr}`
     插值与转义符号（`\n` `\t` `\\` `\{` 等）；
   - 带**单引号**：原文——不解释内嵌变量与转义符号，一切按字面字节保留
     （等价于单引号字符串的跨行形态）。
3. **体**：开标签行之后到结束行之前的全部行，逐行拼接（保留换行与行首缩进）；
   体内容中的单引号、双引号**无需转义**，按字面保留。
4. **结束标识**：必须**顶格**独自占一行——从行首开始，与开始标签名一致，且除
   紧跟的一个分号外前后不能有任何空白或字符（缩进的结束行不收口，会一直吃到
   文件尾并报「未结束」编译错）。
5. **必须后接分号，否则编译通不过**：规范写法是结束行写作 `标签名;`；若结束行
   只写 `标签名`，则分号须在紧随的语句位置补上，缺失时报「期望 ;」。

带单引号（原文）示例：

```php
$raw = <<<'RAW'
no $interp \n here
keep "quotes" and 'quotes'
RAW;
println($raw);   // no $interp \n here（换行）keep "quotes" and 'quotes'
```


## 字符串方法

### `length` 

返回字符串的长度。

- 参数:
- - 无
- 返回值: `int` **字节数**

```php
$s = "hello world";
println($s->length()); // 11
```

### `charLength`

返回字符串的长度

- 参数:
- - 无
- 返回值: `int` **字符数**

```php
$s = "hello 你好";
println($s->charLength()); // 8
```

### `isEmpty`

判断字符串是否为空

- 参数:
- - 无
- 返回值: `bool`

```php
$s = "hello world";
println($s->isEmpty()); // false
```

### `contains`

判断字符串是否包含指定子串

- 参数:
- - `string $sub` 子串
- 返回值: `bool`

```php
$s = "hello world";
println($s->contains("world")); // true
```

### `startsWith`

判断字符串是否以指定前缀开头

- 参数:
- - `string $prefix` 前缀
- 返回值: `bool`

```php
$s = "hello world";
println($s->startsWith("he")); // true
```

### `endsWith`

判断字符串是否以指定后缀结尾

- 参数:
- - `string $suffix` 后缀
- 返回值: `bool`

```php
$s = "hello world";
println($s->endsWith("ld")); // true
```

### `indexOf`

返回子串首次出现的字符下标，找不到返回 `null`

- 参数:
- - `string $sub` 子串
- 返回值: `?int`

```php
$s = "hello world";
println($s->indexOf("o")); // 4
println($s->indexOf("z")); // null
```

### `lastIndexOf`

返回子串最后出现的字符下标，找不到返回 `null`

- 参数:
- - `string $sub` 子串
- 返回值: `?int`

```php
$s = "hello world";
println($s->lastIndexOf("o")); // 7
println($s->lastIndexOf("z")); // null
```

> `indexOf` 返回 `?int` 而不是 `-1`：找不到是正常情况，用可空类型强制调用方处理。

### `substr`

按字符截取，零拷贝视图

- 参数:
- - `int $start` 起始下标
- - `int $len` 长度
- 返回值: `string`

```php
$s = "hello你好";
println($s->substr(5, 6)); // o你
```

### `substrBytes`

按字节截取

- 参数:
- - `int $start` 起始下标
- - `int $len` 长度
- 返回值: `string`

```php
$s = "hello world";
println($s->substrBytes(6, 7)); // wo
```

### `slice`

按字符截取，`end` 不含，`null` 到末尾

- 参数:
- - `int $start` 起始下标
- - `?int $end` 结束下标
- 返回值: `string`

```php
$s = "hello world";
println($s->slice(0, 5)); // hello
println($s->slice(6));    // world
```

### `split`

按分隔符拆分

- 参数:
- - `string $sep` 分隔符
- 返回值: `string[]`

```php
$s = "a,b,c";
$parts = $s->split(",");        // ["a", "b", "c"]
```

### `chars`

拆成单字符数组

- 参数:
- - 无
- 返回值: `string[]`

```php
$s = "abc";
$chars = $s->chars();           // ["a", "b", "c"]
```

### `lines`

按 `\n` 拆行，保留原有换行符

- 参数:
- - 无
- 返回值: `string[]`
  
```php
$s = "a\nb\nc";
$lines = $s->lines();           // ["a\n", "b\n", "c"]
```

### `trim`

去除首尾空白

- 参数:
- - 无
- 返回值: `string`

```php
$s = "  hi  ";
println($s->trim()); // "hi"
```

### `trimStart` / `trimEnd`

单侧去除

- 参数:
- - 无
- 返回值: `string`

```php
$s = "  hi  ";
println($s->trimStart()); // "hi  "
println($s->trimEnd());   // "  hi"
```

### `toUpper` / `toLower`

转大写 / 小写

- 参数:
- - 无
- 返回值: `string`
  
```php
$s = "abc";
println($s->toUpper()); // "ABC"
$a = "ABC";
println($a->toLower()); // "abc"
```

### `replace`

全部替换，返回新串

- 参数:
- - `string $from` 被替换子串
- - `string $to` 替换为
- 返回值: `string`

```php
$s = "a-b-c";
println($s->replace("-", "_")); // "a_b_c"
```

### `repeat`

重复 n 次

- 参数:
- - `int $n` 次数
- 返回值: `string`

```php
$s = "a";
println($s->repeat(3)); // "aaa"
```

### `padStart` / `padEnd`

左侧 / 右侧填充

- 参数:
- - `int $len` 目标长度
- - `string $pad` 填充内容
- 返回值: `string`

```php
$s = "7";
println($s->padStart(3, "0")); // "007"
$a = "a";
println($a->padEnd(3, "b"));   // "abb"
```

> **`toUpper()` / `toLower()` 只处理 ASCII。** Unicode 大小写映射涉及多对一（如 `ß` → `SS`）和语言差异（土耳其语的 `i`），会改变字符串长度，与「零拷贝视图」的假设冲突。需要时使用标准库的 Unicode 版本。

### 与数组的互转

```php
$arr = ["a", "b", "c"];
$s = $arr->join(",");        // "a,b,c"

$chars = "abc"->chars();     // ["a", "b", "c"]
```

### 性能提示

| 操作                       | 复杂度 | 说明                         |
| :------------------------- | :----- | :--------------------------- |
| `length()`                 | O(1)   | 字节数，直接读字段           |
| `charLength()`             | O(n)   | 需扫描 UTF-8                 |
| `$s[i]` / `charAt(i)`      | O(n)   | 需定位字符边界               |
| `substr()`                 | O(n)   | 需定位字符边界，但不复制内容 |
| `substrBytes()`            | O(1)   | 只调整偏移与长度             |
| `contains()` / `indexOf()` | O(n·m) | 朴素子串匹配                 |
| `+` 拼接                   | O(n+m) | **分配新缓冲并复制**         |

> 循环内大量拼接请使用 `StringBuilder`，见 [不可变性](#不可变性)。