# 命名空间

命名空间用于解决**命名冲突**问题：不同模块可以定义同名函数、类、常量而互不干扰。

每个 `.tp` 文件都属于一个命名空间，使用 `namespace` 关键字声明。

## 声明

```php
namespace math;

const PI = 3.1415926;    // 作用域在 math 命名空间

function add($a: int, $b: int): int {
    return $a + $b;
}

interface iTemplate {}

class Calculator {}

enum Color: int {}

struct Point {
    public $x: f64;
    public $y: f64;
}
```

**命名空间必须写在文件顶部**，位于所有其它声明之前（`use` 除外）。一个文件只能声明一个命名空间。

## 目录映射

命名空间与目录结构一一对应：

```
myproject/
├── Service/
│   ├── UserService.tp        // namespace Service;
│   └── OrderService.tp
├── Model/
│   └── User.tp               // namespace Model;
├── Controller/
│   ├── Admin/
│   │   └── UserController.tp // namespace Controller\Admin;
│   └── UserController.tp     // namespace Controller;
└── main.tp                   // 程序入口，无命名空间
```

规则：

| 情形 | 命名空间 |
| :--- | :--- |
| 文件在项目根目录 | **不需要**声明，属于全局命名空间 |
| 文件在子目录下 | 必须声明，且与目录路径一致 |
| 声明缺失或不一致 | 编译错误 |

```php
// Service/UserService.tp
namespace Service;

class UserService {}
```

```php
// Controller/Admin/UserController.tp
namespace Controller\Admin;

class UserController {}
```

> 目录映射是**强制的**，不是约定：编译器按路径校验命名空间，不一致直接报错。这样可以保证「看到 namespace 就知道文件在哪」。

## 使用命名空间

### 导入类、接口、枚举、结构体

```php
use math\Calculator;                          // 单个
use math\{Input, Output};                     // 多个
use math\{Calculator as Calc, Color as C};    // 带别名
```

### 导入函数

```php
use function math\add;
use function math\{add, sub};
use function math\{add as a, sub as s};
```

### 导入常量

```php
use const math\PI;
use const math\{PI, E};
```

### 完整示例

```php
// myapp/math/Calculator.tp
namespace math;

class Calculator {
    public function add($a: int, $b: int): int {
        return $a + $b;
    }
}
```

```php
// myapp/main.tp
use math\Calculator;

function main(): void {
    $calc = new Calculator();
    println($calc->add(1, 2));    // 3
}
```

### 全名直接使用

不导入时可以用完整路径，但不推荐（可读性差）：

```php
function main(): void {
    $calc = new math\Calculator();
}
```

## 查找顺序

TPHP 按以下顺序解析一个名字：

| 顺序 | 位置 |
| :---: | :--- |
| 1 | 当前文件所在命名空间 |
| 2 | 当前文件顶部的 `use` 导入 |
| 3 | 全局命名空间 |
| 4 | TPHP 标准库（`lib` 目录） |

找不到时编译错误。

## 相对引用

在同一命名空间内，直接写短名即可：

```php
namespace math;

function add($a: int, $b: int): int {
    return $a + $b;
}

function addAll(...$nums: int): int {
    $total = 0;
    for ($nums as $n) {
        $total = add($total, $n);   // 直接调用同命名空间的 add
    }
    return $total;
}
```

引用**父级或其他命名空间**时必须写全名或先 `use`：

```php
namespace Controller\Admin;

use Service\UserService;          // 导入
// 或
// $svc = new \Service\UserService();

class UserController {
    public function index(): void {
        $svc = new UserService();
    }
}
```

## 规则汇总

| 规则 | 说明 |
| :--- | :--- |
| 一文件一命名空间 | 无法在一个文件中声明多个命名空间 |
| 位置 | 必须在文件顶部，`use` 之前 |
| 目录必须一致 | 命名空间与目录路径严格对应，不一致报错 |
| 根目录无命名空间 | 入口文件所在目录的文件属于全局命名空间 |
| 类型与函数分开导入 | 类型用 `use`，函数用 `use function`，常量用 `use const` |
| 大小写敏感 | 命名空间与类型名均区分大小写 |

## 常见错误

| 写法 | 结果 |
| :--- | :--- |
| 文件在 `Service/` 下但未声明 `namespace Service;` | Error：命名空间缺失 |
| `Service/User.tp` 里写 `namespace Model;` | Error：与目录不符 |
| `namespace` 写在函数定义之后 | Error：必须在文件顶部 |
| `use math\Calculator;` 但文件不存在 | Error：找不到类型 |
| `use function math\Calculator;`（把类当函数导入） | Error：类型不匹配 |
