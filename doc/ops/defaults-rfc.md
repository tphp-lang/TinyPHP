# RFC：默认值语义修复（参数空数组默认值 + struct 字段默认值不生效）

> 状态：**已落地（2026-12-16，D1 + D2；§6.4 遗留同日二轮收口）**——实现与补充发现见 §6 落地记录。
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

## 6. 落地记录（2026-12-16）

**D1 / D2 均已落地**；`php tests/run.php` → **165 通过, 0 失败**（158 原有 + 7 新增用例）。

### 6.1 实际改动

| 层 | 改动 |
| ---- | ---- |
| Checker `CheckDeclTrait` | 新增 `isDefaultLiteral()`（标量/null 字面量，或空数组 `[]`；二轮放开为非空数组字面量）；参数 / 属性 / 接口属性三处默认值闸门改用之（初版文案 `... a scalar, null, or empty array literal`，二轮改 `... a scalar, null, or array literal`）；新增 `annotateDefaultType()` 回填数组默认值节点类型 |
| Checker `CheckExprTrait` | 新增数组字面量实参上下文检查（初版名 `checkArrayLitArg`，二轮统一为期望类型机制 `checkExprWith` + `checkArrayLitWithExpect`，见 §6.4），接入 `checkArgs` / `checkClosureCallArgs` / `checkStructLit` 三处（见 §6.2） |
| Gen `Gen.php` | 新增 `structFieldInit()`（default 优先、零值兜底），`zeroValue()` struct 分支改用它 |
| Gen `GenExprTrait` | `genStructLit` 省略字段改用 `structFieldInit()` |

### 6.2 实施中发现的 RFC 未覆盖项（已一并修复）

1. **数组默认值 AST 没有类型标注**（原 §2.1「类型核对无需新代码」只对了一半）：
   Checker 的默认值闸门只跑 `literalMatchesType`，从未 `checkExpr` 默认值表达式，
   节点 `type` 保持 `Type::NONE`。标量字面量在 Gen 侧不读 type 字段所以侥幸可用；
   空数组字面量进 `genArrayLit` 要读 `arrayElemOf($e->type)` / `arrayElemFlags($e->type)`，
   未回填会生成 `tphp_arr_new(sizeof(void), 0, 0)`。已在三处闸门通过后回填
   `type = 声明类型`（`annotateDefaultType`）。
2. **调用位数组字面量无上下文定型**（D1 的 Db 用法实为被此卡住）：
   - `(?string)[] $params = []` 声明修好后，`query("x", ["a"])` 仍报
     `expected ?string[], got string[]`（数组不变型：`(?string)[]` 元素是
     `tphp_opt_String`，与 `string[]` 布局不同，不能协变）；
   - 显式传空字面量 `fill([])` 更严重：`[]` 在调用位仍是裸 `Type::I_ARRAY`，
     `genArrayLit` 生成 `tphp_arr_new(sizeof(void), 0, 0)` → 元素尺寸 1 字节，
     push 后读回错值（实测 `fill([])` push 123456 读回 64）——潜在堆越界写。
   修法：调用实参与 struct 字面量字段值位置复用赋值位的 `checkArrayLitAgainst` 并把节点
   类型回填为形参类型（二轮该机制推广为 `checkExprWith`，覆盖位点见 §6.4）；Gen 侧无需改动。
   用例 `tests/cases/04_array_literal_arg_context.tp` 钉住两种形态。
3. **接口属性默认值闸门**（原 §2.1 只提参数与属性）：`registerIfaceProp` 同款白名单
   一并放行 `[]` 并回填类型，避免三处闸门漂移。

### 6.3 核验结果

- D1 探针：`query("select 1")` → `n=0`；`--mem-stats` → `arrays 1/1 ... leaks=0`
  （内联形态是调用点 hoist 的**新鲜空数组临时**，不是共享常量/零值表达式；语句尾释放配对）；
- D2 探针：p1 复跑输出 `[127.0.0.1] 3306`，`Config{port: 1}` 的 host 取默认值；
  四路径（声明零值 / 字面量省略 / new 构造打底 / fallback return）+ 嵌套 struct + JSON 缺字段均验证；
