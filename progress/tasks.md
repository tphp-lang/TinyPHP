# 任务记录

> 2026-11-30（三）：**阶段 6 ✅ / 阶段 7 ✅ / 阶段 8 ✅ 均完成**（阶段 8：run 60 / cross 5 / dot 7 全绿）。
> 2026-11-30（续二）：**#22/#23/#24/#25 规范修复完成并提交 `25e1478`**，run 68 / cross 5 / dot 7 全绿。
> 2026-12-01：**常量块复检完成**——首字母大写、覆盖可见性收窄、类常量数组（#5）、`static::` 延迟绑定四项落地，run 77 / cross 5 / dot 7 全绿，已提交 `6103633`。
> 2026-12-01（续二）：**编译器用户可见输出全部改英文**（诊断/CLI/`--help`/panic 文本，+45 条 expect-error 同步），提交 `552abef`，77/5/7 全绿。
> 2026-12-01（续三）：**10 命名空间用例落地**（run.php 多文件支持 + 5 用例 + Parser 裸名别名解析修复），82/5/7 全绿。
> 2026-12-01（续四）：**examples 03/04 重建 + legacy 语义缺口补齐**（闭包 use 捕获/instanceof/:self 链式 +5 用例），87/5/7 全绿。
> 2026-12-01（续五）：**legacy 目录删除（70 文件）+ 挂账项 #2/#3/#6/#10/#11 全部处置**——
> 匿名类删除（#11）、接口静态方法 + `: self` 延迟绑定落地（#10，含 R29 类→接口赋值漏 incref 修复）、
> in/for 边界反例固定（#6）、接口方法默认值改编译错误（#3 关闭）、接口 `?->` 反例固定（#2 转 P3）。
> **95/5/7 全绿，阶段 9 完成。**
> 2026-12-01（续六）：**阶段 10 完成**——README/doc 全量重写对齐 17 章（README/compiler/grammar/
> type/closure/function/memory/not-doing，phpc.md/package.md 删除，analysis.md 历史存档横幅）、
> runtime 死代码清理（#18：cmem 统计 + tphp_str_c）、R34 内联临时取属性泄漏修复
> （genPropFetch 补 rcHoist + 用例 12_inline_prop）。**96/5/7 全绿，十个阶段全部完成。**
> 2026-12-02：**维护批次**——#31 嵌套闭包修复（pendingClosures 收集，thunk 定义提升到文件作用域，
> 用例 03_closure_nested）+ #33 heredoc 按用户裁决「删实现（严格按规范）」（Scanner 报错+跳体恢复，
> TokenKind/Parser/文档同步，反例 06_err_heredoc/06_err_nowdoc）。**99/5/7 全绿。**
> 2026-12-02（续二）：**稳健性批次 + #2**——#15 范围上限溢出 panic、#21 INT_MIN/-1 panic、
> #16/#20 报错文案、#13 标签深度断言化、#2 接口 `?->` 落地（接口值 null 形态修复：
> `(TphpIface){0}`）。**104/5/7 全绿。**
> 2026-12-02（续三）：**重构收官**——refactor-plan 第八节最终验收清单 6 项全部核对通过
> （17 章用例覆盖 / README 与管道示例实测 / run 104 全绿含 leaks=0 / cross 5 + dot 7 /
> grep 无残留 / doc 与 README 同步）。**实现侧无挂账，项目进入维护态**（余 5 项待规范定稿）。
> 2026-12-02（续四）：**余 5 项按用户裁决全部关闭，台账清空**——#4 `err`→`ERR`（顺带修
> 注入条件反转 bug）、#14 维持现状、#17 支持 `1_000`、#19 `panic:` 前缀、#32 规范写明
> 不支持链式；规范 TinyPHPGrammar 04/05/09/15 章同步。**run 108 / cross 5 / dot 7 全绿。**

## 已完成：阶段 10 — 文档同步与收尾（2026-12-01）

1. ✅ **删除规范外文档**：doc/phpc.md、doc/package.md
2. ✅ **README.md 全量重写**：开篇示例（interface + or{} 兜底）实测跑通；语言概览对齐 17 章；
   CLI 对齐现行 --help；多文件命名空间目录映射规则；生成 C 示例用真实产物
