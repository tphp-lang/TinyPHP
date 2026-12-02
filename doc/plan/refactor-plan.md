# TPHP 语法重构执行计划

> 仓库：`c:\project\tphp\TinyPHP`，**提交直接落在 `main`**（不建临时分支；旧版 TinyPHP 保存在 p2/p3 分支）
> 基线：MinPHP 编译器架构 + 阶段 1 删除成果；**MinPHP 仓库保持原样，一切提交只发生在本仓库**
> 规范：本仓 [doc/grammar](../grammar/) 17 章（原 TinyPHPGrammar 仓，已纳入本仓）+ 管道 `|>`（占位符 `##`）

## 一、目标与验收

把 MinPHP 编译器的**语言表面**重构为 TinyPHPGrammar 规范，本阶段不含任何规范之外的功能。

验收标准 = **端到端跑通**：规范各章示例 `.tp` 文件经
Scanner → Parser → Checker → Gen → TCC 编译并运行，测试全绿。

## 二、范围

### 纳入（严格按 TinyPHPGrammar）

- `.tp` 文件、无 `<?php`、顶层仅声明、入口全局 `function main(): void`
- 类型：`bool/string/i8~u64/int(=i32)/f32/f64/float(=f32)/null/void`、`?T`、`!T`、`T[]`、`(T)` 转换、`fn(T): U`
- 四类声明：`class`、`struct`（新增，值语义）、`interface`、`enum`；`const`、`namespace`/`use`
- 控制流：`if`（含 if 表达式）、`match`（语句/表达式/范围模式/类名模式）、`for` 六种形式、`goto`/标签、`in`/`!in`
- 错误处理：`?T` 判空收窄、`?->` 可选链、`or{}` 兜底、`error()` panic、`!T`（无异常）
- 运算符：规范 14 级优先级表，含 `|>` 管道（占位符 `##`）
- 闭包（规范 04 章：匿名 `function() use`、`fn()=>expr`）、heredoc/EOF（规范 06 章）
- 内置：`println/printf/strval/intval/floatval/boolval/sqrt/error/clone`、数组方法 ~40、字符串方法 ~27、`dump(depth)` 自动生成
- `instanceof` 收窄、`self::/parent::/static::`、可见性、构造析构、静态成员

### 移除（规范中没有的）

| 项 | 位置（盘点结论） |
| :--- | :--- |
| phpc：`#include/#flag/#struct/#enum/#[export]`、`c->`、`#if` 预处理 | TokenKind L17-27、Scanner L128-212/L303-350、Parser DeclTrait L36-73 与 #if 块、AST CStructDecl/CCallExpr/CConstExpr、Checker checkCCall/export、Gen emitIncludes 与 c-> 生成 |
| 包管理：`#import`、`ext/`、`mod.php` | Builder PackageResolver + expandPackages 等 ~150 行、ext/ 目录、tests/packages.php、examples/05_package.php |
| trait | KwTrait/KwInsteadof、AST TraitDecl/UseTrait、Parser/Checker/Gen 散点 |
| `throw` 异常（换 `error()` + `?T`/`!T`） | AST ThrowStmt、CheckStmtTrait L196 等散点、Gen throw 传播；runtime err 机制改造为 panic 语义 |
| `map<K,V>` 类型（Map 归标准库） | Table mapOf、runtime/tphp_map.h、相关用例 |
| `while`/`do-while`/`switch`/`foreach` | Parser/Checker/Gen 对应分支（for/match 取代） |
| `echo` → `println`、`var_dump()` → `dump()`、`len()` → `->length()` | 语句/内置符号表 |
| 位运算 `& | ^ << >>`、`**`、数组 `+` 拼接、**字符串 `.` 拼接（`..` 区间保留）**、`?:`、`===` | Parser/Checker 运算符分支 |
| `final`/`abstract`、`unset`、`object` 类型 | 12 章无此三者；`object` 换 instanceof/`?T` 流收窄（机制保留） |
| `shared` 子命令与 `#[export]`（phpc 关联） | Pref、tests/shared.php |
| `class Main` 入口 → `function main` | Builder L48 正则、Checker validateEntry |

### 保留（规范内、MinPHP 已有实现）