- 行为审计：全仓（tests/cases + lib + examples）扫 struct 字段默认值仅两处——
  `16_err_in_struct.tp`（`0.0`）与 `json_nested.tp`（`zip = 0`），均为零值默认，语义无变化；
- 新增用例（7）：`04_param_default_empty_array.tp`、`04_array_literal_arg_context.tp`、
  `04_err_param_default_nonempty_array.tp`、`04_err_param_default_array_type.tp`、
  `04_err_prop_default_nonempty_array.tp`、`17_struct_field_default.tp`、
  `json_missing_field_default.tp`（其中两个「非空数组默认值拒绝」用例二轮已由
  `04_err_param_default_nonliteral_array.tp` / `04_err_prop_default_nonliteral_array.tp`
  / `04_err_prop_default_static_array.tp` 取代，见 §6.4）；
- 规范同步：17 章「默认值与零值」+ 对比表；04 章「默认值」；Db.md §6/§12-6/§12-7/§13 标记已解。

### 6.4 后续收口（2026-12-16 二轮）

原遗留三项收口结果：

1. ✅ **非空数组字面量默认值**：`isDefaultLiteral` 放开到「元素全为字面量的数组字面量」
   （`isConstLiteral` 递归）；`literalMatchesType` 支持可空类型提升（`T` 字面量 → `?T`）；
   `annotateDefaultType` 递归回填嵌套数组类型。参数 / class 属性 / struct 字段 / JSON 路径
   实测通过（tcc + gcc）。
2. ⛔ **数组类型协变**：不做（`string[]` 与 `(?string)[]` 元素布局不同，物理上不能共享存储；
   04 章规范已明示）。
3. ✅ **内建数组方法实参上下文定型**：`bmArg` 改走 `checkExprWith`（`pushAll(["a"])`、
   `pushAll([])`、嵌套 `push([1, 2])` 等按形参元素类型定型）。

同一族上下文定型统一机制（`Checker::$expectedType` + `checkExprWith` +
`arrayContextOf`/`checkArrayLitWithExpect`），覆盖位点：

- 声明 / 赋值（原有，扩展到可空数组目标 `?T[]`）；
- 调用实参（用户函数 / 方法 / 静态 / 构造 / 闭包变量调用）；
- struct 字面量字段、内建方法实参、`return`、箭头闭包末表达式；
- 三元两分支、`if` 表达式 / `match` 分支、`or {}` 兜底块末表达式；
- 嵌套数组字面量递归定型（`checkArrayLitAgainst` 元素位改用 `checkExprWith`，`[[]]` 不再
  退化成裸 `I_ARRAY`）；可空数组目标字面量按内层数组定型，可空包装由消费侧 `nullableWrap` 生成。

同轮发现并修复的关联缺陷（默认值 / 数组字面量触发或暴露）：

1. **JSON 覆盖默认数组泄漏**（class `emitPropDefaults` 数组 + struct `zeroValue` 数组被 fill
   覆盖未 unref，实测 leaks=4/1）：struct decode 入口改纯零打底（`structInitValue(..., false)`，
   默认值统一由 fill 的 `emitPropDefaults` 写入，不再重复打底）；`jsonFillValue` 数组分支与
   可空 null 分支覆盖前 `jsonReleaseDest` unref 旧值。用例 `json_default_array.tp`。
2. **or 上下文零值占位泄漏**（`!int[] or {}` 实测 leaks=2；带默认值 struct 的 `!T` 返回在
   `or { error(ERR) }` 下同样泄漏）：`wrapFailable` 的 `__ov` 改 `blankValue`（数组 NULL /
   struct 纯零，不分配）；`genOrExpr` 的 `!T` 分支改唯一临时结果变量并把兜底值写入改走
   `rcAssignText`（释放 call 错误路径带回的旧值、借用兜底值补引用）。`f(false) or { [] }`
   由「错值 + leaks=2」转为正确输出 + leaks=0。