3. ✅ **doc/ 七份重写/清理**：grammar.md（EBNF 速查）、type.md（现行类型总表）、
   closure.md（fn 类型 + 捕获，$this 不可用/嵌套闭包限制实测确认）、function.md（内置清单）、
   memory.md（删 phpc/map，补借用 vs 装箱所有权）、release.md（删 ext/）、
   not-doing.md（object/匿名类改「不做」）、analysis.md（历史存档横幅）
4. ✅ **runtime 死代码清理（#18）**：cmem 统计 + tphp_str_c 删除，--mem-stats 输出去 cmem 字段
5. ✅ **R34 修复**：`(new X())->prop` 内联临时泄漏——genPropFetch 补 rcHoist；用例 12_inline_prop
6. ✅ 全量 96/5/7 全绿

## 已完成：阶段 9 — 测试与示例重建（2026-11-30 开工，2026-12-01 续五完成）

## 已完成：阶段 6 — 错误处理（2026-11-30 收尾）

### 已实现（本轮全部落地，既有 27 用例无回归）
1. ✅ 判空收窄：`!= null` 分支收窄、`== null` 守卫子句（提前 return 后收窄）、`&&` 短路收窄——复用 instanceof 收窄机制（narrowFacts/nullNarrowFact）；Gen 侧值类型 tag 读 `.v`（varReadText）
2. ✅ `?->` 可空链：Scanner 新 token QuestionArrow；PropFetch/MethodCall.nullSafe；Checker 接收者须为可空具体类（接口/struct/值类型接收者报错挂账）；结果 = nullableOf(member)；Gen 合成非空接收者（trustedNonNull 跳过冗余空检查）+ 堆字段 incref + 值型成员回绕 {true, v}
3. ✅ or{} 两种形式：?T 空值兜底（genOrNullExpr：结果收窄为 T、块尾=兜底值、跳转块不产生值）+ !T err 兜底（genOrErrExpr 原机制）；块内 return/break/continue；不可达兜底值告警；or 挂接移到 parsePipe（优先级 13、orAttachable 句法白名单、**中部禁用报错**、or 后禁 ->/::、块体裸尾）
4. ✅ error()：!T 函数体内 = 软 raise（err_set + 返回零值，调用点 or{} 捕获或就地 panic）；其余上下文 = 硬 panic；可作 or 块尾（永不返回与任何 T 兼容）；error() 后不可达告警
5. ✅ 非空返回路径分析：bodyTerminates（return/error/if-else 双分支）；非空返回类型缺 return → 编译错误
6. ✅ wrapFailable 门控：仅 !T（mayPanic）调用交互 err；非 or 路径**就地 panic**（无隐式传播）；非 !T 调用零开销直调
7. ✅ runtime：err_uncaught 输出改 panic 风格（"panic: msg"）

### 顺手修复的既有 bug（本轮第 3 批）
| bug | 说明 |
| :--- | :--- |
| **可空类属性解析死循环** | parseMemberList 不识别 `?` 前缀类型（isTypeStart 不含 Question）→ 成员解析脱轨 → 无限报错循环 OOM。此前无用例声明过可空属性。已修：typeRef 判定加 Question |
| **nullableOf 非幂等** | `?->` 链式时 nullableOf(?Pet) 产生 ??Pet（规范 14 章 ??T 非法）→ 第二段 ?-> 接收者判定失败。已修：已可空直接返回（幂等折叠） |
| **空函数体 lastReturned 残留** | `function f(): ?int {}` 继承上一函数的 lastReturned=true → 隐式 null 兜底 return 没生成 → TCC 视为 void 函数。已修：genBodyStmts 入口重置 |
| **genExpr CallExpr 双层包裹** | genExpr 尾部残留历史 wrapFailable + genCall 内聚包裹叠加（error() 触发 `void __r` 非法 C）。已修：包裹内聚 genCall，genExpr 直返 |

### 收尾调试记录（2026-11-30，已解决）
**原余项：06_nullable tp:89 TCC `';' expected (got '}')` → 已修复（issues.md R11/R12）**

- 定位：用 `/^\s*#line .*$/m` 剥离 #line（保留行数）→ 真实错误在生成 C 的 **raw 179**（`?->` 语句表达式），
  最小 C 复现确认 TCC 行为。
