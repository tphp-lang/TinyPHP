# Semver

语义化版本标准库（`lib/Semver/`，安装库——`use function Semver\satisfies;`）。

SemVer 2.0.0 的 **v1 子集**（与 `tphp pkg` 内部实现同语义）：版本解析、比较、
约束匹配。**纯 TP、零 C**——解析用字符级循环（规范 16 章无正则）。

## 用法

```php
use function Semver\parse;
use function Semver\compare;
use function Semver\satisfies;
use function Semver\normalize;

$v = parse("1.2.3-alpha.1") or { null };
$ok = satisfies("1.2.5", "^1.2.3");           // true
$ord = compare("1.0.0-alpha", "1.0.0");       // -1（预发布 < 正式版）
$canon = normalize("01.02.03-beta");          // "1.2.3-beta"
```

## API

| 函数 | 签名 | 说明 |
| --- | --- | --- |
| `parse($s)` | `(string): ?Ver` | 解析为版本结构；非法返回 `null` |
| `normalize($s)` | `(string): ?string` | 规范化输出（数值化去前导零）；非法 `null` |
| `compare($a, $b)` | `(string, string): ?int` | SemVer 优先级：-1 / 0 / 1；任一非法 `null` |
| `satisfies($version, $constraint)` | `(string, string): bool` | 约束匹配；非法约束项该分支无效 |

`Ver` struct：`major` / `minor` / `patch`（int）+ `pre`（string，空 = 正式版）。

## 版本与比较

- 版本形态 `MAJOR.MINOR.PATCH[-pre]`；总长 ≤64，数值段每段 ≤9 位；
- 比较按 major/minor/patch 数值；预发布**低于**正式版；
- 预发布标识符按段比：数字段数值比、字母段 ASCII 字典序、**数字段 < 字母段**、
  前缀相同则段多者大（`1.0.0-alpha < 1.0.0-alpha.1 < 1.0.0-alpha.beta < 1.0.0-beta`）。

## 约束语法（v1 子集）

| 形态 | 语义 |
| --- | --- |
| `^1.2.3` | 同最左非零段：`>=1.2.3 <2.0.0`；`^0.2.3` → 同 0.2；`^0.0.3` → `=0.0.3` 起 |
| `~1.2.3` | 同 MAJOR.MINOR：`>=1.2.3 <1.3.0` |
| `=1.2.3` / `1.2.3` | 精确 |
| `>=` / `>` / `<=` / `<` / `!=` | 比较运算 |
| `1.x` / `1.2.x` / `*` | 通配（`1.2.*` 同 `1.2.x`） |
| 裸 `1.2` / `>=2` | 两段/单段规范化：`1.2` ≡ `1.2.x`、`>=2` ≡ `>=2.0.0`（npm/Composer 语义） |
| 空格 | AND（`>=1.2.0 <2.0.0`） |
| `\|\|` | OR |

**预发布规则**：预发布版本只被**显式包含预发布**的约束选中（`^1.2.3` 不选中
`1.2.5-alpha`；`>=1.2.0-alpha` 与 `=1.2.5-alpha` 选中）；`*`/空约束同样不选中。

## 限制

- 仅 v1 子集：build 元数据段（`+build`）、范围区间语法（`1.2.3 - 2.0.0`）未提供；
- 标识符含 `e` 的段按 ASCII 字符串比较（如 `1.0.0-1e3`）——比 PHP `is_numeric`
  的数值解释更贴 SemVer 规范；
- 约束串非法项 → 该 OR 分支整体无效（pkg 在校验阶段报错，库层兜底不匹配）。

## 稳定性

用例：`tests/cases/lib_semver_parse.tp`（解析/规范化/非法形态/预发布排序）、
`tests/cases/lib_semver_satisfies.tp`（约束语法全形态 + 预发布规则）。
