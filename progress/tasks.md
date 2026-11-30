# 任务记录

> 2026-11-30（三）：阶段 6 实现基本完成（既有 27 用例无回归，06 系列新用例 8/9 PASS），
> 剩最后一个 C 层编译错误调试中（06_nullable tp:89）。**下次从暂停点直接续，勿重读规范。**

## 当前任务：阶段 6 — 错误处理（实现基本完成，调试收尾中）

### 已实现（本轮全部落地，既有 27 用例无回归）
1. ✅ 判空收窄：`!= null` 分支收窄、`== null` 守卫子句（提前 return 后收窄）、`&&` 短路收窄——复用 instanceof 收窄机制（narrowFacts/nullNarrowFact）；Gen 侧值类型 tag 读 `.v`（varReadText）
2. ✅ `?->` 可空链：Scanner 新 token QuestionArrow；PropFetch/MethodCall.nullSafe；Checker 接收者须为可空具体类（接口/struct/值类型接收者报错挂账）；结果 = nullableOf(member)；Gen 合成非空接收者（trustedNonNull 跳过冗余空检查）+ 堆字段 incref + 值型成员回绕 {true, v}
3. ✅ or{} 两种形式：?T 空值兜底（genOrNullExpr：结果收窄为 T、块尾=兜底值、跳转块不产生值）+ !T err 兜底（genOrErrExpr 原机制）；块内 return/break/continue；不可达兜底值告警；or 挂接移到 parsePipe（优先级 13、orAttachable 句法白名单、**中部禁用报错**、or 后禁 ->/::、块体裸尾）
4. ✅ error()：!T 函数体内 = 软 raise（err_set + 返回零值，调用点 or{} 捕获或就地 panic）；其余上下文 = 硬 panic；可作 or 块尾（永不返回与任何 T 兼容）；error() 后不可达告警
5. ✅ 非空返回路径分析：bodyTerminates（return/error/if-else 双分支）；非空返回类型缺 return → 编译错误
6. ✅ wrapFailable 门控：仅 !T（mayPanic）调用交互 err；非 or 路径**就地 panic**（无隐式传播）；非 !T 调用零开销直调
7. ✅ runtime：err_uncaught 输出改 panic 风格（"panic: msg"）

### 顺手修复的既有 bug（本轮第 3 批）
| bug | 说明 |
| :--- | :--- |
| **可空类属性解析死循环** | parseMemberList 不识别 `?` 前缀类型（isTypeStart 不含 Question）→ 成员解析脱轨 → 无限报错循环 OOM。此前无用例声明过可空属性。已修：typeRef 判定加 Question |
| **nullableOf 非幂等** | `?->` 链式时 nullableOf(?Pet) 产生 ??Pet（规范 14 章 ??T 非法）→ 第二段 ?-> 接收者判定失败。已修：已可空直接返回（幂等折叠） |
| **空函数体 lastReturned 残留** | `function f(): ?int {}` 继承上一函数的 lastReturned=true → 隐式 null 兜底 return 没生成 → TCC 视为 void 函数。已修：genBodyStmts 入口重置 |
| **genExpr CallExpr 双层包裹** | genExpr 尾部残留历史 wrapFailable + genCall 内聚包裹叠加（error() 触发 `void __r` 非法 C）。已修：包裹内聚 genCall，genExpr 直返 |

### 暂停点（下次直接续）
**唯一余项：06_nullable tp:89 `println(implicitNull() == null);` → TCC `';' expected (got '}')`**

