# Math

数学函数标准库（`lib/Math/`，安装库——`use function Math\sqrt;` 按命名空间激活）。

**面向宿主环境**：freestanding 环境下本库不可用（与 `Os` 同口径）。

**语义分层**：

- **浮点函数**遵循 IEEE-754 标准语义——`sqrt(-1)` → NaN、`log(0)` → -Inf，
  **不**转 `error`。数值计算要的是标准语义；
- **整数助手**的可表示性/参数边界用 `?T` 返回 `null`（预期内情况，
  调用方判空即可，不必进 error 通道）。

## 激活

```php
use function Math\sqrt;
use function Math\floor;
use const Math\PI;

$x = sqrt(2.0) + floor($y);
if ($x > PI) { }
```

一律 `Math\` 前缀，**不做**全局内建。

## 常量

| 常量 | 类型 | 值 |
| --- | --- | --- |
| `PI` | `f64` | 3.14159265358979323846 |
| `E` | `f64` | 2.71828182845904523536 |

`use const Math\PI; use const Math\E;`

## 浮点函数

签名一律 `f64 → f64`（双参数除外）。返回 NaN/Inf 时按 IEEE-754，不报错。

| 函数 | 签名 | 说明 |
| --- | --- | --- |
| `sqrt(x)` | `(f64): f64` | 平方根；`x < 0` → NaN |
| `pow(x, y)` | `(f64, f64): f64` | `x` 的 `y` 次幂 |
| `floor(x)` | `(f64): f64` | 向 -∞ 取整 |
| `ceil(x)` | `(f64): f64` | 向 +∞ 取整 |
| `round(x)` | `(f64): f64` | 四舍五入，半程**远离零** |
| `abs(x)` | `(f64): f64` | 绝对值 |
| `sin(x)` / `cos(x)` / `tan(x)` | `(f64): f64` | 三角函数（弧度） |
| `atan2(y, x)` | `(f64, f64): f64` | 反正切；**y 在前**（与数学记法一致） |
| `hypot(x, y)` | `(f64, f64): f64` | `sqrt(x²+y²)`，避免中间溢出 |
| `exp(x)` | `(f64): f64` | `eˣ` |
| `log(x)` | `(f64): f64` | 自然对数；`x ≤ 0` → -Inf / NaN |
| `min(a, b)` | `(f64, f64): f64` | 取小（NaN 传播：任一为 NaN → NaN） |
| `max(a, b)` | `(f64, f64): f64` | 取大（NaN 规则同 `min`） |

```php
use function Math\sqrt;
use function Math\hypot;

$d = hypot(3.0, 4.0);        // 5.0
$r = sqrt(2.0) * sqrt(2.0);  // ≈ 2.0
```

## 整数助手

| 函数 | 签名 | 说明 |
| --- | --- | --- |
| `absInt(x)` | `(i64): ?i64` | 绝对值；**i64 最小值无正数对应 → null** |
| `minInt(a, b)` | `(i64, i64): i64` | 取小 |
| `maxInt(a, b)` | `(i64, i64): i64` | 取大 |
| `gcd(a, b)` | `(i64, i64): ?i64` | 最大公约数，恒非负；负数按绝对值参与；`gcd(0, 0) = 0`；任一为 i64 最小值 → null |
| `clampInt(v, lo, hi)` | `(i64, i64, i64): ?i64` | 夹到 `[lo, hi]`；**`lo > hi` → null**（不静默换义） |

```php
use function Math\gcd;
use function Math\clampInt;

$g = gcd(-12, 18);       // ?i64 → 6
$c = clampInt(15, 1, 10); // ?i64 → 10
if ($c == null) {
    // lo > hi
}
```

## 边界与限制

- **无重载**：TP 严格类型、无泛型——`min`/`max` 是 `f64`，整数用 `minInt`/`maxInt`；
- **`round` 与 PHP `round` 不同**：PHP 默认半程取偶，本库跟随 C `round`（半程远离零）；
- **浮点精度**：`printf("%.17g")` 见底；测试用容差比较，不作精确字面量断言；
- **非目标**：复数、大整数、随机数（→ `Rand`）、统计分布、符号计算。

## 稳定性

- 用例：`tests/cases/lib_math.tp`（比较容差断言，不打印裸浮点）；
- 双平台验证通过。
