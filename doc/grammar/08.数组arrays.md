# 数组(arrays)

## 数组声明

数组是同类型元素的集合

- 数组是动态的，可以自动增长或缩小
- 数组中的元素必须是同类型的
- 数组索引从 0 开始
- **数组是引用类型**：赋值和传参共享同一份数据，需要副本时用 `clone()`

```php
// 简单声明
$nums = [10, 20, 30]; // 自动推断类型为 array<int>
println($nums[0]); // 10
$nums[1] = 5; // 修改元素
println($nums); // [10, 5, 30]

// 显式类型声明
$strs:string[] = ["hello", "world"];
var $floats:float[] = [1.1, 2.2, 3.3];
```

## 数组初始化

```php
// 空数组
$empty:int[]; // 声明一个空数组
println($empty->length()); // 0

// 指定长度和初始值
$arr:int[]{"length" => 5, "initial" => -1};
println($arr); // [-1, -1, -1, -1, -1]

// 默认使用索引作为初始值
$count:int[]{"length" => 4};
println($count); // [0, 1, 2, 3]

// 指定容量(预分配内存)
$arr_with_cap:int[]{"capacity" => 1000};
println($arr_with_cap->length()); // 0
println($arr_with_cap->capacity()); // 1000
```

## 添加元素

```php
$nums = [10, 20, 30];
$nums[] = 4;            // 追加单个元素到末尾
$nums->pushAll([6, 7]); // 追加一组元素
println($nums); // [10, 20, 30, 4, 6, 7]
```

## 数组字段

```php
$nums = [1, 2, 3];
println($nums->length()); // 元素数量: 3
println($nums->capacity()); // 容量: 3

$nums[] = 4;

println($nums->length()); // 元素数量: 4
println($nums->capacity()); // 容量: 6 （容量自动增长）
```

## 多维数组

```php
$matrix = [
    [1, 2, 3],
    [4, 5, 6],
    [7, 8, 9]
];
println($matrix[1][2]); // 6

// 初始化二维数组
$grid = int[][]{"length" => 3, "initial" => int[]{"length" => 3, "initial" => 0}};
$grid[1][1] = 5;
println($grid); // [[0, 0, 0], [0, 5, 0], [0, 0, 0]]
```

## 引用语义与 `clone`

**数组是引用类型。** 赋值不会复制数组，两个变量指向同一份数据；通过任一变量修改，另一方都可见。

```php
$a = [1, 2, 3];
$b = $a;          // b 与 a 指向同一个数组
$b[0] = 99;
println($a[0]);   // 99  —— a 也被改了
```

需要独立副本时必须显式复制：

```php
$a = [1, 2, 3];
$b = $a->clone();  // 深拷贝，b 是独立数组
$b[0] = 99;
println($a[0]);    // 1  —— a 不受影响
```

### `clone` 的复制深度

| 元素类型 | `clone` 行为 |
| :--- | :--- |
| 基本类型（`int`、`string`、`bool`、浮点） | 复制值 |
| 字符串 | 复制引用（字符串本身不可变，无需深拷贝） |
| 对象 | **复制引用**，两个数组仍共享同一对象 |
| 嵌套数组 | **深拷贝**，逐层复制 |

```php
class Dog { public $name: string = "旺财"; }

$a = [new Dog()];
$b = $a->clone();      // 数组是新的，但元素仍指向同一个 Dog
$b[0]->name = "小黑";
println($a[0]->name);  // 小黑 —— 对象被共享
```

> 一句话：**`clone` 深拷贝数组结构本身，不深拷贝其中的对象。** 对象要保持独立，需要对其逐个 `->clone()`。

### 多变量共享的成本

赋值只增加一次引用计数，不分配也不复制，所以给数组起别名几乎零成本；真正昂贵的是 `clone()` 和首次扩容。

## 参数传递

```php
function printArray($arr: int[]) {
    println($arr);
}

printArray([1, 2, 3]); // [1, 2, 3]
```

参数传递同样是**引用传递**：函数内修改数组，调用方的数组也会改变。

```php
function addOne($arr: int[]) {
    $arr[] = 1;
}

$nums = [10, 20];
addOne($nums);
println($nums->length());   // 3
```

若希望函数不修改原数组，在函数内 `clone`，或在调用处传入副本：

```php
function safeDo($arr: int[]) {
    $local = $arr->clone();
    $local[] = 1;           // 只改副本
}

safeDo($nums);              // $nums 不变
```

## 边界与越界