闭包（GenClosureTrait 等）、heredoc/nowdoc（Scanner scanHeredoc）、类/接口/枚举/命名空间、
instanceof、引用计数与 GenRcTrait、TCC 后端、交叉编译与 `.` 指令（CLI 能力，非语言）。

## 三、关键事实（盘点结论）

- src/ 102 文件约 13k 行；改造集中：Scanner(659)、Parser 三 trait(1790)、Checker 三 trait(3238)、Gen(约 4176)
- 类型为 u32 索引码：Type.php 固定索引 + `C_ALIASES`/`BUILTIN_NAMES`（现 `float`=64 位，需改 32 位）；别名注册在 Table::__construct
- tests：83 个用例，**27 个（33%）依赖待删功能**（09,12,15,18~21,26~32,37,38,54~60,62,64~66）；`19_pipe` 用旧 `...` 占位符需改 `##`；expect 格式沿用（`// expect:` / `expect-error:` / `expect-panic:`）
- runtime/ 7 头约 1126 行：删 tphp_map.h，保留 tphp_callable.h（闭包）
- 最大风险文件：CheckExprTrait(~1734)、GenExprTrait(~1323) 的散点删改

## 四、验证策略

1. **阶段 1 结束**：现有测试全绿（删功能的同时删对应用例）。
2. **阶段 2~8**：旧用例整体移入 `tests/legacy/`（不参与 run.php）；每阶段在 `tests/cases/` 新增**累积式冒烟 `.tp` 用例**，阶段末编译运行通过作为验证。冒烟用例语法随阶段推进演进（阶段 2 可暂用仍合法的旧结构，逐步替换）。
3. **阶段 9**：按 17 章重建完整用例集，`php tests/run.php` 全绿 = 端到端验收。
4. 每阶段结束**本地提交**（不 push，push 由用户执行）。

## 五、阶段任务

### 阶段 0：开分支
- ~~开分支~~ → 用户指示**直接提交到 main**，不建临时分支
- 验证：分支正确、工作区干净

### 阶段 1：删除孤立旧功能
1. phpc 全链路删除（见范围表第 1 行，按 Token→Scanner→Parser→AST→Checker→Gen 顺序）
2. 包管理删除（Builder、ext/、tests/packages.php、examples/05_package.php）
3. trait 删除；`shared` 子命令与 `#[export]` 删除
4. `throw` 语法删除（or{} 语义留待阶段 6；runtime err 暂留）
5. map 类型删除（Table、tphp_map.h、用例）
6. 删 27 个依赖用例
- 验证：`php tests/run.php` 全绿；`grep -r` 确认 `#include|KwTrait|PackageResolver|ThrowStmt|mapOf|CCallExpr` 无残留

### 阶段 2：文件模型与词法
1. `.tp` 后缀：Pref 校验/收集（L123/131/169）、tests/examples 机械改名
2. 删 `<?php`（Scanner skipOpenTag）；文件 = 纯声明流
3. 关键字增：`match/goto/struct`；`fn/instanceof` 已有；同步 keyword() L636-697
4. 管道占位符 token：`PipeRight/Ellipsis` → `##`
5. 字符串插值核对（`{$expr}`、`\{`、单引号不插值），缺则补
6. 旧用例移入 `tests/legacy/`
7. 【阶段2补漏 2026-11-28，抽查问题 5~8】`\'` 双引号转义、heredoc 结束标识强制顶格独占一行、顶层报错文案补 `enum`、`0...5` 报「三个点不是区间」（规范 06/16 措辞）
- 验证：冒烟用例（.tp + 无标签 + 注释/字符串/插值/数字字面量）编译运行

