# 项目历史（归档）

> 2026-12-02 收官后由 `progress/` 目录归档至此：原 `issues.md`（问题台账）与
> `log.md`（工作日志）合并保留——含 R1~R47 全部问题根因与修法、各批次决策来龙去脉。
> 原 `tasks.md` / `progress.md` / `README.md`（过程性任务清单与进度总览）已删除，
> 阶段历史见 git 提交记录；阶段计划与决策表见 [refactor-plan.md](refactor-plan.md)。

---
# 问题台账（Known Issues）

> 记录重构过程中发现的所有未决问题，按优先级分组。
> 分工：本文件管「问题」（是什么、影响、何时处理）；tasks.md 管「任务分解」（当前阶段做什么）；
> [refactor-plan.md](refactor-plan.md) 第六节管「决策」。问题解决后移入文末「已解决」区留痕。
>
> 优先级：P1 = 阻塞当前/下一阶段；P2 = 已挂账到明确阶段；P3 = 边缘/维护项，顺手处理。
> 更新：2026-12-02（续二：稳健性批次——#15/#21 溢出 panic、#16/#20 报错文案、#13 断言化；
> #2 接口 `?->` 落地（含接口值 null 形态修复）——104/5/7 全绿）

## P1 — 当前阶段内

> **十个阶段已全部完成（2026-12-01）**，项目进入维护态。2026-12-02：#31 修复关闭、#33 删除关闭、
> 稳健性批次（#15/#21/#16/#20/#13）与 #2 接口 `?->` 全部落地关闭。
> P1 无阻塞项——P3 余 #14/#17/#19/#32（均待规范定稿）。

| # | 问题 | 影响 | 处理时机 |
| :---: | :--- | :--- | :--- |
| 22 | ~~**类常量声明形式不符规范 12 章**~~ ✅ 已修（`25e1478`）：parseMemberList 分派重写支持槽位 `[可见性] [类型] [const] NAME = 值`（类型可省推导/const 后置可省/省可见性）；ClassConstDecl.typeRef/value 可空；旧顺序与 const 开头报错；**顺带修**：类常量覆盖父类（原一律报冲突，规范 12 允许覆盖、类型必须相同 → checkConstOverride）；用例 12_class_const + 4 反例 | 已修复 | 移已解决区 |
| 23 | ~~**接口常量/属性契约未实现**~~ ✅ 已修（`25e1478`）：InterfaceDecl +consts/props、InterfaceSymbol +consts/findConst/props/findProp、parseInterfaceRest 三成员解析、registerIfaceConst/Prop、checkStaticConst 接口名与类继承回退、validateImplements 覆盖校验 + **属性契约合成**（用户裁决「沿用接口默认值（示例优先）」——规范 13 自相矛盾项）、Gen 接口常量宏 + 按声明接口输出；接口场景全过 | 已修复 | 移已解决区 |
| 24 | ~~**枚举常量未实现**~~ ✅ 已修（`25e1478`）：registerClassConst 增 StaticConst 分支（枚举 case 引用 + 类型匹配 + isEnumCase 置位供 Gen 单例指针）；parseEnumDecl 同槽位分派；用例 11_enum_const + 反例 | 已修复 | 移已解决区 |
| 25 | ~~**枚举 `values()` 与实现 `cases()` 不一致**~~ ✅ 用户拍板「严格按规范」→ 改名 `values()`（Checker 合成方法 / Gen 声明与实现 3 处）；顺带修同章两处：纯枚举 `->value` 被拒（规范 11 遍历示例默认 0/1/2 → 改返回 int）、纯枚举 case 禁赋值（规范 11「自定义枚举值」无 backing 带整数值 → 允许 + 值唯一校验）；Gen 纯枚举结构体补 `int32_t value;`。新增 11_enum 用例，61/5/7 全绿 | 规范符合性 | 已解决（`7f570e8`），移已解决区 |
| 26 | ~~**类名 C 字符串字面量未转义**：命名空间类 `math\Calculator` 生成 `"math\Calculator"` → TCC `unknown escape sequence '\C'` 警告 + 运行时类名错~~ ✅ 已修 6 处（GenDeclTrait vtable/vtbox name；GenBuiltinMethodTrait dump 截断/enumNameStr/dump helper 前缀/echo 类名），统一 cEscape、长度用原串；60/5/7 全绿 | 编译警告+输出错误 | 已解决（`f8ae6f2`），移已解决区 |

## P2 — 挂账到明确阶段

> 2026-12-01（续五）：#3/#6/#10/#11 已处置关闭（移已解决区 R29-R33）；#2 反例固定后降级 P3。
> 2026-12-02（续四）：#4/#14/#17/#19/#32 五项按用户裁决全部关闭（移已解决区 R43-R47），
> 规范（TinyPHPGrammar 04/05/09/15 章）同步更新——**台账清空，无挂账项**。

| # | 问题 | 影响 | 处理时机 |
| :---: | :--- | :--- | :--- |
| 12 | ~~`tests/legacy/` 旧用例待按 17 章重建~~ ✅ 2026-12-01（续五）目录已删（git 历史留痕）；~~README/doc 大量旧语法描述、phpc.md/package.md 应删~~ ✅ 阶段 10 完成（README/compiler/grammar/type/closure/function/memory/not-doing 重写，phpc.md/package.md 删除，analysis.md 加历史存档横幅） | ~~文档债~~ 已清偿 | 移已解决区 |

## P3 — 边缘 / 维护项（顺手处理，不主动排期）

| # | 问题 | 影响 | 处理时机 |
| :---: | :--- | :--- | :--- |
| — | **暂无**（2026-12-02 五项关闭后清空） | — | — |

## 已解决（留痕）

