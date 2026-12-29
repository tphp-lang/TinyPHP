# 结构体(struct)

`struct` 是**值语义**的复合类型。它表达「一组相关的数据」，是 C 的 `struct` 在 TPHP 中的对应物。

`struct` 与 `class`、`interface`、`enum` 并列为四种类型声明。

## 为什么需要 struct

当前所有复合类型都是 `class`（引用语义 + 堆分配 + 虚表 + 引用计数）。用它表达纯数据有两个问题：

**内存开销**。一个 16 字节的坐标点，实际占用约 48 字节（引用计数头 + 虚表指针 + 数据 + 分配器开销）。

**数组局部性丢失**。`class` 数组是指针数组，每个元素单独分配：

| | `class` 数组 | `struct` 数组 |
| :--- | :--- | :--- |
| 分配次数 | 每个元素一次 `malloc` | 整个数组一次 |
| 内存布局 | 分散的指针 | **连续内存块** |
| 遍历 | 指针追逐，缓存缺失 | 顺序扫描，预取友好 |

对于「编译到 C」的语言，**连续内存布局是它相对解释型语言的主要优势之一**。

## 与 class 的对比

| 特性 | `class` | `struct` |
| :--- | :--- | :--- |
| 语义 | 引用语义 | **值语义** |
| 赋值 | 共享同一对象 | **复制** |
| 内存位置 | 堆 | **栈或内联** |
| 虚表 | 有 | **无**（方法静态派发） |
| 引用计数 | 有 | **无** |
| 方法 | 有 | **有**（静态派发） |
| 构造函数 | 有 | **有** |
| 继承 | 单继承 | **不支持** |
| 实现接口 | 支持 | **支持**（装箱） |
| 默认值 | 无（必须初始化） | **字段默认值，无默认值取零值** |
| 能否为 `null` | 能（`?Dog`） | 能（`?Point`，内联 tag） |
| 成员访问 | `->` | `->` |

一句话：**`class` 表达「有身份的对象」，`struct` 表达「一组值」。**

## 声明

```php
struct Point {
    public $x: f64;
    public $y: f64;

    public function __construct($x: f64, $y: f64) {
        $this->x = $x;
        $this->y = $y;
    }

    public function lengthSquared(): f64 {
        return $this->x * $this->x + $this->y * $this->y;
    }
}
```

### 成员规则

| 成员 | 是否允许 | 说明 |
| :--- | :--- | :--- |
| 字段 | 允许 | 必须有类型，可省略默认值 |
| 方法 | 允许 | **静态派发**，无虚表 |
| 构造函数 `__construct` | 允许 | 可用 `new Point(...)` 或字面量 |
| 析构函数 `__destruct` | **禁止** | struct 无引用计数，离开作用域即销毁 |
| 静态方法与常量 | 允许 | 属于类型本体 |
| 继承 `extends` | **禁止** | 值类型不参与继承层次，用字段嵌套代替 |
| 实现 `implements` | 允许 | 赋值给接口变量时装箱，见「实现接口」 |
| 字段可见性 | `public` / `private` / `protected` | 与 class 一致 |

### 默认值与零值

与 `class` 不同，**struct 天然有零值**；字段也可以写默认值（标量字面量、`null` 或数组字面量）：

```php
struct Point {
    public $x: f64;                  // 零值 0.0
    public $y: f64;
    public $label: string = "p";     // 字段默认值
    public $ids: int[] = [1, 2];     // 数组字面量默认值（元素须为字面量）
}

$p:Point;               // 合法：x/y 零值，label 取默认值 "p" → {0.0, 0.0, "p"}
$q = Point{x: 1.0};     // 省略的字段同样取默认值（label = "p"，y = 0.0）
```

**初始化规则「默认值优先、零值兜底」**，四条路径一致：

| 路径 | 写法 |
| :--- | :--- |
| 声明零值 | `$p:Point;` |
| 字面量省略字段 | `Point{x: 1.0}` |
| 构造器打底 | `new Point(...)`（默认值先写入，再执行 `__construct`） |
| 兜底 return / JSON 缺字段 | `!T` 兜底返回、`Json::decode` 缺字段 |

无默认值的字段按类型零值初始化（`0` / `0.0` / `false` / `""` / 空数组）。

这让 struct 可以像 `int` 一样声明即用。

## 方法：静态派发

struct 的方法**全部是静态派发**：编译器在编译期就能确定调用哪个函数，不需要虚表。

