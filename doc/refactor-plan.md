# TPHP 语法重构执行计划

> 仓库：`c:\project\tphp\TinyPHP`，**提交直接落在 `main`**（不建临时分支；旧版 TinyPHP 保存在 p2/p3 分支）
> 基线：MinPHP 编译器架构 + 阶段 1 删除成果；**MinPHP 仓库保持原样，一切提交只发生在本仓库**
> 规范：`c:\project\tphp\TinyPHPGrammar` 17 章 + 管道 `|>`（占位符 `##`）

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

### 阶段 3：类型系统
1. Type/Table 重排：内置索引改为 `i8~u64/f32/f64/int/float(=f32)/bool/string/void/null`；删 `c.*`、`double`、`map`、`callable`；`BUILTIN_NAMES` float 改 32 位
2. `?T` 表示设计：引用类型 = 可空指针；值类型 = tag 结构（动手前定稿并记录决策）
3. `!T`：FnSymbol 返回类型标记；`fn(T): U` 闭包类型（替代 callable）
4. 数值提升表按 16 章（`u32+i32→i64` 等）；string 与数值不互转
5. 默认值表：对象/接口无默认值必须初始化；struct 字段零值
- 验证：冒烟（各类型声明/默认值/`(T)` 转换/溢出 panic）

### 阶段 4：声明与入口
1. ~~入口改全局 `function main(): void`（Builder L48 正则 + validateEntry）~~ **已于 2026-11-28 提前完成**（Builder 列首正则 + validateEntry 查全局符号表 + Gen `int main(void)` 薄包装；argc/argv 构造器机制规范未定义，随删）
2. `struct` 声明新增（字段/方法/构造/静态/常量/实现接口；禁析构与继承；值语义）
3. 核对并改造：const（`[const] NAME[:类型]`、大写命名）、enum（默认递增/值唯一/`->name/value/values()`/禁 new）、interface（属性契约/常量/静态方法/`extends` 单个）、class（属性声明形式、类常量覆盖规则、`dump(depth)` 生成）
4. namespace 目录映射（10 章，编译期校验路径一致）；`use`/`use function`/`use const` 分组与 `as`
5. 【计划级补录 2026-11-28，经用户 review】变量声明格式（03 章）：`$age:int = 18` 类型后置冒号 + 可选 `var` 关键字；按规范**替换**现有 PHP 式 `int $age = 18`（不并存），冒烟同步改写
6. 【同上】可变参数（04 章）：`function sum(int ...$nums)` —— parseParamList 识别 `...`（Ellipsis token 保留复用），必须最后一个、仅一个、必须标类型，与 `&` 互斥
7. 【同上】fn 块体隐式返回（04 章）：`fn(int $x): int => { …末表达式 }` 块体末表达式即返回值（仅 fn；function 匿名与具名仍须显式 return）
- 验证：冒烟（四类声明 + 新入口跑通、`$age:int` 声明、可变参数、fn 块体隐式返回）

### 阶段 5：语句与控制流
1. `match`：语句式/表达式式、字面/范围/常量范围/类名/else 模式、分支体可选花括号、**穷尽性编译检查**（无 else 未覆盖 → 编译错误）
2. if 表达式；`goto`/标签（同函数校验）
3. `in`/`!in`（优先级 7）
4. `for` 六式：`for($a as $v)`、`$k => $v`、范围 `0..4 as $i`、C 式三段、`for(true)`、for 表达式（值 = 末表达式）
5. 删 while/do-while/switch/foreach；`echo`→`println`；`var_dump`→`dump`
- 验证：冒烟（控制流全套）

### 阶段 6：错误处理
1. `?T`：判空收窄（分支内收窄为 T）、`?->`（整链短路、结果 `?T`）
2. `or{}` 新语义：`?T` 判 null 兜底折回 T；`!T` 失败兜底；块末表达式 = 兜底值；块内 `return/break/continue`；不可达兜底告警；**or 后禁接 `->`/`::`**；表达式中部禁用（括号豁免）
3. `error()`：panic、永不返回、可作块末、后接不可达提示
4. `!T` 未处理即 panic（沿用 err 传播机制改名，输出格式换 panic 风格）
- 验证：冒烟（?T/or/!T/error/?->/越界 panic）