| # | 问题 | 解决方式 | 解决于 |
| :---: | :--- | :--- | :--- |
| R1 | Scanner 反引号双重消费（scanOperator 已 step，scanBacktickChar 再 step → 字符静默丢失） | 方法内不再消费开引号 | 2026-11-30 |
| R2 | 调用点默认参数从不填充（Checker 校验、Gen 落空 → 非法 C） | padDefaultArgs 应用到全部调用点 | 2026-11-30 |
| R3 | genNewHelper 丢弃带默认值的实参（永远转发默认值字面量） | 形参原样透传 | 2026-11-30 |
| R4 | 类的裸构造调用 `Box(...)` 走 struct 值语义（生成非法 C） | 类裸调用 ≡ new（规范 17 章等价规则仅限 struct） | 2026-11-30 |
| R5 | 常量类型范围与规范冲突（07 章「任何类型」vs 仅标量） | 用户拍板：标量 + 数组，对象移除；规范已修订 | 2026-11-30 |
| R6 | for 表达式规范示例 `// 20`、for(true) 示例 `// 10` 算术错误 | 规范修正为 `// 6` / `// 12` | 2026-11-30 |
| R7 | **可空类属性解析死循环**：parseMemberList 不识别 `?` 前缀（isTypeStart 不含 Question）→ 成员解析脱轨 → 无限报错循环 OOM | typeRef 判定加 Question；首次暴露（此前无用例声明可空属性） | 2026-11-30 |
| R8 | nullableOf 非幂等：`?->` 链式时 nullableOf(?T) 产生 ??T（规范 14 章 ??T 非法） | 已可空直接返回（幂等折叠） | 2026-11-30 |
| R9 | 空函数体继承上一函数的 lastReturned → ?T 隐式 null 兜底 return 丢失 → TCC 视为 void | genBodyStmts 入口重置 | 2026-11-30 |
| R10 | genExpr CallExpr 分支残留历史 wrapFailable 与 genCall 内聚包裹叠加（error() 触发 `void __r` 非法 C） | 包裹内聚 genCall（!T 门控），genExpr 直返 | 2026-11-30 |
| R11 | **?-> 生成的 C 两处非法形态**（06_nullable 编译错误根因，raw 179）：① if/else 作为 GNU 语句表达式末项 → 值为 void，赋给 ?T 报「cannot convert 'void'」；② else 分支内嵌套 `({...})` 缺尾分号 → TCC `';' expected`。用 `/^\s*#line .*$/m` 剥离 #line 拿到真实行号 + 最小 C 复现定位 | genNullSafeMember 改为两分支写入临时 `__v`、末尾 `__v;` 作值表达式（与 or{} 形态一致），内嵌语句表达式补赋值与分号 | 2026-11-30 |
| R12 | **genOrNullExpr 泄漏外层 hoist 临时**：左侧产生式（如 `pick()?->chain`）的 `__hN` 释放登记在块外，块内 captureValueBlock 的 rcStmtBegin 清空释放表且未恢复 → 释放语句丢失 → leaks=1 | 与 genOrExpr 一致：缓冲交换时保存/恢复 rcStmtReleases | 2026-11-30 |
| R13 | **`in [字面量数组]` 泄漏**：genBinary 对 `in/!in` 右值直接 genExpr，新鲜数组字面量无人释放 → leaks=1（07_operators 暴露） | 右值为新鲜堆值产生式时 rcHoist 入临时、语句尾释放 | 2026-11-30 |
| R14 | **genAssignStmt 推断声明启发式误伤引用参数**：以 `rcScopeFind(name)===null` 判「未声明」，而 byRef 参数不做 RC 登记 → `$a = $b`（a 为引用参数）被当成新声明生成 `int32_t a = ...` → C 重定义 | 推断声明落地路径排除 `sym->byRef` 的目标 | 2026-11-30 |
| R15 | **methodSignature 非静态分支漏引用参数**：手拼参数列表未带 `*`，与调用点 `&arg`/vtable 槽位类型不匹配 → `pointer expected` | 与 paramListC 同规则：byRef 参数输出 `ct* name` | 2026-11-30 |
| R16 | **pop 对值型 ?T 写裸值**：`__r = get` 把 int 写进 `?struct` 的 tag 位（编译错/int→struct 转换错） | 改 `__r.ok = true; __r.v = get` 分字段写 | 2026-11-30 |
| R17 | **slice 第二参分派错误**：对普通 int 也按 tag 解包、NullLit 生成 `NULL` 赋给 tag → 类型错配 | 按 `args[1] instanceof NullLit \|\| isNullable(type)` 分派 | 2026-11-30 |
| R18 | **struct→接口装箱覆盖对象头**：`*__bx = p` 整体拷贝覆盖 rc 字段（rc 变成 float 位型，unref 变负永不释放 → 泄漏/堆损坏） | 装箱类型 `tphp_box_M{HEAD; Point value}` + 字段级 `__bx->value = __bv` | 2026-11-30 |
| R19 | **clone 可空引用字段漏 incref**：`?Pet` 字段走标量分支不解包不增引用 → 双重释放堆损坏 0xC0000374 | nullable 解引用后按元素类型分派（cloneFieldStmt/cloneStructHelper 重写） | 2026-11-30 |
| R20 | **#7 struct→接口装箱与 instanceof 未实现** | box typedef/vtbox/boxdtor + itab 转发 thunk；foldInstanceOf 对 struct 返回 false；赋值/实参/返回全链路装箱 + RC 平衡（08_struct_iface 用例） | 2026-11-30 |
| R21 | **#8 dump/枚举输出格式未定** | `dump(depth)` 自动生成（默认深度 1 仅顶层；struct 自身层级始终展开）；枚举 `Color::Red`；整值浮点补 `.0`；枚举不提供 dump/clone | 2026-11-30 |
| R22 | **#9 内置方法整体缺口** | 数组 32 + 字符串 25 方法、回调 7 方法、printf/转换函数/TPHP_VERSION、移除 len/dump/implode/unset 并迁移用例（阶段 8 四批次 `a343a67` `61e3f03` `50ef909` `1816dbc`） | 2026-11-30 |
| R23 | **#26 类名 C 字符串字面量未转义**：命名空间类 `math\Calculator` 生成 `"math\Calculator"` → TCC `unknown escape sequence '\C'` + 运行时类名错 | 6 处统一 `cEscape`（GenDeclTrait vtable/vtbox name；GenBuiltinMethodTrait dump 截断/enumNameStr/dump helper 前缀/echo 类名），长度参数用原串（C 运行时长度 = 转义前）；60/5/7 全绿 | 2026-11-30（`f8ae6f2`） |
| R24 | **#5 类常量不支持数组**：类常量走 `#define` 宏，数组无法宏展开 → 一律报错 | `emitConsts` 把文件级/类级/接口级数组常量统一收进惰性初始化全局通道（`tphp_const_ready_*` + `tphp_consts_cleanup`）；`genStaticConstName` 对数组常量包 ready 调用；用例 `12_const_array`、`12_err_const_array_write` | 2026-12-01（`6103633`） |
| R25 | **常量名首字母大写未校验**（规范 07/12 章）：类常量与函数级常量 `public name = 1`、`const count = 1` 均编译通过 | `registerClassConst` 与 `LocalConstStmt` 分支各加首字母判定（`mb_strtolower($f) === $f && mb_strtoupper($f) !== $f`）；用例 `12_err_const_lowername`、`12_err_localconst_lowername` | 2026-12-01（`6103633`） |
| R26 | **覆盖常量可见性可收窄**（规范 12/13 章）：子类 `private` 覆盖父类 `public`、实现类 `private` 覆盖接口常量均编译通过 | `checkConstOverride` 加 `$vis` 参数 + `visRank`（private 0/protected 1/default 2）比对；`validateImplements` 接口常量循环要求 `public`；用例 `12_err_const_vis_narrow`、`13_err_const_vis_narrow` | 2026-12-01（`6103633`） |
| R27 | **`static::` 延迟静态绑定未实现**（规范 12 章）：`static::CONST` / `static::method()` 一律按定义处解析，子类覆盖不生效 | Parser `KwSelf/KwParent` 扩为含 `KwStatic`；Checker `resolveStaticClass('static')` 返回当前类（类外/闭包报错）+ `markLsbUse` 标记；Gen 静态方法加隐藏形参 `__lsb`、调用点传链、存在覆盖时生成 `switch (__lsb[0])` 分派器（链继续下传）；实例方法经 self 的 vt 链取链；用例 `12_static_lsb` + 2 反例 | 2026-12-01（`6103633`） |
| R28 | **use 类别名不参与裸名解析**（10_namespace 用例暴露）：`use math\Point;` 后 `Point(...)` 裸构造报 `undefined function 'Point()'`、`Point{...}` 字面量报 `Point is not a struct`——Parser `resolveFunctionName`/`resolveConstName` 只查函数/常量导入表，不查 classImports | 两处各补 classImports 回退（裸构造 ≡ new / struct 字面量按类解析，规范 17）；10_namespace 正例即覆盖 | 2026-12-01（续三） |
| R29 | **类 → 接口赋值借用语义漏 incref（段错误 0xC0000005）**：`$c:Collection = $l` 生成的 C 无引用操作，作用域结束对同一对象双重 unref——genLocalDecl 注释「装箱值是新鲜堆值，所有权移交」只对 struct 装箱成立，类包装仅包胖指针借用源对象 | genAssign 的 `$ifaceWrapped` 新鲜值判定与 genLocalDecl 的 `$freshBox` 豁免均改为仅 struct 装箱（类包装照常走借用补引用）；13_iface_self 暴露并验证 | 2026-12-01（续五） |
| R30 | **#11 匿名类删除**（规范 12 章无 `new class`）：parseAnonClass/parseFile 合并循环/anonClassDecls/anonClassSeq/ClassDecl.isAnon/Checker displayName 分支全链路清除；KwNew 遇 KwClass 报错 + 花括号深度计数吞类体恢复 | 反例 12_err_anon_class（报文 `anonymous class is not part of the language (spec 12)`） | 2026-12-01（续五） |
| R31 | **#10 接口核对落地两处规范 13 章缺口**：① 接口静态方法原被 Parser 拒绝（与语法概要 `public static function create(): self;` 冲突）→ 支持 + InterfaceSymbol.staticMethods 独立存储（不进 itab）+ validateImplements 校验；② 接口方法 `: self` 延迟绑定 → 签名记接口码 + FnSymbol.retIsSelf、signaturesMatch 按实现类码比对、Gen itab 槽位 tphp_selfret_* thunk（类包装 TphpIface / struct 装箱） | 用例 13_iface_self、13_iface_props | 2026-12-01（续五） |
| R32 | **#3 接口方法参数默认值**：实测静默接受但 Gen itab 调用点不补缺省实参 → C 层 `too few arguments`（陷阱）；规范 13 章无此写法 → Parser 拒绝 `interface method parameters cannot have default values` | 反例 13_err_iface_param_default | 2026-12-01（续五） |
| R33 | **#6 边界反例固定**：in 对 struct 元素数组 / 可空·接口元素数组、for 遍历可空元素数组（实现已有报错，补反例防回归）；顺带确认元素可空数组须写 `(?int)[]`（`?int[]` 是可空数组，规范 14 章括号消歧） | 反例 16_err_in_struct、16_err_in_nullable、09_err_for_nullable | 2026-12-01（续五） |
| R34 | **内联临时对象取属性泄漏**（P3 #30）：`(new User())->name` 新鲜接收者不释放——genPropFetch 缺 rcHoist（genMethodCall 有同规则） | genPropFetch 补新鲜堆值接收者 hoist；用例 12_inline_prop | 2026-12-01（阶段 10） |
| R35 | **#18 runtime 死代码**：cmem 统计（tphp_mem_track_cmem 零调用方，phpc 删除后残留）、tphp_str_c 无调用方 | runtime 两处删除；--mem-stats 输出去掉 cmem 字段（run.php 过滤按 mem: 前缀不受影响） | 2026-12-01（阶段 10） |
| R36 | **#31 嵌套闭包 C 编译失败**：闭包字面量出现在另一闭包体内时，内层 thunk/env dtor/box dtor/具名函数适配器定义直接追加到 `sections['closures']`，而外层 thunk 体正流式写入同一缓冲 → 内层定义落进外层函数体内 → TCC `function without file scope cannot be static` | 新增 `pendingClosures` 收集列表：thunk 体改为写独立缓冲（save/clear/restore），完成后的全部闭包节文本统一在 `generate()` 尾部 `flushClosures()` 落位；用例 `03_closure_nested`（三层深度/use 捕获/循环内创建/堆值 dtor） | 2026-12-02 |
| R37 | **#33 heredoc/nowdoc 实现超出规范**：Scanner 完整支持 `<<<EOT`（插值）/`<<<'EOT'`（原文），但规范 06 章修订后已无此节 | **用户裁决「删实现（严格按规范）」**：scanHeredoc 改为报错 `heredoc/nowdoc is not supported (spec 06)` + 跳过整个 heredoc 体恢复（产出空字符串字面量 + 归还分号，单次报错无级联）；TokenKind.NowdocLit 与 Parser 分支删除；反例 `06_err_heredoc`/`06_err_nowdoc`；not-doing.md 与 grammar.md 同步 | 2026-12-02 |
| R38 | **#15 范围循环上限溢出 UB**：`for (0..2147483647 as $i)` 末次迭代后 C 层 `i++` 回绕 | genForIterate 循环入口检查 `hi == 元素类型 MAX`（intLimits 各型常量）→ panic `range overflow: upper bound is the maximum of its type`；hi==max 时 lo<=hi 恒真，无条件 panic 精确；用例 05_panic_range_max | 2026-12-02 |
| R39 | **#21 `INT_MIN / -1` 除法溢出 UB**：仅有除零检查 | `intDivGuards` 统一三处检查子句（genBinary / 变量复合赋值 / 数组元素复合赋值）：i32/i64 的 `(/|%` MIN && 除数==-1 → panic（更窄类型经 C 整型提升无 UB 不查；字面量非 0/-1 零开销直出）；用例 07_panic_div_min | 2026-12-02 |
| R40 | **#16/#20 报错文案**：悬空 `..`（如条件表达式内）与 `for (; cond; post)` 空初始化段均落通用「expected X」文案 | Parser::expect 拦截 DotDot + parsePrimary default 分支 → `range .. may only be used in for range loops and match range patterns (spec 16)`；parseFor 空初始化段专门报错 `for loop initialization must be a declaration (spec 09 ...)` 并按三段恢复；用例 05_err_dangling_range、05_err_for_empty_init | 2026-12-02 |
| R41 | **#13 collectLabels/rcScopeBegin 人工镜像**：新增块类构造不同步会导致 goto 清理错位，无检测 | genStmt 的 LabelStmt 分支即时断言：预登记深度（curLabelDepths）与实际 RC 作用域深度不符 → internal error；既有 05_goto 及全量用例通过（镜像当前一致） | 2026-12-02 |
| R42 | **#2 接口 `?->` 未实现**（itab 胖指针收窄的空安全访问）+ **接口值 null 形态潜伏缺陷** | Checker：requireNullSafeReceiver 放行 ?Iface、checkMethodCall 增接口分支（签名查接口 + implsOf 保守集 + 结果 = ?ret）、`?->prop` 专门报错（接口属性是契约）；Gen：genNullSafeMember 接口判空取 `.obj == NULL`、itab 路径尊重 trustedNonNull；**顺带修**：接口是 C 值结构，`return null`（?Iface）/默认值/`$x = null` 三条路径的 `NULL`/裸 `{0}` 统一改为 `(TphpIface){0}`（原生成非法 C，无用例覆盖过）；用例 13_iface_nullsafe、13_err_iface_nullsafe（改为属性反例） | 2026-12-02 |
| R43 | **#4 or{} 内 `err` 常量去留**（规范未定义）+ **顺带发现注入条件反转 bug**：Checker 形式一(?T)注入/形式二(!T)不注入，而 Gen 只在形式二生成 `const String ERR`——两边正好相反，`err` 从未真正可用（一读即崩，无用例覆盖） | 用户裁决「改为 `ERR` 保留」：checkOr 传参交换（形式一 false/形式二 true）+ 注入 `consts['ERR']` + Gen 生成 `const String ERR`；规范 15 章形式二小节补 ERR 说明（仅 !T 块内，?T 空值无错误消息）；用例 06_err_const（含链式转译读 ERR） | 2026-12-02 |
| R44 | **#14 for 推断声明作用域语义**（规范未定义） | 用户裁决「维持现状」（循环局部新变量遮蔽外层、与 C `for (int i=0; ...)` 一致）：规范 09 章「for 条件循环」补作用域语义说明 + 示例（`$i = 100; for ($i = 0; ...) → 100`）；实现不动 | 2026-12-02 |
| R45 | **#17 `1_000` 数字分隔符不支持**（决策表原记「不做」，规范未定稿） | 用户裁决「支持」：Scanner 新增 `takeDigits`（`_` 必须夹在两个合法数字字符之间，非法位置报错吞掉恢复）+ emit 前 `str_replace('_','')` 剥离；十进制/hex/bin/oct/小数/指数全覆盖；规范 05 章新增「数字字面量」小节；用例 02_numsep、02_err_numsep_end、02_err_numsep_double | 2026-12-02 |
| R46 | **#19 panic 输出格式/退出码**（规范 15 章原列为待定项） | 用户裁决「`panic:` 前缀」（与规范 15 章自带示例 `panic: index out of bounds` 一致）：`tphp_panic` 前缀 `TinyPHP runtime error:` → `panic:`（`tphp_err_uncaught` 本就是 `panic:`，两路统一）+ exit(1)；规范 15 章新增「panic 输出格式」小节定稿，待定事项仅留堆栈样式；expect-panic 子串匹配消息内容不受前缀影响 | 2026-12-02 |
| R47 | **#32 `(expr)(args)` 立即调用链不支持** | 用户裁决「规范写明不支持」（先核实：规范 04 章「函数返回值」有 `$double = createMultiplier(2); $double(5)` 示例——**变量中转本来就有规范支持**，真正未定义的只有链式形态）：规范 04 章该示例后补注「不支持对调用/括号表达式的结果立即再调用」；实现不动（Parser 在 VarExpr 后识别 `(`） | 2026-12-02 |


---

# 工作日志（只追加，不删改历史）

## 2026-11-27

### 规划
- 确定范围：架构用 MinPHP、语法严格按 TinyPHPGrammar 17 章，其余一律不加；
  端到端跑通为验收标准；phpc 归功能语法一并排除。
- 纠正两处早期误判：**闭包（04 章）与 heredoc（06 章）在规范内 → 保留**；trait/phpc/包管理不在规范 → 删除。
- `|>` 管道纳入范围，并补写进规范 [16.运算符](../grammar/16.运算符operators.md)
  （优先级第 12 级，`or` 顺延 13、赋值 14）；占位符按用户要求定为 **`##`**（非 `...`）。
- 内置方法范围拍板：数组 ~40 + 字符串 ~27 **一次做完**。
- 完成 17 章语法清单与 MinPHP 源码盘点两份摸底，写成执行计划
  `doc/plan/refactor-plan.md`（8 条规范未定义项决策经用户审阅通过）。

### 执行（原计划在 MinPHP 落地，后按用户指示改到 TinyPHP）
- **阶段 0~1**：曾在 MinPHP 完成（phpc/包管理/trait/throw/map/桥接内置删除，
  88 文件 +93/−4426，测试 63/5/7 全绿）。
- **迁移**：MinPHP 全部回滚至 `main @ 4b96b50`（零残留），成果经 `git archive`
  迁入 TinyPHP 并提交 `bce27f3`；TinyPHP 旧源码删除（历史在 p2/p3 分支）。
- **阶段 2**：`.tp` 后缀、删 `<?php` 处理、`##`→HashHash token、单 `#` 报错、
  关键字 match/goto/struct、`\{` 插值转义修复、旧用例归档 `tests/legacy/`、
  新增冒烟 `01_syntax.tp`、examples 改 `.tp`。提交 `4fbe787`。
- 收工验证：run 1 / cross 5 / dot 7 全绿，工作区干净。

### 暂停点
- 阶段 3（类型系统）启动即中断，**无残留改动**；下次从阶段 3 任务清单开工，
  详见 tasks.md。

## 2026-11-27（续二：阶段完成度检查 + 规范符合性抽查）

### 阶段 1/2 完成度检查
- 阶段 1 验收 grep（#include/#flag/KwTrait/PackageResolver/ThrowStmt/mapOf/CCallExpr/shared/#[export]）
  **零残留**；ext/、tests/packages.php、runtime/tphp_map.h 等均已删。✓
- 阶段 2 六项逐条实测通过：`.tp` 强制后缀、`<?php` 报"顶层只允许声明"、单 `#` 报错、
  `##`→HashHash（管道外使用也正确报错）、match/goto/struct 关键字、`\{` 转义、legacy 归档 70 个。✓

### 检查中发现并修复的问题（**3 项改动在工作区，未提交**）
1. **tcc/ 缺 Windows 包二进制**——目录里只有 Linux ELF `tcc` + win32 源码子目录，
   `tcc/tcc.exe` 等 4 个 exe 不存在，导致 run/cross/dot 测试全挂。
   用 `MinPHP/build/tcc-win.zip` 解出补齐（tcc/ 在 .gitignore，不涉及提交）。
2. **CI 工作流被阶段 2 破坏**——`test.yml`（原生+交叉两处）与 `package.yml` 冒烟用例
   仍在生成 `hello.php` + `<?php` 标签，阶段 2 后必挂。已改为 `.tp` 无标签写法（本地实测通过）。
3. **`tests/shared/host.c` 孤儿文件**——引用已删的 tests/shared.php 与 #[export]，已删。

修复后三套测试全绿：run 1 / cross 5 / dot 7。

### 规范符合性抽查（对照 TinyPHPGrammar 17 章，25 个探针 .tp 实测）

**通过项**：单/双引号插值、`{$expr}`、`\{` 转义、单引号不插值、字符串不可变
（`$s[i]=` 正确报错）、string+int 编译错误、`##` 占位符位置校验、管道 `|>`、
fn 表达式体、顶层 enum、`int` 默认值 0、heredoc 基本读写、单 `#` 报错、`<?php` 报错、
`0...5` 报编译错误。

**发现的问题（均未修复，按优先级）**：

计划级遗漏——规范有、[refactor-plan.md](refactor-plan.md) 阶段任务未覆盖，
**需先补进计划再实现**（硬性规则：不擅自新增决策）：

