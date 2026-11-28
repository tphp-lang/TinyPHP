# 任务记录

> 2026-11-28：阶段 4（声明与入口）基本完成。冒烟 11 用例 + cross/dot 全绿。
> 余项：interface 核对（self 延迟绑定/属性契约核对）+ 2 项待用户 review。

## 当前任务：阶段 5 — 语句与控制流（未开工）

完整描述见 [../doc/refactor-plan.md](../doc/refactor-plan.md) 第五节阶段 5，
任务分解如下（规范依据：09 控制流 / 16 运算符）：

1. **match**：语句式/表达式式、字面/范围/常量范围/类名/else 模式、分支体可选花括号、
   **穷尽性编译检查**；范围模式的反引号字符字面量 `` `0`..`9` ``（Scanner 新增 token）
2. if 表达式；`goto`/标签（同函数校验，goto 关键字已有）
3. `in`/`!in`（优先级 7；数组按元素值、字符串按子串、左侧类型须一致）
4. `for` 六式（C 式三段已可用；范围 `0..4 as $i`/`for(true)`/for 表达式待做——
   `..` 区间无 token，需新增；`as`/`=>` 形式待做）
5. 删 while/do-while/switch/foreach（含 KwWhile/KwDo/KwSwitch/KwForeach 全链路）；
   `echo`→`println`；`var_dump`→`dump`（输出格式按规范 04 章重写）
6. `..` 区间 token 化（两 Dot 合并或独立 token）；区间仅限 for/match

**验收**：`tests/run.php` 全绿 + cross/dot 全绿；grep src `KwWhile|KwSwitch|KwForeach|KwDo|KwEcho` 零命中。

## 阶段 4 余项（下次顺手）

| 事项 | 处理时机 |
| :--- | :--- |
| interface 核对：接口中 `self` 指实现类（延迟绑定）验证、接口属性契约（声明不占存储/带默认值实现类沿用）核对 | 阶段 9 全量用例时一并核对（机制已在，用规范示例验证） |
| 构造器属性提升 `__construct(public string $name)`——规范以注释形式出现，**待用户 review** 是否纳入 | 待 review |
| 常量类型范围：07 章写「数组、对象等任何类型」，当前仅标量——**待用户 review** 定界 | 待 review |
| struct→接口赋值（装箱）、struct 的 instanceof——Checker 已拦截报错，机制随阶段 8 | 阶段 8 |
| struct 数组元素含堆字段的释放（elem_flags 需扩展第 4 种）——标量字段 struct 数组已可用 | 阶段 8/9 |
| `dump` 对 struct/枚举的输出格式（当前 struct 元素 dump 打印为 %lld 兜底） | 阶段 5（var_dump→dump 时统一） |
| 匿名类 `new class(...)`——规范无，未删（靠 legacy 兼容）；建议随阶段 9 删除 | 阶段 9 |
| `f(...)` 已删但 Scanner 对 `??`/`?->` 的旧文案先于 Parser 触发；`const NAME:类型` 已实现（顶层+局部） | 阶段 6 |

## 未决事项 / 注意点

| 事项 | 处理时机 |
| :--- | :--- |
| 非空返回类型「必须有 return 值」的路径分析未实现（?T 隐式 return null 兜底已由 zeroValue 覆盖） | 阶段 6 |
| `1_000` 数字分隔符不支持（决策：沿用 MinPHP 现有能力） | 不做（除非规范定稿） |
| `runtime/tphp_object.h` 的 cmem 统计成死代码 | 阶段 10 |
| `tphp_str_c` 无调用方但保留 | 阶段 10 |
| `tests/legacy/` 旧用例阶段 9 重建时作参考 | 阶段 9 |
| README 与 doc/ 大量旧语法描述（phpc.md/package.md 应删） | 阶段 10 |

## 下轮任务：阶段 5 余项（match/控制流新件）

1. **match**（最大件）：语句式/表达式式、字面/范围/常量范围/类名/else 模式、
   分支体可选花括号、**穷尽性编译检查**；范围模式反引号字符字面量 `` `0`..`9` ``
   （Scanner 新增 BacktickChar token）；`..` 区间 token（两 Dot 合并或独立 token）
2. if 表达式（末表达式为值）+ `in`/`!in`（优先级 7）
3. goto/标签（`loop:` 标签解析 + goto 同函数校验）
4. for 六式补全：`for($arr as $v)`、`$k => $v`、范围 `0..4 as $i`（C 式三段已可用、
   for(true) 已可用）、for 表达式
5. 验收：run/cross/dot 全绿 + match/goto/in 新冒烟用例
