# RFC：默认值语义修复（参数空数组默认值 + struct 字段默认值不生效）

> 状态：**已立项，未开工（2026-12-16）**。
> 起因：doc/modules/Db.md 设计稿实测核对（2026-12-16）暴露的两个编译器缺陷——
> 分别卡住 Db P0 前置（§12-6）与构成通用静默错误（§12-7）。
> 性质：**缺陷修复 + 小幅能力放开**，非新特性；两事项同属「默认值」语义族，
> 一个 RFC 收口。
> 实测证据：Db.md §6 实测表；探针 p1/p6/p7（struct 默认值不生效 / `= []` 非法 /
> class 对照生效），均 2026-12-16 于 main 分支复跑。
> 关联：[doc/modules/Db.md](../modules/Db.md) §12-6/§12-7（本 RFC 是 Db P0 前置）、
> 规范 04 章（参数默认值）、17 章（struct 默认值与零值）。

---

## 1. 问题陈述

### 1.1 事项一：`[]` 空数组字面量不能作参数默认值

**现象**：`function query(string $sql, (?string)[] $params = [])` 编译报
`parameter default must be a scalar or null literal`。Db §6 定案的参数签名
（元素可空 + 默认空数组）被此闸门卡死，当前只能降级为「省略默认值 + 调用点显式传 `[]`」。

**根因链**：

1. 闸门在 [src/Checker/CheckDeclTrait.php:795-797](../../src/Checker/CheckDeclTrait.php)：
   参数默认值过 `isLiteralScalar()` 白名单（[1409 行](../../src/Checker/CheckDeclTrait.php)
   定义）——只放行标量字面量、其一元正负与 `null`，数组字面量一律拒绝；
2. 属性默认值是同款白名单（[737 行](../../src/Checker/CheckDeclTrait.php)），
   但**常量路径早已支持数组字面量**（`isConstLiteral` [328-338 行](../../src/Checker/CheckDeclTrait.php)
   递归放行 `ArrayLit`，`const A = [1,2]` 合法）；
3. **类型核对层同样已就绪**：`literalMatchesType` [1428-1438 行](../../src/Checker/CheckDeclTrait.php)
   对 `ArrayLit` 逐元素核对、注释明写「空数组恒匹配」——为数组默认值预留过，
   只是被前一步白名单拦住；
4. 调用点内联消费在 [src/Gen/GenExprTrait.php:1651-1652](../../src/Gen/GenExprTrait.php)：
   实参缺位即把默认表达式塞进调用点——标量平凡；数组字面量内联涉及临时数组的
   引用计数生命周期（ref/unref 配对），是当年收白名单的合理动机。

**结论**：不是设计拒绝，是**半成品闸门**——Checker 类型层已备好，Gen 内联层
对「空数组」这一特例其实也是平凡的（共享空数组/零值表达式），只差放行与核验。

### 1.2 事项二：struct 字段默认值静默不生效

**现象**：`public string $host = "127.0.0.1";` 写在 struct 上**语法通过、零值恒为空/0**；
同样写在 class 上生效（探针 p8 → `[127.0.0.1]`，p1/p6 → `[]`）。无任何警告——
静默拿到零值比报错危险。

**根因链（Checker 存了、Gen 没人读）**：

1. **Checker 接受**：[CheckDeclTrait.php:736-750](../../src/Checker/CheckDeclTrait.php)
   对 class/struct 字段一视同仁，`hasDefault`/`default` 照存符号表；
2. **class 有消费路径**：`emitPropDefaults`（[GenDeclTrait.php:1198-1218](../../src/Gen/GenDeclTrait.php)
   生成 `self->field = default;`）挂在 **genNewHelper 构造打底**（[1089 行](../../src/Gen/GenDeclTrait.php)）
   与 **JSON 缺字段打底**（[GenJsonTrait.php:292](../../src/Gen/GenJsonTrait.php)）两处——
   所以 class 两条路都拿到默认值；
3. **struct 四条初始化路径全不消费**：

   | 路径 | 落点 | 现状 |
   | ---- | ---- | ---- |
   | 声明零值 `$c:Config;` | [GenStmtTrait.php:224](../../src/Gen/GenStmtTrait.php) → `zeroValue` | 查零值不查 default |
   | 字面量省略 `Config{port: 1}` | [GenExprTrait.php:1721-1723](../../src/Gen/GenExprTrait.php) `genStructLit` | `trivialZero ?? '0'`，注释写死「取零值」 |
   | `new` 构造打底 | [GenExprTrait.php:1689](../../src/Gen/GenExprTrait.php) `genConstruction` | `zeroValue($class->code)` 打底后跑用户构造器 |
   | 兜底 return / JSON 缺字段等 | [Gen.php:321 `zeroValue`](../../src/Gen/Gen.php) struct 分支 | 只给非平凡字段（String）显式零，不查 default |

   其中 **3/4 条汇聚在 `zeroValue`**——它是修复的主落点。

**规范冲突点（须先拍板）**：17 章对比表现写 struct「默认值 = 字段零值」、
「`$p:Point;` 合法，零值 {0.0, 0.0}」。修复后语义应为
**「字段有 default 取 default，无 default 取零值」**（与 class 字段默认值、
C++ 成员初始化器一致）；`Point` 无默认值字段，既有行为与既有用例不受影响。