调试状态与线索（勿重走弯路）：
- 已排除：Scanner `?->` token ✓、parsePostfix ✓、TCC 对 `f().ok` 的支持（独立最小 C 验证通过）、函数体交错（误读，实际生成正确）、空函数体（已修）
- 关键线索：**上次 #line 剥离正则错了**——生成 C 中有大量**缩进的** #line 指令（如 `    #line 37`），`/^#line /m` 匹配不到 → 剥离后仍有 #line → 拿到的"真实行号"仍是映射值。**下次第一步：用 `/^\s*#line .*$/m` 重新剥离** build/tests/06_nullable.c，拿真正的 raw 行号即可定位
- 复现路径：`head -81 tests/cases/06_nullable.tp > /tmp/b1.tp; printf '}\n' >> /tmp/b1.tp; php main.php /tmp/b1.tp --emit-c -o /tmp/b1.c; tcc 编译 /tmp/b1.c` → 触发语句是 tp:81 `$name = $y->friend?->name;`（生成的语句表达式 178-186 行，形态 `tphp_opt_String name = ({ ... });` + `tphp_object_unref(y);`）
- 疑点方向：语句表达式内嵌套 else 分支里的 `({...})`（`({ String __m = __o4->name; (tphp_opt_String){true, __m}; })`）或复合字面量在分支内的 TCC 解析——最小化到独立 C 文件验证即可

### 验收（剩余）
06_nullable PASS → run/cross/dot 全绿 → issues.md/tasks.md/log.md 收尾 → 提交「阶段6：错误处理」。

## 下轮任务：阶段 7 — 表达式与运算符（未开工）

见 [../doc/refactor-plan.md](../doc/refactor-plan.md) 第五节阶段 7（规范依据：16 运算符）：
14 级优先级落地、管道 `##` 脱糖（首参插入/占位符/接收者禁含调用）、删位运算/`**`/`.` 拼接/`?:`/`===`（Parser 拒绝 + 替代提示）、`&` 引用细则、`++/--` 溢出 panic、string `+` 拼接（已有）与删 `.` 拼接、`..` 仅 for/match（已落地）。

## 已解决的 review 项（2026-11-30 用户拍板）

| 事项 | 决策 | 落地 |
| :--- | :--- | :--- |
| for 表达式示例注释 `// 20` | 注释写错了，纠正 | 规范 09 章改为 `// 6` 并补语义说明；for(true) 示例 `// 10` → `// 12` |
| goto 禁跳入更深的块 | 接受（Go 同款约束） | 规范 09 章 goto 注意事项补正式规则；实现保持 |
| 构造器属性提升 | 纳入（≡ 显式声明 + 构造体开头隐式赋值的语法糖） | Parser 脱糖实现（含 struct）；12 章转正为正式语法；尾逗号参数表顺带支持 |
| 常量类型范围 | 对象不做；**数组常量必须支持** | 07 章修订（标量 + 数组，排除对象并写明理由）；实现：惰性初始化全局 + frozen 只读标记 + 编译期写拒绝 + 别名写运行时 panic |

## 阶段 4 余项（未变，下次顺手）

| 事项 | 处理时机 |
| :--- | :--- |
| interface 核对：接口中 `self` 延迟绑定、接口属性契约核对 | 阶段 9 全量用例时一并核对 |
| struct→接口赋值（装箱）、struct 的 instanceof | 阶段 8 |
| struct 数组元素含堆字段的释放（elem_flags 需扩展第 4 种） | 阶段 8/9 |
| `dump` 对 struct/枚举的输出格式（dump(depth) 深度参数） | 阶段 8 |
| 匿名类 `new class(...)`——规范无，未删 | 阶段 9 |
| `??`/`?->` 的 Scanner 旧文案（阶段 6 实现 ?-> 时换掉） | 阶段 6 |
| **类常量数组**：文件级/函数级数组常量已支持，类常量数组暂报错（生成机制随阶段 8） | 阶段 8 |
| 接口方法上的参数默认值：itab 动态分发无法静态补缺省实参——接口方法默认值暂不支持（Gen 调用点不补齐） | 阶段 8/9 定语义 |

## 未决事项 / 注意点