3. **struct 字面量堆字段 move 语义未生效（UAF / 堆破坏）**：`rcStmtEnd` 忽略
   `rcHoist(..., flushable=false)`，把 move 进 struct 的数组字面量字段在语句尾 unref 掉
   （`$t = T{ids: [9]}` 实测堆损坏 0xC0000374，既有缺陷）。修法：`rcStmtEnd` 跳过
   flushable=false（与 `genReturn` 的 flush 规则对齐）；`isFreshProducer` 纳入带堆字段的
   struct 字面量（借用赋值路径 `rcAssignText` 曾把字面量文本求值两次，if/match 表达式分支
   的 struct 默认数组实测 leaks=2 → 0；`genArgs`/`genArrayLit`/方法接收者等 hoist 点随之
   正确释放调用方副本）；`genArrayLit` 对带堆字段 struct 字面量元素 hoist + 语句尾 unref。
   用例 `17_struct_default_ifexpr.tp`。
4. 历史小清理：`checkArrayLitAgainst` 调用位曾有 `if (!void)` 恒真判断，已顺手移除。

### 6.5 三轮收口（2026-12-16 同日，§6.4 留档的四项既有问题）

1. ✅ **`?struct` 可空结构体**（此前生成非法 C——`Table::isRefLike` 把 struct 当引用型、
   与 `cType` 的值结构处理互相矛盾）：按规范 17 章实现内联 tag——`isRefLike` 排除 struct、
   每个 struct 生成 `tphp_opt_<tag>` typedef（`{ bool ok; S v; }`，紧随定义按值依赖拓扑排序
   发放）与 ok 守卫的 opt ref/unref 助手；判空收窄 / `or` / `?->` / JSON / dump / match null
   模式全链路走 `.ok/.v`。**struct 按值互包含（含可空字段）新增 Checker 编译错**（无限大小，
   规范 17 章）。同轮顺带修复：可空形参收 fresh 实参时 hoist 临时被声明成 tag 结构的
   双重包装（`?S` 收 `S{}`、`?string` 收拼接串实测非法 C）。用例 `tests/cases/14_nullable_struct.tp`。
2. ✅ **静态属性非标量默认值**（`static string $x = "..."` 等 C 常量初始化失效）：编译器
   生成 `tphp_static_props_init()` 在 main 开头写入运行期初始化（string lit/empty、数组构建、
   struct 零值），堆值退出经 `tphp_static_props_cleanup()`（atexit / freestanding 退出链）
   统一 unref。**静态属性数组字面量默认值随之放开**（此前 Checker 拒绝）。静态 props 的
   堆值退出清理也覆盖 `lib/Http` 类运行期赋值场景。用例 `tests/cases/12_static_props_runtime.tp`。
3. ✅ **带堆字段 struct 的数组字段级 RC**（`Row[]` 类数组的释放语义此前整体缺失）：
   runtime `Array` 增加 `elem_ref/elem_dtor` 函数指针（编译器在创建点写入 per-struct 助手），
   unref / clear / clone / push_all / insert / ref_elem 按元素调用；push 与下标覆盖走
   「借用语义补 incref + 释放被覆盖槽位」，pop/removeAt 所有权随元素移出（move-out，
   顺带修复堆串 pop 的槽位泄漏——既有）；sort 的 `__ev` 副本补 incref/unref（顺带修复
   堆串排序的悬垂——既有）；foreach / map / filter / reverse / slice 创建点与绑定全部接通，
   Checker 解除「for 迭代堆字段 struct 数组不支持」限制（`elemBindCode` struct 分支同步
   修正——此前误走 get_obj 指针读取）。用例 `tests/cases/08_struct_array_rc.tp`。
4. ✅ **接口属性不接受数组类型**（parser 以「类型后是否紧跟 `$var`」预判成员种类，
   `int[] $tags` 被误判为常量）：改为先解析完整类型再分派属性 / 常量。
   用例 `tests/cases/13_iface_array_prop.tp`。

测试：**172 通过, 0 失败**（+2：`08_struct_array_rc.tp`、`13_iface_array_prop.tp`、
`12_static_props_runtime.tp`、`14_nullable_struct.tp`；`04_err_prop_default_static_array.tp`
随静态数组默认值放开删除）。`cross.php`（4 目标 + no-main）与 `dot.php` 全绿；
tcc / gcc 双编译器验证。

仍不做：数组类型协变（物理布局不可行）。`Json::encode/decode` 顶层目标仍限
struct / class（数组顶层是独立能力缺口，未列本 RFC）。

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