# 进度总览

> 更新于 2026-11-28（阶段 3 类型系统完成收工）
> 分支：`main`（提交直接落在 main），工作区干净

## 阶段状态

| 阶段 | 内容 | 状态 | 提交 |
| :---: | :--- | :---: | :--- |
| 0 | 开分支 | ✅ | — |
| 1 | 删除孤立旧功能（phpc/包管理/trait/throw/map/shared + 桥接内置） | ✅ | `bce27f3`（含从 MinPHP 迁入的基线） |
| 2 | 文件模型与词法（.tp 后缀、无 PHP 标签、`##` 占位符、match/goto/struct 关键字、`\{` 插值转义、旧用例归档）+ 11-28 补漏（`\'`/heredoc 顶格/enum 文案/三点措辞） | ✅ | `4fbe787`、`26404b2` |
| 3 | 类型系统（i8~u64 一等化、float=f32、删 c.*/double/callable/object、T[]/?T/!T/fn 类型语法、数值提升、`(T)` 溢出 panic、具名函数作 fn 实参） | ✅ | 本轮提交 |
| 4 | 声明与入口（**function main 入口已于 11-28 提前完成**；struct、变量声明 `$age:int` 后置、可变参数、fn 块体隐式返回、const/interface 核对待做） | 🔄 部分 | — |
| 5 | 语句与控制流（match/goto/in/for 六式、删 while/switch/foreach/echo） | ⬜ | — |
| 6 | 错误处理（?T 收窄、?->、or{}、error()、删 throw 语义） | ⬜ | — |
| 7 | 表达式与运算符（14 级优先级、`##` 管道、删位运算与 `**`） | ⬜ | — |
| 8 | 内置方法与函数（数组 ~40、字符串 ~25、printf 校验、dump()、print/TPHP_VERSION） | ⬜ | — |
| 9 | 测试与示例重建（按 17 章，全绿 = 端到端验收） | ⬜ | — |
| 10 | 文档同步与收尾 | ⬜ | — |

## 当前测试基线

| 命令 | 结果 |
| :--- | :--- |
| `tests/run.php` | 8 通过 / 0 失败（01_syntax、02_types、02_bang、02_panic_cast、02_err×4） |
| `tests/cross.php` | 5 通过 / 0 失败 |
| `tests/dot.php` | 7 通过 / 0 失败 |

阶段 3 收工时复跑全绿（2026-11-28）。

## 关键背景

- **计划文件** [../doc/refactor-plan.md](../doc/refactor-plan.md)：范围、验证策略（阶段 2~8
  用累积冒烟守门、旧用例在 `tests/legacy/` 阶段 9 重建）、规范未定义项决策表
  （第六节已含阶段 3 落地的 6 项新决策：?T tag 结构、i64×u64 显式强转、浮点吸收整数、
  (bool) 暂定规则、非空 vs null 比较禁止、字面量值域吸附）。
- 基线来源：MinPHP 编译器架构（其历史见 MinPHP 仓库，**不动它**）；本仓库旧版在 `p2`/`p3` 分支。
- 规范与实现的既定差异：管道占位符 `##`（MinPHP 旧实现是 `...`）。
- **float = f32 已在阶段 3 落地**（语言名 `float`/`f32` 同码 = C `float`；`f64` = C `double`）。
- 本地 PHP CLI：`C:\env\php-8.5.1-nts-Win32-vs17-x64\php.exe`（机器 PATH 有，Git Bash 需全路径调用）。
