# 任务记录

> 2026-11-28：阶段 3（类型系统）**完成**。冒烟 8 用例 + cross/dot 回归全绿，
> 决策已录入计划第六节。下一步：阶段 4（声明与入口，除已完成的入口项外全部待做）。

## 当前任务：阶段 4 — 声明与入口（未开工）

完整描述见 [../doc/refactor-plan.md](../doc/refactor-plan.md) 第五节阶段 4，
任务分解如下（规范依据：03 变量 / 04 函数 / 07 常量 / 10 命名空间 / 11 枚举 / 12 类 / 13 接口 / 17 结构体）：

1. ~~入口改全局 `function main(): void`~~ ✅ 已提前完成（`016da71`）
2. **struct 声明新增**：字段/方法/构造/静态/常量/实现接口；禁析构与继承；值语义；
   字面量构造 `Point{x: 1.0}` / 位置形式 / `new` 等价（计划任务 8）；递归按值包含（含 ?T）禁止
3. **变量声明格式**（03 章）：`$age:int = 18` 类型后置冒号 + 可选 `var` 关键字；
   **替换** PHP 式 `int $age = 18`（不并存），冒烟同步改写（01_syntax 也用类型前置，需一并改）
4. **可变参数**（04 章）：`function sum(int ...$nums)` —— parseParamList 识别 `...`
   （Ellipsis token 已保留），必须最后一个、仅一个、必须标类型，与 `&` 互斥
5. **fn 块体隐式返回**（04 章）：`fn(int $x): int => { …末表达式 }` 块体末表达式即返回值
6. **const 核对**（07 章）：const 可省略、类型后置、大写命名、类常量 const 后置形式；
   常量类型范围（数组/对象）需 review 定界（计划任务 9）
7. **interface/class 核对**：接口 self 延迟绑定、属性契约、常量覆盖（计划任务 10）；
   构造器属性提升是否纳入需 review（计划任务 11）
8. **namespace 目录映射**（10 章）：编译期校验路径一致；`use`/`use function`/`use const`
   分组与 `as`
9. 删 `final`/`abstract`（阶段 4 清单项，含 KwFinal/KwAbstract 与 Parser/Checker/Gen 散点）

**验收**：`tests/run.php` 全绿（01/02 用例改 `$age:int` 后置形式）、cross/dot 全绿、
grep src `KwFinal|KwAbstract` 零命中、struct 冒烟（字段/方法/字面量构造/零值）。

## 后续阶段

见 [progress.md](progress.md) 阶段 5~10 一览与计划文件第五节任务分解。

## 未决事项 / 注意点

> 阶段 3 期间发现/遗留（按处理时机排列）：

| 事项 | 处理时机 |
| :--- | :--- |
| `f(...)` 一等可调用旧形式已删，**Ellipsis token 保留**；Scanner 对 `??`/`?->` 的旧报错文案（"不支持 ?? 与 ?-> 运算符"）在 `??T` 场景先于 Parser 触发——阶段 6 实现 `?->` 时统一调整 | 阶段 4/6 |
| `??T`/`?void`/`!?int` 等 Parser 报错已按 14 章落地；`const X:?int` 的「常量不允许可空」校验已实现，但 `NAME:类型` 常量形式本身属阶段 4 | 阶段 4 |
| 非空返回类型「必须有 return 值」的路径分析未实现（规范 04/14 章；?T 隐式 return null 的 Gen 兜底已由 zeroValue 覆盖） | 阶段 6（与 or/收窄一起做控制流分析） |
| `1_000` 数字分隔符不支持（决策：沿用 MinPHP 现有能力） | 不做（除非规范定稿） |
| `??int` 场景 Scanner 先报旧文案（见上）；`dump` 对 fn 类型打印 "callable"（阶段 5 var_dump→dump 时统一重写输出格式） | 阶段 5/8 |
| `runtime/tphp_object.h` 的 cmem 统计成死代码（恒 0/0） | 阶段 10 统一决定去留 |
| `tphp_str_c` 无调用方但保留（04_string 回归注释引用它） | 阶段 10 与文档一起处理 |
| `tests/legacy/` 63 个旧用例 + multi：阶段 9 按新语法重建时作参考 | 阶段 9 |
| README 与 doc/ 大量旧语法描述（phpc.md/package.md 应删；doc/type.md 有 map 残留） | 阶段 10 |