- 根因 ①：**if/else 不能作 GNU 语句表达式末项**——其值为 void，赋给 `?T` 报
  「cannot convert 'void'」（`({... if/else ...})` 形态本身在 GCC/TCC 下均非法）。
- 根因 ②：else 分支内嵌套 `({...})` 缺尾分号 → TCC `';' expected`。
- 修复：`genNullSafeMember` 改为两分支写入临时 `__v`、末尾 `__v;` 作值表达式（与 or{} 生成形态一致）。
- 修复后暴露 **leaks=1**（v2 二分定位 `pick()?->chain or {}`）：根因 ③——`genOrNullExpr`
  未像 `genOrExpr` 那样保存/恢复 `rcStmtReleases`，块内 rcStmtBegin 清掉外层 hoist（`__h0`）的
  释放登记 → 释放语句丢失。已补保存/恢复。

### 验收结果（2026-11-30）
`tests/run.php` **35/35**（06 系列 9/9，含 leaks=0）；`cross.php` 5/5；`dot.php` 7/7 —— 全绿。

## 已完成：阶段 7 — 表达式与运算符（2026-11-30，提交 `bc0fa76`）

### 落地内容
1. ✅ 14 级优先级核对（binPrec 按规范 16 章重排注释与条目）；修正 **`!in` 缺 minPrec 守卫**——
   `$a + $b !in $c` 原会被解析为 `$a + ($b !in $c)`，现按比较级（7）正确解析
2. ✅ 删位运算 `| ^ & << >>`、`**`、`.` 拼接、`?:`、非规范复合赋值（`&= |= ^= <<= >>= **= .=`）：
   Parser 报错 + 规范替代写法提示 + 吞右操作数恢复；`===` 阶段 2 已由 Scanner 拒绝；
   Checker/Gen 对应死分支同步删除（含 opText 表瘦身）
3. ✅ `&` 引用参数全链路：`int &$x` 声明（禁 `?T`/默认值/`...` 组合/string，调用处写 `&`/返回引用/闭包参数/常量实参
   均拒绝）→ Param/ParamSymbol/VarSymbol.byRef → C 签名 `ct*`（全局/方法/vtable/itab/fnPtrCast 全部覆盖）→
   读写 `(*name)` 解引用 → 调用点取址（`&变量`、`&属性`、数组元素经 `tphp_arr_elem_ptr` + 逐层冻结检查）→
   RC：入口不 incref、出口不登记（借用语义，赋值逻辑天然正确）
4. ✅ `++/--` 与复合赋值（`+= -= *=`）整型溢出 panic：≤32 位拓宽 64 位计算 + 目标范围检查；
   i64/u64 走 prelude 新增 `tphp_add/sub/mul_i64/u64` 检查助手（数组元素 raw/int 路径同步覆盖）
5. ✅ string `+` 拼接与混合类型报错细化（`+` 提示 strval、其余算术提示「string 只能用 + 拼接」）；
   数组 `+` 报错带 `concat/pushAll` 替代写法（规范 16 章）
6. ✅ or 左侧白名单补**完整三元**（规范 16 章解析示例 `$a ? $b : $c or { $d }`）

### 顺手修复的既有 bug（issues.md R13-R15）
- `in [字面量数组]` 泄漏（genBinary 右值新鲜堆值未 hoist）→ rcHoist
- genAssignStmt 推断声明启发式误伤引用参数（rcScopeFind 未登记 byRef 参数 → C 重定义）
- methodSignature 非静态分支漏引用参数 `*`（与调用点/vtable 类型不匹配）

### 验收结果（2026-11-30）
`tests/run.php` **55/55**（07 系列 20 用例：运算符全套 / 19_pipe 按 `##` 重建 / 引用正反例 / 溢出 panic，含 leaks=0）；
`cross.php` 5/5；`dot.php` 7/7 —— 全绿。决策已录入计划第六节「阶段 7 落地新增决策」。

## 已完成：阶段 8 — 内置方法与函数（2026-11-30，提交 `a343a67` `61e3f03` `50ef909` `1816dbc`）