### 阶段 3：类型系统 ✅（2026-11-28 完成，提交见 [HISTORY.md](HISTORY.md)）
1. ~~Type/Table 重排：内置索引改为 `i8~u64/f32/f64/int/float(=f32)/bool/string/void/null`；删 `c.*`、`double`、`map`、`callable`；`BUILTIN_NAMES` float 改 32 位~~ ✅（`c.*`/CPointer/Object/`array<T>`/callable 全链路删除；新增 IntType/FloatType/FnType/Nullable 四种 TypeKind）
2. ~~`?T` 表示设计~~ ✅ 引用 = 同一指针、值类型 = tag 结构（决策已录入第六节）；`??T`/`?void`/`!?int` 报错文案按 14 章
3. ~~`!T`：FnSymbol 返回类型标记；`fn(T): U` 闭包类型（替代 callable）~~ ✅（`: !`/`: !void`/`: !T` 均可用，mayPanic 已挂 FnSymbol；闭包静态类型 = fnTypeOf(params, ret)，签名侧信道 closureSig/retClosureSig/f(...) 适配器全链路删除）
4. ~~数值提升表按 16 章~~ ✅（值域并集最小容纳 + 同位宽异号取更宽有符号 + 字面量吸附；除零 panic 扩到全部整型；`(T)` 溢出 panic 运行时助手 tphp_cast_* 入 prelude）
5. ~~默认值表~~ ✅（对象/接口无默认值必须初始化；T[] 默认空数组 tphp_arr_new；?T 默认 null）
6. 【计划级补录·已随阶段 3 落地】具名函数作 fn 类型实参（规范 04 章 `apply(1, 2, sub)`）：checkArgs 校验签名后打 NameExpr.fnAdapter 标记，Gen 生成全局适配 thunk（`tphp_fnadapter_*`）；`f(...)` 旧形式已删，Ellipsis token 保留待阶段 4 可变参数
- 验证 ✅：`tests/cases/01_syntax + 02_types + 02_bang + 02_panic_cast(expect-panic) + 02_err_{null,narrow,nullcmp,stringnum}(expect-error)` 共 8 用例 + cross 5 + dot 7 全绿；grep `KwDouble|KwCallable|KwObject|c\.i8|array<`（语言层面）src/ 零残留

### 阶段 4：声明与入口
1. ~~入口改全局 `function main(): void`（Builder L48 正则 + validateEntry）~~ **已于 2026-11-28 提前完成**（Builder 列首正则 + validateEntry 查全局符号表 + Gen `int main(void)` 薄包装；argc/argv 构造器机制规范未定义，随删）
2. `struct` 声明新增（字段/方法/构造/静态/常量/实现接口；禁析构与继承；值语义）
3. 核对并改造：const（`[const] NAME[:类型]`、大写命名）、enum（默认递增/值唯一/`->name/value/values()`/禁 new）、interface（属性契约/常量/静态方法/`extends` 单个）、class（属性声明形式、类常量覆盖规则、`dump(depth)` 生成）
4. namespace 目录映射（10 章，编译期校验路径一致）；`use`/`use function`/`use const` 分组与 `as`
5. 【计划级补录 2026-11-28，经用户 review】变量声明格式（03 章）：`$age:int = 18` 类型后置冒号 + 可选 `var` 关键字；按规范**替换**现有 PHP 式 `int $age = 18`（不并存），冒烟同步改写
6. 【同上】可变参数（04 章）：`function sum(int ...$nums)` —— parseParamList 识别 `...`（Ellipsis token 保留复用），必须最后一个、仅一个、必须标类型，与 `&` 互斥
7. 【同上】fn 块体隐式返回（04 章）：`fn(int $x): int => { …末表达式 }` 块体末表达式即返回值（仅 fn；function 匿名与具名仍须显式 return）
8. 【第二轮补录 2026-11-28】struct 字面量构造（17 章）：`Point{x: 1.0, y: 2.0}` 按名 / `Point{1.0, 2.0}` 位置形式；`new Point(...)` ≡ `Point(...)`（不表示堆分配）；struct 递归按值包含（含 `?T` 形式）禁止、struct 无 `__destruct`、禁继承可 implements（implements 装箱）
9. 【第二轮补录 2026-11-28】const 核对补充（07 章）：`const` 可省略（顶层 `NAME = "x"` 合法）、类型后置 `NAME[:类型]`、大写命名强制；类常量 const 后置（`public string const TYPE`）与顶层形式不通用；~~常量类型范围需 review 定界~~ ✅ 2026-11-30 用户拍板：标量 + 数组（对象移除），已实现并修订规范 07 章
10. 【第二轮补录 2026-11-28】interface 核对补充（13 章）：接口中 `self` 指实现类（延迟绑定，实现类签名须保持写 self）；接口属性契约（声明不占存储、带默认值实现类可沿用）；接口常量覆盖（实现类可覆盖、经接口名访问恒为原值）；接口无零值（`$a:InterfaceA;` 编译错误——阶段 3 已落地）
11. 【第二轮补录 2026-11-28，需 review】构造器属性提升（12 章）：~~是否纳入 v1 由用户定~~ ✅ 2026-11-30 用户批准纳入，已实现（Parser 脱糖），规范 12 章已转正
- 验证：冒烟（四类声明 + 新入口跑通、`$age:int` 声明、可变参数、fn 块体隐式返回）