| # | 问题 | 实测证据 |
| :---: | :--- | :--- |
| 1 | **变量声明格式**（规范 03 章）：要求 `$age:int = 18;`（类型后置冒号）与可选 `var` 关键字；当前只支持 PHP 式 `int $age = 18` | `$age:int = 18;` 报"期望 ';'，得到 'int'"；`var $hello = "hi";` 报类型不匹配（var 被当类名） |
| 2 | **可变参数**（规范 04 章）：`function sum(int ...$nums)` 未实现，parseParamList 不识别 `...` | 编译爆 31 个级联错误 |
| 3 | **fn 块体隐式返回**（规范 04 章）：`fn(int $x): int => { $x * 2; }` 应返回最后一行表达式值 | **静默错值**：输出 0 而非 42（表达式体 `=> $x*2` 正常） |
| 4 | **字符串拼接方向相反**（规范 06/16 章）：规范是 `+` 拼接、无 `.` 拼接运算符；当前实现是 `.` 拼接、`+` 遇字符串报错让改用 `.` | `"age = " + $a` 报"字符串拼接请使用 . 运算符"（与规范提示语相反）。阶段 7"14 级优先级落地"隐含此改动，但移除清单未列 `.`，需显式记录 |

词法层小违规（阶段 2 范围，可顺手修）：

| # | 问题 | 实测证据 |
| :---: | :--- | :--- |
| 5 | 双引号 `\'` 转义未处理（规范 06 转义表要求 `\'`→`'`） | `"q: \'x\' end"` 输出原样 `\'` |
| 6 | heredoc 结束标识未强制顶格（规范 06 规则 3：必须行首、前后无空白） | `    EOF;`（缩进）通过；`EOF ;`（分号前空格）也通过 |

边角/文案：

| # | 问题 | 说明 |
| :---: | :--- | :--- |
| 7 | 顶层声明报错文案缺 `enum` | enum 实际可顶层声明（实测通过），仅提示语没列 |
| 8 | `0...5` 报"意外的 Token"而非规范的"三个点不是区间" | 规范 16 章易错点表有明确措辞 |
| 9 | tasks.md 未决事项「`f(...)` 待移除」措辞误导 | 应为：删 `f(...)` **调用形式**，但 Ellipsis token 必须**保留**改作可变参数前缀（问题 2），不能整个删 |

**阶段未到、不算违规**（到对应阶段实现）：
`for (0..2 as $i)` 范围 → 阶段 5；`?->` 当前被 Scanner 拒绝 → 阶段 6；
`strval`/`println` 等内置 → 阶段 8；`while`/`switch`/`echo`/`unset`/`final`/`abstract`
仍在 → 阶段 4/5 计划删除项。

### 暂停点
- 上述 9 项问题**均未修复**；3 项修复改动已提交 `1371b71`（CI×2 + host.c 删除），三套测试全绿。
- 下次（或接手 AI）建议顺序：
  1. 决策计划级遗漏 1~4 归入哪个阶段（补进 refactor-plan 第五节，经用户 review）；
  2. 词法小项 5~6 是否随阶段 3 开工前顺手修；
  3. 修问题 9 的 tasks.md 措辞；
  4. 3 项工作区改动何时本地提交。
- 探针用例在 `build/chk*.tp`（gitignore 内），可复跑复现。

## 2026-11-28

### 昨夜外部检测接收
- 另一 AI 完成 CI 冒烟修复（`1371b71`/`f139e63`：test.yml/package.yml 改 `.tp` 无标签、删
  tests/shared/host.c）与 25 探针规范抽查，发现 9 项问题（证据见上方 11-27「规范符合性抽查」节）。
- 本会话复测：三套测试仍全绿（1/5/7），计划级问题 ①④ 实测复现（`$age:int` 报错、
  `"age = " + 18` 提示语与规范相反）。

### 决策（用户 review 通过）
- 计划级 4 项按项归位：①变量声明格式 ②可变参数 ③fn 块体隐式返回 → **阶段 4**；
  ④`+` 拼接与删 `.` → **阶段 7**。已补进 refactor-plan 第五节及移除清单。
- 词法/文案 4 项（问题 5~8）**现在修**；问题 9（tasks.md 措辞）昨夜更新时已更正。

### 阶段 2 补漏完成（提交 `26404b2`）
- `\'` 双引号转义（resolveEscape 补 case）、heredoc 结束标识强制 `label;` 顶格独占一行、
  顶层报错文案补 `enum`、`0...5` 首错报「三个点不是区间（区间是 ..）」。
- 独立复测：4 探针逐一通过、run/cross/dot 全绿、`php -l` 通过；`...` 既有用法
  （可变参数/一等可调用路径）逐字节对比未受影响。
- 注：struct 尚不能顶层声明（Parser 无该分支），顶层文案暂不含 struct——阶段 4 落地 struct 解析时同步补。

### tests 清理与入口改造（用户 review 指出，均已完成）
- **清理**：根目录探针 exe 2 枚 + `build/` 全部产物（约 90 个，均 gitignore 可再生）；
  `tests/legacy/` 按计划保留作阶段 9 参考。
- **入口机制提前落地**（原阶段 4 任务 1）：`class Main` → 全局 `function main(): void`，
  严格按规范 01 章「入口规则和 C 语言一样」。
  - Builder 入口正则改列首 `^function\s+main\s*\(`（防类内同名方法误判）；Checker `validateEntry`
    改查全局符号表（无参数、返回 void）；Gen 生成 `int main(void)` 薄包装调 `tphp_main()`；
    argc/argv 构造器入口机制（规范未定义）随删。
  - 连带改造：`01_syntax.tp`、4 个 examples、`dot.php` 临时用例、CI workflow 内嵌冒烟。
  - 验证：run/cross/dot 全绿；5 探针过（正常运行 / 仅 class Main 报错 / 多入口报错 /
    返回类型错 / 带参报错）；grep src `class Main|Main::|tphp_args_array` 零命中；examples 逐个编译通过。
  - 备注：docs/README 仍写 class Main（阶段 10 统一改）；入口正则列首匹配意味着顶层
    `function main` 若缩进书写会漏判入口文件，但 Checker 校验仍正确，规范示例均为列首。

### 暂停点（阶段 3 启动即中断）
- 阶段 3（类型系统）代理启动后仅完成规范阅读与基线探针（`build/probe_default.tp`：
  默认参数 + `.` 拼接现状摸底），**源码零改动**（`tphp_array.h` 显示 M 为换行符虚状态，内容与 HEAD 一致）。
- 探针与 build 产物已清理，工作区干净 @ `e2fcf15`。
- 下次（或接手 AI）：**直接重开阶段 3，无需 resume 该代理**；任务清单见
  tasks.md「当前任务」与计划第五节阶段 3，规范依据 05/14/15/16/04 五章。

## 2026-11-28（续三：复查 + 阶段 3 完成）

### 三项复查（用户追加要求）
- **阶段 0~1 复查**：trait/包管理/throw/map/shared/phpc 全链路 grep 零残留
  （phpc 命中均为 `$c->parent` 之类误匹配）；发现并清理旧版遗留 `test/`（单数）
  目录（8 个 exe + 空目录，全部 gitignore，git 状态本就不可见）。
- **阶段 2 复查**：正探针（转义表 7 项、heredoc/nowdoc/自定义标识、插值边缘、
  0x/0b/科学计数法）+ 负探针 8 项（`<?php`、单 `#`、`##` 越位、`0...5`、
  heredoc 缩进/尾随空白/缺分号、`.php` 后缀）全部符合规范文案。
  信息项：`1_000` 数字分隔符不支持（与「沿用现状」决策一致，记录备查）。
- **计划完善性复查**（两份勘察：规范 17 章穷尽清单 + 实现 102 文件盘点）：
  发现 7 项计划遗漏，已按轮次补录 refactor-plan（任务 8~11 及阶段 5/8 各条）：
  `print` 内置、printf 全转换符集、TPHP_VERSION、具名函数作 fn 实参、
  match 反引号字符字面量、struct 字面量构造、const/interface 细节核对；
  2 项标注「需 review」：构造器属性提升、常量类型范围。

### 阶段 3 完成（类型系统）
- **Type/Table 重排**：i8~u64/f32/f64 一等化（IntType/FloatType/FnType/Nullable 四种
  TypeKind）；`int`=i32、`float`=f32 别名同码；`c.*`、CPointer、Object、`array<T>`、
  callable、double 全链路删除；KwI8~KwU64/KwF32/KwF64 新关键字。
- **新类型语法**：`?T`（?int[] = ?(int[])；括号组合 (?int)[]）、`!T`/`: !` 简写
  （FnSymbol.mayPanic）、`fn(T, U): R` 函数类型、`T[]` 后缀。
- **Checker 语义**：null 只赋 ?T（?X←?Y/提升/收窄方向表）；数值提升 = 值域并集
  最小容纳 + 同位宽异号取更宽有符号 + 字面量值域吸附；i64×u64 编译错误；
  除零 panic 扩到全部整型；对象/接口无默认值必须初始化；T[] 默认空数组；
  常量禁可空；非可空与 null 比较禁止。
- **闭包衔接**：闭包静态类型 = fnTypeOf(params, ret)；closureSig/retClosureSig/
  f(...) 适配器签名侧信道全链路删除；具名函数作 fn 类型实参（`apply(1, 2, sub)`）
  经 NameExpr.fnAdapter 标记 + Gen 全局适配 thunk 落地（规范 04 章）。
- **Gen**：?T 双表示（引用 = 同指针 / 值类型 = tphp_opt_* tag 结构，prelude 预置
  12 个 typedef）；赋值/传参/返回/数组元素/声明初始化全路径回绕；?T 与 null 比较
  读 ok 标志；`(T)` 溢出 panic 助手 tphp_cast_i8~u64 + tphp_cast_ifromf；
  混合精度运算按结果类型转型（C 侧 u32+i32→i64 落地）；string + string 拼接。
- **过程事故（已恢复）**：一次 Gen 批量改造脚本因 nowdoc 终止符被变量插值破坏，
  误将脚本文本注入 GenExprTrait.php——`git checkout` 恢复该文件后改用 Edit 工具
  重做全部 Gen 改动，其余文件经 git status 复核未受影响。
- **验收**：冒烟 8 用例（02_types 覆盖默认值/别名/提升/(T)/?T/fn 类型/具名函数实参；
  02_bang 验证 `: !`；02_panic_cast 验证 (u8)300 panic；02_err×4 验证
  null 赋值/收窄方向/null 比较/string↔数值）+ cross 5 + dot 7 **全绿**；
  grep `KwDouble|KwCallable|KwObject|c\.i8|array<`（语言层面）src/ 零残留。

### 暂停点
- 阶段 3 全部完成并随本轮提交；下次从 **阶段 4** 开工（任务清单见 tasks.md）。
- 遗留小项（`??` 旧文案、非空返回路径分析、dump 格式）已记 tasks.md 未决表。

## 2026-11-28（续四：阶段 4 基本完成）

### 阶段 4-a~d
- **final/abstract 删除**（计划阶段 4 项）：KwFinal/KwAbstract 与 Parser 修饰符、
  Checker（继承/重写/抽象成员校验/实例化/静态调用）、Gen（vt 槽/new 辅助/vtable 实例）
  全链路删除；`final class` 等 PHP 层关键字不受影响。
- **变量声明格式**（规范 03 章）：`$age:int = 18` 类型后置冒号**替换** PHP 式类型前置
  （不并存）；`var` 前缀等价（新增 KwVar）；无类型必须带值（推断声明）。
  for 初始化 `$i = 0` 语义化为循环局部推断声明（作用域限本次循环，genFor 登记 RC）。
- **const 名前形式**（规范 07 章）：`[const] NAME[:类型] [= 值]` —— const 可省略
  （大写名开头 + :/= 前瞻）、类型后置、无值取类型默认值（无类型无值编译错误）、
  首字母大写强制；局部 const 同步改形。
- **fn 块体隐式返回**（规范 04 章）：末表达式即返回值（分号可省，仅 fn；显式 return 优先）；
  Checker 打 ExprStmt.tailReturn，Gen 与显式 return 同路径（所有权一致）。
- **可变参数**（规范 04 章）：`int ...$nums` 与 `...int $nums` 两种写法、必须最后一个、
  仅一个、必须标类型（缺类型编译错误）、不能带默认值；函数体内按 T[] 访问；
  Checker 尾参逐个按元素类型校验、空调用合法；Gen 尾参收集为独立语句注入
  （同 rcHoist 语义，语句尾释放，leaks=0）。

### 阶段 4-e：struct 全套（规范 17 章）
- 声明：`struct Name { members }`（ClassDecl.isStruct 复用符号机制）；禁继承、禁
  __destruct、字段必须有类型（17 章）、按值自包含禁止；implements 声明合法。
- **三种构造**：`Point(3.0, 4.0)` ≡ `new Point(...)`（CallExpr.isCtorCall）≡ 
  零值初始化 + 构造器；`Point{x: 1.0}` 按名 / `Point{1.0, 2.0}` 位置（StructLit AST，
  C99 指定初始化器，缺字段取零值——补充决策）；`$z:Point;` 零值豁免必须初始化规则。
- **值语义**：cType 无指针；emitClassStruct 无对象头；含堆字段 struct 生成
  tphp_rc_ref_/unref_ 字段级引用计数助手（isHeapType(struct)=structNeedsRc，
  赋值/传参/返回/作用域退出全路径复用 RC 机制）；字段访问 struct 值用点号
  （$this 仍箭头）；方法静态派发 self 传指针（非左值接收者先入临时）。
- struct 数组：元素走 raw 值存储（elemFlags 0）；含堆字段元素的数组释放留阶段 8。
- 顺手修复：Gen 遗留 `Type::I_DOUBLE` 常量引用（f64 数组路径——冒烟未覆盖，
  struct 数组探针暴露）；rcRefStmt 改走 rcRefText 统一分发。

### 阶段 4-f（部分）
- use 分组/别名/use function/use const：探针实测**已支持**（`use function Lib\{add as a}`、
  `use const Lib\{MAX}` 跨命名空间调用全通）。
- **namespace 目录映射校验**（规范 10 章强制规则）：Builder 新增 validateNamespaceMapping
  ——子目录文件 namespace 必须与目录段一致、根目录文件禁止声明；不一致中止编译。
  dot.php fixtures 同步更新（sub/helper.tp 加 namespace sub;、main.tp 加 use function）。

### 验收
- 冒烟 **11 用例**全绿（新增 03_fnblock / 03_variadic / 03_struct）+ cross 5 + dot 7。
- struct 引用计数探针（数组字段/赋值拷贝/struct 数组）leaks=0。
- 全量回归 + 映射不一致探针（正确报错并中止）。