## 2. 修复方案

### 2.1 D1（事项一）：放行空数组参数默认值

- **首期范围只放空数组 `[]`**（Db P0 刚需、生命周期最简单）：
  `isLiteralScalar` 旁路新增「`ArrayLit` 且 `items === []`」判定
  （参数与属性两处调用点是否同步放行——属性 `= []` 同属刚需场景，一并放）；
- 类型核对无需新代码：`literalMatchesType` 的 ArrayLit 分支已支持，空数组恒匹配；
- **Gen 调用点内联核验**（[GenExprTrait.php:1651](../../src/Gen/GenExprTrait.php)）：
  确认空数组默认值内联进调用点的生成形态（共享空数组常量 or 零值表达式）、
  引用计数配对正确——这是唯一需要实测的环节，探针先行；
- **非空数组字面量默认值（`=[1,2]`）列二期**：Checker 类型层已备好，但
  非空数组进调用点/属性初始化的 RC 生命周期与常规数组字面量路径（hoist/flush）
  的交互未核验，不与本修复混装。

### 2.2 D2（事项二）：struct 字段默认值接通

- **主落点 `zeroValue`**（[Gen.php:321](../../src/Gen/Gen.php) struct 分支）：
  按字段查 `hasDefault`——有 default 生成 `genExpr(default)`（可空类型走既有
  `nullableWrap`），无 default 维持现零值逻辑。3/4 条路径（声明零值、构造打底、
  兜底 return/JSON 缺字段）自动覆盖，且 class/struct/JSON 三处语义自动对齐；
- **次落点 `genStructLit` 省略字段**（[GenExprTrait.php:1721-1723](../../src/Gen/GenExprTrait.php)）：
  独立实现，同样改「default 优先、零值兜底」；
- `zeroValue(int $code)` 只带 type code——经 `classByCode` 取符号即可，
  无需改签名扩散；
- **规范同步（17 章）**：「默认值与零值」小节补字段默认值语义
  （default 优先、零值兜底、三路径一致）；§对比表「默认值」行措辞更新。
  04 章参数默认值措辞如有类型限制描述一并同步（D1）。

### 2.3 顺序与依赖

D1 先行（解锁 Db P0，工作量小、风险低）；D2 独立（通用缺陷，优先级不因 Db 而变）。
两者无代码依赖，可分批提交。

## 3. 阶段与验收

| 阶段 | 内容 | DoD |
| ---- | ---- | ---- |
| D1 | 空数组参数/属性默认值放行 + Gen 调用点内联核验 + 04 章措辞 | 探针（`(?string)[] $params = []` 声明 + 调用点缺位）过；`php tests/run.php` 158 零回归；新用例入 `tests/cases/`（含标量默认值回归、`leaks=0` 断言——临时数组 RC 配平）；Db.md §6 实测表标记已解 |
| D2 | struct 默认值：`zeroValue` 汇聚点 + `genStructLit` 省略 + 17 章规范 | 探针 p1/p6 复跑输出 `[127.0.0.1]` / `{port:1, host:"127.0.0.1"}`；四路径用例（声明零值 / 字面量省略 / new 构造打底 / 兜底 return）+ JSON struct 缺字段用例入 `tests/cases/`；158 零回归；**行为审计**：grep 既有用例中带默认值的 struct 字段，断言随语义更新；Db.md §12-7 标记已修 |

**验收基准**：两阶段各自独立可回滚（单提交），失败即回退不连坐。

## 4. 风险

| 风险 | 缓解 |
| ---- | ---- |
| D2 是行为变化：现有代码若依赖「struct 默认值被忽略拿到零值」 | 当前行为是缺陷且无文档背书；行为审计（DoD 内）+ 全量回归兜底；17 章规范先行合入 |
| D1 空数组内联的 RC 配对错误 → 泄漏/提前释放 | 探针先行 + 用例断 `leaks=0`（tests/run.php 基线自带） |
| `zeroValue` 语义改名后被误用于「纯零值」场景（如 memset 类生成） | 实现时区分 `zeroValue`（纯零）与 `initValue`（default 优先），按调用点逐一核对——不盲目全局替换 |
| JSON struct 缺字段路径顺带获得 default（行为扩展） | 与 class JSON 路径（已打底 default）对齐，属一致性修复；用例覆盖 |

## 5. 非目标

- 非空数组字面量默认值（`=[1,2]`）——二期，见 §2.1；
- 计算型默认值（函数调用、常量表达式以外的运行期值）——默认值仍是编译期字面量；
- struct 构造器参数默认值之外的构造体系改动（`padDefaultArgs` 机制不动）；
- Db 库实现本身——归 doc/modules/Db.md P0/P1。

---

内容由AI生成

---
AIGC:
  Label: "1"
  ContentProducer: 001191340100MA8QP9WJ5400000
  ProduceID: 36007741-05bc-4aff-999b-025848041b88:3774fd4c-7727-42e0-9d2e-3d574502b6bd
  ReservedCode1: ""
  ContentPropagator: 001191340100MA8QP9WJ5400000
  PropagateID: 36007741-05bc-4aff-999b-025848041b88:3774fd4c-7727-42e0-9d2e-3d574502b6bd
  ReservedCode2: ""
---