```php
$p = Point(3.0, 4.0);
println($p->length());    // 5.0
```

编译后等价于：

```c
double point_length(Point *self);
point_length(&p);
```

**运行期零开销** —— 方法只是语法糖，没有间接跳转。这也是 struct 与 class 在性能上的关键差异：class 的方法调用需要查虚表，struct 不需要。

### 打印与 `dump()`

`struct` 与 `class` 的打印规则一致：`println($p)` 只输出类型名 `Point`，`$p->dump()` 输出字段。

```php
$p = Point(1.0, 2.0);
println($p);          // Point
println($p->dump());  // Point{x: 1.0, y: 2.0}
```

与 `class` 的唯一差异：**struct 不含引用环（不允许递归包含自身），因此 `dump()` 始终完整展开，不受深度限制**。格式规则见 [类与对象 § 对象的字符串表示](12.类&对象class.md#对象的字符串表示)。

## 实现接口

struct 可以 `implements` 接口：

```php
interface Shape {
    public function area(): f64;
}

struct Rect implements Shape {
    public $w: f64;
    public $h: f64;

    public function area(): f64 {
        return $this->w * $this->h;
    }
}

function printArea($s: Shape): void {
    println($s->area());
}

printArea(Rect(2.0, 3.0));   // 6.0
```

### 装箱：赋值给接口变量时的代价

接口变量是**胖指针**（数据指针 + 虚表指针），需要数据在堆上。因此把 struct 赋给接口变量会触发**装箱**：

```php
$s:Shape = Rect(2.0, 3.0);   // 装箱：把 Rect 复制到堆上
```

| 场景 | 是否装箱 |
| :--- | :--- |
| struct 变量直接调用方法 | **否**，栈上直接调用 |
| struct 作为 struct 参数传递 | **否**，按值复制 |
| struct 赋给接口类型变量/参数 | **是**，堆分配一份副本 |
| struct 存入接口数组 | **是** |

> **装箱是有意付出的代价**：值语义在类型边界内保持连续布局，只有跨到接口（引用世界）时才需要堆分配。这与 Swift 的 `any Protocol`、C# 的接口装箱行为一致。

### 通过接口访问时仍用 `->`

装箱后得到的是接口胖指针，属于**引用语义**，但访问符不变：

```php
$s:Shape = Rect(2.0, 3.0);
println($s->area());    // 走虚表，动态派发
```

> 同一个 struct，直接调用用 `->`（静态派发），通过接口调用也用 `->`（动态派发）。**符号相同，派发方式不同** —— 与 class 的情况完全一致，不需要额外记忆。

## 构造

三种方式：

**方式一：零值**

```php
$p:Point;               // {0.0, 0.0}
$p->x = 1.0;
```

**方式二：构造函数**

```php
$p = Point(1.0, 2.0);
$q = new Point(1.0, 2.0);      // 等价
```

**方式三：字面量**

```php
$p = Point{x: 1.0, y: 2.0};
$q = Point{1.0, 2.0};          // 位置形式
```

| 形式 | 适用 |
| :--- | :--- |
| `Point(1.0, 2.0)` | 有构造函数时，最简洁 |
| `Point{x: 1.0}` | 无构造函数，或需要按名指定 |
| `$p:Point;` | 零值 / 字段默认值即可 |

> `new Point(...)` 与 `Point(...)` 等价。`new` 作用于 struct 时只表示「构造」，不表示堆分配 —— struct 的内存始终在栈或内联位置。

## 值语义

赋值、传参、返回、数组元素存储，**全部是复制**：

```php
$a = Point(1.0, 2.0);
$b = $a;              // 复制
$b->x = 99.0;

println($a->x);       // 1.0
```

### 字段含引用类型时的复制深度

| 字段类型 | 复制行为 |
| :--- | :--- |
| 基本类型（`int` / `f64` / `bool`） | 复制值 |
| 另一个 `struct` | **递归复制值** |
| `string` | 复制引用（不可变，无需深拷贝） |
| 数组 | **复制引用**（数组是引用类型） |
| `class` 对象 | **复制引用**（共享同一对象） |

```php
struct Box {
    public $n: int;
    public $items: int[];
}

$a = Box{n: 1, items: [1, 2, 3]};
$b = $a;
$b->n = 99;              // 不影响 a
$b->items[0] = 99;       // **影响 a**（数组共享）
```

这是**浅拷贝**语义。需要完全独立时用 `clone()`：

```php
$b = $a->clone();        // 深拷贝，数组也被复制
```

**为什么浅拷贝**：深拷贝会让 `$b = $a` 的代价取决于运行时数据，与「性能可预测」冲突。浅拷贝的成本固定为字段大小之和，与 C 一致。

## 递归限制

struct **不能按值包含自身**（直接或间接）：

```php
struct Node {
    public $next: Node;      // Error: 无限大小
}

struct A { public $b: B; }
struct B { public $a: A; }   // Error: 间接递归
```

**可空形式同样受限**：`?T` 对 struct 采用**内联 tag**（`{ bool has; T v; }`），不引入指针，因此仍然无限大小：

```php
struct Node {
    public $value: int;
    public $next: ?Node;     // Error: 仍然无限大小
}
```

需要链表、树等递归结构时，用 `class`：

```php
class Node {
    public $value: int = 0;
    public $next: ?Node;     // 合法，class 是引用，next 只是指针
}
```

> 这是刻意的分工：**struct 表达扁平数据，class 表达图结构**。若允许 struct 递归，就必须让 `?T` 退化成指针，那会破坏「struct 始终内联、无隐藏分配」的核心性质。

## struct 数组

`Point[]` 是**连续的值数组**，这是 struct 的核心价值：

```php
$points:Point[];
$points[] = Point(1.0, 2.0);
$points[] = Point(3.0, 4.0);

for ($points as $p) {
    println($p->x);         // p 是副本
}
```

| 特性 | 说明 |
| :--- | :--- |
| 内存布局 | `sizeof(Point) × length`，连续 |
| 遍历 | 顺序访问，缓存友好 |
| `for` 循环变量 | **每次是副本**，修改不影响数组 |
| `$arr[i]->x = 1` | 直接改数组内的值 |

```php
// for 循环中修改不生效
for ($points as $p) {
    $p->x = 0.0;            // 只改了副本
}

// 要修改需按下标
for (0..$points->length() - 1 as $i) {
    $points[$i]->x = 0.0;   // 真正修改
}
```

**字段级引用计数**：元素含堆字段（string / 数组 / 含堆字段的嵌套 struct）时，数组经
`elem_ref/elem_dtor` 钩子逐元素管理字段引用——push/insert 按借用语义补 incref，
覆盖写释放旧值，pop/removeAt 所有权随元素移出，数组销毁逐元素 unref。
`foreach` / `map` / `filter` / `sortBy` / `clone` / `pushAll` 对 struct 元素同样可用。

## 与引用参数配合

`&` 用于避免复制大 struct：

```php
function normalize(&$p: Point): void {
    $len = $p->length();
    $p->x = $p->x / $len;
    $p->y = $p->y / $len;
}
```

| 传参方式 | 行为 | 适用 |
| :--- | :--- | :--- |
| `Point $p` | 复制整个 struct | 小 struct（≤ 16 字节） |
| `&$p: Point` | 不复制，可修改 | 大 struct，或需要修改 |

> 经验值：struct 超过 16–24 字节时，按值传递的复制成本超过指针间接成本，应改用 `&`。

## 命名空间中的 struct

struct 与 class、interface、enum 一样属于**类型**，遵循相同的命名空间规则：

```php
namespace Geometry;

struct Point {
    public $x: f64;
    public $y: f64;
}
```

### 导入与使用

```php
use Geometry\Point;

function main(): void {
    $p = Point(1.0, 2.0);
    println($p->x);
}
```

| 场景 | 写法 |
| :--- | :--- |
| 导入单个 | `use Geometry\Point;` |
| 全名使用 | `new Geometry\Point(1.0, 2.0)` |
| 别名 | `use Geometry\Point as P;` |

### 跨文件的布局可见性

`struct` 的大小与字段偏移必须在**编译期**确定。因此编译单元之间需要共享完整定义：

| 文件 | 内容 |
| :--- | :--- |
| `Geometry/Point.tp` | `struct Point { ... }` 定义 |
| `main.tp` | `use Geometry\Point;` 导入 |

> 编译器把 struct 定义写入对应的头文件，其他编译单元包含它即可获得完整布局。这与 C 处理 struct 的方式一致。

**约束：struct 不能只写前向声明**。不存在「只有字段名、没有完整定义」的写法 —— 用到 `Point` 就必须能看到完整定义。

### 与目录映射

沿用 [命名空间](10.命名空间namespace.md) 的规则：

```php
myproject/
├── Geometry/
│   ├── Point.tp        // namespace Geometry;
│   └── Rect.tp
└── main.tp
```

## 匿名结构体

### 问题：类型标识

TPHP 采用**名义类型**（nominal typing）：类型由名字决定，不看结构。

```php
class A { public $x: int = 0; }
class B { public $x: int = 0; }

function f($a: A): void { }
f(new B());        // Error: B 不是 A
```

匿名结构体没有名字，只能靠**结构**判断类型，这就引入了第二套类型规则：

```php
$p = struct { public $x: int; }{1};
$q = struct { public $x: int; }{2};
// p 和 q 是同一类型吗？
```

| 判定方式 | 后果 |
| :--- | :--- |
| **结构相同即同类型**（Go 风格） | 引入结构化类型，与名义类型并存，规则翻倍 |
| **每次出现都是新类型** | 匿名结构体无法跨函数传递，失去意义 |

### 推荐：v1 不引入

| 理由 | 说明 |
| :--- | :--- |
| 与名义类型冲突 | 需要引入结构等价判定，规则复杂度显著上升 |
| 有替代方案 | 命名 struct 只多一行声明，清晰度反而更高 |
| 跨文件困难 | 匿名类型无法出现在函数签名中（调用方看不见定义） |

临时数据应定义一个小 struct：

```php
struct Pair {
    public $first: int;
    public $second: int;
}
```

> 若后续确实需要，建议采用「每次声明即新类型」而非结构等价，以保持名义类型体系的一致性。但那样匿名结构体只能在同一函数内使用，实用性有限。

## 完整示例

```php
interface Shape {
    public function area(): f64;
}

struct Rect implements Shape {
    public $w: f64;
    public $h: f64;

    public function __construct($w: f64, $h: f64) {
        $this->w = $w;
        $this->h = $h;
    }

    public function area(): f64 {
        return $this->w * $this->h;
    }
}

function printArea($s: Shape): void {
    println($s->area());
}

function main(): void {
    $r = Rect(2.0, 3.0);

    println($r->area());      // 6.0  静态派发，无装箱
    printArea($r);            // 6.0  装箱一次

    $shapes:Shape[];
    $shapes[] = Rect(1.0, 1.0);
    $shapes[] = Rect(4.0, 5.0);
    for ($shapes as $s) {
        println($s->area());  // 动态派发
    }
}
```

## 设计决策总表

| 事项 | 决定 | 理由 |
| :--- | :--- | :--- |
| 语义 | **值语义**（赋值复制） | 与 C 一致，成本可预测 |
| 内存 | **栈或内联**，无堆分配 | 连续布局是核心价值 |
| 方法 | **允许**，静态派发 | 零运行期开销 |
| 继承 | **禁止** | 引入继承就要引入虚表，破坏值类型性质 |
| 实现接口 | **允许**，赋值时装箱 | 行为与 C# 接口、Swift `any Protocol` 一致 |
| 递归包含 | **禁止**（含 `?T` 形式） | 否则无限大小 |
| 复制深度 | **浅拷贝** | 成本固定为字段大小之和 |
| `?Struct` 表示 | **内联 tag** | 保住连续布局，不隐式堆分配 |
| 匿名结构体 | **v1 不支持** | 与名义类型体系冲突 |
| 成员访问符 | **`->`** | 与 class、接口访问统一 |
| 构造成本 | **零值 / 构造函数 / 字面量** | 三种方式覆盖不同场景 |

## 为什么访问符用 `->` 而不是 `.`

`.` 是可行的（Go、Rust、Swift、C# 都用 `.`），且有一个真实好处：**让值语义与引用语义在调用点可见**。

但它与 interface 组合时会产生不一致：

```php
$r = Rect(2.0, 3.0);
println($r->area());      // 直接调用用 ->（静态派发）

$s:Shape = $r;
println($s->area());      // 通过接口用 ->（动态派发）
```

两者符号一致，但派发方式不同。若改用 `.`，就变成同一个 struct 在不同位置用两种符号：

| 方案 | 优点 | 缺点 |
| :--- | :--- | :--- |
| **统一 `->`（采纳）** | 规则单一；class ↔ struct 重构无需改访问符 | 失去「值/引用」的视觉信号 |
| `.` 用于 struct | 语义信号清晰 | 与接口访问不一致；重构成本高 |

PHP 本身用 `->`，统一 `->` 也符合「语法形态借鉴 PHP」的定位。