### 阶段 5：语句与控制流 ✅（2026-11-30 完成，提交见 [HISTORY.md](HISTORY.md)）
1. ~~`match`：语句式/表达式式、字面/范围/常量范围/类名/else 模式、分支体可选花括号、**穷尽性编译检查**~~ ✅
2. ~~if 表达式；`goto`/标签（同函数校验）~~ ✅（语句层 `else if` 空格形式一并补齐）
3. ~~`in`/`!in`（优先级 7；字符串按子串、数组按元素值、左侧类型须与容器元素一致）~~ ✅
4. ~~`for` 六式：`for($a as $v)`、`$k => $v`、范围 `0..4 as $i`（闭区间含 high）、C 式三段、`for(true)`、for 表达式（值 = 末表达式）~~ ✅
5. ~~删 while/do-while/switch/foreach；`echo`→`println`；`var_dump`→`dump`~~ ✅（2026-11-28 已完成）
6. ~~match 范围模式的**反引号字符字面量**（09 章）——Scanner 新增 BacktickChar token；`..` 仅限 for 与 match~~ ✅
- 验证 ✅：run 21 / cross 5 / dot 7 全绿（新增 10 个 05 系列冒烟用例）；grep 旧控制流关键字零残留

### 阶段 6：错误处理 ✅（2026-11-30 完成，提交见 [HISTORY.md](HISTORY.md)）
1. `?T`：判空收窄（分支内收窄为 T）、`?->`（整链短路、结果 `?T`）
2. `or{}` 新语义：`?T` 判 null 兜底折回 T；`!T` 失败兜底；块末表达式 = 兜底值；块内 `return/break/continue`；不可达兜底告警；**or 后禁接 `->`/`::`**；表达式中部禁用（括号豁免）
3. `error()`：panic、永不返回、可作块末、后接不可达提示
4. `!T` 未处理即 panic（沿用 err 传播机制改名，输出格式换 panic 风格）
- 验证 ✅：run 35 / cross 5 / dot 7 全绿（06 系列 9 用例，含 ?T 收窄/?->/or{} 两形式/error()/panic）

### 阶段 7：表达式与运算符 ✅（2026-11-30 完成，提交见 [HISTORY.md](HISTORY.md)）
1. 14 级优先级落地（`|>`=12、`or`=13、赋值=14）——核对既有实现并修正 `!in` 在更紧上下文被抢占的缺陷（minPrec 守卫）
2. 管道 `##` 脱糖：首参插入/占位符/接收者禁含调用/左结合链式/与 or 组合 ✓（阶段 2/6 已落地，本轮随 07_pipe 验证）
3. ~~删位运算、`**`、数组 `+`、**字符串 `.` 拼接**、`?:`、`===`（Parser 拒绝并给替代写法提示）~~ ✅（`===` 阶段 2 已由 Scanner 拒绝）
4. `&` 引用细则（禁 `?T`/默认值/与 `...` 组合、实参必须变量、string 禁引用）✅（参数 `&` 全链路：Parser/Checker/Gen 签名与取址、调用处不写 &、返回引用/闭包参数/常量实参拒绝）
5. `++/--` 溢出 panic、除零 panic、`int/int` 向零截断、string `+` 规则、比较规则、`(T)` 溢出 panic、`..` 仅 for/match ✅
6. 【计划级补录 2026-11-28】字符串拼接方向翻转：落地 `string + string` 拼接、**删除 `.` 拼接运算符** ✅
- 验证 ✅：run **55** / cross 5 / dot 7 全绿（新增 07 系列 20 用例：运算符全套/管道 ## 重建/引用正反例/溢出 panic）