### 落地内容（四批次，每批全绿后提交）
1. ✅ 数组方法 32 个（08 章）：查询 get/first/last/indexOf/contains/sum/min/max/count 等、
   修改 push/pop/shift/unshift/insert/removeAt/sort/sortBy/reverse/unique/clear/concat/slice/join 等、
   回调 map/filter/reduce/any/all/find/findIndex；可空返回语义按规范（`pop/get/min/max/find → ?T`、
   `indexOf/findIndex → ?int`、空数组 `sum→0`/`any→false`/`all→true`/`reduce→init`）；
   初始化容量按字面量长度（下限 4，规范 08：`[1,2,3]` 容量 3 → push → 6）
2. ✅ 字符串方法 25 个（06 章）：length/substr/slice/split/trim/toUpper/toLower/replace/
   padStart/padEnd/startsWith/endsWith/indexOf/lastIndexOf/repeat/chars/lines 等；
   `substr` 为 UTF-8 字符语义（06 章示例 "obb" 系规范笔误，用例注释标注，期望按 `ob`）
3. ✅ 内置函数（04 章）：`println`/`print`/`printf`（转换符 `dsfexXoc` 全集 + `%%`，
   格式串必须字面量、编译期校验）、`strval/intval/floatval/boolval/sqrt/error/clone`、
   `TPHP_VERSION = "0.3"`；移除 `len/dump/implode/unset`（用例全量迁移
   → `->length()`/`println`）；内置不可重定义、不可作值传递
4. ✅ `println` 全类型：null/标量/数组/具体类名/接口**运行时类名**（TphpVTHead 加 name 字段）/
   枚举 `Color::Red`；整值浮点补 `.0`（规范示例 `7.0`/`5.0`）
5. ✅ `dump(depth)` 自动生成（class/struct；默认深度 1 = 仅顶层展开，字段嵌套对象需 depth ≥ 2）；
   struct 自身层级始终展开、深度只约束嵌套对象；枚举不提供 dump/clone；clone = 数组深拷贝/对象共享 incref
6. ✅ struct→接口装箱（17 章）：`tphp_box_<M>{HEAD; Point value}` + `tphp_vtbox_<M>` +
   `tphp_boxdtor_<M>` + itab 转发 thunk；`instanceof` 对 struct 折叠为 false；赋值/实参/返回全链路装箱 + RC 平衡

### 顺手修复的既有 bug（issues.md R16-R19）
| bug | 说明 |
| :--- | :--- |
| **pop 值型 ?T 裸值** | `__r = get` 把 int 写进 `?struct` 的 tag 位 → 改 `__r.ok/v` 分字段写 |
| **slice 第二参分派** | 对普通 int 也按 tag 解包 / NullLit 生成 `NULL` 赋 tag → 按 NullLit/nullable 分派 |
| **装箱覆盖对象头** | `*__bx = p` 覆盖 rc 字段（unref 变负永不释放）→ 字段级 `__bx->value = __bv` |
| **clone 可空引用漏 incref** | `?Pet` 字段走标量分支 → 堆损坏 0xC0000374 → nullable 解引用后按元素类型分派 |

### 余项（随阶段 9/10）
- issues #5 类常量数组、#2 `?->` 接收者边界（接口/struct）、#3 接口方法默认值、#6 `in` 边界再评
- README/examples 旧语法重建（阶段 9/10）

### 验收结果（2026-11-30）
`tests/run.php` **60/60**（08 系列 5 用例：数组/字符串方法全套、printf、dump/clone、struct 装箱，含 leaks=0）；
`cross.php` 5/5；`dot.php` 7/7 —— 全绿。决策见计划第六节「阶段 8 落地新增决策」。

## 进行中：阶段 9 — 测试与示例重建（2026-11-30 开工，WIP 存档）

见 [../doc/refactor-plan.md](../doc/refactor-plan.md) 第五节阶段 9（端到端验收阶段）：
1. 按 TinyPHPGrammar 17 章**每章 ≥1 用例**重建用例集（01–17 全覆盖）
2. 改写 `tests/legacy/` 旧用例（作参考，旧语法按新规范迁移）
3. examples 重建为 `.tp`（README 最小示例原样跑通）
4. 全量 `run`/`cross`/`dot` 全绿（含 leaks=0）= 端到端验收
- 一并核对：interface `self` 延迟绑定、接口属性契约、匿名类 `new class(...)`（规范无 → 删）、
  struct 数组元素含堆字段的 elem_flags 第 4 种