### 暂停点
- 阶段 4 余项：interface 核对（阶段 9 一并）、2 项待用户 review（构造器属性提升、
  常量类型范围）、struct 装箱/instanceof（阶段 8）。详见 tasks.md。
- 下次：**阶段 5 语句与控制流**（match 全模式 + for 六式 + 删旧控制流）。

## 2026-11-28（续五：阶段 5 部分完成——删旧控制流 + println/print/dump）

### 删除（规范 09 章：无 while/do-while/switch/foreach）
- KwWhile/KwDo/KwSwitch/KwForeach/KwEcho 五关键字 + WhileStmt/DoWhileStmt/
  SwitchStmt/ForeachStmt/EchoStmt/CaseClause 六 AST 节点 + Parser/Checker/Gen
  对应分支与函数全链删除；grep src 零残留。

### echo → println/print（规范 04 章）
- println($v)：打印值 + 换行；print($v)：打印值不换行；单参数任意类型
  （数组/对象递归打印语义属阶段 8，暂限标量并报错提示）。
- var_dump → dump（dump(depth) 深度参数与格式化输出属阶段 8，当前沿用简单 dump）。
- 冒烟 11 用例、dot.php fixtures、CI 两处内嵌用例、examples 01/02 同步改写；
  examples 03/04 留阶段 9（依赖数组方法）。

### 验收
- run 11 / cross 5 / dot 7 全绿；examples 01/02 编译运行正确（FizzBuzz/阶乘）。
- grep src `KwWhile|KwSwitch|KwForeach|KwDo|KwEcho|var_dump|EchoStmt` 零命中。

### 暂停点
- 阶段 5 余项（下次继续，任务清单见 tasks.md）：match 全模式（含反引号字符字面量、
  穷尽性检查）、if 表达式、goto/标签、for 六式（as/$k=>$v/范围 0..4 —— 需 `..` token）、
  in/!in、`..` 仅限 for/match。

## 2026-11-30（阶段 5 余项全部完成：match / if 表达式 / goto / for 六式 / in / .. 区间）

### 词法（Scanner + TokenKind）
- 新 token：`DotDot`（`..` 闭区间，`...` 检查在前不受影响）、`BacktickChar`（反引号字符字面量，
  支持 `\\` `` \` `` `\n` `\t` `\r` `\0` 转义）、`KwIn`（in）、`NotIn`（!in，Parser 组合非词法直出）。
- **踩坑修复**：scanOperator 的 `step()` 已消费开反引号，scanBacktickChar 内又 step 一次——
  双重消费导致字符静默丢失且报错位置错位（靠逐行插桩定位）；修复为方法内不再消费开引号。

### match 全模式（规范 09 章）
- AST：MatchExpr/MatchArm/MatchPattern（kind: lit/range/class/else；Checker 把裸类名从 lit
  重分类为 class 并回填提升类型）。语句式 = ExprStmt 承载（结尾分号可选，规范示例无分号）；
  表达式式分支类型统合（全 void = 语句式，有值须一致）。
- 模式：字面/常量/枚举 case（指针恒等）/类名（instanceof）/范围（`` `0`..`9 `` 反引号字符、
  `START..END` 常量、负数边界）；多模式逗号共享分支；分支体可选花括号（裸表达式或块体，
  块体末分号可省——规范 `{ println("Windows") }` 形态）。
- **穷尽性编译检查**（决策表具体化）：enum 全 case / bool 全值覆盖可省 else；
  int/string/类等主体必须带 else（用例 05_err_match 断言）。
- 主体只求值一次（临时 + 借用 incref）；范围模式主体为单字符 string 时按首字符码比较
  （规范示例 `$c = "t"` 的语义）。

### if 表达式（规范 09 章）+ 语句层 `else if` 补齐
- AST：IfExpr（值 = 各分支末表达式，两分支类型统合；必须有 else——值上下文）。
- 分支块允许裸尾表达式（`{ "even" }`）与多语句分号形态并存；if 表达式可作实参。
- **规范符合性修复**：语句层 parseIf 原先只认 `elseif`（连写），规范 09 章用 `else if`
  （空格）——两种写法统一支持（语句与表达式两路）。

### goto / 标签（规范 09 章）
- AST：LabelStmt/GotoStmt；Checker：函数内标签表 + goto 前向收集函数尾统一校验
  （目标不存在报错；**禁跳入更深的块**——跳过堆变量初始化会破坏引用计数，实现决策待 review）；
  闭包体独立标签空间（快照/恢复）。
- Gen：标签 `L_<name>: ;`（`;` 兜底 C99 块尾限制）；goto 前按 **RC 作用域深度差**清理被离开
  作用域的堆变量（collectLabels 预登记标签深度，与 rcScopeBegin 位置人工镜像——长期注意点）。
- 用例：反向计数循环、从嵌套块向外跳出（leaks=0 兜底）、前向跳转、缺标签报错。

### for 六式（规范 09 章）
- ForStmt 扩展 subject/valName/keyName；parseFor 分派：类型化/推断声明初始化（C 式）、
  表达式初始化（C 式）、条件式 `for (true)`、数组迭代 `as $v` / `$k => $v`、范围迭代
  `low..high as $i`（闭区间含 high；两端只求值一次；`..` 优先级低于加减 → `0..$n-1` 正确）。
- `as &$v` 引用报错（循环变量是副本，规范 09 章）；可空元素 / 含堆字段 struct 元素数组
  明确报错挂账阶段 8；键名恒为 int；循环变量持有元素副本自己的引用（借用 incref，
  作用域退出释放，leaks=0）。
- for 表达式（ForExpr）：值 = 末表达式最后一次求值（结果变量逐次写入，循环未执行 = 零值）；
  末表达式改写经 forExprVar/forExprTail 上下文完成。**规范示例 `// 20` 与此语义矛盾
  （应为 18），判定规范笔误待修订**。
- 顺手：GenStmtTrait 遗留的 foreach 死代码 elemBindCode 被迭代式复用（不再是死代码）。

### in / !in（规范 16 章优先级 7）
- parseBinary：`!in` 由 Not+KwIn 组合；KwIn/NotIn 与比较同级（prec 7，左结合）。
- Checker：右侧 string → 左侧须 string（子串）；右侧数组 → 左侧 assignable 到元素类型
  （可空/接口/struct 元素明确报错挂账）。Gen：runtime 新增 `tphp_str_contains`
  与 `tphp_arr_contains_{int,double,float,bool,str,ptr}`。

### `..` 区间与其他
- `..` 不是普通表达式运算符：parseBinary 静默止步，由 for 范围 / match 范围模式显式消费；
  语句层/实参表/局部声明的悬空 `..` 给出明确报错（05_err_range 断言）。
- 反引号字符字面量仅 match 范围模式合法（Checker patternCtx 校验）。

### 验收
- run **21** / cross 5 / dot 7 全绿（新增 05_match/05_for/05_ifexpr/05_goto/05_in +
  05_err_match/05_err_goto/05_err_in/05_err_range/05_err_forref）。
- grep src `KwWhile|KwSwitch|KwForeach|KwDo|KwEcho|EchoStmt|SwitchStmt|ForeachStmt|WhileStmt|DoWhileStmt`
  零残留；`foreach` 命中均为编译器宿主语言自身语法。

### 发现的规范问题（待规范修订）
1. 09 章 for 表达式示例注释 `// 20`：与「值 = 末表达式」语义矛盾（实测自洽结果为 6——末次求值在 i=3，i=5 即 break）。
2. 09 章 for(true) 无限循环示例注释 `// 10`：算术错误，实际 12（10 > 10 为 false）。

### 暂停点
- 阶段 5 全部完成。下一阶段：**阶段 6 错误处理**（?T 收窄/?->/or{} 新语义/error()/!T panic）。

## 2026-11-30（续二：用户 review 4 项决策落地 + 3 个既有 bug 修复）

### 规范修订（TinyPHPGrammar，用户授权）
- 09 章：for 表达式示例注释 `// 20` → `// 6`（补语义说明：值 = 末表达式最后一次求值，
  末次求值在 i=3，i=5 即 break）；for(true) 示例 `// 10` → `// 12`；goto 注意事项补
  「不能跳入更深的块」正式规则。
- 07 章：常量类型范围修订——标量 + 数组；对象移除（与「编译期确定的常量」矛盾，命名对象
  集合用枚举）；补数组常量只读语义（直接写编译错、别名写运行时 panic）。
- 12 章：构造器属性提升转正为正式语法（含规则：仅 __construct、类型不可省略、可带默认值、
  与显式声明冲突报错）。

### 构造器属性提升（规范 12 章，Parser 脱糖）
- parseParamList 捕获可见性修饰符 → Param.vis；__construct 的提升参数脱糖为
  「属性声明（追加到类属性表）+ 构造体开头隐式 $this->name = $name」（节点全部携带 pos）；
  全局函数/接口/普通方法/静态方法的提升参数明确报错；struct 构造器同机制支持；
  参数表尾逗号（多行声明的标准写法）顺带支持。

### 数组常量（规范 07 章）
- Checker：validConstType 放行数组；inferArrayConstType 推断元素类型（字面量元素公共类型
  统合、嵌套递归、空数组需显式类型）；literalMatchesType 支持数组字面量逐元素核对；
  局部 const 同步放开；类常量数组暂报错（挂账阶段 8）。
- Gen：数组常量 → 惰性初始化全局（ready 函数 + frozen=1）+ atexit 退出清理
  （mem-stats leaks=0 断言依赖）；局部数组常量落地为 RC 登记的局部变量。
- runtime：Array 加 frozen 字段（tphp_arr_new 初始化 0），tphp_arr_write_check 挂到
  push 与全部 set_* 写入口 → 写冻结数组 panic("cannot modify a constant array")。
- Checker checkAssign：经常量名直接写元素/追加 → 编译错误（局部/全局常量双路查找）。

### 顺手修复的既有 bug（新特性实现时暴露）
1. **调用点默认参数从不填充**（Checker 校验、Gen 落空 → 非法 C）：新增 padDefaultArgs
   应用到函数/new/struct 构造/方法/静态调用全部调用点（接口 itab 分发除外——动态分发
   无法静态补缺省，挂账）。
2. **genNewHelper 丢弃带默认值的实参**（永远转发默认值字面量）：改为形参原样透传。
3. **类的裸构造调用 `Box(...)` 走 struct 值语义**（生成非法 C）：genConstruction 对非
   struct 分派到 genNew（裸调用 ≡ new；规范 17 章等价规则仅限 struct）。
4. match else 臂加固：else 必须是最后一个分支、不能与其他模式组合（解析期报错）。

### 验收
- run **27** / cross 5 / dot 7 全绿（新增 04_promoted/04_constarray/04_err_promoted/
  04_err_constarr/04_panic_constalias/05_err_elselast 共 6 用例）。

### 暂停点
- 下阶段：**阶段 6 错误处理**。规范 09/07/12 章修订已在 TinyPHPGrammar 仓库本地提交（用户 push）。

## 2026-11-30（续三：问题台账建立）

- 新增 progress/issues.md：全部已知问题按 P1（4 项，阶段 6 范围）/ P2（8 项，挂账阶段 8/9）/ P3（6 项，边缘维护）分级，
  解决项移入留痕区（本轮 R1-R6：反引号双重消费、默认参数三连、裸构造、规范纠错）。
- progress/README.md 接手须知加入 issues.md 阅读顺序（第 4 位）。
- 下一步推荐：阶段 6 错误处理（理由见当日会话结论：阶段 8 规范示例依赖 ?T 收窄 + or{} 新语义，依赖顺序正确且尺寸适中）。

## 2026-11-30（续四：阶段 6 实现基本完成，WIP 存档——积分用尽暂停）

### 已落地（既有 27 用例无回归；06 系列新增 9 用例中 8 个 PASS）
- 判空收窄：`!= null` 分支 / `== null` 守卫子句（提前 return 后收窄）/ `&&` 短路——复用 instanceof 收窄机制，
  新增 nullNarrowFact；Gen 值类型 tag 读 `.v`（varReadText）。
- `?->` 可空链：QuestionArrow token、PropFetch/MethodCall.nullSafe、Checker 接收者校验（可空具体类，
  接口/struct/值类型挂账）、结果 nullableOf(member)、Gen 合成非空接收者（trustedNonNull）+ 堆字段 incref
  + 值型回绕 {true, v}；`??T` 幂等折叠（Table::nullableOf）。
- or{} 两种形式：?T 空值兜底（genOrNullExpr，结果收窄为 T）/ !T err 兜底（genOrErrExpr）；块内跳转、
  不可达告警；or 挂接移 parsePipe（优先级 13、orAttachable 白名单、中部禁用、or 后禁 ->/::、裸尾块体）。
- error()：!T 函数体 = 软 raise（err_set + 返回零值）→ 调用点 or{} 捕获或就地 panic；其余上下文 = 硬 panic；
  可作 or 块尾（永不返回兼容任何 T）；error() 后不可达告警。
- 非空返回路径分析：bodyTerminates（return/error/if-else 双分支）→ 缺 return 编译错误。
- wrapFailable 门控：仅 !T 调用交互 err，非 or 路径就地 panic（无隐式传播），非 !T 零开销直调；
  runtime err_uncaught 改 panic 风格。

### 顺手修复的既有 bug（第 3 批，详见 issues.md R7-R10）
1. 可空类属性解析死循环（parseMemberList 不识别 `?` → OOM）——此前无用例声明过可空属性。
2. nullableOf 非幂等（??T）。
3. 空函数体 lastReturned 残留（?T 隐式 null 兜底丢失）。
4. genExpr CallExpr 双层包裹（error() 触发 void __r）。

### 暂停点（下次直接续，勿重读规范）
- **唯一余项**：06_nullable tp:89 `println(implicitNull() == null)` → TCC `';' expected (got '}')`。
  触发语句实为 tp:81 `$name = $y->friend?->name;`（#line 映射偏移）。
- **下次第一步**：用 `/^\s*#line .*$/m` 剥离 build/tests/06_nullable.c 的 #line（上次正则漏了缩进的
  #line → 拿到的仍是映射行号）→ 拿真实 raw 行号定位。
- 复现：`head -81 tests/cases/06_nullable.tp > /tmp/b1.tp; printf '}\n' >> /tmp/b1.tp;
  php main.php /tmp/b1.tp --emit-c -o /tmp/b1.c` → tcc 编译 /tmp/b1.c。