### 阶段 8：内置方法与函数 ✅（2026-11-30 完成，提交见 [HISTORY.md](HISTORY.md)）
1. 数组方法 ~40：Checker 方法表特判 + Gen 映射 + tphp_array.h C 实现；初始化形式 `T[]{"length"=>n,"initial"=>v}`/`{"capacity"=>n}`、`$arr[]=v`；可空返回语义按规范（`pop/get/min/max/find → ?T`、`indexOf/findIndex → ?int`，空数组 `sum→0`、`any→false`、`all→true`、`reduce→init`）✅（落地 32 个）
2. 回调方法（map/filter/sortBy/reduce/any/all/find/findIndex）复用闭包机制（fn 类型）✅
3. 字符串方法 ~25（06 章）：length/charLength/isEmpty/contains/startsWith/endsWith/indexOf/lastIndexOf（→?int）/substr（字符，切片钳制）/substrBytes/slice(start,?end)/split/chars/lines/trim/trimStart/trimEnd/toUpper/toLower（仅 ASCII）/replace/repeat/padStart/padEnd ✅（UTF-8 字符语义）
4. 内置函数：`println`、`print`（【第二轮补录】04 章 print 与 println 双内置）、`printf`（【第二轮补录】转换符全集 `%d %s %f %e %x %X %o %c %%` + 修饰 `%5d %-5d %05d %.2f %8.2f`，编译期校验类型与个数）、`strval/intval/floatval/boolval/sqrt/error/clone`、`TPHP_VERSION` 预定义常量（【第二轮补录】07 章）；内置不可重定义、不可作值传递 ✅（len/dump/implode/unset 移除并迁移用例）
5. `dump(depth)` 自动生成（class/struct；**enum 不提供 dump**——【第二轮补录】打印格式固定 `Color::Red`、枚举数组 `[Red, Green]`）；`println(对象)` = 类名（静态类型为接口时打运行时真实类名）✅（TphpVTHead 加 name 字段）
6. struct→接口装箱（17 章）✅（box/vtbox/boxdtor + itab thunk + foldInstanceOf false + 全链路 RC）
- 验证 ✅：run **60** / cross 5 / dot 7 全绿（08 系列 5 用例：数组/字符串全套、printf、dump/clone、struct 装箱）

### 阶段 9：测试与示例重建
1. 按 17 章建用例（每章 ≥1；expect / expect-error / expect-panic 覆盖）
2. 改写 legacy 中仍适用的语义用例（类/接口/闭包/命名空间）
3. examples/ 重建为 `.tp`
4. `php tests/run.php` 全绿（含 leaks=0）；`tests/cross.php`、`tests/dot.php` 回归
- 验证：**全量测试绿 = 端到端验收**

### 阶段 10：文档同步与收尾
1. README 重写（快速开始/语言概览；架构章节微调）
2. doc/：删 phpc.md、package.md；grammar.md/type.md/function.md/compiler.md 按新语法重写；closure.md 按规范 04 章核对
3. 本文档第六节的实现决策补入相应文档
4. 本地提交（不 push）
- 验证：`git status` 干净；文档与实现一致性抽查

## 六、规范未定义项的实现决策（review 重点）

| 开放问题 | 决策 |
| :--- | :--- |
| match 穷尽性 | 编译期检查：无 `else` 且模式未覆盖 → 编译错误（符合「编译期查清」原则） |
| panic 输出格式/退出码 | ~~沿用 MinPHP 现有 panic 格式与退出码（规范标注待定）~~ → **2026-12-02 定稿**：`panic: <msg>` + exit(1)（与规范 15 章自带示例一致；tphp_panic 与 tphp_err_uncaught 两路统一），规范 15 章已补「panic 输出格式」小节，仅堆栈样式仍待定 |
| 数字字面量形态、标识符字符集 | ~~沿用 MinPHP 现有能力，不增不减（0x/0b/科学计数法可用；`1_000` 分隔符无）~~ → **2026-12-02 定稿支持 `1_000`**：分隔符必须夹在两个数字之间（`1_`/`1__0` 报错、`_1` 为标识符），Scanner `takeDigits` + emit 前剥离；规范 05 章已补「数字字面量」小节 |
| goto 限制 | 同函数内；允许跳出循环（C 语义）；不可达代码告警沿用 |
| printf 细节 | 按 04 章示例集实现，编译期校验格式与实参 |
| namespace 目录映射 | 按 10 章编译期校验文件路径与命名空间一致 |
| `unset`（4b96b50 新增）、`object` 类型、`final`/`abstract` | 规范均无 → 删除；流收窄机制保留用于 `instanceof`/`?T` |

