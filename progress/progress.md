# 进度总览

> 更新于 2026-11-27（阶段 2 完成后收工）
> 分支：`refactor/tp-grammar`，工作区干净

## 阶段状态

| 阶段 | 内容 | 状态 | 提交 |
| :---: | :--- | :---: | :--- |
| 0 | 开分支 | ✅ | — |
| 1 | 删除孤立旧功能（phpc/包管理/trait/throw/map/shared + 桥接内置） | ✅ | `bce27f3`（含从 MinPHP 迁入的基线） |
| 2 | 文件模型与词法（.tp 后缀、无 PHP 标签、`##` 占位符、match/goto/struct 关键字、`\{` 插值转义、旧用例归档） | ✅ | `4fbe787` |
| 3 | 类型系统（i8~u64 一等化、float=f32、删 c.*/double/callable/object、T[]/?T/!T/fn 类型语法） | ⬜ **未开工** | — |
| 4 | 声明与入口（function main、struct、const/enum/namespace 核对） | ⬜ | — |
| 5 | 语句与控制流（match/goto/in/for 六式、删 while/switch/foreach/echo） | ⬜ | — |
| 6 | 错误处理（?T 收窄、?->、or{}、error()、删 throw 语义） | ⬜ | — |
| 7 | 表达式与运算符（14 级优先级、`##` 管道、删位运算与 `**`） | ⬜ | — |
| 8 | 内置方法与函数（数组 ~40、字符串 ~27、printf 校验、dump()） | ⬜ | — |
| 9 | 测试与示例重建（按 17 章，全绿 = 端到端验收） | ⬜ | — |
| 10 | 文档同步与收尾 | ⬜ | — |

## 当前测试基线

| 命令 | 结果 |
| :--- | :--- |
| `tests/run.php` | 1 通过 / 0 失败（`01_syntax` 冒烟） |
| `tests/cross.php` | 5 通过 / 0 失败 |
| `tests/dot.php` | 7 通过 / 0 失败 |

阶段 2 收工时复跑全绿（2026-11-27）。

## 关键背景

- **计划文件** [../doc/refactor-plan.md](../doc/refactor-plan.md)：范围、验证策略（阶段 2~8
  用累积冒烟守门、旧用例在 `tests/legacy/` 阶段 9 重建）、规范未定义项决策表。
- 基线来源：MinPHP 编译器架构（其历史见 MinPHP 仓库，**不动它**）；本仓库旧版在 `p2`/`p3` 分支。
- 规范与实现的两处既定差异：管道占位符 `##`（MinPHP 旧实现是 `...`）、
  `float` = **f32**（MinPHP 旧行为是 64 位）。