- 疑点方向：?-> 语句表达式（raw 178-186）内嵌套结构（else 分支内的 ({...}) 与复合字面量）的 TCC 解析。

### 收尾清单（下次）
06_nullable PASS → run/cross/dot 全绿 → issues.md #1 移留痕 → 提交「阶段6：错误处理」→ 阶段 7。

## 2026-11-30（续二：阶段 6 收尾完成）

### 06_nullable C 层错误定位与修复（原暂停点，issues.md R11）
- 按暂停点线索用 `/^\s*#line .*$/m` 剥离生成 C 的 #line（保留行数）→ 真实错误在 **raw 179**（?-> 语句表达式）。
- 最小 C 复现确认根因两处：① **if/else 不能作 GNU 语句表达式末项**（值为 void，赋给 ?T 报
  "cannot convert 'void'"）；② else 分支内嵌套 `({...})` 缺尾分号（TCC `';' expected`）。
- 修复 `genNullSafeMember`：两分支写入临时 `__v`、末尾 `__v;` 作值表达式（与 or{} 生成形态一致），
  内嵌语句表达式改为对 `__v` 的赋值并补分号。

### 修复后暴露并修复 leaks=1（issues.md R12）
- 三段二分（v1 ?-> 属性 / v2 pick()?->chain or{} / v3 ?-> 方法）定位 v2 泄漏。
- 根因：`genOrNullExpr` 未像 `genOrExpr` 保存/恢复 `rcStmtReleases`——左侧产生式 hoist（`__h0`）
  的释放登记被 or 块内 captureValueBlock 的 rcStmtBegin 清空 → 释放语句丢失。
- 修复：缓冲交换时保存/恢复 `rcStmtReleases`。

### 验收（全绿）
- `tests/run.php` **35/35**（06 系列 9/9，含 leaks=0）；`tests/cross.php` 5/5；`tests/dot.php` 7/7。
- 顺手项核销：`??`/`?->` Scanner 旧文案已在阶段 6 实现时换掉（QuestionArrow + 现行 `??` 报错文案）。
- 收尾：issues.md（P1 清空、#2~#4 移 P2、新增 R11/R12）、tasks.md（阶段 6 完成记录）。
- 下一阶段：阶段 7 — 表达式与运算符（见 refactor-plan.md 第五节）。
## 2026-11-30（续三：阶段 7 表达式与运算符 完成）

### 实现（规范 16 章，提交 bc0fa76）
- **优先级核对**：binPrec 按 14 级重排；修正 `!in` 缺 minPrec 守卫——`$a + $b !in $c` 原被解析为
  `$a + ($b !in $c)`，现按比较级正确得 `(a+b) !in c`。
- **删除的运算符**（Parser 报错 + 规范替代提示 + 吞右操作数恢复）：位运算 `| ^ & << >>`、`**`（parsePower 整体删除）、
  `.` 拼接、`?:` 省略三元、非规范复合赋值（`&= |= ^= <<= >>= **= .=`）；Checker/Gen 死分支与 opText 同步清理。
- **引用参数 `&` 全链路**（新增特性，此前完全未实现）：
  - Parser：`int &$x`（type 与变量名之间），拒绝 `?T &`/默认值/`...` 组合/string；调用处写 `&`、返回引用、
    闭包参数（fn 类型无法表达 &）均报错；`for as &$v` 沿用既有报错。
  - Checker：实参必须是变量/属性/数组元素/常量拒绝；**类型必须完全一致**（取址无法隐式转换——决策已录入计划）。
  - Gen：C 签名 `ct*`（paramListC/methodSignature/vtable/itab/fnPtrCast 全覆盖）；读写 `(*name)`；
    调用点取址（数组元素走新增 `tphp_arr_elem_ptr` + 逐层 `tphp_arr_write_check` 冻结检查，规范 07 章）；
    RC 借用语义（入口不 incref、出口不登记——赋值逻辑对调用方存储天然正确）。
- **整型溢出 panic**（`++/--`、复合赋值 `+= -= *=`）：≤32 位拓宽 64 位计算 + 目标范围检查；
  i64/u64 走 prelude 新增 `tphp_add/sub/mul_i64/u64` 检查助手；数组元素 int/raw 路径同步覆盖。
- **string + 拼接**报错细化（`+` → strval 提示；其余算术 → 「只能用 + 拼接」）；数组 `+` 报错带
  concat/pushAll 替代写法；or 左侧白名单补完整三元（规范 16 章解析示例）。

### 测试中暴露并修复（issues R13-R15）
1. `in [字面量数组]` 泄漏：genBinary 右值新鲜堆值未 hoist → rcHoist（07_operators 暴露）。
2. genAssignStmt 推断声明启发式误伤引用参数（rcScopeFind 未登记 byRef → C 重定义 `int32_t a = ...`）。
3. methodSignature 非静态分支漏引用参数 `*`（调用点 `&arg` 与签名不匹配 → pointer expected）。

### 验收（全绿）
- `tests/run.php` **55/55**（07 系列 20 用例：07_operators 优先级全套 / 07_pipe 由 legacy 19_pipe 按 `##`
  重建 / 07_ref 引用正例（demo/swap/数组元素/属性/方法/struct 字段/数组重赋值）/ 15 个 expect-error /
  2 个 expect-panic（255++、$u8+=1），含 leaks=0）；`cross.php` 5/5；`dot.php` 7/7。
- 新增决策 5 条已录入 refactor-plan.md 第六节「阶段 7 落地新增决策」；新增 P3 问题 #20（for 空初始化段）、
  #21（INT_MIN/-1 除法溢出）。

### 下一阶段
阶段 8 — 内置方法与函数（数组 ~40 + 字符串 ~25 + printf/strval 等 + dump(depth) + struct→接口装箱）。

## 2026-11-30（续四：阶段 8 内置方法与函数 完成）

### 实现（规范 08 数组 / 06 字符串 / 04 函数 / 17 章装箱，四批次提交 a343a67 / 61e3f03 / 50ef909 / 1816dbc）
- **批次 1 — 数组方法 32 个 + 字符串方法 25 个**：新增 `GenBuiltinMethodTrait` / `CheckBuiltinMethodTrait`；
  可空返回语义按规范（`pop/get/min/max/find → ?T`、`indexOf/findIndex → ?int`、空数组
  `sum→0`/`any→false`/`all→true`/`reduce→init`）；字符串为 UTF-8 字符语义（charlength/substr/slice 等
  字符偏移换算）；初始化容量按字面量长度（下限 4——规范 08：`[1,2,3]` 容量 3 → push → 6）。
- **批次 2 — 内置函数**：`println/print/printf/strval/intval/floatval/boolval/sqrt/error/clone` +
  `TPHP_VERSION = "0.3"`；printf 转换符 `dsfexXoc` 编译期校验（格式串必须字面量、`%%` 跳过、
  实参按 cnames 重写 d→lld/llu、`%s` 走 String 局部 + `tphp_str_cref`）；移除 `len/dump/implode/unset`
  （用例全量迁移 `->length()` / `println`）；关闭函数 `fnAdapter` 适配机制覆盖回调。
- **批次 3 — dump/clone**：`dump(depth)` 自动生成（class/struct；默认深度 1 = 仅顶层，嵌套对象需
  depth ≥ 2；struct 自身层级始终展开）；`clone` = 数组深拷贝/对象共享 incref；枚举打印 `Color::Red`
  （不提供 dump/clone）；println 全类型（null/标量/数组/类名/接口**运行时类名**——TphpVTHead 加 name
  字段 + vtable 初始化补 `'<ClassName>'`）；整值浮点补 `.0`（`tphp_fmt_needs_dot0`，规范示例 7.0/5.0）。
- **批次 4 — struct→接口装箱**（17 章）：`tphp_box_<M>{TPHP_OBJECT_HEAD Point value}` +
  `tphp_vtbox_<M>`（chain/ifaces/name）+ `tphp_boxdtor_<M>`（structNeedsRc 时调 rcHelper）+
  itab 转发 thunk `tphp_boxthunk_<M>_<method>`（`void*` → `&box->value`）；赋值/实参/pushCall 全链路
  装箱临时 + rcStmtReleases 平衡；`foldInstanceOf` 对 struct 返回 false（不再走运行期读垃圾）。

### 测试中暴露并修复（issues R16-R19）
1. pop 值型 ?T 写裸值（int→struct 编译错）→ `__r.ok/v` 分字段写。
2. slice 第二参对普通 int 按 tag 解包 / NullLit 生成 NULL 赋 tag → 按 NullLit/nullable 分派。
3. **装箱覆盖对象头**（`*__bx = p` 覆盖 rc → unref 变负永不释放，泄漏/堆损坏）→ 字段级 `__bx->value = __bv`。
4. **clone 可空引用字段漏 incref**（`?Pet` 走标量分支 → 0xC0000374 堆损坏）→ nullable 解引用后按元素类型分派。
- 另修：宏名笔误 `Tphp_OBJECT_HEAD`（正确 `TPHP_OBJECT_HEAD`）、genPrintf `%` 丢失、
  genPrintf 类型提示 CallExpr、PowerShell `Set-Content -NoNewline` 加 BOM 破坏 `// expect:` 解析（剥 BOM）、
  CRLF 下正则 `$` 失配（`\r?$`）。

### 验收（全绿）
- `tests/run.php` **60/60**（08 系列 5 用例：08_builtin_methods 数组/字符串全套、08_printf、
  08_dump_clone、08_struct_iface + expect-error/expect-panic，含 leaks=0）；`cross.php` 5/5；`dot.php` 7/7。
- 决策已录入 refactor-plan.md 第六节「阶段 8 落地新增决策」；挂账 #2/#3/#5/#6 转阶段 9，#7/#8/#9 移已解决（R20-R22）。

### 下一阶段
阶段 9 — 测试与示例重建（17 章每章 ≥1 用例、legacy 改写、examples 重建 .tp，全绿 = 端到端验收）。

## 2026-11-30（续五：阶段 9 开工 WIP 存档——下班暂停）

### 本轮完成
- **基线确认**：run 60/60 / cross 5/5 / dot 7/7 全绿（阶段 8 收尾后 src 未动）。
- **17 章覆盖盘点**（详见 tasks.md「进行中：阶段 9」）：13 章已覆盖；缺口 = 10 命名空间、
  11 枚举专项、12 类专项（extends/parent::/静态/类常量 **完全无用例**）、13 接口专项
  （class implements/接口常量/属性契约/收窄，仅 struct 装箱有覆盖）。
- **冒烟验证**（build/ 下未入库）：继承/vtable 多态/parent::/静态、class implements、
  枚举 ->name/value/from/tryFrom、命名空间多文件（use/use function/use const + 目录映射）
  机制全部可用、leaks=0——缺口在「无用例」与「部分语法未实现」，不在机制本身。

### 发现的问题（阻塞用例编写，下次先修）
1. **类常量声明形式与规范 12 章不符**：规范 `[可见性] [类型] [const] NAME = 值;`
   （类型可省→按值推导、const 后置可省、`public LEGS = 4;` 合法）；实现只认
   `const TYPE NAME`（const 前置 + 类型必填）→ `public string const TYPE = "狗";`、
   `public LEGS = 4;`、枚举 `public Color DEFAULT = Color::Red;` 全部解析失败。
   位置：ParserDeclTrait::parseMemberList L475、parseEnumDecl L145；ClassConstDecl
   typeRef 必填需改可空 + Checker registerClassConst 补推导。
2. **接口常量/属性契约未实现**（规范 13 章 `public TIMEOUT = 30;`、`public string $name = "default";`）：
   parseInterfaceRest 只解析方法签名——Parser/Checker/Gen 全链路缺失。
3. **枚举 `values()` 与实现 `cases()` 不一致**：规范 11 章写 `Color::values()`，
   实现合成方法名是 `cases()`（CheckDeclTrait L666）——改名或双名**待用户定**。
4. **（✅ 已全量测试并提交 `f8ae6f2`）类名 C 字符串字面量未转义**：命名空间类 `math\Calculator` 生成
   `"math\Calculator"` → TCC `unknown escape sequence '\C'` 警告 + 运行时类名错。
   已修 6 处（GenDeclTrait vtable/vtbox name 2 处；GenBuiltinMethodTrait dump 截断字面量、
   enumNameStr、dump helper 类名前缀、echo 类名 4 处），统一 `cEscape`、长度用原串。
   提交后 run 60 / cross 5 / dot 7 全绿。

### 下次继续（顺序）
1. ~~全量测试 → 提交 cEscape 修复~~ ✅（`f8ae6f2`）
2. 修问题 1/2（类常量形式、接口常量/属性契约）；问题 3 先问用户
3. 补 10/11/12/13 章用例（10 需 run.php 支持多文件用例）
4. legacy 改写 + examples 03/04 重建（03_array_string/04_class 旧语法编译失败 62/23 错）
5. 挂账 #5/#2/#3/#6 → 全绿 → 收尾提交

## 2026-11-30（续二）— #25/#22/#24/#23 一批规范修复（未提交改动，见下）

**用户指令**：「除非 TinyPHPGrammar 写得有问题，否则严格按照此规范！」——规范是唯一准绳，
此裁决直接解决 #25（规范 11 写 `values()` → 实现改名，不搞双名）。

### 已完成（本轮会话）

1. **#25 枚举 values() 改名 + 同章两处规范冲突**（已提交 `7f570e8`）：
   - `cases` → `values`（Checker 合成方法 / Gen 声明与实现 3 处）
   - **纯枚举 `->value` 被拒** → 规范 11 遍历示例要求默认 0/1/2：改为返回 int
   - **纯枚举 case 禁赋值** → 规范 11「自定义枚举值」`enum HttpStatus { case Ok = 200; }` 无 backing 合法：
     允许整数字面量 + 值唯一校验，未赋值按声明序取 0,1,2；Gen 纯枚举结构体补 `int32_t value;`
   - 新增 `11_enum.tp`（规范 11 三示例逐字节对上）