### 阶段 3 落地新增决策（2026-11-28，随实现定稿）

| 开放问题 | 决策 |
| :--- | :--- |
| **`?T` 值类型内存表示** | **引用类型（数组/类/接口/fn）= 同一指针**（null = NULL，零成本）；**值类型（i8~u64/f32/f64/bool/string，struct 同理）= tag 结构** `tphp_opt_<T>{bool ok; T v;}`，12 个基本 typedef 预置 prelude.h（规范 17 章「?T 对 struct 是内联 tag」的推广）；赋值 T→?T 回绕 `{true, v}`、null→?T `{false}`；`?T` 与 null 比较读 ok 标志 |
| **i64 × u64 混合运算** | 编译错误，需显式强转到同一类型（值域并集 [-2^63, 2^64-1] 无整型可容纳；规范未定义，按「显式转换」原则定） |
| **整数 × fN 浮点** | 结果取浮点侧类型（规范表 i32+f32→f32、i64+f64→f64 的推广：浮点侧吸收整数侧） |
| **`(bool)` 转换** | 数值 ≠ 0 → true；string ≠ "" → true（规范 04 章标注「未定稿」，暂按此实现，规范定稿后对齐） |
| **非可空类型与 null 比较** | 编译错误（「null 只能赋给可空类型」的推论；可空值仅可与 null 比较，== / != 均可） |
| **整数字面量按值域吸附** | `u16 $x = 300`、`u8 $m + 1` 等字面量以编译期取值匹配目标类型（值域内即可）；这是「复合赋值不做隐式收窄」能成立的前提（规范 03「有类型有值」按值检查） |

### 阶段 5 落地新增决策（2026-11-30，随实现定稿）

| 开放问题 | 决策 |
| :--- | :--- |
| **goto 跳转边界** | 只能跳到同函数内**同层或更浅**的标签（跳入更深层会跳过堆变量初始化，引用计数无法保证 → Checker 报错）；跳出作用域时按 RC 作用域深度差清理堆变量（Gen 预登记标签深度，与 rcScopeBegin 人工镜像）。✅ 2026-11-30 用户批准（Go 同款约束），规范 09 章 goto 注意事项已补正式规则 |
| **match 穷尽性的具体化** | 决策表「编译期检查」落地：枚举主体全 case 覆盖、bool 主体 true/false 全覆盖 → 可省 else；其余主体（int/string/类等）无 else → 编译错误 |
| **match 范围模式主体** | 整数主体直接比较；单字符 string 主体按首字符码比较（规范 09 章示例 `$c = "t"` 与 `` `a`..`z` `` 的语义）；多字符 string 不命中 |
| **match/if 表达式分支值** | 分支块末表达式为值（块体末分号可省，规范 `{ "even" }` 形态）；全 void 分支 = 语句式；有值分支类型须统合一致（NONE 报错）；if 表达式必须有 else（值上下文） |
| **for 表达式值语义** | 值 = 循环体末表达式**最后一次求值**结果（结果变量逐次写入；break/continue 不清值；循环未执行 = 零值）。✅ 2026-11-30 用户确认：规范 09 章示例注释 `// 20` 为笔误（实测自洽结果 6），规范已修正为 `// 6` 并补语义说明 |
| **`else if` 两种写法** | 规范 09 章用 `else if`（空格），旧实现只认 `elseif`（连写）——两种统一支持（语句层 + if 表达式） |
| **match 语句分号** | 语句式 match 结尾分号可选（规范示例无分号）；表达式式（赋值右侧）按语句分号 |
| **`..` 的解析归属** | 不是普通表达式运算符：parseBinary 静默止步，仅 for 范围 / match 范围模式显式消费；其他位置报「区间 .. 只能用于 for 范围循环与 match 范围模式」 |
| **反引号字符字面量边界** | 仅 match 范围模式合法（patternCtx 校验），其他位置编译错误（规范仅在 09 章范围模式中定义） |
| **in / for-as 的元素边界（临时）** | 可空元素数组、接口元素数组（装箱）、struct 元素数组（无值相等语义）→ Checker 明确报错挂账阶段 8；类/嵌套数组元素按指针恒等 |

