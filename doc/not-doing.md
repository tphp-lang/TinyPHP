# 评估后明确不做

留下结论与理由，避免将来重复论证。新增条目须写清"为什么不做"与"什么条件下可重启评估"。
> 2026-12-01（阶段 10）按重构后的语言现状重写：早期"已支持"结论中随阶段 1-9 语言收敛
> 被删除的条目改为"不做"并保留存档理由；完整决策表见
> [refactor-plan.md](refactor-plan.md) 第六节。

## object 类型

**不做。**

- 规范 12/13 章的对象域只有 `class` / `interface` / `enum` / `struct`，没有 `object`；
  阶段 1 已随桥接内置一并删除（原实现存档于 git 历史 p2/p3 分支）
- 曾经的"不做"理由（继续成立）：AOT 下静态类型一旦擦除为 `object`，方法槽位**编译期不可求**：
  类/接口的方法分发靠 `TPHP_VT`（需编译期 vttype）+ itab，而 `object` 既不携带方法集写头，
  值内也没有分发入口，故 `$o->m()` 无法发射
- 跨边界传对象/回调的正确形态：**接口值** `TphpIface{obj, itab}`（操作集大小 k 固定、
  入口随值传递）与 `fn(T): R` 函数类型——二者均已在语言内

## 匿名类

**不做。**

- 规范 12 章无 `new class`；2026-12-01 按规范删除（issues #11，此前实现经
  "强制 implements 具名接口"路径存活，随 #11 一并清除）
- 原"不做"理由（继续成立）：唯一有价值的形态（`extends` / `implements`）本可由
  **就近的普通类**零成本替代（TinyPHP 多文件合并单 TU）；纯匿名类仅局部推断可用，
  跨边界（参数/返回/字段）**无类型可写**；mock/测试框架需求明确时再评估
  "强制父类型"方案

## heredoc / nowdoc（`<<<`）

**不做。**

- 规范 06 章（2026-11-27 修订后）未定义 heredoc/nowdoc；实现曾完整支持
  （插值 heredoc + 原文 nowdoc），2026-12-02 按「严格按规范」裁决删除（issues #33）
- 遇 `<<<` 报编译错 `heredoc/nowdoc is not supported (spec 06)` 并跳过整个
  heredoc 体恢复（产出空字符串字面量，单次报错无级联）
- 替代写法：多行文本用双引号插值字符串逐行拼接（语言内无原生多行字符串字面量）
- 重启评估条件：规范恢复 heredoc/nowdoc 章节（实现已在 git 历史留痕，恢复成本低）

## 流敏感类型收窄（已支持）

- `instanceof`（类/接口/枚举）+ 静态可判定时编译期折叠；收窄形态：if 正分支、
  守卫子句、`&&` 右侧、三元 then；语义为**分支局部、退出即失效**，对变量赋值使其失效
- 实现：纯编译期——Checker 写入收窄影子 `VarSymbol` + Gen 零成本指针转型 /
  `.obj` 解包；无运行期判定、无单态化
- 守卫须写 `!($x instanceof C)`：`!$x instanceof C` 因 `!` 要求 bool 操作数而是类型错误

## 已随语言收敛删除的规范外特性

阶段 1/5/7 一次性删除（均为 TinyPHPGrammar 17 章没有的语法/能力，逐项理由见
[refactor-plan.md](refactor-plan.md)）：

- **能力级**：phpc C 互操作（`#include`/`#flag`/`c->`/`c_fn`/`cbuf`）、包管理
  （`#import`/ext/）、`#[export]` 注解与 `shared` 库命令、`map<K,V>`、`callable`、
  `throw` / `unset`、`trait`、`abstract` / `final`、`var_dump` / `implode` / `len`
- **语法级**：PHP 标签（`<?php`）、`while` / `do-while` / `switch` / `foreach`
  （控制流收敛为 for 六式 + match）、`echo` 多参、`.` 字符串拼接（改 `+`）、
  位运算、`**`、`?:` 短三元、`===`
- 前缀类型声明 `Type $x`（规范 03 章只有后置 `$x:Type`）

## 边缘项（规范未定稿，暂不做）

- `1_000` 数字分隔符（沿用现能力，规范定稿再说）
- for 推断声明初始化 `for ($i = 0; ...)` 的作用域语义（现按 MinPHP 行为：
  循环作用域新建变量、遮蔽外层同名变量——规范定稿时核对）
