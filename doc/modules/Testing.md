# Testing

测试断言标准库（`lib/Testing/`，安装库——`use function Testing\assertTrue;`）。
纯 TP、零 C 依赖。

失败语义直接复用语言的错误模型（规范 15 章）：断言失败 = `error()` 软 raise。
语句位直接调用（不写 `or`）时失败沿调用链传播到顶层 panic（exit 1，stderr 消息
含 label 与期望/实际值）——「测试失败即终止」，与 CI 的退出码 / stderr 门禁
天然衔接。通过静默；`done()` 执行到即代表此前全部断言通过。

## 用法

```php
use function Testing\{section, assertEqInt, assertEqStr, assertNear, done};

function testAdd(): void
{
    assertEqInt(add(1, 2), 3, "add basic");
    assertEqInt(add(-1, 1), 0, "add negation");
    assertEqStr("a" + "b", "ab", "concat");
    assertNear(0.1 + 0.2, 0.3, 0.0001, "float assoc");
}

function main(): void
{
    section("math");
    testAdd();
    done();     // 打印 "testing done"
}
```

断言失败：

```console
$ tphp run app_test.tp
panic: assert failed: add basic expected 4, got 3
$ echo $?
1
```

## 进阶：失败收集（不中断）

套件需要收集全部失败再统一报告时，在断言后接 `or {}` 块（`!void` 兜底语义）：

```php
use function Testing\{assertTrue, assertEqInt};

$fails: string[] = [];
assertTrue(1 > 2, "case-a") or { $fails->push("case-a"); };
assertEqInt(1 + 1, 3, "case-b") or { $fails->push("case-b"); };
// $fails->length() == 2，程序继续
```

## 断言「会失败」的错误路径

无异常模型下，`!T` 函数的失败路径用 `or` 兜底后断言兜底值即可：

```php
$r = parse("-x") or { "FAIL" };
assertEqStr($r, "FAIL", "rejects negative");
```

程序级 panic（数组越界等编程错误）无法在进程内捕获——按预期
`panic` 退出码验证（CI 层面的 expect-panic 模式）。

## API

| 断言 | 说明 |
| --- | --- |
| `fail(label)` | 无条件失败（前置条件不满足 / 标记不可达分支） |
| `assertTrue(cond, label)` / `assertFalse` | 布尔条件 |
| `assertEqInt(got, want, label)` | `int`（i32）相等 |
| `assertEqI64(got, want, label)` | `i64` 相等 |
| `assertEqF64(got, want, label)` | `f64` 位级相等（两侧同 NaN 视为相等） |
| `assertNear(got, want, eps, label)` | `f64` 近似相等（`\|got - want\| <= eps`；两侧同 NaN 视为相等） |
| `assertEqStr(got, want, label)` | 字符串相等 |
| `assertEqBool(got, want, label)` | bool 相等 |
| `assertEqIntArr(got, want, label)` | `int[]` 长度 + 逐元素 |
| `assertEqStrArr(got, want, label)` | `string[]` 长度 + 逐元素 |
| `assertEqBytes(got, want, label)` | `u8[]` 长度 + 逐字节（Hash/Crypto 摘要比对） |
| `assertNullStr(v, label)` / `assertNullInt(v, label)` | 可空为 null |
| `assertContains(haystack, needle, label)` | 字符串包含 |
| `assertGtInt(got, min, label)` / `assertLtInt(got, max, label)` | 数值序关系 |
| `section(name)` | 打印 `== name ==` 分组标题（CI 日志定位） |
| `done()` | 收尾标记（能执行到即全部通过） |

全部断言函数返回 `!void`（`section`/`done` 为 `void`）。

## 限制

- 无重载/无泛型 → 按类型一一命名（`assertEqInt`/`assertEqStr`/...）；
  struct 与无类型擦除数组不在覆盖面，逐字段断言即可。
- 无 `__LINE__`/反射 → 失败定位靠调用方传入 `label`（约定写「函数名+行为」，
  如 `"add negation"`）。
- 失败消息格式：`assert failed: <label> expected <want>, got <got>`（数组只报
  长度与元素下标，不打印全量内容）。

## 稳定性

稳定。失败消息的子串格式（`assert failed:` 前缀、`expected ... got ...`）是
事实上的门禁接口，只在主版本变更。