### 阶段 7 落地新增决策（2026-11-30，随实现定稿）

| 开放问题 | 决策 |
| :--- | :--- |
| **引用实参的类型匹配** | 实参类型必须与形参**完全一致**——取址无法表达数值宽化/类向上转型（`&u8` 不能当 `int*`），不一致 → 编译错误「引用不支持隐式转换」 |
| **闭包参数的 `&`** | 不支持：fn 类型签名（规范 04 章 `fn(T): U`）无法表达 `&`，Parser 对闭包参数报错；具名函数带引用参数作 fn 类型值同样在适配处拦截。**待规范定稿确认** |
| **溢出 panic 的范围** | `++/--` 与复合赋值 `+= -= *=`（整型）做溢出 panic（规范 16 章明确要求）；普通二元 `+ - *` 沿 C 语义（规范未要求）；`/ %` 仅除零 panic。实现：≤32 位拓宽到 64 位计算后做目标范围检查，i64/u64 走 prelude 专用检查助手（tphp_add/sub/mul_i64/u64） |
| **or 左侧句法白名单** | 补入**完整三元**——规范 16 章「`$a ? $b : $c or { $d }` 解析为 `(三元) or`」；二元表达式仍禁止（`$a + $b or {}` 是「表达式中部」） |
| **已移除运算符的报错与恢复** | Parser 层报错并给规范替代写法提示，同时吞掉右操作数保持解析同步（位运算/`**`/`.` 拼接/`?:`/非规范复合赋值同策略） |

### 阶段 8 落地新增决策（2026-11-30，随实现定稿）

| 开放问题 | 决策 |
| :--- | :--- |
| **dump 默认深度** | 默认深度 1 = 仅顶层展开（字段嵌套对象需 depth ≥ 2 才展开，条件 `depth > 1`、递归 `depth - 1`）；struct 自身层级**始终展开**，深度只约束嵌套对象 |
| **clone 语义** | 数组**深拷贝**、对象**共享 + incref**（与赋值一致，规范未要求深克隆对象）；枚举不提供 dump/clone（规范仅定义打印格式） |
| **闭包参数的 `&`** | 不支持（阶段 7 决策延续）：fn 类型无法表达引用参数，Parser 报错；**待规范定稿** |
| **引用实参类型** | 必须与形参完全一致（阶段 7 决策，方法调用/内置回调同样适用） |
| **printf 格式串** | 必须是字面量（编译期校验转换符与实参类型/个数；`%%` 跳过，不支持的转换符报错） |
| **字符串数组的打印格式** | 按规范 04 章 print 格式表：**不带引号**（与 dump 的带引号区分） |
| **struct→接口装箱** | 装箱对象 `tphp_box_<M>{TPHP_OBJECT_HEAD; struct value}` 堆分配，dtor 回调 struct RC helper；itab 方法经 thunk 转发；`instanceof` 对 struct 折叠为 false（值类型无继承）；装箱临时在赋值/实参/pushCall 处登记释放 |
| **浮点整值打印** | 整值浮点补 `.0`（`tphp_fmt_needs_dot0`：7 → `7.0`、5 → `5.0`，规范 04/08 章示例）；整数打印不带小数 |

### 阶段 9 落地新增决策（2026-12-01，随实现定稿）

