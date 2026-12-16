# 类&对象

类是对象的蓝图或模板，它定义了对象的属性和行为。对象是类的实例，具有类的属性和行为。

## 术语定义

| 术语                 | 定义                                                           |
| :------------------- | :------------------------------------------------------------- |
| 类                   | 类是对象的蓝图或模板，它定义了对象的属性和行为。               |
| 实例（instance）     | 实例是类的具体实现，它具有类的属性和行为。                     |
| 实例化               | 通过 `new` 运算符创建实例的过程。                              |
| 成员（member）       | 类体内声明的属性、方法、类常量的统称。                         |
| 属性（property）     | 隶属于实例或类的变量，亦称「成员变量」。                       |
| 方法（method）       | 隶属于类的函数。                                               |
| $this                | 在实例方法内指向当前调用对象的伪变量。                         |
| 可见性（visibility） | 对成员访问作用域的约束，由 public / protected / private 指定。 |
| 范围解析操作符 ::    | 用于访问类常量、静态成员、静态方法。                           |
| 对象运算符 ->        | 用于访问实例的属性与方法。                                     |

## 可见性

| 修饰符    | 可访问作用域                                 |
| :-------- | :------------------------------------------- |
| public    | 任意作用域；未显式书写时的默认值             |
| protected | 声明类、其子类及父类内部                     |
| private   | 仅限声明该成员的类内部（子类亦不可直接访问） |

## 类的定义

```php
// 关键字 class , 名字首字母习惯大写.
class Dog {

    // 属性： [访问修饰符] 类型 var(可选) $变量名 = 默认值;
    public string var $name = "旺财";

    // 常量： [访问修饰符] 类型 const(可选) 常量名 = 常量值;
    public string const TYPE = "狗";

    // 方法： 访问修饰符 function 方法名(参数): 返回类型;
    public function bark(): void {
        println("{$this->name}:汪汪汪!");
    }
}

function main():void {
    $a = new Dog();
    $b = new Dog();

    $a->name = "小黑"; // 读作"的"，改的是 a 这只狗的 name 属性
    $b->name = "小白"; // b 完全不受影响
    // 属性可变,不可增加或删除

    $a->bark(); // 小黑：汪汪！
    $b->bark(); // 小白：汪汪！
}
```

## 语法概要

```php
class ClassName [extends ParentClass] [implements InterfaceName, ...]
{
    // 类常量（可见性可省略，默认 public）
    [public|protected|private] type [const] NAME = value;

    // 属性（可见性可省略，默认 public）
    [public|protected|private] type [var] $property = value;

    // 方法（可见性可省略，默认 public）
    [public|protected|private] [static] function method(type $arg): returnType
    {
        // 方法体
    }
}

function main():void {
    $obj = new ClassName(args);   // 实例化
    $obj->property;               // 访问实例属性
    $obj->method();               // 调用实例方法
    ClassName::CONSTANT;          // 访问类常量 / 静态成员
}
```

## 属性、常量声明

类内成员的声明格式与函数内不同：**可见性修饰符写在最前面，但可以省略**。

```php
[public|private|protected] [type] 成员名 = [值];
```

**省略可见性修饰符时默认为 `public`**，与显式书写完全等价——`LEGS = 4;` 即 `public LEGS = 4;`。可见性一旦书写，就必须位于声明的最前面。类型可以省略，省略后按值自动推导；`var` 与 `const` 关键字在类内也可省略。与函数内变量一致，**类型和值不能同时省略**，否则编译不通过。

| 写法 | 示例 | 说明 |
| :--- | :--- | :--- |
| 属性，有类型有值 | `public string $name = "旺财";` | 最完整写法 |
| 属性，有类型无值 | `public int $age;` | 取类型默认值 `0` |
| 属性，无类型有值 | `public $age = 0;` | 自动推导为 `int` |
| 属性，可空无值 | `public ?string $nickname;` | 默认为 `null` |
| 常量，有类型有值 | `public string TYPE = "狗";` | 常量名首字母必须大写 |
| 常量，无类型有值 | `public LEGS = 4;` | 自动推导为 `int` |
| 省略可见性（属性） | `int $age = 0;` | 等价于 `public int $age = 0;` |
| 省略可见性（常量） | `LEGS = 4;` | 等价于 `public LEGS = 4;` |