2. **#22 类常量声明形式**（规范 12 槽位 `[可见性] [类型] [const] NAME = 值`）：
   - Parser `parseMemberList` 重写分派：类型可省→按值推导、const 后置可省、可见性可省、
     类型与值不能同时省略（Parser 报）；`parseClassConstRest`/`recoverMember` 抽出复用
   - 旧顺序 `public const int SECRET = 7` → 报「const 应位于类型之后」；`const NAME = 1` 开头 → 报「不能以 const 开头」
   - `ClassConstDecl.typeRef/value` 改可空；`registerClassConst` 推导分支 + `pos` 兜底
   - **新发现并修复**：规范 12「子类可覆盖父类常量（类型必须相同）」——原实现一律报冲突 →
     `checkConstOverride` 支持覆盖 + 类型一致性校验
   - 用例：`12_class_const`（含覆盖）、`12_err_const_start/oldorder/nomismatch/type_value` 4 反例

3. **#24 枚举常量**（规范 11 `public Color DEFAULT = Color::Red`）：
   - `registerClassConst` 增 StaticConst 分支：解析枚举 case 引用、类型必须匹配、置 `isEnumCase`
     供 Gen 按单例指针表达式生成；枚举体内常量走同一通道（`parseEnumDecl` 同槽位分派）
   - 用例：`11_enum_const`、`11_err_enum_const_case`

4. **#23 接口常量/属性契约**（规范 13，本轮最大件）：
   - `InterfaceDecl` 增 `consts`/`props`；`InterfaceSymbol` 恢复原结构（extends/orderedMethods/
     extendsClosure 保持）+ 增 `consts`/`findConst`/`props`/`findProp`（沿 extends 链）
   - `parseInterfaceRest` 解析三种成员：方法签名 / 常量（同 12 槽位）/ 属性契约 `type $name [= 默认]`
   - Checker：`registerIfaceConst`（接口先于枚举收集 → 值仅标量字面量）、`registerIfaceProp`
     （必须声明类型；对象类型不能给默认值）
   - `checkStaticConst`：接口名优先查 ifaces（`Shape::MAX_SIDES` 恒为接口值）；
     类未声明时沿 `requiredInterfaces` 继承
   - `validateImplements`：常量覆盖类型校验 + **属性契约合成**（实现类未声明 → 按接口契约
     合成 VarSymbol，类型/默认值取自接口——用户裁决「沿用接口默认值（示例优先）」）
   - Gen：`emitConsts` 输出接口常量宏；`genStaticConstName` 接口回退 + **按声明接口输出宏**
     （修 bug：CircleShape 继承 Shape 的常量曾生成 `TPHP_CONST_CIRCLESHAPE_*` 未定义宏）
   - 用例场景（build/chk_iface.tp）全过：接口名访问/类继承/父接口常量/覆盖/合成属性 unnamed/0

### 用户裁决（本轮新增，已实现）

- **接口属性契约矛盾**（规范 13 自相矛盾）：135 行示例 Robot 不写也能用 vs 150 行约束表
  「不能省略」→ **裁决：沿用接口默认值（示例优先）**，实现类可省略，编译器按契约合成。

### 测试基线（2026-11-30 收工）

- `php tests/run.php` → **68/68**、`cross.php` → 5/5、`dot.php` → 7/7（新增 7 用例后）
- 规范 11/12/13 三章核心示例均有用例覆盖

### 未提交改动（下次开工先处理）→ ✅ 已提交 `25e1478`（2026-11-30 收工，全量 68/5/7 全绿后提交）

```
M  src/AST/decl/ClassConstDecl.php      typeRef/value 可空
M  src/AST/decl/InterfaceDecl.php       +consts/props
M  src/Checker/CheckDeclTrait.php       registerClassConst 重写、checkConstOverride、
                                         registerIfaceConst/Prop、validateImplements 扩展
M  src/Checker/CheckExprTrait.php       checkStaticConst 接口常量
M  src/Gen/GenDeclTrait.php             emitConsts 空值/接口宏
M  src/Gen/GenExprTrait.php             genStaticConstName 接口回退
M  src/Parser/ParserDeclTrait.php       parseMemberList 分派重写、parseEnumDecl、
                                         parseInterfaceRest、parseClassConstRest、recoverMember
M  src/Table/InterfaceSymbol.php        +consts/findConst/props/findProp
?? tests/cases/ 11_enum_const、11_err_enum_const_case、12_class_const、
   12_err_const_start/oldorder/nomismatch/type_value（7 个）
```

### 发现但未修（记录待办）

- **legacy 旧类常量形式**（`public const string VERSION = 1.0`、`private const int SECRET`）
  现按规范报错——`tests/legacy/07_const.php` 等文件是旧语法，属阶段 9 legacy 改写范围，不冲突
- **接口常量值不支持枚举 case 引用**（collectInterfaces 先于 collectEnums，枚举尚未注册）：
  `public Color DEFAULT = Color::Red;` 写在 interface 里会报「无法推导」——规范 13 未出现此写法，
  暂按现状；若将来需要，调整收集顺序或两阶段注册
- **struct 字段与接口属性契约**：struct 不实现接口（规范 17），未做交叉验证用例
- `parseInterfaceRest` 中 `rejectPromotedParams($params, '接口方法')` 保留——规范 13 无提升参数

## 2026-12-01（阶段 9 续：常量块复检——TinyPHPGrammar 11-30 修订未同步的实现缺口）

### 背景

用户：「检查一下常量那一块，因为之前更新了 TinyPHPGrammar，在昨晚时并没有同步更新，可能有误差什么的。」
→ 对照 07（常量）/12（类常量与 `::`）/13（接口常量）三章逐条核对既有实现，冒烟复现 **4 个缺口 + 挂账 #5**；
AskUserQuestion 后用户裁决 **「全部修复（推荐）」**。

### 复现（修复前冒烟 build/smoke_const_gap*.tp）

- `public legs = 4;`（类常量首字母小写）、`const local = 1;`（函数级常量首字母小写）→ 编译通过 ❌
- 子类 `private LEGS = 2;` 覆盖父类 `public`、实现类 `private` 覆盖接口常量 → 编译通过 ❌
- 类常量 `Config::ITEMS[0]` → 有明确报错（挂账 #5）❌
- `static::LEGS` / `static::method()` → 按定义处解析，子类覆盖不生效 ❌（规范 12 章要求取运行时类）

### 修复（4 项 + #5）

1. **常量名首字母大写**（规范 07/12 章）：`registerClassConst`（类/枚举常量）与 `LocalConstStmt`（函数级）
   各加首字母判定 `mb_strtolower($f) === $f && mb_strtoupper($f) !== $f` → 编译错误（首字母小写按变量处理）
2. **覆盖常量可见性不可收窄**（规范 12「约束与接口常量一致」+ 13 接口常量只能 public）：
   `checkConstOverride` 增 `$vis` 参数 + `visRank`（private 0 / protected 1 / default 2）比对；
   `validateImplements` 接口常量循环要求实现侧必须 public
3. **#5 类常量数组**：`emitConsts` 把文件级/类级/接口级数组常量统一收进惰性初始化全局通道
   （`tphp_const_ready_*` + `tphp_consts_cleanup` 汇总）；`genStaticConstName` 对数组常量包 ready 调用；
   `checkAssign` 补 `IndexExpr + StaticConst` 基的只读写保护
4. **`static::` 延迟静态绑定**（本轮最大件，规范 12 章）：
   - **Parser** `parsePrimary`：`KwSelf/KwParent` 分支扩为三 case，返回 `'static'` 的 NameExpr
     （裸关键字仍由 Checker 报错）
   - **Checker**：`resolveStaticClass('static')` → 当前类（类外报「static:: 只能在类中使用」、
     闭包内报「static:: 不支持在闭包中使用」）；新增 `markLsbUse`（仅**静态方法体内**标记
     `FnSymbol.usesLsb`），挂在 `checkStaticConst` 与 `checkStaticCall`
   - **Gen**：
     - `paramListC` 对 `isStatic && usesLsb` 追加 `const int32_t *__lsb`（`methodSignature`/`emitProtos`
       同源 → 签名与原型自动一致；`buildVtable` 已排除静态方法，虚表/itab 不受影响）
     - 新增 `curIsStatic`（genMethod / genGlobalFn / genClosure 存取恢复）
     - `lsbChainText()`：静态方法 → `__lsb`；实例方法 → `((TphpVTHead*)((TphpObjHead*)self)->vt)->chain`；
       struct 无对象头 → `tphp_tchain_<struct>`（不可继承，链恒为自身）
     - 调用点传链：`self::/parent::/类名::` → `tphp_tchain_<解析类>`（静态绑定）；`static::` → 运行时链
     - 分派：仅当「当前类 ∪ 全部子类」中存在**覆盖**（成员声明处不同）时才生成
       `tphp_lsbcall_*` / `tphp_lsbconst_*`（`switch (__lsb[0])` → 转发到最近声明处，
       `usesLsb` 的实现继续收链）；无覆盖 → 与 `self::` 等价静态取宏/直调
   - 新增决策已录入 [refactor-plan.md](refactor-plan.md) 第六节「阶段 9 落地新增决策」

### 测试基线（2026-12-01）

- `tests/run.php` → **77/77**、`cross.php` → 5/5、`dot.php` → 7/7（+9 用例，含 leaks=0）
- 新增用例：`12_const_array`、`12_err_const_array_write`、`12_err_const_lowername`、
  `12_err_localconst_lowername`、`12_err_const_vis_narrow`、`13_err_const_vis_narrow`、
  `12_static_lsb`（15 断言）、`12_err_static_scope`、`12_err_static_closure`
- **已提交 `6103633`**（8 源文件 + 9 用例，564/50）；本文件与 refactor-plan/issues/tasks/progress
  随后单独提交

### 发现但未修（记录待办）

- **`static::` 解析错误位置传 `null`** → 报 `<unknown>:1:1`——与既有 `self::`/`parent::` 同款
  （`resolveStaticClass(string $name)` 无 pos 参数），本轮不改签名
- **静态 `__construct`**：实测 `static function __construct(int $n)` + `new A(1)` → TCC
  `too many arguments to function`（newHelper 向静态构造器透传 `self`）——**既有未定义形态**
  （规范 12 无静态构造器），其体内 `static::` 亦未覆盖，不处理
- **`parent::` 传链取 `tphp_tchain_<父类>`**：PHP 的 LSB 会把 called class 保持为调用处的类，
  规范 12 只写 `parent::` = 「定义当前成员的父类」，按 settled 设计取解析到的父类；
  若规范将来明确，改 `lsbChainText` 调用点一处即可
- 工作区有 3 个**仅行尾差异**的文件（`runtime/prelude.h`、`runtime/tphp_object.h`、
  `src/Checker/Checker.php`——与 HEAD 内容逐字节等价，仅 LF vs CRLF），非本轮改动，提交时未纳入

## 2026-12-01（续二：编译器用户可见输出全部改英文）

### 背景与裁决

用户：「检查一下，编译器这边报错或者提示等信息都用英文吧，用中文不合适。」
AskUserQuestion 两项裁决：
1. **范围** = 全部用户可见输出（编译期诊断 + Builder/Cc 致命错误 + 构建进度 + `--help`）
2. **规范引用**保留，英文化为 `(spec N)`（如 `（规范 12 章）` → `(spec 12)`）

### 覆盖面（60 文件 / 608 行改动，改后仍全绿）

| 层 | 文件 | 内容 |
| :-- | :-- | :-- |
| 词法 | `Scanner.php` | 23 条 |
| 语法 | `Parser.php` + `Parser{Expr,Decl,Stmt}Trait` | 141 条（含 `expect(kind, '描述')` 30 处） |
| 语义 | `CheckExprTrait` / `CheckDeclTrait` / `CheckStmtTrait` / `CheckBuiltinMethodTrait` / `Checker` | 293 条 + 显示名 `'匿名类'` → `anonymous class` |
| CLI | `Builder.php` / `Cc.php` / `Pref.php` | 致命错误、构建进度、用法错误、`--help` 整块 |
| 生成代码 | `GenExprTrait` | 拼进 C 的 panic 文本（null 成员访问 / null 接口调用 / i32 溢出 / u64 转换） |
| 运行时 | `runtime/prelude.h` | 18 条 `tphp_panic`（cast/integer overflow 系列） |
| 用例 | `tests/cases/*_err_*.tp` | 45 条 `// expect-error:` 断言同步为英文子串 |

翻译约定：插值与拼接结构一字不动只翻中文片段；全角标点转半角；句首小写无句末句号；
内部排期括号（「随阶段 8 一起落地」）删除，规范依据保留为 `(spec N)`；
**PHP/C 注释与文档块一律保持中文**（已用 grep 复核，剩余中文命中全部在注释内）。

### 保留中文的部分（有意为之）

- `tests/run.php` / `cross.php` / `dot.php` 的测试架输出（`FAIL …（编译失败）`）——非编译器输出
- `tests/cases/06_panic_error.tp` 的 `error("硬 panic")`——**被测程序自己的字符串**，不是编译器消息
- 全部源码注释与文档块

### 测试基线（2026-12-01）

`tests/run.php` → **77/77**、`cross.php` → 5/5、`dot.php` → 7/7 全绿；`php -l` 14 个改动文件全过。
**已提交 `552abef`**。

> 注：上一条「仅行尾差异」记录中的 `src/Checker/Checker.php` 已因本次翻译产生真实改动并随
> `552abef` 提交；`runtime/tphp_object.h` 仍为仅行尾差异，未纳入。


## 2026-12-01（续三：10 命名空间用例落地——run.php 多文件支持 + Parser 裸名别名解析修复）

### 落地内容（待办③，阶段 9 唯一缺口章补齐）

1. ✅ **tests/run.php 支持多文件用例**：casesDir 下子目录 = 一个多文件用例（命名空间场景）。
   递归收集全部 .tp 作输入（入口由 Builder 自动探测 = 含 function main 的文件）；expected /
   expect-error / expect-panic 从子目录 main.tp 头部提取；缺 main.tp 的目录 SKIP。
2. ✅ **正例 `10_namespace/`**（规范 10 章全形态）：use 单个导入、分组导入 `use math\{Color, Point}`、
   use function 单个+分组别名（addAll as total 内部相对引用 + 可变参数）、use const 同名常量
   别名区分（math\PI vs geo\PI）、全名直接使用 `new math\Logger()`、查找顺序 3（math 内函数调
   全局 greet()）、命名空间内 enum/struct。
3. ✅ **4 个反例**：映射不一致（10_err_ns_mismatch）、缺失（10_err_ns_missing）、根目录声明
   namespace（10_err_ns_root，含 2 文件以触发映射校验——单文件编译跳过校验）、use 缺失类型
   （10_err_use_missing，实际报文 `undefined class`）。