| 事项 | 处理时机 |
| :--- | :--- |
| 非空返回类型「必须有 return 值」的路径分析未实现 | 阶段 6 |
| `in` 对可空元素 / 接口元素数组的支持（装箱语义）、struct 元素数组（无值相等语义） | 阶段 8 |
| for 遍历可空元素数组——Checker 明确报错 | 阶段 8 |
| `1_000` 数字分隔符不支持（决策：沿用 MinPHP 现有能力） | 不做（除非规范定稿） |
| `runtime/tphp_object.h` 的 cmem 统计成死代码；`tphp_str_c` 无调用方 | 阶段 10 |
| `tests/legacy/` 旧用例阶段 9 重建时作参考 | 阶段 9 |
| README 与 doc/ 大量旧语法描述（phpc.md/package.md 应删） | 阶段 10 |
| Gen 侧标签深度预登记（collectLabels）与 rcScopeBegin 位置人工镜像——新增块类构造时须同步 | 长期注意 |
| for 推断声明初始化 `for ($i = 0; ...)` 会在循环作用域新建变量：外层同名变量被遮蔽（沿用 MinPHP 行为，规范未定义） | 待规范定稿 |

## 本轮修复的既有 bug（实现新特性时暴露）

| bug | 说明 |
| :--- | :--- |
| **调用点默认参数从不填充** | Checker 校验默认值、Gen 落空——`f(1)` 遇 `function f(int $a, int $b = 5)` 生成「实参不足」的非法 C。现有用例从未覆盖。已修：padDefaultArgs 在全部调用点（函数/new/struct 构造/方法/静态调用）补齐缺省实参 |
| **genNewHelper 丢弃带默认值的实参** | 构造辅助函数对带默认值的参数永远转发默认值字面量——`new User("阿黄", 3)` 的 3 被丢弃。已修：形参原样透传 |
| **类的裸构造调用 `Box(...)` 走 struct 值语义** | 生成非法 C（非指针类型初始化为 NULL）。规范 17 章「Point(...) ≡ new Point(...)」仅限 struct；类的裸调用已改为等价 new |
| **Scanner 反引号双重消费** | scanOperator 的 step() 已消费开反引号，scanBacktickChar 内又消费一次 → 字符静默丢失（阶段 5 引入，已修） |

# 任务记录

> 2026-11-30（三）：阶段 6 实现基本完成（既有 27 用例无回归，06 系列新用例 8/9 PASS），
> 剩最后一个 C 层编译错误调试中（06_nullable tp:89）。**下次从暂停点直接续，勿重读规范。**

## 当前任务：阶段 6 — 错误处理（实现基本完成，调试收尾中）

### 已实现（本轮全部落地，既有 27 用例无回归）
1. ✅ 判空收窄：`!= null` 分支收窄、`== null` 守卫子句（提前 return 后收窄）、`&&` 短路收窄——复用 instanceof 收窄机制（narrowFacts/nullNarrowFact）；Gen 侧值类型 tag 读 `.v`（varReadText）
2. ✅ `?->` 可空链：Scanner 新 token QuestionArrow；PropFetch/MethodCall.nullSafe；Checker 接收者须为可空具体类（接口/struct/值类型接收者报错挂账）；结果 = nullableOf(member)；Gen 合成非空接收者（trustedNonNull 跳过冗余空检查）+ 堆字段 incref + 值型成员回绕 {true, v}
3. ✅ or{} 两种形式：?T 空值兜底（genOrNullExpr：结果收窄为 T、块尾=兜底值、跳转块不产生值）+ !T err 兜底（genOrErrExpr 原机制）；块内 return/break/continue；不可达兜底值告警；or 挂接移到 parsePipe（优先级 13、orAttachable 句法白名单、**中部禁用报错**、or 后禁 ->/::、块体裸尾）
4. ✅ error()：!T 函数体内 = 软 raise（err_set + 返回零值，调用点 or{} 捕获或就地 panic）；其余上下文 = 硬 panic；可作 or 块尾（永不返回与任何 T 兼容）；error() 后不可达告警
5. ✅ 非空返回路径分析：bodyTerminates（return/error/if-else 双分支）；非空返回类型缺 return → 编译错误
6. ✅ wrapFailable 门控：仅 !T（mayPanic）调用交互 err；非 or 路径**就地 panic**（无隐式传播）；非 !T 调用零开销直调
7. ✅ runtime：err_uncaught 输出改 panic 风格（"panic: msg"）