属性值可变，常量值不可变。

> **类常量与普通常量的声明形式不同，两种形式不通用。**
>
> | | 声明形式 | `const` 位置 |
> | :--- | :--- | :--- |
> | 普通常量（文件级 / 函数级） | `[const] NAME[:类型] [= 值];` | **前置**，可省略 |
> | 类常量 | `[可见性] [类型] [const] NAME = 值;` | **后置**，可省略 |
>
> 因此类体内写 `const NAME = 1;`（无可见性、关键字前置）不合法，函数内写 `public NAME = 1;` 也不合法。普通常量的完整规则见 [常量](07.常量constants.md)。

> **对象与接口类型的属性没有默认值。** `int`、`string` 等有类型默认值（`0`、`""`），但对象和接口类型不存在「空对象」，因此必须在声明时赋值，或在构造函数中初始化，否则编译报错：
>
> ```php
> class User {
>     private Dog $pet;              // Error: 对象类型属性未初始化
>     private Dog $pet = new Dog();  // 合法
>     private ?Dog $pet;             // 合法，默认为 null
> }
> ```属性类型可以是可空类型 `?T`，未给默认值时默认为 `null`；常量不允许可空。

> 注意：可空属性在类内**不会**被流程收窄，`if ($this->pet != null)` 之后访问 `$this->pet->name` 仍会报错，需先取局部变量。详见 [可空类型](14.可空类型nullable.md)。

```php
class User
{
    public string $name;              // 类型属性，无默认值 → 初始化状态为 空字符串,按照变量默认值以此类推
    public int $age = 0;              // 含默认值 → 初始化为 0

    public string const TYPE = "人";  // 常量属性，不可变 。不可无值无类型声明
    // 和普通常量定义机制一样,仅作用域不同
}
```

## 方法与`$this`

```php
class Counter
{
    private int $n = 0;

    public function increment(): int
    {
        $this->n++;      // $this 指向调用该方法的实例
        return $this->n;
    }
}

function main():void {
    $c1 = new Counter();
    $c2 = new Counter();
    println($c1->increment());   // 1
    println($c1->increment());   // 2
    println($c2->increment()); // 1  ← 与 $c1 状态隔离
}
```

约束

- `$this` 仅在非静态实例方法中可用；在类外、普通函数或静态方法中出现将导致 Error（静态方法应使用 `self:: / static::`）。
- 属性访问写作 `$obj->prop`，方法调用写作 `$obj->method()`；-> 后不加 `$`。误写为 `$obj->$prop` 将按可变变量解析。

## 构造函数`__construct`与析构函数`__destruct`

构造函数和析构函数是不返回任何类型的,所以不用写`返回类型声明`。

构造函数和析构函数,可以不写但会默认一个`空函数`存在,写了则覆盖默认函数。

> 析构函数的调用时机是**对象的最后一个引用消失时**，而不是等到程序结束或垃圾回收。因此可以用它做确定性资源释放（关闭文件、释放锁）。

```php
class Counter
{
    private int $n = 0;

    public function __construct(int $n)
    {
        $this->n = $n;
    }

    public function increment(): int
    {
        $this->n++;
        return $this->n;
    }

    public function __destruct()
    {
        println("Counter {$this->n} is destroyed.");
    }
}

function main():void {
    $c1 = new Counter(1); // 构造函数
    // new Counter(); // 报错,缺少必须参数
    $c1->increment();
    $c1->increment();
// 当最后一个引用离开作用域时，析构函数自动被调用并释放资源
// 底层为引用计数：计数归零即析构，时机确定可预测
    // Counter 3 is destroyed.

}
```

### 构造器属性提升

