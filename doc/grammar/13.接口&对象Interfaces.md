# 接口&对象

使用 `interface` 声明纯契约类型：规定「实现类必须提供哪些方法、哪些属性」，**接口自身不持有任何状态**。类可以实现多个接口。

接口不存储数据，但可以**声明属性契约**——要求实现类必须提供某个属性，并可给出默认值。

## 语法概要

```php
interface InterfaceName {
    public const NAME: type = value;         // 常量（可被覆盖，类型须一致；const 可省）
    public $prop: type = default;            // 属性契约（可被覆盖，var 可省）
    public function method($arg: type): type; // 仅签名，以分号结尾，无方法体
    public static function create(): self;   // 可声明静态方法
}

class Impl extends ParentClass implements InterfaceName, OtherInterface {
    // 必须补全全部接口方法，且可见性为 public
}

function main(): void {
    $obj = new Impl();
    $obj instanceof InterfaceName;    // bool
    InterfaceName::NAME;              // 访问接口常量
}
```

书写顺序约束：`extends` 只能有一个且必须位于 `implements` 之前；`implements` 后可接多个接口，用 `,` 分隔。

## 接口类型的变量与参数

接口不能 `new`，但可以声明为变量类型或参数类型，指向任意实现类的实例。这是接口存在的意义——同一份代码处理不同的实现。

