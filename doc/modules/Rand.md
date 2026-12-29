# Rand

伪随机数标准库（`lib/Rand/`，安装库——`use function Rand\intIn;`）。

**非密码学**：测试夹具、ID、采样、重试抖动足够；密码学随机见 `Crypto`。

命名注记：`int`/`bool`/`float` 是类型关键字，不能作函数名——用 `intIn`/`coin`/`unit`。

## 用法

```php
use function Rand\seed;
use function Rand\intIn;

seed(42);                       // 可复现序列；不调用则首次使用自动播种
$port = intIn(10000, 20000);    // [10000, 20000)
```

## API

| 函数 | 签名 | 说明 |
| --- | --- | --- |
| `seed($s: u64)` | `void` | 设定种子；同种子 → 同序列 |
| `intIn(lo, hi)` | `(i64, i64): !i64` | 均匀整数 **`[lo, hi)`**；`lo >= hi` → error |
| `unit()` | `: f64` | 均匀 `[0.0, 1.0)` |
| `coin()` | `: bool` | 等概率 true/false |
| `bytes(n)` | `(int): !u8[]` | `n` 个伪随机字节；`n < 0` → error |
| `shuffleInt(int[])` | `void` | 原地 Fisher-Yates（无泛型，其他类型按同型自写） |

## 限制

- 周期约 2³¹（够测试/ID，不够蒙特卡洛）；
- 状态是全局单实例（无多线程独立流——`Rand` 与 `Threads` 同用时各自串行化）；
- `shuffleInt` 仅 `int[]`（无泛型；`string[]` 等照模板手写下标交换）。

## 稳定性

用例：`tests/cases/lib_rand.tp`（种子复现、区间、边界 error、unit/coin/bytes/洗牌多重集）。