构造函数参数带可见性修饰符（`public` / `protected` / `private`）即为**属性提升**：
等价于「声明同名属性 + 构造体开头隐式赋值」的语法糖，二者完全兼容。

```php
class User
{
    public function __construct(
        public string $name,
        private int $age = 0,
    ) {
        println("created {$this->name}");  // 提升赋值发生在构造体语句之前
    }
}
// 等价于：
// class User
// {
//     public string $name;
//     private int $age = 0;
//
//     public function __construct(string $name, int $age = 0) {
//         $this->name = $name;
//         $this->age = $age;
//         println("created {$this->name}");
//     }
// }
```

规则：

- 提升参数必须是 `__construct` 的参数；普通方法参数带可见性修饰符编译报错
- 提升参数可选带默认值；类型不可省略（属性声明必须有类型）
- 同一类中提升属性与显式声明的属性重名 → 编译错误
- 提升属性同样受可见性约束（`private` 提升属性子类不可直接访问）

## 类常量、静态成员与 `::`

以 `static` / 常量的成员归属于类本身，在全部实例间共享单一存储。

```php
class Dog
{
    public LEGS = 4;                   // 类常量，不可修改，类型推导为 int
    public static int $count = 0;      // 静态属性，可变

    public string $name;               // 实例属性，每对象一份

    public function __construct(string $name)
    {
        $this->name = $name;
        self::$count++;                // 类内引用自身静态成员
    }

    public static function total(): int
    {
        return self::$count;           // 静态方法中不可用 $this
    }
}

function main():void {
    println(Dog::LEGS);          // 4
    println(Dog::$count);        // 0

    new Dog('小黑');
    new Dog('大白');

    println(Dog::total());       // 2
    println((new Dog('花花'))->name);   // 花花
}
```

> 静态属性是 C 文件级 `static` 存储：标量 / `null` 默认值走 C 常量初始化器；
> **string 与数组默认值是运行期调用**——编译器生成 `tphp_static_props_init()` 在
> main 开头写入（数组字面量默认值同样可用），堆值退出时统一 unref。

### 类常量的继承与覆盖

子类可以声明与父类同名的常量来覆盖，**类型必须相同**：

```php
class Animal {
    public LEGS = 4;
    public NAME = "动物";
}

class Bird extends Animal {
    public LEGS = 2;          // 覆盖，合法
    // NAME 未覆盖，沿用 "动物"
}

println(Animal::LEGS);    // 4   —— 父类本身不变
println(Bird::LEGS);      // 2   —— 被覆盖
println(Bird::NAME);      // 动物 —— 继承
```

约束与接口常量一致：**名称相同、类型必须相同、可见性不可收窄**。

```php
class Bad extends Animal {
    public LEGS = "two";      // Error: 类型不匹配，父类为 int
}
```

> `Bird::LEGS` 是覆盖后的值，`Animal::LEGS` 始终不变。通过父类名访问永远得到父类定义的值。

内引用关键字

|    写法    |                   含义                    |
| :--------: | :---------------------------------------: |
|  `self::`  |             定义当前成员的类（静态绑定）   |
| `parent::` | 定义当前成员的父类,常用于调用被重写的方法 |
| `static::` |    运行时调用者的类（延迟静态绑定）        |

> `self::LEGS` 访问的是**定义该成员所在类**的常量；`static::LEGS` 访问的是**运行时类**的常量（可能已被子类覆盖）。

> `self::` 在**接口**中的含义不同：接口没有实例，`self` 指向实现类，等价于 `static`。详见 [接口](13.接口&对象Interfaces.md)。

| 操作符 |               左操作数                |                含义                |
| :----: | :-----------------------------------: | :--------------------------------: |
|  `::`  | `类名` / `self` / `parent` / `static` | 用于访问类常量、静态成员、静态方法 |
|  `->`  |               对象实例                |         实例属性、实例方法         |

## 继承与重写