4. ✅ **修 Parser 裸名解析缺口（R28）**：`resolveFunctionName` / `resolveConstName` 补 classImports
   回退——use 类别名参与的 `Point(...)` 裸构造（≡ new，规范 17）与 `Point{...}` struct 字面量
   原本只查函数/常量导入表而报 undefined。同名常量/函数导入优先级不变。
5. ✅ struct 无 __construct 时用字面量 `Point{x: 1.5, y: 2.5}`（位置形式与带构造器裸调用已有
   03_struct 用例覆盖）。

### 测试基线（2026-12-01 续三）

`tests/run.php` → **82/82**（+5：10_namespace、3 个映射反例、use 缺失反例）、cross 5/5、
dot 7/7 全绿；`php -l` Parser.php / run.php 过。

### 下次开工

待办④：legacy 语义用例改写 + examples 03/04 重建（注意旧类常量形式迁移）。


## 2026-12-01（续四：examples 03/04 重建 + legacy 语义缺口补齐）

### 落地内容（待办④，阶段 9 端到端验收基本完成）

1. ✅ **examples/03_array_string.tp、04_class.tp 重建**（原为旧语法，62/23 个编译错误清零）：
   迁移点：`array<int>`→`int[]`、`double`→`f64`、`foreach`→`for` 六式、`echo` 多参→`println`/`print`、
   `.`拼接→`+`、`var_dump`→`println`（数组打印）、`$a[] =`→`->push()`、前缀声明→`$x:Type` 后置
   （`Shape[] $x` 前缀形式解析器不支持——规范 03 只有后置冒号形式）、`(string)/(f64)` cast 保留。
   两个示例编译运行输出正确（多态 vtable、嵌套数组、插值、下标读取）。
2. ✅ **legacy 语义盘点**（58 个 .php 用例 vs 87 个新用例对照）：
   - 已被新用例覆盖：管道（07_pipe）、收窄（06_nullable）、判空、数组/字符串方法、错误处理等
   - **真缺口：闭包 use 捕获（0 用例！阶段 6/7 机制）、instanceof（仅 struct fold false）、:self 链式（0 用例）**
3. ✅ **迁移 4 个 legacy 用例语义 → 5 个新用例**（全过，含 leaks=0）：
   - `05_closure`：12 断言——箭头闭包自动按值捕获 / use 按值 / **引用捕获 use (&$x) 盒子逃逸共享** /
     返回闭包捕获参数 / 捕获 fn 类型变量体内调用 / 闭包 fn 形参体内调用 / 先声明后赋值重赋路径 /
     管道 `4 |> apply(##, $add)` 传闭包
   - `05_err_closure_use`：未 use 报文 `must be captured with use (...)`
   - `05_err_closure_ghost`：箭头闭包引用未定义变量 `undefined variable`
   - `13_self_chain`：: self 链式返回（Complex 三连 add）
   - `13_instanceof`：类层级/接口/枚举/编译期折叠（无继承关系 → 常量 false）
   - callable→fn(int): int 类型迁移顺畅（签名随捕获/赋值流动机制全部健在）
4. ⏸ **legacy/ 目录未删**：约半数用例是规范外特性（anon class/abstract/final/unset/PHP 标签），
   作历史参考保留；删除与否待用户决策。

### 测试基线（2026-12-01 续四）

`tests/run.php` → **87/87**（+5）、cross 5/5、dot 7/7 全绿。

### 下次开工

待办⑤：挂账项再评（#2 ?-> 接收者边界、#3 接口方法默认值、#6 in 边界、#10 interface self 核对、
#11 匿名类删除）→ 全绿收尾 → legacy 处置决策。

## 2026-12-01（续五：legacy 删除 + 挂账项 #2/#3/#6/#10/#11 全部处置 → 阶段 9 完成）

### 落地内容

1. ✅ **tests/legacy/ 目录删除**（用户指令）：70 个文件（58 cases .php + multi/ 4 组 + full.php）回收站删除 + 空目录清理。历史留痕在 git 历史。
2. ✅ **#11 匿名类删除**（规范 12 章无 `new class`）：
   - Parser：`parseAnonClass()` 整体删除；parsePrimary 的 KwNew 分支遇 KwClass 报错
     `anonymous class is not part of the language (spec 12)` + 花括号深度计数吞类体恢复；parseFile 匿名类合并循环、
     `anonClassDecls`/`anonClassSeq` 字段、AST `ClassDecl.isAnon`、Checker displayName 分支全部清除
   - 反例 `12_err_anon_class`
3. ✅ **#10 接口核对 → 发现并落地两处规范缺口**（规范 13 章语法概要明确允许，实现缺失）：
   - **接口静态方法**：Parser 原报 `interfaces do not support static methods`（与规范 13 章
     `public static function create(): self;` 冲突）→ 支持解析；`InterfaceSymbol.staticMethods` 单独存储
     （不进 itab——静态方法无动态分发）；`validateImplements` 校验实现类必须提供同签名 public static 方法
   - **接口方法 `: self` 延迟绑定**：接口签名中 self 解析为接口码 + `FnSymbol.retIsSelf` 标记；
     `signaturesMatch` 对 self 签名按实现类码比对；经接口调用静态类型 = 接口本身（itab 槽位返回 TphpIface）；
     Gen 新增 `tphp_selfret_<Class>_<Iface>_<m>` 槽位 thunk——类实现包装为胖指针、struct 实现装箱返回
   - 用例 `13_iface_self`（静态工厂 create():self / 经接口变量 map():self 链式 / instanceof 收窄读结果）、
     `13_iface_props`（属性契约覆盖与沿用合成 / 接口常量覆盖 / 接口名访问恒为接口值）
4. ✅ **#6 边界反例固定**（实现已有报错，补反例防回归）：`16_err_in_struct`（struct 无值相等语义）、
   `16_err_in_nullable`（`(?int)[]` 元素可空——**注意 `?int[]` 是可空数组不是元素可空**，规范 14 章括号消歧）、
   `09_err_for_nullable`（for 迭代 as 语法）
5. ✅ **#3 关闭——接口方法参数默认值改为编译错误**：实测发现接口签名默认值被静默接受但 Gen itab 调用点
   不补缺省实参 → C 层 `too few arguments`（陷阱而非功能）；规范 13 章签名概要无默认值 →
   Parser 拒绝 `interface method parameters cannot have default values`；反例 `13_err_iface_param_default`
6. ✅ **#2 固定——接口 `?->` 保持显式报错**：itab 胖指针收窄的空安全访问未实现（工作量大，暂不支持）；
   反例 `13_err_iface_nullsafe` 固定行为。#2 保留为 P3（不再标「阶段 9」）。
7. ✅ **R29 修复：类 → 接口赋值借用语义漏 incref**（13_iface_self 暴露段错误 0xC0000005）：
   `$c:Collection = $l` 生成的 C 无引用计数操作，作用域结束对同一对象双重 unref。根因：genLocalDecl 注释
   「装箱值是新鲜堆值，所有权移交」只对 struct 装箱成立（有真实分配）；类包装只是包胖指针、借用源对象。
   修复：genAssign 的 `$ifaceWrapped` 新鲜值判定与 genLocalDecl 的 `$freshBox` 豁免均改为仅 struct 装箱。
8. 📌 **R30 新发现未修（P3）：内联临时对象取属性泄漏**——`(new User())->name` 临时对象不释放（leaks=N），
   同形态方法调用 `(new Dog())->describe()` 不泄漏（12_class_const 在用）。13_iface_props 初版暴露，
   用例已改用变量规避。

### 测试基线（2026-12-01 续五）

`tests/run.php` → **95/95**（+8：13_iface_self、13_iface_props、12_err_anon_class、
16_err_in_struct、16_err_in_nullable、09_err_for_nullable、13_err_iface_param_default、13_err_iface_nullsafe）、
cross 5/5、dot 7/7 全绿。examples/04 复跑正常。

### 下次开工

**阶段 9 完成**。进入阶段 10：文档同步（README/doc 旧语法、phpc.md/package.md 删除）、
runtime 死代码清理（#18）、P3 边缘项顺手处理。

## 2026-12-01（续六：阶段 10 文档同步与收尾——十个阶段全部完成）

### 落地内容（三批提交）

1. ✅ **第一批 `5befa7c`**：删除 doc/phpc.md、doc/package.md（规范外能力文档）；
   README.md 全量重写——开篇示例（interface + or{} 兜底）与命名空间多文件示例均实测编译运行；
   语言概览/CLI/交叉编译/库模式/内存安全全部对齐现行实现；compiler.md 重写（.tp 后缀、
   目录输入、function main 入口、namespace 目录映射）；not-doing.md 按现状重写
   （object/匿名类改「不做」保留存档理由）
2. ✅ **第二批 `33cd79b`**：doc/ 七份重写——grammar.md（doc 内 EBNF 速查，权威指向 17 章）、
   type.md（i8~u64 一等化/fn 类型/struct 值语义/elem_flags 3）、closure.md（fn 类型 + use 捕获；
   **$this 不可用与嵌套闭包限制均实测确认**）、function.md（现行内置清单）、memory.md（删 phpc/map、
   补借用 vs 装箱所有权说明）、release.md（删 ext/）、analysis.md（历史存档横幅）
3. ✅ **第三批（本轮）**：
   - **#18 runtime 死代码清理**：tphp_object.h 删 cmem 统计（tphp_mem_track_cmem 零调用方）、
     tphp_string.h 删 tphp_str_c；--mem-stats 输出去掉 cmem 字段（run.php 过滤按 mem: 前缀不受影响）
   - **R34 修复**：内联临时对象取属性泄漏（P3 #30）——genPropFetch 对新鲜堆值接收者补 rcHoist
     （与 genMethodCall 同规则）；`(new User())->name` 不再泄漏；新增用例 12_inline_prop
4. ✅ 全量回归 **96/5/7 全绿**

### 后续（重构计划十阶段已全部完成）

- 剩余 P3 边缘项均为规范未定稿依赖（#14/#15/#19/#20/#21）或待需求拉动（#2 接口 ?->），
  无主动排期项；规范修订时按 tasks.md 未决表跟进
- push 由用户操作

### 测试基线（2026-12-01 续六）

`tests/run.php` → **96/96**、cross 5/5、dot 7/7 全绿。

## 2026-12-01（续七：发现未修项入账）

用户指令「如果有发现问题并未修复，请记录一下，后续再修复」→ 盘点阶段 9/10 期间发现但未修的项，
新入账 issues.md P3 三条（均实测确认、有明确报错或文档化过渡写法）：

- **#31 嵌套闭包 C 编译失败**：闭包字面量嵌在另一闭包体内前端接受，内层 thunk 定义生成在外层
  thunk 函数体内 → `function without file scope cannot be static`（closure.md §6 已文档化过渡写法；
  修复方向明确：内层 thunk 定义提升到文件作用域，待排期）
- **#32 `(expr)(args)` 立即调用链不支持**：`println((make())())` 解析报错，需变量中转；
  规范未定义该形态，待规范定稿
- **#33 heredoc/nowdoc 规范疑点**：Scanner 完整支持但规范 06 章已无此节（规范修订删除）——
  「严格按规范」裁决下应删或规范恢复，待规范定稿/用户裁决

顺带刷新 #13/#15/#16 的过期处理时机标注（阶段 10 已完成，不再挂"阶段 10"）。
无代码改动，96/5/7 基线不变。

## 2026-12-02（维护批次：#31 嵌套闭包修复 + #33 heredoc 删除）

### 用户裁决

项目十个阶段已全部完成，AskUserQuestion 确认下一步：
1. **修 #31 嵌套闭包**（修复方向已定：内层 thunk 定义提升到文件作用域）
2. **#33 heredoc 去留** → **「删实现（严格按规范）」**（沿用匿名类/phpc 等规范外即删先例）

### #31 嵌套闭包 C 编译失败（修复）

- **根因**：闭包字面量出现在另一闭包体内时，内层 thunk/env dtor/box dtor/具名函数适配器
  定义直接 `sections['closures'] .=`，而外层 thunk 体正流式写入同一缓冲（genClosureExpr
  设 cur='closures' 后逐语句 w()）→ 内层定义落进外层函数体内 → TCC
  `function without file scope cannot be static`
- **修复**（Gen 侧，Checker 门控不变）：
  - 新增 `pendingClosures` 收集列表 + `flushClosures()`（Gen::generate 在 emitBodies 后统一落位）
  - genClosureExpr：env dtor 与 thunk 体改为收集——thunk 体先 save/clear `sections['closures']`
    再流式生成（嵌套内层闭包在同一缓冲内完整生成并收集，互不嵌套），完成后整段文本进
    `pendingClosures`；box dtor（genBoxDecl）与具名函数适配器（genNamedFnAdapter）同步改收集
  - 语义不变：原型仍在 protos 节，C 对定义顺序不敏感；捕获门控（仅直接外层、byRef 仅函数层）
    维持 closure.md §4 既有规则
- 用例 `03_closure_nested`：三层深度 / 内层按值捕获直接外层 / function 闭包 use 捕获 /
  循环体内创建 / 嵌套捕获堆值（string）走环境 dtor，leaks=0

### #33 heredoc/nowdoc 删除（用户裁决「删实现」）

- Scanner `scanHeredoc` 重写为拒绝路径：报错
  `heredoc/nowdoc is not supported (spec 06); use an interpolated string instead`，
  跳过整个 heredoc 体到顶格 `Label;` 结束行，产出空字符串字面量 + 归还分号
  （`$s = <<<EOT ... EOT;` 恢复为 `$s = "";` 形态解析——单次报错、无级联）
- `TokenKind::NowdocLit` 与 Parser 对应分支删除；双引号 DStrLit 通道不受影响
- 反例 `06_err_heredoc`（插值形式）、`06_err_nowdoc`（原文形式）
- 文档：not-doing.md 新增 heredoc/nowdoc 小节（理由 + 替代写法 + 重启评估条件）；
  grammar.md 词法节同步（`<<<` 不支持）
- refactor-plan.md / analysis.md 中的 heredoc 字样为历史记录，不改

### 测试基线（2026-12-02）

- `tests/run.php` → **99/99**、`cross.php` → 5/5、`dot.php` → 7/7（+3 用例，含 leaks=0）
- issues.md：#31 → R36、#33 → R37 移已解决区；P3 余 #2/#13/#14/#15/#16/#17/#19/#20/#21/#32