### 本轮已完成（2026-11-30 开工日）
- **基线确认**：run 60/60、cross 5/5、dot 7/7 全绿（阶段 8 收尾后未动 src）。
- **17 章覆盖盘点**（现有 60 用例 vs 17 章）：
  - 已覆盖：01/02/03/04/05/06/07/08/09/14/15/16/17（01_syntax、02_types、03_fnblock/variadic/struct、
    04_constarray/promoted、05_for/match/goto/in/ifexpr、06_nullable/or、07_operators/pipe/ref、
    08_builtin_methods/printf/dump_clone/struct_iface 等）
  - **缺口**：10 命名空间（无用例）、11 枚举专项（->name/value/values/枚举方法/枚举常量，仅 05_match
    顺带 case 模式）、12 类专项（extends/parent::/静态成员/类常量/继承覆盖，**完全无用例**）、
    13 接口专项（class implements/接口常量/属性契约/instanceof 收窄/接口继承，仅 08_struct_iface 覆盖 struct 装箱）
- **冒烟验证机制可用**（build/smoke_inherit.tp、smoke_enum.tp、ns_test/，未入库）：
  - 继承/parent::/vtable 多态/静态成员/class implements/枚举 ->name/value/from/tryFrom ✅ 可跑
  - 命名空间多文件（use / use function / use const、目录映射）✅ 可跑，leaks=0
- **修复 1 个既有 bug（✅ 已全量测试 60/5/7 全绿并提交 `f8ae6f2`）**：类名嵌入 C 字符串字面量未转义——
  命名空间类（`math\Calculator`）生成 `"math\Calculator"` → TCC `unknown escape sequence '\C'` 警告 +
  运行时类名错。已修 6 处：GenDeclTrait vtable/vtbox name（2 处）+ GenBuiltinMethodTrait
  dump 截断字面量/enumNameStr/dump helper 类名前缀/echo 类名（4 处），统一走 `cEscape`，
  长度参数用**原串**（C 运行时长度 = 转义前）。

### 本轮已完成（2026-12-01：常量块复检——TinyPHPGrammar 11-30 修订后未同步的实现缺口）

用户指令「检查一下常量那一块，之前更新了 TinyPHPGrammar 但昨晚没同步更新，可能有误差」→ 对照 07/12/13 章
逐条核对，发现 4 个缺口 + 挂账 #5，经用户裁决 **「全部修复」** 一次性落地：

1. ✅ **常量名首字母大写**（规范 07/12 章）：`registerClassConst`（类/枚举常量）与 `LocalConstStmt`（函数级常量）
   各加首字母判定；首字母小写 = 按变量处理的标识符 → 编译错误。
   用例 `12_err_const_lowername`、`12_err_localconst_lowername`
2. ✅ **覆盖常量可见性不可收窄**（规范 12 章「约束与接口常量一致」+ 13 章接口常量只能 public）：
   `checkConstOverride` 增 `$vis` 参数 + `visRank` 比对（private 0 / protected 1 / default 2）；
   `validateImplements` 接口常量循环要求实现侧必须 public。
   用例 `12_err_const_vis_narrow`、`13_err_const_vis_narrow`
3. ✅ **#5 类常量数组**：`emitConsts` 把文件级/类级/接口级数组常量统一收进惰性初始化全局通道，
   `genStaticConstName` 对数组常量包 `tphp_const_ready_*`；只读写保护（`IndexExpr + StaticConst` 基）已补。
   用例 `12_const_array`、`12_err_const_array_write`