使用 ``extends`` 建立父子类关系。TPHP 为单继承：一个类只能有一个父类，可通过 `implements` 实现多个接口。接口本身可以多继承，详见 [接口](13.接口&对象Interfaces.md)。

```php
class Dog
{
    
    public string $name;

    public function __construct(string $name) {
        $this->name = $name;
    }

    // 简写：构造器属性提升 —— 与上面完全等价
    // public function __construct(public string $name) {}
    // 提升参数 = 「声明同名属性 + 构造体开头隐式赋值 $this->name = $name」的语法糖

    public function bark(): void
    {
        println("{$this->name}：汪汪！");
    }
}

// 继承 extends 
class GuardDog extends Dog
{
    public function guard(): void
    {
        println("{$this->name} 在门口警戒");
    }

    // 重写（override）：签名须与父类兼容
    public function bark(): void
    {
        println ("{$this->name}：汪！汪汪！（警戒）");
        // parent::bark();   // 如需复用父类实现
    }
}

function main():void {
    $d = new GuardDog('阿黄');
    $d->name;      // '阿黄'  ← 继承自 Dog
    $d->bark();    // 阿黄：汪！汪汪！（警戒）
    $d->guard();   // 阿黄 在门口警戒
}
```

规则

- 子类继承父类的 `public` 与 `protected` 成员；`private` 成员不被子类直接访问。
- 重写时参数类型和返回类型不可变，否则错误。

## 对象的字符串表示

`println($obj)` 只打印**类名**；要查看字段用 `$obj->dump()`。二者分工明确：前者是身份，后者是内容。

```php
class Pet {
    public string $name;
    private int $age;
    public ?Pet $friend = null;

    public function __construct(string $name, int $age) {
        $this->name = $name;
        $this->age = $age;
    }
}

function main(): void {
    $a = new Pet("旺财", 3);
    println($a);          // Pet

    $b = new Pet("小黑", 1);
    $a->friend = $b;

    println($a->dump());  // Pet{name: "旺财", age: 3, friend: Pet{...}}
    println($b->dump());  // Pet{name: "小黑", age: 1, friend: null}
}
```

### `dump()` 的格式规则

| 项 | 规定 |
| :--- | :--- |
| 外形 | `类名{字段: 值, 字段: 值}`，类名紧贴花括号 |
| 字段顺序 | **声明顺序**；有继承时父类字段在前，逐层自上而下 |
| 分隔 | `名: 值`，冒号后一个空格；字段间 `, ` |
| 字符串 | 双引号包裹并转义 `\"` `\\` `\n` |
| 空对象 | `Pet{}`，与被深度截断的 `Pet{...}` 区分 |
| `null` | `null`，不加前缀 |
| 私有/受保护字段 | **全部打印**，不标可见性 |
| 嵌套对象 | 默认深度 **1**，超出显示为 `Pet{...}` |
| 深度参数 | `dump(int $depth = 1)`，需要更深时显式传参 |

三个刻意的取舍：

| 决定 | 理由 |
| :--- | :--- |
| 不打印地址（`Pet@0x7f3a`） | 地址不可复现，日志无法比较；也暴露内存布局 |
| 不隐式调用 `toString()` | 虚分发藏在 `println` 里会让输出成本随运行时类型变化。自定义输出请显式写 `println($o->toString())` |
| 不做环检测 | 环检测需要运行期 visited 表，代价不可预测；用深度上限截断即可 |

`dump()` 与数组的 `->length()`、枚举的 `->name` 一样，是由类型自身提供的成员，**不占用全局内置函数名额**。`dump()` 不修改对象状态，可在生产代码中调用；它是调试视图，**不是序列化**——持久化格式属于标准库。

常见错误对照

|              写法               |             结果              |
| :-----------------------------: | :---------------------------: |
|          `Dog::bark()`          | Error：非静态方法不可静态调用 |
| `println($this->name;)`（类外） |    Error：$this 上下文无效    |
|          `$d->name()`           |     Error：name 不是方法      |
|     `$d->age = 18;`(未声明)     |    Error：未声明 `age` 属性    |