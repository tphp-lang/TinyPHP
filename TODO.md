# TODO

## [ ] 类型级引用环检测（编译期警告）

### 背景（2026-12-12 实测确认的缺口）

- TinyPHP 纯引用计数，引用环（A→B→A）永不归零 → 泄漏，是文档记录的「已知例外」
  （doc/guide/memory.md 第 20 行；对策是 weak<T> + 手动断开）。
- 现状防线只有三层，且都护不住小白：
  1. `warnSelfCycle`（src/Checker/Checker.php:434）——**仅**同名自引用
     （`$o->f = $o` / `$this->f = $this`），且是 **warning 不阻断**；
  2. `--mem-stats leaks=N` —— 事后、需主动加 flag；
  3. 测试架 `leaks=0` 断言 —— 只护测试代码，护不了用户代码。
- **实测**：`$a->peer = $b; $b->peer = $a;` 编译**零警告**通过，运行 `leaks=2`
  —— 互指场景用户完全无感知（对照：`$o->me = $o` 有 warning 但仍编译通过）。

### 方案：类型级环检测（零运行时，纯编译期）

1. **构建字段类型图**（Checker 类表已有全部信息，check 之后构建一次）：
   - 节点 = class；边 A→B = A 的某字段类型**持有强引用**可达 B；
   - 边的规则：`?T` 仍是强边（存了就持强引用，可空不断环）；
     `weak<T>` **不产生边**（弱引用不计数）；`T[]` 数组元素是强边。
   - 用 Tarjan/SCC 求出所有互相可达的类型对（类型环）。
2. **字段写入点告警**：对 `a->f = b`（PropFetch 赋值，接收者与右值为**不同**变量）：
   - 目标字段类型不是 `weak<T>`，且（接收者静态类型 ↔ 右值静态类型）在类型图上互相可达
     → warn。文案指向 weak<T>（规范 14 章）与 doc/guide/memory.md。
   - 与现有 `warnSelfCycle` 互补不重叠：自引用是同名变量，本规则是不同变量。
3. **是 warning 不是 error**：类型可达 ≠ 运行时必然成环（控制流可能单向、
   中间可能有 `$a->p = null` 断开），硬 error 会误伤合法代码。
   Python/Swift 同样不禁止环，只要求懂规则。
4. 断环手段只有 `weak<T>`——`?T` 不断环，文档/文案里不要暗示可空即可断。

### 边界（不查，文档说明即可）

- 跨函数 / 容器间接成环：`$a->p = makeNode($a)`、`$arr[0]->p = $arr[1]`
  —— 需过程间别名分析，原理上不可判定；Rust 也不查 Rc 环，只靠文档。
- 本任务是 TinyPHP **静态类型独有的差异化优势**：V 用 GC 无需查、Rust 不查，
  TinyPHP 编译期字段布局全知，「这对类型可能成环」是编译期可证的事实。

### 实现位置

- `src/Checker/Checker.php`：`warnSelfCycle`（约 :434）旁扩展；
  类型图在 `check()` 流程内构建一次（类表 `src/Table/` 的 ClassSymbol->properties）。
- 触发点：字段赋值检查处（PropFetch 赋值），复用 `errors->warn(...)` 形式。

### 验收

- 新测试用例（tests/cases/）：
  - 互指 `$a->p = $b; $b->p = $a` → expectWarning（含 weak 提示文案子串）；
  - 单向 `$a->p = $b`（类型不成环）→ 无警告；
  - `weak<T>` 互指 → 无警告（弱边不入图）；
  - `?T` 互指 → 有警告（可空不断环）。
- 全量回归：run（154+新增）/ cross 5 / dot 7 全绿；clang -Wunused-value 0 警告。
- 文档：memory.md「已知例外」段补一句编译器检测说明。

### 参考结论（同题调研，2026-12-12）

- Rust：move 层写不出环；`Rc` 互指实测泄漏（strong_count=2，drop 后 weak 仍存活），
  靠 `Weak` 打破——与 TinyPHP weak<T> 同构，Rust 也不做静态环检测。
- Zig：裸指针 + 手动 allocator，环不是语言问题，也无任何防线。
- V 0.5.2：默认 Boehm tracing GC 天然回收（实测 400 万环对象内存平稳 6MB），
  `-gc none` 下环泄漏（188MB）且无 weak、无警告、无量化。
- CPython：RC + 分代 cycle collector 自动回收（运行时代价）。
- 结论：零运行时阵营（TinyPHP/Swift/Rust-shared）的完整配置 =
  RC + weak + 警告 + leaks 量化；本任务补上「警告」在互指场景的缺口。
