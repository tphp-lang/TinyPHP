# 进度总览

> 更新于 2026-12-01（**阶段 9 进行中**：11-30 的 `25e1478`（#22/#23/#24/#25）之后，
> 2026-12-01 完成**常量块复检**——常量首字母大写、覆盖可见性收窄、类常量数组（#5）、
> `static::` 延迟静态绑定四项落地（用户裁决「全部修复」）；新增 9 用例，
> run 77 / cross 5 / dot 7 全绿，已提交 `6103633`；详见 [tasks.md](tasks.md) 与 [log.md](log.md) 2026-12-01）
> 同日续：**编译器全部用户可见输出改英文**（诊断 / CLI / `--help` / 生成的 panic 文本 / runtime panic，
> 60 文件 +608/−608，45 条 `expect-error` 同步），提交 `552abef`，测试仍 77/5/7 全绿。
> 分支：`main`（提交直接落在 main），工作区干净

## 阶段状态

| 阶段 | 内容 | 状态 | 提交 |
| :---: | :--- | :---: | :--- |
| 0 | 开分支 | ✅ | — |
| 1 | 删除孤立旧功能（phpc/包管理/trait/throw/map/shared + 桥接内置） | ✅ | `bce27f3` |
| 2 | 文件模型与词法 + 11-28 补漏 | ✅ | `4fbe787`、`26404b2` |
| 3 | 类型系统（i8~u64 一等化、float=f32、?T/!T/fn 类型/T[]、提升与溢出 panic、具名函数实参） | ✅ | `b856d3d` |
| 4 | 声明与入口：final/abstract 删除、`$age:int` 后置声明 + var、const 名前形式、fn 块体隐式返回、可变参数 `...`、struct 全套、namespace 目录映射校验；interface 核对留余项 | ✅ 基本完成 | `23f0306` |
| 5 | 语句与控制流：**删 while/do-while/switch/foreach、echo→println/print、var_dump→dump（11-28）+ match 全模式/if 表达式/goto 标签/for 六式/in!in/.. 区间（11-30）**；随 review 决策补齐：构造器属性提升、数组常量（frozen 只读）、调用点默认参数补齐、类裸构造调用修复 | ✅ | 198dc11 |
| 6 | 错误处理：判空收窄（!= null/== null 守卫）、?-> 可空链、or{} 两种形式（?T 空值兜底 / !T err 兜底）、error() 软 raise/硬 panic、非空返回路径分析；顺手修 4 个既有 bug；收尾修 2 个新 bug（?-> 语句表达式 void/缺分号、genOrNullExpr hoist 泄漏，见 issues R11/R12） | ✅ | `93a873e` |
| 7 | 表达式与运算符：14 级优先级核对（修 !in minPrec 守卫）、删位运算/`**`/`.` 拼接/`?:`/非规范复合赋值（Parser 拒绝+替代提示）、**引用参数 `&` 全链路**（声明细则/C 签名/取址/RC 借用语义）、`++/--` 与复合赋值整型溢出 panic（i64/u64 专用助手）、string `+` 拼接与数组 `+` 报错、or 白名单补三元；修 R13-R15（in 字面量泄漏/推断声明误伤引用参数/methodSignature 漏 `*`） | ✅ | `bc0fa76` |
| 8 | 内置方法与函数：数组 32 方法 + 字符串 25 方法（UTF-8 字符语义）+ 回调类方法（map/filter/reduce/sortBy 等）+ printf（编译期格式校验）/strval/intval/floatval/boolval/sqrt/TPHP_VERSION + **移除 len/dump/implode/unset**（->length()/->join()/println 替代）+ println 全类型打印（数组递归/?T/null/类名/枚举 Color::Red/接口运行时类名）+ dump(depth)/clone（类与 struct）+ **struct→接口装箱**（装箱类型/itab thunk/instanceof 静态折叠）+ 整值浮点打印 X.0；余项：类常量数组（#5）、?-> 接收者边界（#2）、接口方法默认值（#3）→ 阶段 9 | ✅ | `a343a67`、`61e3f03`、`50ef909`、`1816dbc` |
| 9 | 测试与示例重建（按 17 章，全绿 = 端到端验收）：**#22 类常量槽位/覆盖、#23 接口常量+属性契约全链路、#24 枚举常量、#25 values() 改名——已修已提交 `25e1478`**；**2026-12-01 常量块复检：首字母大写 / 覆盖可见性收窄 / 类常量数组（#5）/ `static::` 延迟绑定——已修**；余：10 命名空间用例（run.php 多文件）、legacy 改写、examples 03/04 重建 | 🔄 进行中 | `f8ae6f2`、`25e1478`、`6103633` |
| 10 | 文档同步与收尾 | ⬜ | — |

## 当前测试基线

| 命令 | 结果 |
| :--- | :--- |
| `tests/run.php` | **77 通过 / 0 失败**（2026-12-01：常量复检 +9 用例，含 leaks=0） |
| `tests/cross.php` | 5 通过 / 0 失败 |
| `tests/dot.php` | 7 通过 / 0 失败 |

## 关键背景

- **计划文件** [../doc/refactor-plan.md](../doc/refactor-plan.md)：范围、验证策略、决策表
  （第六节含阶段 3 的 6 项决策、阶段 5 落地新增决策——goto 禁跳入深层块、match 穷尽性具体化、
  for 表达式值语义与规范示例出入等，均已录入）。
- 基线来源：MinPHP 编译器架构（不动它）；旧版在 `p2`/`p3` 分支。
- 管道占位符 `##`；float = f32（阶段 3 已落地）。
- 本地 PHP CLI：要求 PHP >= 8.4，路径因机器而异（Git Bash 下需完整路径调用）。