### 顺手修复的既有 bug（本轮第 3 批）
| bug | 说明 |
| :--- | :--- |
| **可空类属性解析死循环** | parseMemberList 不识别 `?` 前缀类型（isTypeStart 不含 Question）→ 成员解析脱轨 → 无限报错循环 OOM。此前无用例声明过可空属性。已修：typeRef 判定加 Question |
| **nullableOf 非幂等** | `?->` 链式时 nullableOf(?Pet) 产生 ??Pet（规范 14 章 ??T 非法）→ 第二段 ?-> 接收者判定失败。已修：已可空直接返回（幂等折叠） |
| **空函数体 lastReturned 残留** | `function f(): ?int {}` 继承上一函数的 lastReturned=true → 隐式 null 兜底 return 没生成 → TCC 视为 void 函数。已修：genBodyStmts 入口重置 |
| **genExpr CallExpr 双层包裹** | genExpr 尾部残留历史 wrapFailable + genCall 内聚包裹叠加（error() 触发 `void __r` 非法 C）。已修：包裹内聚 genCall，genExpr 直返 |

### 暂停点（下次直接续）
**唯一余项：06_nullable tp:89 `println(implicitNull() == null);` → TCC `';' expected (got '}')`**

调试状态与线索（勿重走弯路）：
- 已排除：Scanner `?->` token ✓、parsePostfix ✓、TCC 对 `f().ok` 的支持（独立最小 C 验证通过）、函数体交错（误读，实际生成正确）、空函数体（已修）
- 关键线索：**上次 #line 剥离正则错了**——生成 C 中有大量**缩进的** #line 指令（如 `    #line 37`），`/^#line /m` 匹配不到 → 剥离后仍有 #line → 拿到的"真实行号"仍是映射值。**下次第一步：用 `/^\s*#line .*$/m` 重新剥离** build/tests/06_nullable.c，拿真正的 raw 行号即可定位
- 复现路径：`head -81 tests/cases/06_nullable.tp > /tmp/b1.tp; printf '}\n' >> /tmp/b1.tp; php main.php /tmp/b1.tp --emit-c -o /tmp/b1.c; tcc 编译 /tmp/b1.c` → 触发语句是 tp:81 `$name = $y->friend?->name;`（生成的语句表达式 178-186 行，形态 `tphp_opt_String name = ({ ... });` + `tphp_object_unref(y);`）
- 疑点方向：语句表达式内嵌套 else 分支里的 `({...})`（`({ String __m = __o4->name; (tphp_opt_String){true, __m}; })`）或复合字面量在分支内的 TCC 解析——最小化到独立 C 文件验证即可

### 验收（剩余）
06_nullable PASS → run/cross/dot 全绿 → issues.md/tasks.md/log.md 收尾 → 提交「阶段6：错误处理」。

## 下轮任务：阶段 7 — 表达式与运算符（未开工）

见 [../doc/refactor-plan.md](../doc/refactor-plan.md) 第五节阶段 7（规范依据：16 运算符）：
14 级优先级落地、管道 `##` 脱糖（首参插入/占位符/接收者禁含调用）、删位运算/`**`/`.` 拼接/`?:`/`===`（Parser 拒绝 + 替代提示）、`&` 引用细则、`++/--` 溢出 panic、string `+` 拼接（已有）与删 `.` 拼接、`..` 仅 for/match（已落地）。

## 已解决的 review 项（2026-11-30 用户拍板）

