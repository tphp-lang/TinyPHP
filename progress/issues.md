# 问题台账（Known Issues）

> 记录重构过程中发现的所有未决问题，按优先级分组。
> 分工：本文件管「问题」（是什么、影响、何时处理）；[tasks.md](tasks.md) 管「任务分解」（当前阶段做什么）；
> [refactor-plan.md](../doc/refactor-plan.md) 第六节管「决策」。问题解决后移入文末「已解决」区留痕。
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