## 2026-12-02（续二：稳健性批次 + 接口 ?-> 落地）

### 用户裁决

AskUserQuestion 确认推进方向（可多选）：**稳健性批次（#15/#21/#16/#20）+ #13 断言化 + #2 接口 ?->** 全选。

### #15 范围循环上限溢出 panic（R38）

- genForIterate（for 语句与 for 表达式共用）循环入口检查 `hi == 元素类型 MAX`
  （intLimits 各型常量，i8~u64 全覆盖）→ `tphp_panic("range overflow: upper bound is the maximum of its type")`
- 精确性：hi == max 时 `lo <= hi` 恒真（末次迭代必然执行，i++ 必回绕），无条件 panic 不误伤
- 用例 05_panic_range_max（`0..2147483647`）

### #21 INT_MIN(/)%-1 除法溢出 panic（R39）

- 新增 `intDivGuards`/`emitDivChecks` 助手，三处统一：genBinary（`/ %`）、变量复合赋值
  （`/= %=`）、数组元素复合赋值（get 落临时避免二次求值）
- 仅 i32/i64 有 MIN/-1 检查（更窄类型经 C 整型提升在 int 域内相除无 UB）；
  右值为既非 0 也非 -1 的字面量 → 零开销直出（与既有优化同型）
- 消息：`integer overflow: INT32_MIN / -1`；用例 07_panic_div_min

### #16/#20 报错文案（R40）

- 悬空 `..`：Parser::expect 拦截 DotDot（任何「期望 X 处遇到 ..」）+ parsePrimary default
  → 专门提示 `range .. may only be used in for range loops and match range patterns (spec 16)`
  （此前 `if (1 .. 2)` 落通用 `expected ')'`）
- `for (; cond; post)` 空初始化段：parseFor 专门报错
  `for loop initialization must be a declaration (spec 09 defines for ($i = 0; ...))` 并按三段恢复解析
  （genFor 对 null init 本就支持，恢复路径安全）
- 用例 05_err_dangling_range、05_err_for_empty_init

### #13 标签深度镜像断言化（R41）

- genStmt 的 LabelStmt 分支即时断言：collectLabels 预登记深度 ≠ 实际 RC 作用域深度
  → internal error（新增块类构造漏 rcScopeBegin 镜像时编译期即暴露，不再靠 goto 清理错位的
  运行时表现发现）；既有全量用例通过（当前镜像一致）

### #2 接口 `?->` 落地（R42）

- **语义**（沿用类 `?->`，决策录入 refactor-plan 第六节）：null 接收者整链短路为零值（?T 形态），
  非空经 itab 分发；**仅方法调用**——接口属性是契约（规范 13 章），`?->prop` 与 `->prop` 一致报错
- Checker：requireNullSafeReceiver 放行 ?Iface；checkMethodCall 增接口分支
  （签名查接口 + implsOf 动态分发保守集 + 结果 = ?ret / void 短路）；resolveProp 增属性反例
- Gen：genNullSafeMember 接口判空取 `$o.obj == NULL`（胖指针值结构）；genMethodCall 的
  itab 路径尊重 trustedNonNull（合成接收者跳过冗余 null 检查）
- **顺带修（潜伏缺陷，无用例覆盖过）**：接口在 C 是值结构 `TphpIface{obj, itab}`，null = obj NULL，
  不能以指针形态生成——`return null` 于 `?Iface` 函数（生成 `__rv = NULL`）、
  返回类实例到 `?Iface`（指针直赋）、默认值 zeroValue、`$x = null` 赋值回绕四条路径统一改为
  `(TphpIface){0}`；用例 13_iface_nullsafe 暴露
- 用例 13_iface_nullsafe（null 短路 / itab 分发 / void 方法 / ?int null 打印）、
  13_err_iface_nullsafe 改写为属性反例（原「暂不支持」反例随实现过时）

### 测试基线（2026-12-02 续二）

- `tests/run.php` → **104/104**、`cross.php` → 5/5、`dot.php` → 7/7（+5 用例，含 leaks=0）
- issues.md：#15/#21/#16/#20/#13/#2 → R38~R42 移已解决区；P3 余 #14/#17/#19/#32（全待规范定稿）

## 2026-12-02（续三：重构收官——第八节最终验收清单通过）

### 用户裁决

AskUserQuestion 确认走「验收清单打勾收官」。

### 逐项实证（refactor-plan 第八节 6 项）

| 项 | 核对方式 | 结果 |
| :-- | :-- | :-- |
| 17 章每章示例可编译运行 | 用例前缀 01-13/16 共 104 个；14/15/17 章内容由 06_nullable / 06_or / 03_struct 覆盖（前缀按功能分组） | ✅ |
| README 最小示例与管道 `\|>`/`##` 跑通 | 实测 README L6-34 示例 → `hello, world!` / `n = 3`（与 README console 输出逐行一致）；`3 \|> power(2, ##)` = 8、`4 \|> apply(##, $add)` = 9 | ✅ |
| run.php 全绿含 leaks=0 | 2026-12-02 实测 104/104 | ✅ |
| cross.php / dot.php 回归 | 5/5、7/7 | ✅ |
| grep 无残留 | `.tp` 用例与 examples 对 `#include\|#flag\|#import\|KwTrait\|PackageResolver\|ThrowStmt\|mapOf\|CCallExpr\|class Main\|foreach\|echo` 零命中；README/doc 命中均为「说明这些已删除」的清单文字（README 不做清单、not-doing.md 条目）与 analysis.md 历史存档横幅；src 中的 foreach/echo 是编译器 PHP 实现自身 | ✅ |
| doc/ 与 README 同步、无 phpc/package 残留 | doc/ 10 份，phpc.md/package.md 已删 | ✅ |

### 收官结论

- **十个阶段 + 维护批次全部完成，实现侧无挂账**；refactor-plan 第八节 6 项全部打勾
- 余 5 项（#4 err 常量、#14 for 遮蔽、#17 分隔符、#19 panic 格式、#32 立即调用链）
  **全部待规范定稿**——按硬约束「实现严格遵循 TinyPHPGrammar」，需规范先定稿再落地
- 项目进入维护态：有新需求或规范定稿时再推进

## 2026-12-02（续四：余 5 项按用户裁决全部关闭——台账清空）

### 用户裁决（AskUserQuestion + 直接指示）

1. **#4**：`err` 常量改为 **`ERR` 保留**，规范同步更新
2. **#14**：**维持现状**（循环局部新变量遮蔽外层），规范补语义说明
3. **#17**：**支持** `1_000` 数字分隔符，规范同步
4. **#19**：经询问后裁决 **`panic:` 前缀**（推荐方案：与规范 15 章自带示例一致）
5. **#32**：经澄清后裁决 **规范写明不支持链式**——用户原以为「变量中转」也无规范支持，
   实测规范 04 章「函数返回值」有 `$double = createMultiplier(2); $double(5)` 示例
   （变量中转本来就有规范支持），真正未定义的只有 `(make())(5)` 链式形态

### 实现改动（TinyPHP 仓库）

1. **#4 `err`→`ERR` + 顺带修注入条件反转 bug（R43）**：
   - **发现既有 bug**：Checker 形式一(?T)传 `true` 注入 / 形式二(!T)传 `false` 不注入，
     而 Gen 只在形式二（genOrExpr）生成 `const String err`——两边正好相反，`err`
     **从未真正可用**（形式一读→未声明 C 变量；形式二读→undefined name），无用例覆盖过
   - 修复：checkOr 传参交换（形式一 false / 形式二 true——语义也对：空值不是错误无消息）
     + 注入 `consts['ERR']` + Gen 生成 `const String ERR`
   - 规范 15 章形式二补 ERR 说明（仅 `!T` 块内，附示例）；用例 `06_err_const`
     （含链式转译读 ERR：`failing() or { error("caught: " + ERR) }`）
2. **#17 `1_000` 支持（R45）**：Scanner 新增 `takeDigits`——`_` 必须夹在两个合法数字
   字符之间（`prevOk && nextOk` 校验，非法报错 `digit separator _ must sit between two
   digits` 并吞掉恢复）；十进制/hex/bin/oct/小数/指数六处 takeWhile 替换；emit 前
   `str_replace('_','')` 剥离再交 Parser。规范 05 章新增「数字字面量」小节（进制前缀 +
   分隔符规则）。用例 `02_numsep`（7 断言）、`02_err_numsep_end`、`02_err_numsep_double`
3. **#19 `panic:` 前缀（R46）**：`tphp_panic` 输出 `TinyPHP runtime error: %s` →
   `panic: %s`（`tphp_err_uncaught` 本就是 `panic:`，两路统一）+ exit(1)；
   expect-panic 子串匹配消息内容（`integer overflow` 等）不受前缀影响，用例零改动；
   规范 15 章新增「panic 输出格式」小节定稿，待定事项仅留堆栈样式

### 规范改动（TinyPHPGrammar 仓库，5 处）

| 章 | 改动 |
| :-- | :-- |
| 04 函数 | 「函数返回值」示例后补注：不支持对调用/括号表达式结果立即再调用（`(createMultiplier(2))(5)` 编译错误） |
| 05 基本类型 | 新增「数字字面量」小节：进制前缀 + `_` 分隔符规则（夹在两数字间，`1_`/`1__0` 报错） |
| 09 控制流 | 「for 条件循环」补推断声明作用域语义（新建变量遮蔽外层、结束后外层不受影响，附示例 `$i = 100 → 100`） |
| 15 错误处理 | 形式二补 `ERR` 常量说明；新增「panic 输出格式」小节（`panic: <msg>` + exit(1)）；待定事项仅留堆栈样式 |

### 测试基线（2026-12-02 续四）

- `tests/run.php` → **108/108**、`cross.php` → 5/5、`dot.php` → 7/7（+4 用例，含 leaks=0）
- issues.md：#4/#14/#17/#19/#32 → R43-R47 移已解决区——**P1/P2/P3 全部清空，台账无挂账项**
- refactor-plan 第六节决策表两条旧记录（panic 格式、数字字面量）更新为定稿结果

## 2026-12-02（续五：CI 全红修复——git 索引目录大小写与 namespace 不一致）

### 现象

- **Package 全红**：phar 版运行 `Class "Tphp\Ast\expr\StrLit" not found`（Table.php 构造时）
- **Test linux 全红**：原生编译步骤 `php main.php run hello` 直接 exit 255（真实错误被 `set -e` +
  `out=$(...)` 吞掉，日志只见步骤头）

### 根因（两处同源）

**git 索引记录的是 `src/AST/`（65 文件，大写），磁盘与 namespace 是 `src/Ast/`（Camel）**：
- Windows 文件系统大小写不敏感 → 本地 checkout/运行全绿，`git status` 也干净（索引与磁盘视为一致），
  问题从未暴露
- **CI Linux checkout 按索引创建 `src/AST/`**，而 main.php 的 PSR-4 兜底按类名拼路径
  （`Tphp\Ast\expr\StrLit` → `src/Ast/expr/StrLit.php`）→ 大小写敏感下 `is_file` 为 false →
  类加载失败（test 源码模式 fatal exit 255）
- **phar 同理**：打包时按磁盘真实路径 `src/AST/` 入包，运行时 autoload 拼 `src/Ast/`——
  phar 是 zip 格式、内部路径大小写敏感（Windows runner 也红）→ `StrLit not found`

### 修复

- `git rm -r --cached src/AST` + `git add src/Ast`：只改索引（Windows 上 case-only `git mv`
  报 `Invalid argument`，改走索引操作），磁盘文件不动——62 个纯路径 rename（0 insertions/deletions），
  索引与 namespace/`Tphp\Ast`、autoload 拼接路径完全一致
- **test.yml 顺手改进**：原生编译步骤 `out=$(...)` 在 `set -e` 下失败会吞掉错误（本次诊断即被它坑），
  改为 `if ! out=$(...); then echo "$out"; exit 1; fi`——失败时先打印真实输出再退出
- 本地验证：`git ls-files` 严格大小写检查无 `src/AST/` 残留；phar 构建 99 文件全进、
  phar 前端运行正常（编译至 C 生成成功）；全量 108/5/7 全绿

### 后续小修（同日）：linux 安装 C 编译器步骤加固（`4cfce8a`）

- **现象**：linux-aarch64 clang 变体在「安装 C 编译器」步骤 exit 100——
  `apt-get update` 拉 `ports.ubuntu.com` 的 noble-security Packages.xz 时
  「File has unexpected size（Mirror sync in progress）」哈希不符，纯瞬态镜像故障
- **修复**：已有目标编译器（`command -v`）则跳过（ubuntu 预装 gcc，无需跑 apt-get）；
  `apt-get update` 失败重试 3 次（间隔 15s）；只装 `matrix.cc` 所需编译器

## 2026-12-02（续六：doc 目录整理——规范纳入本仓 + 顶层文档分子目录）

### 变更

- **规范纳入**：`doc/grammar/`（17 章，原 TinyPHPGrammar 仓的字节级副本，逐文件 MD5 一致）
  正式入 git——**用户后续将删除 TinyPHPGrammar 仓，规范唯一准绳自此为 `doc/grammar/`**；
  README 与 `guide/grammar.md` 的权威指向已从 TinyPHPGrammar 改为 `doc/grammar/`
- **顶层 11 份文档分子目录**（`git mv`，历史提交记录随 rename 保留）：
  - `doc/guide/`（语言实现）：grammar.md（语法速查）、type.md、closure.md、memory.md、function.md
  - `doc/ops/`（使用与发布）：compiler.md、release.md
  - `doc/plan/`（计划、决策与历史）：refactor-plan.md、not-doing.md、analysis.md、HISTORY.md
- **引用同步**：README（5 处 doc 链接 + 3 处 TinyPHPGrammar 指向）、runtime 4 个头文件注释、
  src 11 处注释/错误消息（含 Checker 泄漏提示 `see doc/guide/memory.md`）、build.php、
  tests/cases/05_closure.tp 注释、doc 内部相对链接（含 HISTORY 的 `../grammar/16.运算符operators.md`）
  ——全仓 `doc/旧路径` 模式复验零残留；TinyPHPGrammar 字样仅存 HISTORY/refactor-plan/analysis
  的历史叙述（非链接，保留）

### 验证

- 全量测试 run 108 / cross 5 / dot 7 全绿（本次改动仅注释与文档路径，无行为变化）