以 [完整示例](#完整示例) 中的 `InterfaceA` 为例，下面的规则都基于它展开。

### 隐式上转：实现类 → 接口

把实现类的实例赋给接口类型的变量或参数，**自动完成，无需转换**：

```php
$a:InterfaceA = new ImplA("A");   // 合法，隐式上转
say(new ImplB());                 // 合法
```

编译器会静态检查 `ImplA implements InterfaceA` 是否成立，不成立则编译报错：

```php
class Unrelated { }
say(new Unrelated());             // Error: Unrelated 未实现 InterfaceA
```

### 接口类型只能用接口声明的方法

通过接口类型访问时，**只认接口声明过的成员**，实现类额外的方法不可见：

```php
interface InterfaceA {
    public function hello(): void;
}

class ImplA implements InterfaceA {
    public function hello(): void { }
    public function extra(): void { }   // 接口之外的方法
}

function f($obj: InterfaceA): void {
    $obj->hello();   // 合法
    $obj->extra();   // Error: InterfaceA 未声明 extra
}
```

### 隐式下转不允许，需先 `instanceof` 收窄

接口类型不能直接当实现类用。需要访问实现类特有成员时，必须先用 `instanceof` 判断，判断通过后编译器自动收窄类型：

```php
function f($obj: InterfaceA): void {
    // $obj->extra();                  // Error

    if ($obj instanceof ImplA) {
        $obj->extra();                 // 合法：已收窄为 ImplA
    }
}
```

理由：接口可能有任意多个实现类，编译期无法确定实例的真实类型。强制 `instanceof` 保证类型安全，避免运行期拿到错误的方法表。

### 没有零值

接口类型没有默认值——不存在「不属于任何实现类的契约对象」：

```php
$a:InterfaceA;              // Error: 接口类型必须初始化
$a:?InterfaceA;             // 合法，默认为 null
$a:InterfaceA = new ImplA("A");   // 合法
```

需要「可能还没有对象」时用 `?InterfaceA`，配合判空或 `or` 兜底。详见 [可空类型](14.可空类型nullable.md)。

### 方法表如何选择

`say($objA)` 与 `say($objB)` 调用的是同一个 `say` 函数，但 `$obj->hello()` 分别执行 `ImplA::hello` 和 `ImplB::hello`。这是**运行期多态**：变量的静态类型是 `InterfaceA`，实际执行的方法由对象的真实类型决定。

> 一个直觉：接口类型决定了「能调用哪些方法」（编译期确定），对象的真实类型决定了「实际执行哪段代码」（运行期确定）。

## 接口属性

接口可以声明**属性契约**：规定实现类必须提供某个属性，并可给出默认值。接口本身**不存储**任何数据，属性的实际存储与初始化都在实现类里。

```php
interface Named {
    public $name: string = "unnamed";    // 属性契约，带默认值
    public $id: int;                     // 属性契约，无默认值
    public $tags: string[] = [];         // 属性契约可以是数组类型（默认值同为字面量规则）
}

class User implements Named {
    public $name: string = "unnamed";    // 可用接口默认值
    public $id: int = 0;
}
```

### 可被实现类覆盖

接口属性的默认值只是**建议值**，实现类可以声明同名属性并给出不同的默认值：

```php
interface Named {
    public $name: string = "unnamed";
}

class User implements Named {
    public $name: string = "guest";      // 覆盖默认值，合法
}

class Robot implements Named {
    // 不写，沿用接口的 "unnamed"
}

println((new User())->name);    // guest
println((new Robot())->name);   // unnamed
```

覆盖的约束：

| 约束 | 说明 |
| :--- | :--- |
| **类型必须相同** | 接口为 `string`，不能改成 `int` |
| 名称必须相同 | 否则是新增属性，不是覆盖 |
| 可见性必须为 `public` | 接口属性只能是 `public` |
| 不能删除 | 声明了就必须实现，不能省略 |
| 不能在接口中初始化对象类型 | 对象属性无默认值，表达式初始化留给实现类 |

### 统一规则：接口默认值都可覆盖

接口中的属性和常量遵循**同一条规则**：都是「接口给出的默认值」，实现类都可以覆盖，只有一条硬约束：

| | 属性 | 常量 |
| :--- | :--- | :--- |
| 能否覆盖 | 能 | 能 |
| 类型约束 | 必须相同 | 必须相同 |
| 接口名访问 | — | 恒为接口值 |

```php
interface Config {
    public $name: string = "default";   // 属性默认值
    public TIMEOUT = 30;               // 常量默认值
}

class FastConfig implements Config {
    public $name: string = "fast";      // 覆盖属性
    public TIMEOUT = 5;                // 覆盖常量，类型仍为 int
}
```

**为什么统一成「都能覆盖」**：属性和常量在使用者眼里都是「接口提供的默认值」。若一个能改一个不能改，就没有可解释的判据——为什么字符串默认值能改成 `"fast"`，而整数默认值不能从 `30` 改成 `5`？统一后只需记住一条：**接口的默认值都能覆盖，但类型不能变。**

### 与普通属性的区别

接口中声明的属性**只是声明**，不占存储。真正的存储由实现类的属性提供：

```php
interface Named {
    public $name: string = "unnamed";    // 无存储
}

class User implements Named {
    public $name: string = "unnamed";    // 这才是真正的存储单元
}
```

## 接口常量

接口可以声明常量。常量属于接口本身，实现类**直接继承**，无需重复声明：

```php
interface Shape {
    public MAX_SIDES = 100;
    public function area(): f64;
}

class Circle implements Shape {
    public $r: f64 = 1.0;
    public function area(): f64 { return 3.14159 * $this->r * $this->r; }
}

println(Shape::MAX_SIDES);    // 100
println(Circle::MAX_SIDES);   // 100  —— 从接口继承
```

### 可被实现类覆盖

接口常量的值只是**默认值**，实现类可以声明同名常量覆盖它，只影响该类，不影响接口本身和其他实现类：

```php
interface Shape {
    public MAX_SIDES = 100;
}

class Circle implements Shape {
    public MAX_SIDES = 1;        // 覆盖，合法
}

class Polygon implements Shape {
    // 不声明，沿用 100
}

println(Shape::MAX_SIDES);     // 100  —— 接口本身不变
println(Circle::MAX_SIDES);    // 1    —— 被覆盖
println(Polygon::MAX_SIDES);   // 100  —— 继承
```

> 注意：通过**接口名**访问时永远是接口自己的值（`Shape::MAX_SIDES` 恒为 `100`），覆盖只影响**实现类名**这条访问路径。因此接口对外的承诺没有被破坏。

覆盖的约束：

| 约束 | 说明 |
| :--- | :--- |
| **类型必须相同** | 接口为 `int`，不能改成 `string`，编译错误 |
| 名称必须相同 | 否则是新增常量，不是覆盖 |
| 可见性必须为 `public` | 不能收窄 |

> 这与 [常量](07.常量constants.md) 中「同作用域不能重名」的规则不冲突：覆盖发生在**接口与实现类之间**的继承关系上；同一类型内重复声明常量仍然报错。

### 与类常量的区别

| 特性 | 接口常量 | 类常量 |
| :--- | :--- | :--- |
| 能否被实现类/子类覆盖 | **能** | 能（见 [类与对象](12.类&对象class.md)） |
| 能否有可见性修饰符 | 只有 `public` | `public` / `protected` / `private` |
| 存储位置 | 接口的静态区 | 类的静态区 |

## `self` 与 `static` 在接口中的含义

接口的返回类型或方法体中出现的 `self`，**指实现类，不是接口本身**：

```php
interface Factory {
    public static function create(): self;   // self = 实现类
}

class UserFactory implements Factory {
    public static function create(): self {
        return new UserFactory();            // self = UserFactory
    }
}
```

原因：接口没有实例，`self` 若指向接口就无法构造任何对象。因此编译器把接口中的 `self` 绑定到**调用点的实际类型**，等价于 `static`。

| 位置 | `self` 指向 |
| :--- | :--- |
| 类中 | 声明该成员的类（静态绑定，编译期确定） |
| **接口中** | **实现类（延迟绑定，等价于 `static`）** |

```php
interface Collection {
    public function map($f: fn(int): int): self;   // self = 实现类
}

class IntList implements Collection {
    public function map($f: fn(int): int): self {  // 返回 IntList
        // ...
        return $result;
    }
}
```

实现类的方法签名中，`self` 也必须写成 `self`（与接口保持一致），**不能改写成具体类名**：

```php
class IntList implements Collection {
    public function map($f: fn(int): int): IntList {  // Error: 签名不兼容
        // ...
    }
}
```

理由：接口签名是契约，实现类必须逐字匹配，否则调用方按 `Collection` 类型调用时会对不上。

## 接口继承

**`class` 与 `struct` 都可以实现接口。** 二者的差异在于：

| 实现者 | 语义 | 赋给接口变量时 |
| :--- | :--- | :--- |
| `class` | 引用语义 | 直接赋值，无额外开销 |
| `struct` | 值语义 | **装箱**：复制到堆上一次 |

详见 [结构体](17.结构体struct.md#实现接口)。

类只能单继承，但**接口可以继承多个接口**：

```php
interface Readable {
    public function read(): string;
}

interface Writable {
    public function write($data: string): void;
}

interface ReadWrite extends Readable, Writable {
    public function flush(): void;
}
```

实现 `ReadWrite` 的类必须补全 `read`、`write`、`flush` 三个方法。

接口多继承不会产生菱形问题——接口没有状态、没有实现，同名签名合并即可。若两个父接口声明了同名方法但签名不同，属于编译错误。

## 常见错误：实现类有某个方法，不等于接口能用

最常见的误解是：**看到实现类里有某个方法，就以为能通过接口变量调用它**。实际上编译器只看接口声明了什么。

```php
interface InterfaceA {
    public function hello(): void;
}

class ImplA implements InterfaceA {
    public function hello(): void {
        println("hello A");
    }

    public function extra(): void {      // ImplA 独有
        println("extra A");
    }
}

class ImplB implements InterfaceA {
    public function hello(): void {
        println("hello B");
    }
}

function say($obj: InterfaceA): void {
    $obj->extra();                       // Error: InterfaceA 未声明 extra
}
```

**编译直接失败**，`say()` 不会被调用，注释里的输出都不会出现。

### 为什么不能允许

| 后果 | 说明 |
| :--- | :--- |
| 运行期崩溃 | `say(new ImplB())` 时，`ImplB` 的对象没有 `extra`，方法表里查不到这一项 |
| 接口失去意义 | 接口的价值是「参数声明为 `InterfaceA`，就能安全调用它声明的方法」。若允许调用未声明方法，这个保证不存在，多态失效 |

### 补充一个易错细节

即使 `ImplA` 有 `extra()`，`$obj->extra()` 也**不是**「运行时判断一下有没有」，而是**编译期直接拒绝**。TPHP 不做运行期动态查找，静态类型检查在编译期就完成。

## 三种正确处理方式

### 一、把方法加进接口（所有实现类都能提供）

```php
interface InterfaceA {
    public function hello(): void;
    public function extra(): void;       // 加入契约
}

class ImplB implements InterfaceA {
    public function hello(): void { println("hello B"); }
    public function extra(): void { println("extra B"); }   // 必须补全
}

function say($obj: InterfaceA): void {
    $obj->extra();                       // 合法
}
```

### 二、用 `instanceof` 收窄（只有部分实现类有）

```php
function say($obj: InterfaceA): void {
    $obj->hello();                       // 所有实现都有

    if ($obj instanceof ImplA) {
        $obj->extra();                   // 仅 ImplA 有，收窄后合法
    }
}

say(new ImplA());   // hello A  然后  extra A
say(new ImplB());   // hello B  （跳过 extra）
```

### 三、拆分成独立接口（能力正交）

```php
interface InterfaceA {
    public function hello(): void;
}

interface HasExtra {
    public function extra(): void;
}

class ImplA implements InterfaceA, HasExtra {
    public function hello(): void { println("hello A"); }
    public function extra(): void { println("extra A"); }
}

function say($obj: InterfaceA): void {
    $obj->hello();
}

function sayExtra($obj: HasExtra): void {
    $obj->extra();
}
```

## 怎么选

| 情形 | 选择 |
| :--- | :--- |
| 所有实现类都该有这个方法 | 加进原接口 |
| 只有个别实现类有，使用点不多 | `instanceof` 收窄 |
| 是一组独立能力，会跨多个不相关的类复用 | 拆分新接口 |

> 判断的关键不是「谁有这个功能」，而是「**调用方需要什么保证**」。声明 `InterfaceA $obj` 就是要求「只会用到 `hello`」，超出这个范围的能力不能靠同一个参数拿到。

## 其他常见错误

| 写法 | 结果 |
| :--- | :--- |
| `interface I { private $x: int; }` | Error：接口属性必须 public |
| `interface I { public function f(): void { } }` | Error：接口不能有方法体 |
| `interface I { private function f(): void; }` | Error：接口方法必须 public |
| `new InterfaceA()` | Error：接口不能实例化 |
| `class C implements I { }`（缺方法） | Error：未补全接口方法 |
| `$o:InterfaceA;` | Error：接口类型没有默认值 |
| `$i:ImplA = $obj;`（`$obj` 为 `InterfaceA`） | Error：不能隐式下转，需 `instanceof` |

## 完整示例

```php
interface InterfaceA {
    public function hello(): void;
}

class ImplA implements InterfaceA {

    private $name: string;
    public function __construct($name: string) {
        $this->name = $name;
    }

    public function hello(): void {
        println("hello {$this->name}");
    }
}

class ImplB implements InterfaceA {
    
    public function hello(): void {
        println("hello world");
    }
}

function say($obj: InterfaceA):void {
    $obj->hello();
}

function main(): void {
    $objA = new ImplA("A");
    $objB = new ImplB();
    say($objA); // hello A
    say($objB); // hello world
}
```

