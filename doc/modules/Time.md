# Time

时间标准库（`lib/Time/`，安装库——`use function Time\nowMs;` / `use Time\Time;`）。

**C 仅一处**：`nowMs` 经 5 行头文件包装（`time_impl.h`）——`time()` 两平台同名，
但 `time_t` 宽度随平台/编译选项变，extern 直接按 i64 接是 ABI 风险，包装在 C 侧
收窄为 `long long`。日期换算、格式化、解析**全是纯 TP**（Hinnant civil calendar
算法），不依赖 `gmtime`/时区数据。

**双层定案（stdlib-roadmap §7-1）**：

```php
use function Time\nowMs;
use Time\Time;
use Time\Duration;

$ms = nowMs();                 // 便捷层：Unix 毫秒 i64
$t = Time::fromUnixMs($ms);    // 实体层：日历字段
println(Time\formatIso($t));   // 2026-12-21T13:45:30.123Z
```

**睡眠不在本库**：`Sleep\sleep` 保留原入口（§7-4），本库不设别名。

## nowMs

- 函数: `Time\nowMs(): i64`
- 说明:
  - 当前 **UTC** 时刻，Unix 纪元（1970-01-01）起的**毫秒**
  - **P0 分辨率为秒**（`time() × 1000`）——毫秒位恒为 0；高精度
    （`clock_gettime` / `QueryPerformanceCounter`）列 P1

## Time（struct）

UTC 日历字段。月 1–12、日 1–31、时 0–23、分/秒 0–59、毫秒 0–999。

| 成员 | 签名 | 说明 |
| --- | --- | --- |
| 字段 | `year month day hour minute second ms` | `int` |
| `Time::fromUnixMs(i64 $ms)` | `static → Time` | Unix 毫秒 → 日历（UTC） |
| `unixMs(): i64` | 实例 | 日历 → Unix 毫秒 |

```php
$t = Time{year: 2000, month: 3, day: 1, hour: 12, minute: 34, second: 56, ms: 789};
$ms = $t->unixMs();                 // 951914096789
$t2 = Time::fromUnixMs($ms);        // 字段回读一致
```

范围：Unix 毫秒可为负（1970 前），算法按完整 civil calendar 处理。

## Duration（struct）

| 成员 | 签名 | 说明 |
| --- | --- | --- |
| 字段 | `ms: i64` | 毫秒值；负值合法（反向间隔） |
| `Duration::fromMs(i64)` | `static` | 毫秒 → 时长 |
| `Duration::fromSeconds(i64)` | `static` | 整秒 → 毫秒时长 |
| `asMs(): i64` | 实例 | 取毫秒 |
| `asSeconds(): i64` | 实例 | 截断到整秒（向零） |
| `add(Duration)` / `sub(Duration)` | 实例 | 时长加减 |

## formatIso / parseIso

ISO-8601 **UTC 子集**（带 `Z` 后缀）。时区偏移（`+08:00`）列 P1。

| 函数 | 签名 | 说明 |
| --- | --- | --- |
| `formatIso(Time)` | `: string` | `2026-12-21T13:45:30.123Z`（**恒带毫秒段**，互操作省心） |
| `parseIso(string)` | `: ?Time` | 接受有/无毫秒：`...30Z` 或 `...30.123Z`；非法/超范围 → `null` |

```php
$s = Time\formatIso($t);
$back = Time\parseIso($s) or { println("bad iso"); return; };
```

`parseIso` 校验：分隔符位置、月份 1–12、日 ≤ 当月天数（含闰年）、时分秒范围；
**不**收时区偏移、日期间杂格式（P1/P2）。

## 其他

| 函数 | 签名 | 说明 |
| --- | --- | --- |
| `daysInMonth(year, month)` | `(int, int): int` | 本月天数（含闰 2 月） |
| `isLeap(year)` | `(int): bool` | 闰年 |
| `DAY_MS` | 常量 `i64` | 86400000 |

## 已知限制

- **UTC only**：本地时区转换 P1（需时区数据或平台 tz API）；
- **`nowMs` 秒分辨率**：P0 如此；高精度 P1；
- **`formatIso` 恒带毫秒段**：想省掉 `.000` 用字符串处理；
- **解析器边角**：struct 字面量**尾随逗号**会让 `};` 解析失败（编译器缺陷，
  多行字面量请写到最后一个字段为止）；布尔表达式里未使用的字符串调用结果
  可能不释放（测试里先落局部变量）。

## 稳定性

- 用例：`tests/cases/lib_time.tp`（纪元、已知时间戳往返、闰年、ISO 往返、
  非法输入）；时间戳期望值用 PHP `gmmktime` 校准。