4. ✅ **`static::` 延迟静态绑定**（规范 12 章，本轮最大件）：
   - Parser：`parsePrimary` 的 `KwSelf/KwParent` 分支扩为含 `KwStatic`
   - Checker：`resolveStaticClass('static')` 返回当前类（类外 / 闭包内分别报错）；
     `markLsbUse` 在 `checkStaticConst`/`checkStaticCall` 标记 `FnSymbol.usesLsb`
   - Gen：静态方法签名追加隐藏形参 `const int32_t *__lsb`（`paramListC` 按 `usesLsb` 追加）；
     `curIsStatic` 标志（genMethod/genGlobalFn/genClosure 存取恢复）；
     调用点传链——`self::/parent::/类名::` 传 `tphp_tchain_<类>`（静态绑定）、`static::` 传
     实例方法的 self vt 链 / 静态方法的 `__lsb`；仅当「当前类 ∪ 子类」存在覆盖时生成
     `tphp_lsbcall_*` / `tphp_lsbconst_*` 分派器（`switch (__lsb[0])`，链继续下传给用到 `static::` 的实现）
   - 决策（闭包内禁用、`static::$prop ≡ self::$prop`、链传递与分派粒度）已录入
     [refactor-plan.md](../doc/refactor-plan.md) 第六节「阶段 9 落地新增决策」
   - 用例 `12_static_lsb`（15 断言：常量/静态方法/嵌套链下传/实例方法 self vt/struct/继承不覆盖）
     + `12_err_static_scope`、`12_err_static_closure`
5. ✅ **全量验证**：run **77/77**、cross 5/5、dot 7/7 全绿（新增 9 用例）。

### 待办（下次从这里继续）

> **2026-11-30（续二）更新**：用户裁决「除非规范写得有问题，否则严格按规范」→ 一批规范修复已完成并提交
> `25e1478`，见 log.md 同日条目。**下次开工直接从待办③（10_namespace 用例）继续。**

1. ~~全量测试验证 cEscape 修复 → 本地提交~~ ✅ 已完成（`f8ae6f2`）
2. ~~修实现缺口：#22 类常量形式、#23 接口常量/属性契约、#24 枚举常量、#25 values()~~
   ✅ **本轮完成并提交（`25e1478`；#25 前批 `7f570e8`）**：
   - #25 `cases→values` 改名 + 枚举章两处冲突（纯枚举 `->value` 默认 0/1/2、纯枚举 case 自定义整数值）→ 已提交 `7f570e8`
   - #22 类常量槽位 `[可见性] [类型] [const] NAME = 值`（类型可省推导/const 后置可省/省可见性）+
     **类常量覆盖父类（类型必须相同）** → 未提交
   - #24 枚举常量 `public Color DEFAULT = Color::Red`（StaticConst 值 + isEnumCase）→ 未提交
   - #23 接口常量/属性契约全链路（InterfaceDecl/Symbol + parseInterfaceRest 三成员 +
     registerIfaceConst/Prop + checkStaticConst 接口名 + validateImplements 覆盖校验与**属性合成** +
     Gen 接口宏）→ 未提交；属性契约矛盾已裁决「沿用接口默认值（示例优先）」
   - 新增 7 用例：11_enum_const、11_err_enum_const_case、12_class_const、12_err_const_start/oldorder/nomismatch/type_value
   - **未提交改动清单见 log.md 2026-11-30（续二）**
3. ~~**17 章缺口用例**：10_namespace~~ ✅ **2026-12-01（续三）完成**：
   - `tests/run.php` 支持多文件用例（casesDir 子目录 + main.tp 入口，递归收集 .tp，expect 块从 main.tp 头部提取）
   - 正例 `10_namespace/`（use 单个/分组/别名、use function、use const 同名常量别名区分、全名直接使用、
     相对引用+可变参数、查找顺序 3 全局命名空间、命名空间内 enum/struct）+ 4 反例
     （映射不一致/缺失/根目录声明 namespace/use 缺失类型）
   - **顺带修 Parser 裸名解析缺口**：`resolveFunctionName`/`resolveConstName` 补 classImports 回退——
     `use math\Point;` 后 `Point(...)` 裸构造与 `Point{...}` 字面量原报 `undefined function/class`
     （裸名只查函数/常量导入表，不查类导入表）