数组下标从 `0` 开始，合法区间为 `0 <= i < length()`。**只要下标越界，无论读还是写，一律 panic。**

```php
$nums = [10, 20, 30];   // length() == 3

println($nums[0]);      // 10   合法
println($nums[2]);      // 30   合法
println($nums[3]);      // panic: index out of bounds
println($nums[-1]);     // panic: index out of bounds

$nums[3] = 40;          // panic: index out of bounds
```

### 为什么是 panic 而不是返回零值

| 方案 | 后果 |
| :--- | :--- |
| 返回类型零值 | 越界与「元素本来就是 `0`」无法区分，错误被吞掉，bug 潜伏到很晚才暴露 |
| 返回 `?T` | 每次取值都要判空，业务代码被空值检查淹没，且与 `$nums[i] = v` 写语义不对称 |
| **panic（当前选择）** | **错误立即暴露在出错的语句上**，堆栈直接指向越界点，不会被后续逻辑掩盖 |

选择 panic 的核心理由：数组下标越界是**编程错误**，不是**可恢复的业务状态**。编程错误应当立即终止，而不是转成一个返回值让调用方自行判断。这与语言「内存安全」的目标一致——越界绝不读写相邻内存。

### 安全取值：`get` 与 `or`

下标访问 `$arr[i]` 越界会 panic，这是刻意的。如果业务上「取不到」是正常情况，应改用 `get`，它返回 `?T`：

| 写法 | 返回类型 | 越界时 |
| :--- | :--- | :--- |
| `$arr[i]` | `T` | **panic** |
| `$arr->get(i)` | `?T` | 返回 `null` |
| `$arr->get(i) or { v }` | `T` | 得到 `v` |
| `$arr->get(i) or { error("越界了") }` | `T` | panic，带自定义信息 |

```php
$arr = [10, 20, 30];

println($arr[10]);                    // panic: index out of bounds
println($arr->get(10));               // null
$v = $arr->get(10) or { -1 };         // -1
$w = $arr->get(10) or { error("越界了") };  // panic: 越界了
```

> 关键区分：`$arr[i]` 是**断言**「这里一定存在第 i 个元素」，写错就崩；`$arr->get(i)` 是**询问**「如果有就给我」，返回 `?T` 强制处理。`or` 块的作用是把 `?T` 显式折回 `T`。完整规则见 [错误处理](15.错误处理error-handling.md)。

### 负下标

TPHP **不支持**从末尾倒数的负下标（如 PHP 的 `$arr[-1]`）。负值一律 panic，需要末尾元素时用 `$arr[$arr->length() - 1]`。

### 其他 panic 场景

| 操作 | 行为 |
| :--- | :--- |
| `$arr[i]`，`i` 越界 | panic |
| `$arr[i] = v`，`i` 越界 | panic（**不会**自动扩容到 `i`） |
| `$arr[] = v` | 合法，追加到末尾，等价于 `$arr[$arr->length()] = v` |
| 多维数组任一维越界 | panic |
| 对空数组取 `$arr[0]` | panic |

## 数组方法

数组方法通过 `->` 调用。所有**返回新数组**的方法都不修改原数组（数组是引用类型，这点要特别注意）。

### 长度与容量

### `length`

返回数组的元素个数。

- 参数:
- - 无
- 返回值: `int` 元素个数

```php
$nums = [1, 2, 3];
println($nums->length()); // 3
```

### `capacity`

返回数组已分配的容量。

- 参数:
- - 无
- 返回值: `int` 已分配的容量

```php
$nums = [1, 2, 3];
println($nums->capacity()); // 3

$nums[] = 4;
println($nums->capacity()); // 6  —— 容量按倍增长
```

### `isEmpty`

判断数组是否为空。

- 参数:
- - 无
- 返回值: `bool`

```php
$empty:int[];
println($empty->isEmpty()); // true
```

### `reserve`

预分配容量，避免多次扩容。

- 参数:
- - `int $n` 预分配的容量
- 返回值: `void`

```php
$nums:int[];
$nums->reserve(100);
println($nums->length());   // 0
println($nums->capacity()); // 100
```

### 增删改

### `push`

向数组末尾追加**一个**元素，原地修改数组。

- 参数:
- - `T $v` 追加的元素
- 返回值: `void`

```php
$nums = [1, 2, 3];
$nums->push(4);   // [1, 2, 3, 4]
```