| 开放问题 | 决策 |
| :--- | :--- |
| **`static::` 的运行时链传递** | 静态方法经隐藏形参 `const int32_t *__lsb` 携带祖先 id 链（`static::` 只可能出现在类内）；实例方法直接经 `self` 对象 vt 头取链（`((TphpVTHead*)((TphpObjHead*)self)->vt)->chain`）。`self::` / `parent::` / `类名::` 是静态绑定 → 调用点传编译期已知的 `tphp_tchain_<类>` |
| **`static::` 的分派粒度** | 只在「当前类 ∪ 全部子类」中存在**覆盖**（成员声明处不同）时才生成 `switch (__lsb[0])` 分派器（按类 id 转发到最近声明处，并把链继续下传给用到 `static::` 的实现）；无覆盖时与 `self::` 等价，静态取宏/直调（struct、枚举不可继承 → 恒走此分支，零开销） |
| **`static::` 出现在闭包中** | 编译错误「static:: 不支持在闭包中使用」：闭包编译为独立 C 函数、无类上下文（`self`/链均不可得）；规范 04/12 章均未定义此形态 |
| **`static::$prop`** | ≡ `self::$prop`（取声明处的静态属性存储）：规范未定义静态属性的遮蔽/覆盖规则（07/12 章只对**常量**规定了覆盖语义），按「规范没写的一律不加」不引入链分派 |

### 维护批次落地新增决策（2026-12-02，阶段后维护）

| 开放问题 | 决策 |
| :--- | :--- |
| **接口 `?->`（#2）** | 沿用类 `?->` 语义：null 接收者整链短路为零值（`?T` 形态），非空经 itab 分发到实现类。**仅方法调用**——接口属性是契约（规范 13 章），不经接口值访问，`?->prop` 与普通 `->prop` 一致报错。动态分发保守集与普通接口调用相同（边到全部实现类的最近实现） |
| **接口值是 C 结构体的 null 形态** | 接口胖指针 `TphpIface{obj, itab}` 是值结构，null = `obj == NULL`，不能以指针 `NULL`/裸 `{0}` 生成——return（含 ?Iface）、默认值、`$x = null` 三条路径统一生成 `(TphpIface){0}`（此前 `return null` 于 `?Iface` 函数会生成非法 C，无用例覆盖过的潜伏缺陷，随 #2 用例暴露） |
| **范围循环上限溢出（#15）** | 循环入口检查上限 == 元素类型最大值（i8~u64 各自的 MAX 常量）→ panic `range overflow`；hi == max 时 lo <= hi 恒真（末次迭代必然发生），无条件 panic 是精确的 |
| **`MIN / -1` 除法溢出（#21）** | 与除零检查并列：i32/i64 的 `(/|%` `MIN && 除数 == -1` → panic（C UB）；更窄类型经 C 整型提升在 int 域内相除无 UB，不查；右值为既非 0 也非 -1 的字面量时零开销直出 |

## 七、风险与对策

| 风险 | 对策 |
| :--- | :--- |
| CheckExprTrait/GenExprTrait 大文件散点删改易漏 | 阶段 1 用 grep 残留清单验收 |
| `?T` 值类型表示影响 Gen/引用计数全链路 | 阶段 3 先定设计再动手 |
| 数组+字符串 ~67 个方法工作量大 | 阶段 8 分批：查询类 → 修改类 → 回调类，每批冒烟 |
| 27 删 + 56 改写的回归风险 | 阶段 9 按章节全量重建兜底 |
| 规范开放问题实现走偏 | 第六节决策表先 review，实现中不擅自新增决策 |

## 八、最终验收清单

> 2026-12-02 全部核对通过，重构收官。

- [x] 规范 17 章每章示例可编译运行（每章内容有专属用例：14/15/17 章由 06_nullable/06_or/03_struct 覆盖，前缀按功能分组）
- [x] README 最小示例与管道 `|>`/`##` 示例跑通（实测：`hello, world!` / `n = 3`；`3 |> power(2, ##)` = 8、`4 |> apply(##, $add)` = 9）
- [x] `php tests/run.php` 全绿，含 `leaks=0`（2026-12-02：104/104）
- [x] `cross.php` / `dot.php` 回归通过（5/5、7/7）
- [x] grep 无残留：`#include|#flag|#import|KwTrait|PackageResolver|ThrowStmt|mapOf|CCallExpr|class Main|foreach|echo`（.tp 用例与 examples 零命中；README/doc 中的命中均为「说明这些已删除」的清单文字与历史存档横幅）
- [x] doc/ 与 README 同步完成，无 phpc/package 文档残留（doc/ 10 份，phpc.md/package.md 已删）