4. ~~legacy 语义用例改写（类/接口/闭包/命名空间）、examples 03/04 重建~~ ✅ **2026-12-01（续四）完成**：
   - **examples/03_array_string、04_class 重建**（`array<>`→`T[]`、`double`→`f64`、`foreach`→`for` 六式、
     `echo` 多参→`println`/`print`、`.`→`+`、`var_dump`→`println`、`(string)` cast 保留、`$a[] =`→`->push()`、
     前缀声明→`$x:Type` 后置），编译运行全过
   - **legacy 语义盘点**（82 用例对照）：管道/收窄/判空/泛型数组方法等已被新用例覆盖；
     **真缺口 = 闭包 use 捕获、instanceof、:self 链式**——迁移 4 个 legacy 用例语义：
     - `05_closure`（自 20_closure + 66_closure_callable_use）：箭头闭包自动捕获 / use 按值 /
       引用捕获 use (&$x) 盒子逃逸 / 返回闭包 / 捕获 fn 变量与 fn 形参体内调用 / 管道传闭包
     - `05_err_closure_use`、`05_err_closure_ghost`（自 23/21）：未 use 报文
       `must be captured with use (...)`；箭头闭包引用未定义变量
     - `13_self_chain`（自 24）：c.i32→i32，: self 链式返回
     - `13_instanceof`（自 52）：abstract 已删 → 普通父类；类层级/接口/枚举/编译期折叠 false
   - **legacy 目录处置（待用户决策）**：未删除——58 个 .php 用例中约半数是规范外特性
     （anon class/abstract/final/unset/PHP 标签），作历史参考保留；若决定删除请明确指示
5. ~~挂账项：#2 `?->` 接收者边界、#3 接口方法默认值、#6 `in` 边界再评（#5 类常量数组 ✅ 2026-12-01 已关闭）~~
   ✅ **2026-12-01（续五）全部处置**（#10/#11 一并完成，R29 段错误修复，95/5/7 全绿）：
   - **#11 匿名类删除**：parseAnonClass/合成升格/isAnon 全链路清除，`new class` 报错 + 花括号深度恢复；反例 12_err_anon_class
   - **#10 接口核对**：落地规范 13 章两处实现缺口——**接口静态方法**（原实现拒绝；InterfaceSymbol.staticMethods
     独立存储不进 itab + validateImplements 校验）与**接口 `: self` 延迟绑定**（签名记接口码 + retIsSelf，
     实现类按自身码匹配；itab 槽位经 tphp_selfret_* thunk 包装 TphpIface，struct 装箱）；用例 13_iface_self、13_iface_props
   - **#6 反例固定**：16_err_in_struct、16_err_in_nullable（元素可空须写 `(?int)[]`，规范 14 章括号消歧）、09_err_for_nullable
   - **#3 关闭**：接口方法参数默认值 Parser 拒绝（itab 调用点不补缺省实参，实测 C 层 too few arguments——陷阱）；
     反例 13_err_iface_param_default
   - **#2 固定**：接口 `?->` 保持显式报错；反例 13_err_iface_nullsafe；转 P3
   - **R29**：类 → 接口赋值借用漏 incref（段错误）——genAssign/genLocalDecl 的新鲜值豁免改为仅 struct 装箱
6. ~~全绿 → 收尾 progress → 本地提交~~ ✅ 已完成

### 记录：发现但未修（log.md 2026-11-30（续二）「发现但未修」节）

- 接口常量值不支持枚举 case 引用（collectInterfaces 先于 collectEnums——规范 13 无此写法，暂按现状）
- struct 不实现接口（规范 17），未做属性契约交叉用例

## 已解决的 review 项（2026-11-30 用户拍板）

| 事项 | 决策 | 落地 |
| :--- | :--- | :--- |
| for 表达式示例注释 `// 20` | 注释写错了，纠正 | 规范 09 章改为 `// 6` 并补语义说明；for(true) 示例 `// 10` → `// 12` |
| goto 禁跳入更深的块 | 接受（Go 同款约束） | 规范 09 章 goto 注意事项补正式规则；实现保持 |
| 构造器属性提升 | 纳入（≡ 显式声明 + 构造体开头隐式赋值的语法糖） | Parser 脱糖实现（含 struct）；12 章转正为正式语法；尾逗号参数表顺带支持 |
| 常量类型范围 | 对象不做；**数组常量必须支持** | 07 章修订（标量 + 数组，排除对象并写明理由）；实现：惰性初始化全局 + frozen 只读标记 + 编译期写拒绝 + 别名写运行时 panic |

## 阶段 4 余项（未变，下次顺手）