### 阶段 7：表达式与运算符
1. 14 级优先级落地（`|>`=12、`or`=13、赋值=14）
2. 管道 `##` 脱糖：首参插入/占位符/接收者禁含调用/左结合链式/与 or 组合
3. 删位运算、`**`、数组 `+`、**字符串 `.` 拼接**、`?:`、`===`（Parser 拒绝并给替代写法提示）
4. `&` 引用细则（禁 `?T`/默认值/与 `...` 组合、实参必须变量、string 禁引用）
5. `++/--` 溢出 panic、除零 panic、`int/int` 向零截断、string `+` 规则、比较规则、`(T)` 溢出 panic、`..` 仅 for/match
6. 【计划级补录 2026-11-28，经用户 review】字符串拼接方向翻转（06/16 章）：落地 `string + string` 拼接（混合类型报「需显式转换 strval」，提示语按规范）、**删除 `.` 拼接运算符**（`..` 区间与 `->` 不受影响）
- 验证：冒烟（运算符全套）；`19_pipe` 按 `##` 重建

### 阶段 8：内置方法与函数
1. 数组方法 ~40：Checker 方法表特判 + Gen 映射 + tphp_array.h C 实现；初始化形式 `T[]{"length"=>n,"initial"=>v}`/`{"capacity"=>n}`、`$arr[]=v`
2. 回调方法（map/filter/sortBy/reduce/any/all/find/findIndex）复用闭包机制
3. 字符串方法 ~27：tphp_string.h 扩充（charLength/substr 字符 vs substrBytes/lines 等 UTF-8 语义）
4. 内置函数：`println`、`printf`（编译期校验 `%d/%s/%.2f/%5d/%-5d/%05d` 类型与个数）、`strval/intval/floatval/boolval/sqrt/error/clone`
5. `dump(depth)` 自动生成（class/struct/enum；`println(对象)` = 类名）
- 验证：冒烟；**README 最小示例（Point/sum/get or{}）原样跑通**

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
| panic 输出格式/退出码 | 沿用 MinPHP 现有 panic 格式与退出码（规范标注待定） |
| 数字字面量形态、标识符字符集 | 沿用 MinPHP 现有能力，不增不减 |
| goto 限制 | 同函数内；允许跳出循环（C 语义）；不可达代码告警沿用 |
| printf 细节 | 按 04 章示例集实现，编译期校验格式与实参 |
| namespace 目录映射 | 按 10 章编译期校验文件路径与命名空间一致 |
| `?T` 值类型内存表示 | 阶段 3 动手前定稿（引用 = 可空指针；值类型 = tag 结构），记录到 doc |
| `unset`（4b96b50 新增）、`object` 类型、`final`/`abstract` | 规范均无 → 删除；流收窄机制保留用于 `instanceof`/`?T` |

## 七、风险与对策

| 风险 | 对策 |
| :--- | :--- |
| CheckExprTrait/GenExprTrait 大文件散点删改易漏 | 阶段 1 用 grep 残留清单验收 |
| `?T` 值类型表示影响 Gen/引用计数全链路 | 阶段 3 先定设计再动手 |
| 数组+字符串 ~67 个方法工作量大 | 阶段 8 分批：查询类 → 修改类 → 回调类，每批冒烟 |
| 27 删 + 56 改写的回归风险 | 阶段 9 按章节全量重建兜底 |
| 规范开放问题实现走偏 | 第六节决策表先 review，实现中不擅自新增决策 |

## 八、最终验收清单

- [ ] 规范 17 章每章示例可编译运行
- [ ] README 最小示例与管道 `|>`/`##` 示例跑通
- [ ] `php tests/run.php` 全绿，含 `leaks=0`
- [ ] `cross.php` / `dot.php` 回归通过
- [ ] grep 无残留：`#include|#flag|#import|KwTrait|PackageResolver|ThrowStmt|mapOf|CCallExpr|class Main|foreach|echo`
- [ ] doc/ 与 README 同步完成，无 phpc/package 文档残留