| 事项 | 决策 | 落地 |
| :--- | :--- | :--- |
| for 表达式示例注释 `// 20` | 注释写错了，纠正 | 规范 09 章改为 `// 6` 并补语义说明；for(true) 示例 `// 10` → `// 12` |
| goto 禁跳入更深的块 | 接受（Go 同款约束） | 规范 09 章 goto 注意事项补正式规则；实现保持 |
| 构造器属性提升 | 纳入（≡ 显式声明 + 构造体开头隐式赋值的语法糖） | Parser 脱糖实现（含 struct）；12 章转正为正式语法；尾逗号参数表顺带支持 |
| 常量类型范围 | 对象不做；**数组常量必须支持** | 07 章修订（标量 + 数组，排除对象并写明理由）；实现：惰性初始化全局 + frozen 只读标记 + 编译期写拒绝 + 别名写运行时 panic |

## 阶段 4 余项（未变，下次顺手）

| 事项 | 处理时机 |
| :--- | :--- |
| interface 核对：接口中 `self` 延迟绑定、接口属性契约核对 | 阶段 9 全量用例时一并核对 |
| struct→接口赋值（装箱）、struct 的 instanceof | 阶段 8 |
| struct 数组元素含堆字段的释放（elem_flags 需扩展第 4 种） | 阶段 8/9 |
| `dump` 对 struct/枚举的输出格式（dump(depth) 深度参数） | 阶段 8 |
| 匿名类 `new class(...)`——规范无，未删 | 阶段 9 |
| `??`/`?->` 的 Scanner 旧文案（阶段 6 实现 ?-> 时换掉） | 阶段 6 |
| **类常量数组**：文件级/函数级数组常量已支持，类常量数组暂报错（生成机制随阶段 8） | 阶段 8 |
| 接口方法上的参数默认值：itab 动态分发无法静态补缺省实参——接口方法默认值暂不支持（Gen 调用点不补齐） | 阶段 8/9 定语义 |

## 未决事项 / 注意点

| 事项 | 处理时机 |
| :--- | :--- |
| 非空返回类型「必须有 return 值」的路径分析未实现 | 阶段 6 |
| `in` 对可空元素 / 接口元素数组的支持（装箱语义）、struct 元素数组（无值相等语义） | 阶段 8 |
| for 遍历可空元素数组——Checker 明确报错 | 阶段 8 |
| `1_000` 数字分隔符不支持（决策：沿用 MinPHP 现有能力） | 不做（除非规范定稿） |
| `runtime/tphp_object.h` 的 cmem 统计成死代码；`tphp_str_c` 无调用方 | 阶段 10 |
| `tests/legacy/` 旧用例阶段 9 重建时作参考 | 阶段 9 |
| README 与 doc/ 大量旧语法描述（phpc.md/package.md 应删） | 阶段 10 |
| Gen 侧标签深度预登记（collectLabels）与 rcScopeBegin 位置人工镜像——新增块类构造时须同步 | 长期注意 |
| for 推断声明初始化 `for ($i = 0; ...)` 会在循环作用域新建变量：外层同名变量被遮蔽（沿用 MinPHP 行为，规范未定义） | 待规范定稿 |

## 本轮修复的既有 bug（实现新特性时暴露）

| bug | 说明 |
| :--- | :--- |
| **调用点默认参数从不填充** | Checker 校验默认值、Gen 落空——`f(1)` 遇 `function f(int $a, int $b = 5)` 生成「实参不足」的非法 C。现有用例从未覆盖。已修：padDefaultArgs 在全部调用点（函数/new/struct 构造/方法/静态调用）补齐缺省实参 |
| **genNewHelper 丢弃带默认值的实参** | 构造辅助函数对带默认值的参数永远转发默认值字面量——`new User("阿黄", 3)` 的 3 被丢弃。已修：形参原样透传 |
| **类的裸构造调用 `Box(...)` 走 struct 值语义** | 生成非法 C（非指针类型初始化为 NULL）。规范 17 章「Point(...) ≡ new Point(...)」仅限 struct；类的裸调用已改为等价 new |
| **Scanner 反引号双重消费** | scanOperator 的 step() 已消费开反引号，scanBacktickChar 内又消费一次 → 字符静默丢失（阶段 5 引入，已修） |