| 事项 | 处理时机 |
| :--- | :--- |
| ~~interface 核对：接口中 `self` 延迟绑定、接口属性契约核对~~ ✅ 2026-12-01（续五）落地并验证（13_iface_self/13_iface_props） | 已完成 |
| ~~struct→接口赋值（装箱）、struct 的 instanceof~~ ✅ 阶段 8 已落地（box/vtbox/itab thunk + fold false） | 已完成 |
| struct 数组元素含堆字段的释放（elem_flags 需扩展第 4 种） | 待评估（现 Checker 报错拒绝） |
| ~~`dump` 对 struct/枚举的输出格式（dump(depth) 深度参数）~~ ✅ 阶段 8 已落地 | 已完成 |
| ~~匿名类 `new class(...)`——规范无，未删~~ ✅ 2026-12-01（续五）已删（#11） | 已完成 |
| ~~`??`/`?->` 的 Scanner 旧文案~~ ✅ 阶段 6 实现 `?->` 时已换（QuestionArrow token + 现行 `??` 报错文案） | 已完成 |
| ~~**类常量数组**：文件级/函数级数组常量已支持，类常量数组暂报错（生成机制随阶段 8）~~ ✅ 2026-12-01 已落地（issues R24 / #5 关闭） | 已完成 |
| ~~接口方法上的参数默认值~~ ✅ 2026-12-01（续五）定语义：Parser 拒绝（itab 无法静态补缺省，规范 13 章无此写法），反例 13_err_iface_param_default | 已完成 |

## 未决事项 / 注意点

| 事项 | 处理时机 |
| :--- | :--- |
| ~~`in` 对可空元素 / 接口元素数组的支持、struct 元素数组（无值相等语义）~~ ✅ 2026-12-01（续五）反例固定（16_err_in_nullable/16_err_in_struct） | 已固定 |
| ~~for 遍历可空元素数组——Checker 明确报错~~ ✅ 2026-12-01（续五）反例固定（09_err_for_nullable） | 已固定 |
| `1_000` 数字分隔符不支持（决策：沿用 MinPHP 现有能力） | 不做（除非规范定稿） |
| ~~`runtime/tphp_object.h` 的 cmem 统计成死代码；`tphp_str_c` 无调用方~~ ✅ 阶段 10 已清理（#18/R35） | 已完成 |
| ~~`tests/legacy/` 旧用例阶段 9 重建时作参考~~ ✅ 2026-12-01（续五）目录已删（用户指令，git 历史留痕） | 已完成 |
| ~~README 与 doc/ 大量旧语法描述（phpc.md/package.md 应删）~~ ✅ 阶段 10 已重写清偿 | 已完成 |
| ~~R30：内联临时对象取属性 `(new X())->prop` 泄漏~~ ✅ 阶段 10 已修（R34，12_inline_prop） | 已完成 |
| Gen 侧标签深度预登记（collectLabels）与 rcScopeBegin 位置人工镜像——新增块类构造时须同步 | 长期注意 |
| for 推断声明初始化 `for ($i = 0; ...)` 会在循环作用域新建变量：外层同名变量被遮蔽（沿用 MinPHP 行为，规范未定义） | 待规范定稿 |

## 本轮修复的既有 bug（实现新特性时暴露）

| bug | 说明 |
| :--- | :--- |
| **调用点默认参数从不填充** | Checker 校验默认值、Gen 落空——`f(1)` 遇 `function f(int $a, int $b = 5)` 生成「实参不足」的非法 C。现有用例从未覆盖。已修：padDefaultArgs 在全部调用点（函数/new/struct 构造/方法/静态调用）补齐缺省实参 |
| **genNewHelper 丢弃带默认值的实参** | 构造辅助函数对带默认值的参数永远转发默认值字面量——`new User("阿黄", 3)` 的 3 被丢弃。已修：形参原样透传 |
| **类的裸构造调用 `Box(...)` 走 struct 值语义** | 生成非法 C（非指针类型初始化为 NULL）。规范 17 章「Point(...) ≡ new Point(...)」仅限 struct；类的裸调用已改为等价 new |
| **Scanner 反引号双重消费** | scanOperator 的 step() 已消费开反引号，scanBacktickChar 内又消费一次 → 字符静默丢失（阶段 5 引入，已修） |
