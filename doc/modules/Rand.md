# Rand

伪随机数标准库（`lib/Rand/`，安装库——`use function Rand\intIn;`）。

**纯 TP、零 C**：Park-Miller MINSTD（Lehmer）在 `f64` 中运行——
`state' = state * 16807 mod 2147483647`。`16807 × 2^31 < 2^53`，f64 乘法精确，
再用 `Math\floor` 归约。避开 u64 环绕（TP 整型溢出 panic）与位运算（规范 16 章未引入）。

**非密码学**：测试夹具、ID、采样、重试抖动足够；CSPRNG 列 P2。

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
| `seed(u64 $s)` | `void` | 设定种子；同种子 → 同序列 |
| `intIn(lo, hi)` | `(i64, i64): !i64` | 均匀整数 **`[lo, hi)`**（§7-3）；`lo >= hi` → error |
| `unit()` | `: f64` | 均匀 `[0.0, 1.0)` |
| `coin()` | `: bool` | 等概率 true/false |
| `bytes(n)` | `(int): !u8[]` | `n` 个伪随机字节；`n < 0` → error |
| `shuffleInt(int[])` | `void` | 原地 Fisher-Yates（无泛型，其他类型按同型自写） |

内部（非 API）：`Rng` 类持状态、`nextPm()` 步进。

## 实现要点

- **拒绝采样去偏**：`intIn` 丢弃尾部使值域恰好整除 range，避免模偏差；
- **自动播种**：首次 `nextPm()` 取 `Time\nowMs() % MOD`（避开 0）；
- **seed 混入**：小种子短循环是 Lehmer 已知问题，`seed()` 对大 u64 取模折叠。

## 限制

- 周期约 2³¹（够测试/ID，不够蒙特卡洛）；
- 状态是全局单实例（无多线程独立流——`Rand` 与 `Threads` 同用时各自串行化）；
- `shuffleInt` 仅 `int[]`（无泛型；`string[]` 等照模板手写下标交换）。

## 稳定性

用例：`tests/cases/lib_rand.tp`（种子复现、区间、边界 error、unit/coin/bytes/洗牌多重集）。