> `push` 与 `pushAll` 都是**原地修改**，不返回新数组；需要新数组时用 [`concat`](#concat)。
> 二者不合并成可变参数 `push(T ...$v)`，原因有三：可变参数无法接收**现成的数组**，`push($other)` 会编译失败；`push()` 空调用会静默通过；每次调用还要先构造一个临时数组。

### `pushAll`

向数组末尾追加**一组**元素，原地修改数组。

- 参数:
- - `T[] $vs` 追加的数组
- 返回值: `void`

```php
$nums = [1, 2, 3];
$nums->pushAll([4, 5]);   // [1, 2, 3, 4, 5]
```

### `pop`

移除并返回末尾元素。

- 参数:
- - 无
- 返回值: `?T` 空数组返回 `null`

```php
$nums = [1, 2, 3];
println($nums->pop()); // 3  —— 数组变为 [1, 2]

$empty:int[];
println($empty->pop()); // null
```

### `insert`

在指定下标处插入元素。

- 参数:
- - `int $i` 插入位置
- - `T $v` 插入的元素
- 返回值: `void` `$i` 越界 panic

```php
$nums = [1, 2, 3];
$nums->insert(1, 9); // [1, 9, 2, 3]
```

### `removeAt`

移除并返回指定下标的元素。

- 参数:
- - `int $i` 待移除的下标
- 返回值: `T` 越界 panic

```php
$nums = [9, 2, 3];
println($nums->removeAt(0)); // 9  —— 数组变为 [2, 3]
```

> `pop()` 返回 `?T` 而非 `T`：空数组时没有元素可取，这是正常状态，用可空类型表达。`removeAt` 则不同——传了越界下标属于编程错误，故 panic。

### `clear`

清空数组，容量保留。

- 参数:
- - 无
- 返回值: `void`

```php
$nums = [1, 2, 3];
$nums->clear();
println($nums->length());   // 0
println($nums->capacity()); // 3  —— 容量保留
```

### 查找

### `get`

安全取值，越界返回 `null`。

- 参数:
- - `int $i` 下标
- 返回值: `?T`

```php
$nums = [10, 20, 30];
println($nums->get(1));  // 20
println($nums->get(10)); // null
```

### `indexOf`

返回元素首次出现的下标，不存在返回 `null`。

- 参数:
- - `T $v` 要查找的元素
- 返回值: `?int`

```php
$nums = [10, 20, 30];
println($nums->indexOf(20)); // 1
println($nums->indexOf(99)); // null
```

### `lastIndexOf`

返回元素最后出现的下标，不存在返回 `null`。

- 参数:
- - `T $v` 要查找的元素
- 返回值: `?int`

```php
$nums = [1, 2, 1];
println($nums->lastIndexOf(1)); // 2
```

### `contains`

判断数组是否包含指定元素，等价于 `$v in $arr`。

- 参数:
- - `T $v` 要判断的元素
- 返回值: `bool`

```php
$nums = [10, 20, 30];
println($nums->contains(30)); // true
```

### `count`

返回元素出现的次数。

- 参数:
- - `T $v` 要统计的元素
- 返回值: `int`

```php
$nums = [1, 1, 2];
println($nums->count(1)); // 2
```

### 变换（返回新数组）

> 以下方法都**不修改原数组**，而是返回一个新数组。

### `map`

逐元素映射。

- 参数:
- - `fn(T): U $f` 映射函数
- 返回值: `U[]`

```php
$nums = [1, 2, 3];
$doubled = $nums->map(fn($n: int): int => $n * 2); // [2, 4, 6]
```

### `filter`

保留满足条件的元素。

- 参数:
- - `fn(T): bool $f` 判定函数
- 返回值: `T[]`

```php
$nums = [1, 2, 3, 4, 5];
$evens = $nums->filter(fn($n: int): bool => $n % 2 == 0); // [2, 4]
```

### `slice`

截取一段，`end` 不含。

- 参数:
- - `int $start` 起始下标
- - `?int $end` 结束下标，`null` 表示到末尾
- 返回值: `T[]`

```php
$nums = [1, 2, 3, 4, 5];
$head = $nums->slice(0, 2);    // [1, 2]
$tail = $nums->slice(2, null); // [3, 4, 5]
```

### `concat`

拼接成新数组。

- 参数:
- - `T[] $other` 待拼接的数组
- 返回值: `T[]`

```php
$a = [1, 2];
$b = $a->concat([3, 4]); // [1, 2, 3, 4]

println($a); // [1, 2]  —— 原数组不变
```

> **数组不使用 `+` 拼接**。`[1, 2] + [3, 4]` 是编译错误：PHP 中数组 `+` 是**并集**（键冲突时右侧被丢弃），同名运算符语义反转会静默产出错误结果；而且数组拼接是 O(n+m) 的拷贝，把它藏进运算符与「代价写在调用点」的原则冲突。拼接请显式写 `concat`（返回新数组）或 `pushAll`（原地追加）。

### `reverse`

反转为新数组。

- 参数:
- - 无
- 返回值: `T[]`

```php
$nums = [1, 2, 3];
$rev = $nums->reverse(); // [3, 2, 1]
```

### `sort`

排序，元素需可比较。

- 参数:
- - 无
- 返回值: `T[]`

```php
$nums = [3, 1, 2];
$sorted = $nums->sort(); // [1, 2, 3]
```

### `sortBy`

按 key 排序。

- 参数:
- - `fn(T): int $key` 提取排序键的函数
- 返回值: `T[]`

```php
$words = ["ccc", "a", "bb"];
$sorted = $words->sortBy(fn($s: string): int => $s->length()); // ["a", "bb", "ccc"]
```

### `join`

用分隔符连接成字符串。

- 参数:
- - `string $sep` 分隔符
- 返回值: `string`

```php
$nums = [1, 2, 3];
$joined = $nums->join("-"); // "1-2-3"
```

### 聚合

### `sum`

求和。

- 参数:
- - 无
- 返回值: `T` 空数组返回 `0`

```php
$nums = [1, 2, 3, 4, 5];
println($nums->sum()); // 15

$empty:int[];
println($empty->sum()); // 0
```

### `min` / `max`

返回最小 / 最大值。

- 参数:
- - 无
- 返回值: `?T` 空数组返回 `null`

```php
$nums = [1, 2, 3, 4, 5];
println($nums->min()); // 1
println($nums->max()); // 5

$empty:int[];
println($empty->max()); // null
```

### `reduce`

归约。

- 参数:
- - `fn(U, T): U $f` 归约函数，依次接收「累计值, 当前元素」
- - `U $init` 初始值
- 返回值: `U` 空数组返回 `$init`

```php
$nums = [1, 2, 3, 4, 5];
println($nums->reduce(fn($acc: int, $n: int): int => $acc + $n, 0)); // 15
```

### `any`

是否存在满足条件的元素。

- 参数:
- - `fn(T): bool $f` 判定函数
- 返回值: `bool` 空数组返回 `false`

```php
$nums = [1, 2, 3, 4, 5];
println($nums->any(fn($n: int): bool => $n > 4)); // true
```

### `all`

是否全部满足条件。

- 参数:
- - `fn(T): bool $f` 判定函数
- 返回值: `bool` 空数组返回 `true`（空集定义）

```php
$nums = [1, 2, 3, 4, 5];
println($nums->all(fn($n: int): bool => $n > 0)); // true
```

### `find`

返回首个满足条件的元素。

- 参数:
- - `fn(T): bool $f` 判定函数
- 返回值: `?T` 找不到返回 `null`

```php
$nums = [1, 2, 3, 4, 5];
println($nums->find(fn($n: int): bool => $n > 2)); // 3
println($nums->find(fn($n: int): bool => $n > 9)); // null
```

### `findIndex`

返回首个满足条件的下标。

- 参数:
- - `fn(T): bool $f` 判定函数
- 返回值: `?int` 找不到返回 `null`

```php
$nums = [1, 2, 3, 4, 5];
println($nums->findIndex(fn($n: int): bool => $n > 2)); // 2
```

### 复制

### `clone`

深拷贝数组结构，元素为对象时仍共享同一对象。

- 参数:
- - 无
- 返回值: `T[]`

```php
$a = [1, 2, 3];
$b = $a->clone();
$b[0] = 99;

println($a[0]); // 1  —— 原数组不变
```

### 空数组的返回值汇总

| 方法 | 空数组时 |
| :--- | :--- |
| `length()` / `capacity()` | `0` |
| `isEmpty()` | `true` |
| `pop()` | `null` |
| `get(i)` | `null` |
| `min()` / `max()` / `find()` | `null` |
| `sum()` | `0` |
| `any(f)` | `false` |
| `all(f)` | `true`（空集定义） |
| `reduce(f, init)` | `init` |


## 数组与内存

> **实现说明**：`capacity` 表示已预分配但尚未使用的容量。数组按倍增长策略扩容，因此 `length 3` 追加一个元素后容量会涨到 `6`。

> #### 主要事项
> - 数组是动态的，可以自动增长或缩小
> - 数组中的元素必须是同类型的
> - 数组索引从 0 开始
