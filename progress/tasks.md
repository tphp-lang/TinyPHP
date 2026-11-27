# 任务记录

## 当前任务：阶段 3 — 类型系统（未开工）

完整描述见 [../doc/refactor-plan.md](../doc/refactor-plan.md) 第五节阶段 3，
任务分解如下（规范依据：05 基本类型 / 14 可空 / 15 错误处理 / 16 运算符 / 04 函数）：

1. **类型表重排**（`src/Type/Type.php`、`src/Table/Table.php`）
   - 一等语言类型：`i8~u64`、`f32`、`f64`、`int`(=i32)、`float`(=**f32**)、`bool`、`string`、`void`、`null`
   - 删除：`c.*` 别名（底层 C 映射机制可复用）、`double` 关键字与别名、`callable`、`object`
     （含 KwDouble/KwCallable/KwObject 及 Parser/Checker/Gen 全部分支）
   - `T[]` 取代 `array<T>`（`map<K,V>` 语法已随阶段 1 删除）
2. **新类型语法**（Parser 类型解析）：`?T`（单问号作用于完整类型；`??T`/`?void` 报错）、
   `!T` 仅返回类型（FnSymbol 加标记；`: !` 简写）、`fn(T, U): R` 函数类型、`(?int)[]` 括号组合
3. **Checker 语义**：默认值表按 05 章（类/接口类型无默认值必须初始化）、`null` 只赋 `?T`、
   数值提升按 16 章表（u32+i32→i64 等）、string↔数值算术/比较编译错误、
   `(T)` 转换超范围 panic、Gen 对 i8~u64/f32/f64 发射正确 C 类型
4. **fn 类型衔接闭包**：原 `callable` 位置改 `fn(T): U`
5. **冒烟** `tests/cases/02_types.tp`：类型/别名/默认值/`?T` 赋值规则（判空属阶段 6）/
   转换与溢出 panic（expect-panic）/提升/`string+int` 报错/`fn(int): int` 闭包传参；
   同步修订 `01_syntax.tp` 若用了被删语法
6. **记录决策**：`?T` 值类型内存表示方案追加到计划第六节

**验收**：`tests/run.php` 01+02 全绿、cross/dot 全绿、
grep（src/）`KwDouble|KwCallable|KwObject|c\.i8|array<` 零命中、改动文件 `php -l`。

## 后续阶段

见 [progress.md](progress.md) 阶段 4~10 一览与计划文件第五节任务分解。

## 未决事项 / 注意点

> 2026-11-27 规范符合性抽查发现 9 项问题（未修复），完整证据见 [log.md](log.md)
> 「规范符合性抽查」一节。**计划级 4 项需先补进 refactor-plan 第五节并经用户 review 再实现。**

| 事项 | 处理时机 |
| :--- | :--- |
| 【计划级】变量声明格式：规范 03 要求 `$age:int = 18`（类型后置）+ 可选 `var` 关键字，当前只支持 `int $age = 18` | 需补进计划（建议阶段 4/5），未 review 不动 |
| 【计划级】可变参数 `...type $rest`（规范 04）未实现，parseParamList 不识别 `...` | 需补进计划（建议阶段 4 声明） |
| 【计划级】fn 块体隐式返回（规范 04）未实现，`fn => { $x * 2; }` 静默返回 0 | 需补进计划（建议阶段 4/7 闭包相关） |
| 【计划级】字符串拼接方向：规范 06/16 是 `+` 拼接、无 `.`；当前相反。阶段 7 移除清单未列 `.` | 需补进计划阶段 7 |
| 【词法】双引号 `\'` 转义未处理（规范 06 转义表） | 阶段 3 前顺手修或阶段 9 前 |
| 【词法】heredoc 结束标识未强制顶格（规范 06 规则 3，当前允许缩进/尾随空白） | 同上 |
| 【文案】顶层声明报错缺 `enum`；`0...5` 报错措辞与规范 16 易错点表不符 | 阶段 9/10 顺手 |
| `f(...)` 一等可调用**调用形式**——规范无，删；但 **Ellipsis token 必须保留**改作可变参数前缀（见计划级第 2 项），勿整个移除 | 随可变参数实现一并处理 |
| 【工作区】3 项未提交改动：CI test.yml/package.yml 改 `.tp` 无标签、tests/shared/host.c 删除（三套测试已全绿） | 下次开工先提交 |
| `unset` 内置与语句——规范无 | 阶段 5（与 echo/while 删除同批） |
| `final` / `abstract` 关键字——规范无 | 阶段 4（声明修饰符） |
| `runtime/tphp_object.h` 的 cmem 统计成死代码（恒 0/0） | 阶段 10 统一决定去留 |
| `tphp_str_c` 无调用方但保留（04_string 回归注释引用它） | 阶段 10 与文档一起处理 |
| `tests/shared/` 目录遗留文件 | ✅ 已清理（host.c 已删，目录已空） |
| `tests/legacy/` 63 个旧用例 + multi：阶段 9 按新语法重建时作参考 | 阶段 9 |
| README 与 doc/ 大量旧语法描述（phpc.md/package.md 应删） | 阶段 10 |
