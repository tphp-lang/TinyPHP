# 任务记录

> 2026-11-30（三）：**阶段 6 — 错误处理 ✅、阶段 7 — 表达式与运算符 ✅ 均完成**
> （阶段 7：run 55 / cross 5 / dot 7 全绿，含 leaks=0）。
> 下一阶段：阶段 8 — 内置方法与函数（未开工，见文末任务清单）。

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

## 下一阶段任务：阶段 8 — 内置方法与函数（未开工）

见 [../doc/refactor-plan.md](../doc/refactor-plan.md) 第五节阶段 8（规范依据：08 数组 / 06 字符串 / 04 函数）：
1. 数组方法 ~40（初始化形式 `T[]{...}`、`$arr[]=v`、可空返回语义按规范：`pop/get/min/max/find → ?T`、
   `indexOf/findIndex → ?int`、空数组 `sum→0`/`any→false`/`all→true`/`reduce→init`）
2. 回调方法（map/filter/sortBy/reduce/any/all/find/findIndex）复用闭包机制
3. 字符串方法 ~25（length/substr/split/trim/toUpper/replace/padStart 等，06 章）
4. 内置函数：`println`、`print`、`printf`（转换符全集 + 编译期校验）、`strval/intval/floatval/boolval/sqrt/error/clone`、
   `TPHP_VERSION`；内置不可重定义、不可作值传递
5. `dump(depth)` 自动生成（class/struct；enum 打印格式 `Color::Red`）；`println(对象)` = 类名
- 验证：冒烟；**README 最小示例（Point/sum/get or{}）原样跑通**
- 挂账随阶段 8 处理：issues #5（类常量数组）、#6（in 可空/接口/struct 元素）、#7（struct→接口装箱）、
  #8（dump 格式）、#2/#3（?-> 接收者边界、接口方法默认值）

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
| interface 核对：接口中 `self` 延迟绑定、接口属性契约核对 | 阶段 9 全量用例时一并核对 |
| struct→接口赋值（装箱）、struct 的 instanceof | 阶段 8 |
| struct 数组元素含堆字段的释放（elem_flags 需扩展第 4 种） | 阶段 8/9 |
| `dump` 对 struct/枚举的输出格式（dump(depth) 深度参数） | 阶段 8 |
| 匿名类 `new class(...)`——规范无，未删 | 阶段 9 |
| ~~`??`/`?->` 的 Scanner 旧文案~~ ✅ 阶段 6 实现 `?->` 时已换（QuestionArrow token + 现行 `??` 报错文案） | 已完成 |
| **类常量数组**：文件级/函数级数组常量已支持，类常量数组暂报错（生成机制随阶段 8） | 阶段 8 |
| 接口方法上的参数默认值：itab 动态分发无法静态补缺省实参——接口方法默认值暂不支持（Gen 调用点不补齐） | 阶段 8/9 定语义 |

## 未决事项 / 注意点

| 事项 | 处理时机 |
| :--- | :--- |
| `in` 对可空元素 / 接口元素数组的支持（装箱语义）、struct 元素数组（无值相等语义） | 阶段 8 |
| for 遍历可空元素数组——Checker 明确报错 | 阶段 8 |
| `1_000` 数字分隔符不支持（决策：沿用 MinPHP 现有能力） | 不做（除非规范定稿） |
| `runtime/tphp_object.h` 的 cmem 统计成死代码；`tphp_str_c` 无调用方 | 阶段 10 |
| `tests/legacy/` 旧用例阶段 9 重建时作参考 | 阶段 9 |
| README 与 doc/ 大量旧语法描述（phpc.md/package.md 应删） | 阶段 10 |
| Gen 侧标签深度预登记（collectLabels）与 rcScopeBegin 位置人工镜像——新增块类构造时须同步 | 长期注意 |
| for 推断声明初始化 `for ($i = 0; ...)` 会在循环作用域新建变量：外层同名变量被遮蔽（沿用 MinPHP 行为，规范未定义） | 待规范定稿 |

## 本轮修复的既有 bug（实现新特性时暴露）

| bug | 说明 |
| :--- | :--- |
| **调用点默认参数从不填充** | Checker 校验默认值、Gen 落空——`f(1)` 遇 `function f(int $a, int $b = 5)` 生成「实参不足」的非法 C。现有用例从未覆盖。已修：padDefaultArgs 在全部调用点（函数/new/struct 构造/方法/静态调用）补齐缺省实参 |
| **genNewHelper 丢弃带默认值的实参** | 构造辅助函数对带默认值的参数永远转发默认值字面量——`new User("阿黄", 3)` 的 3 被丢弃。已修：形参原样透传 |
| **类的裸构造调用 `Box(...)` 走 struct 值语义** | 生成非法 C（非指针类型初始化为 NULL）。规范 17 章「Point(...) ≡ new Point(...)」仅限 struct；类的裸调用已改为等价 new |
| **Scanner 反引号双重消费** | scanOperator 的 step() 已消费开反引号，scanBacktickChar 内又消费一次 → 字符静默丢失（阶段 5 引入，已修） |
