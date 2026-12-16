# RFC：M3 裸机 MCU 支持（碎片化安全的静态池分配模型）

> 状态：**已立项，M3a–d 全部落地（2026-12-16）**——M3a 分级空闲链表
> `runtime/tphp_pool.h`（替换 freestanding bump 池），宿主单测
> `tests/embedded/pool_test.c` 全绿（零初始化/LIFO/同级合并/尾部链式回退/
> realloc 四形态/大块/满池 panic/double-free panic），接入 `embedded.php`
> A2 轨道；M3b 双轨 10⁵ 长跑准入（§3.4b）；M3c 板级三件套 + G 轨道；
> **M3d CI 完成（2026-12-16）**：G 随 embedded job 门禁跑（18 轨道本地
> Debian 同栈全绿），size_check 按有意增长流程更新 baseline（text +5%/+8%
> 未触 10% 阈值）。余：真板移植（用户侧按 §4 板级参数换板）与评审准入
> 数据包终审。
> 前置已备：M1 三宏注入（`TPHP_ALLOC/REALLOC/FREE`、`TPHP_PANIC_HANDLER`、
> `TPHP_NO_TLS`）、M2 freestanding 变体（`-os freestanding -arch arm`、QEMU vexpress-a9 冒烟、printf 族替身、
> `TPHP_PUTS` 输出底座、退出链改造）——本 RFC 不重复其设计，只解决裸机**独有**的差距。
> 实测依据：embedded.md §3.4 体积 baseline（text 15–19KB / bss 265KB / data 1.7KB）、
> §3.2 FreeRTOS 参考工程（mps2-an385 启动样板与链接脚本）。
> 关联：[memory.md](../guide/memory.md)（RC 模型与宿主注入）、规范 14 章（weak）、18 章（C 互操作）。

---

## 1. 问题陈述：为什么 bump 池上不了裸机

M2 的 freestanding 默认分配器是 **BSS 静态池 bump**（`prelude_freestanding.h`：
16 字节块头存用户大小、free = no-op、池满 panic）。这在"初始化即计算、退出即结束"的
QEMU 冒烟用例下够用，但对**长驻裸机程序**是死路：

- TinyPHP 是 RC 模型——对象/数组/堆串的分配与释放在运行期**持续发生**；
- bump 池 free 为 no-op → 任何长驻循环都单调耗尽 256KB，直至 panic；
- 引入真 free 后，**碎片化**成为唯一核心风险：外部碎片使"总剩余够、连续块不够"，
  分配失败早于名义水位——这是清单 §4.1 判定"不解决不上裸机"的原因。

**裸机与档二的本质差异**：档二（FreeRTOS/newlib）有 `heap_4`/newlib arena 兜底，
裸机没有——分配模型必须自建且可证明。

## 2. TinyPHP 的独有优势：编译期尺寸全知

与通用 C 运行时不同，TinyPHP 满足（memory.md「架构既有优势」）：

1. **每值堆布局编译期已知**——对象大小 = 其类的字段布局（Gen 单态化为 C struct），
   不存在 C 的 `void*` 尺寸不可知问题；
2. **分配点全集固定**——就是 M1 审计的 9 处（embedded.md §1.2），尺寸来源只有三类：
   对象头+类布局、`Array` 结构+数据区（容量可增长）、堆串 slot（长度运行期已知）；
3. **生成 C 可静态扫描**——对目标程序的生成 C 扫 `tphp_class_*_new(sizeof(...))`
   与数组/串分配点，可离线得出**分配尺寸直方图**（工具：一个脚本，量级估算用）。

结论：裸机分配器不需要（也不应该）做通用级的启发式——可以按尺寸分级定制，
并用目标程序的静态直方图校准池配置。

## 3. 分配器方案对比（核心设计题）

### 3.1 候选

| 方案 | 机制 | 优点 | 缺点 | 结论 |
| ---- | ---- | ---- | ---- | ---- |
| A. bump + 整池重划 | free 攒批，满时要求"无引用则重划" | 实现最小 | RC 下无法判定无引用（需全堆扫描）；与 RC 模型冲突 | ✗ 淘汰 |
| B. 首次适配 / 链表 best-fit | 全局空闲链表 + 尺寸搜索 | 通用 | 搜索 O(n)、外部碎片无界、需要写指针进空闲块（对齐与踩踏风险） | ✗ 淘汰（通用 C 路线，非 TinyPHP 所需） |
| C. **分级空闲链表（segregated free list）** | 尺寸分级（2^n 或 2^n 半级），每级一条 LIFO 链 | 分配/释放 O(1)、同级内零外部碎片、实现小（~200 行） | 内部碎片 ≤50%（上取整）；跨级 realloc 需搬移 | ✓ **主案** |
| D. TLSF（two-level segregated fit） | C 的两级索引，O(1) 且碎片有界 | RTOS 领域成熟（有开源实现可对照） | 实现比 C 复杂（位图+二级索引），对小池收益有限 | △ 备选（池 >64KB 或碎片实测超标时升级） |
| E. buddy 系统 | 2^n 块分裂/合并 | 合并免费 | 对齐放大（最小块 2^n）、实现复杂 | ✗ 淘汰（内部碎片不优于 C） |

### 3.2 主案：分级空闲链表（方案 C）设计要点

```
静态池（链接脚本 TPHP_HEAP_SECTION，见 §4）
 ├─ 块头（8B：size class + 用户长度 + 占用位）——沿用 M2 的"块头存用户大小"思路
 ├─ 分级 freelist[CLASS_0..CLASS_N]（8B 起，如 8/16/32/64/128/256/512/1K/2K/4K/8K+）
 └─ 大块区（数组数据区等 >4K 请求：水位线顺序分配，free 归并回大块区尾部水位线）
```

- **分配**：请求尺寸 → 上取整到级 → 该级 freelist 非空则弹出（O(1)），空则向更高
  级借块分裂，全空则走大块区水位线；**必须 memset 0**（M1 的零初始化契约）。
- **释放**：按块头级号归链（O(1)）；同级相邻块**地址合并**（防止单块级碎成不可用，
  合并只需比较相邻块头，级号相同且空闲即并）。
- **realloc**：同级或更高有余量则原地（拷贝 min(old,new)），否则新块+拷贝+free——
  与 M2 记录 4 的"16 字节块头供 realloc 拷贝旧数据"同思路，语义对齐
  `TPHP_REALLOC(p,0)` = free。
- **数组数据区**（增长型）：`Array` 的 data 区用大块水位线 + 搬移扩容——
  数组增长是唯一高频跨级路径，搬移成本与现 runtime 行为一致（realloc 本就可能搬移）。
- **池满**：返回 NULL → runtime 既有路径 `tphp_panic("out of memory")` →
  `TPHP_PANIC_HANDLER`（M1 已定：宿主复位/记日志，不返回）——**堆耗尽 = panic 口径不变**。
- **统计钩子**：块头级号已含全部信息——水位线（峰值/当前）与**碎片率**
  （Σ(级内最大连续可用) / 总空闲）可从 freelist 长度 O(级数) 算出，供长跑测试
  断言与 `--mem-stats` 扩展输出（可选：`pool: peak=N frag=M%` 行）。

### 3.3 池配置推导（数据驱动）

1. 静态扫描目标程序生成 C（§2.3）→ 分配尺寸直方图；
2. `--mem-stats` 在档二/QEMU 环境长跑 → 存活对象数峰值（RC 语义下的真实需求）；
3. 池大小 = Σ(各级峰值 × 级尺寸) × 余量系数（默认 1.5），链脚本 `-DTPHP_HEAP_SIZE`
   或链接符号覆盖——对齐 M2 §3.4 "bss 被静态池主导、按实测峰值收缩"的既有口径。
4. **准入门槛（评审数据）**：目标程序长跑 ≥10⁵ 次混合分配/释放循环，
   水位线峰值 ≤ 推导值 ×1.5、碎片率 ≤20%（度量用 §3.2 统计钩子）——
   不达标则升级方案 D（TLSF）重新评审。

## 4. 启动代码与链接脚本约定

复用 M2 FreeRTOS 参考工程样板（`tests/embedded/freertos/`：`startup_cm3.s` +
`mps2_cm3.ld`）提炼的**板级无关约定**：

| 事项 | 约定 |
| ---- | ---- |
| 启动 | `-nostartfiles` + 自带 `Reset_Handler`（初始化 `.data`/`.bss` → `main`），向量表含初始栈顶——免工具链 crt0 抢入口（M2 §3.2 踩坑 ③ 同款） |
| 堆段 | 池放**独立段** `TPHP_HEAP_SECTION`（链接脚本命名段，如 `TPHP_HEAP(.bss)` 或专属 RAM region）——与普通 `.bss` 隔离，池大小 = 段长度，链接期即可断言 `TPHP_HEAP_SIZE` |
| 加载地址 | 板级 RAM 基址经链接脚本给定；QEMU vexpress-a9 是 `0x60000000`（与实板 `0x80000000` 不同，M2 §3.1 记录 5 的 `info mtree` 实测教训——**板级参数一律进链接脚本，不硬编码编译旗标**） |
| 输出 | `TPHP_PUTS` 三选一注入：semihosting（QEMU 冒烟，默认 rdimon）、RTT（真板调试首选，SEGGER J-Link）、UART（量产）——同一钩子，宿主 `-D` 切换 |
| panic | `TPHP_PANIC_HANDLER`：输出 → 可选断点（`bkpt`/RTT 停机）→ 看门狗复位；**不得返回**（M1 §2.2 兜底死循环） |
| 退出 | 无 `atexit`——main 末尾退出链已由 M2 记录 7 处理；**裸机 main 永不返回**（主循环形态），退出链仅用于可退出的测试形态 |
| 调试 | semihosting 输出走 QEMU 控制台；真板走 RTT/半主机——GDB + openocd/pyocd 接口不在本 RFC 范围（工具链既有能力） |

## 5. 硬限制（对外口径，与 embedded.md §4.4 一致）

1. **ISR 上下文禁止进入 TinyPHP 代码**——RC 非重入（计数增减非 ISR 安全）、
   单进入前提（`TPHP_NO_TLS` 语义在裸机恒成立，但 ISR 打断主流程即破坏之）；
2. **hard real-time 不承诺**——RC 的 free 时刻由插桩决定，不在代码作者控制内
   （soft real-time 定位见 embedded.md §0）；
3. **堆耗尽 = panic**，无 GC 兜底——池按 §3.3 推导配置，运行期余量可观测；
4. 语言子集沿用 M2 口径（embedded.md §3.1 记录 8）：`lib/Os`/`lib/Http` 不可用、
   浮点格式化为简化实现、数字解析依赖工具链 stdlib。

## 6. 阶段拆分与验收

| 阶段 | 内容 | 工作量 | DoD |
| ---- | ---- | ---- | ---- |
| M3a 分配器 ✅ | 方案 C 实现（`tphp_pool.h`：分级 freelist + 水位线 + 同级合并 + `prevFree/last` 尾部链式回退 + 统计钩子）+ 宿主单测 | 3–5 天 | [x] 单测全绿（`pool_test` 9 组断言）+ A2 轨道入库；freestanding 生成 C 语法冒烟过 |
| M3b 长跑验证 ✅ | 双轨 10⁵ 轮长跑（`pool_longrun.c` A3 轨道）+ 尺寸直方图脚本（`size_hist.php`）+ 门槛数据入档 embedded.md §3.4b | 2–3 天 | [x] A 真实分布 PASS（放大 247%≤300%、中点冻结 0%、归零）；B 最坏负载记录（308%、+7.6% 爬升）；QEMU 集成长跑用例入 E 轨道 |
| M3c 板级样板 ✅ | 通用启动/链接模板（`tests/embedded/board/`：startup_vexpress.s + board.ld + board_uart.h + board_main.c，自参考工程提炼）+ UART/RTT 注入示例 + panic 用例 | 2–3 天 | [x] 模板落地（池独立段 TPHP_HEAP 进链接脚本）；clang 编译级验证过；QEMU 裸机形态（无 semihosting）hello/calc + panic 走 G 轨道（工具链缺失 SKIP，CI 真跑） |
| M3d CI ✅ | embedded job 扩 G 轨道（裸机形态冒烟 + 体积门禁复用 size_check） | 1–2 天 | [x] G 随 `embedded.php` 入门禁（容器 Debian 同栈 18/0，含 G 裸机无 semihosting 三用例实跑）；size_check 绿——分配器并入 text +5%/+8% 未触阈值，baseline 已按有意增长流程更新（池归 data 说明入 tsv 注释） |
| 合计 | | **约 2 周** | **立项评审数据齐 + 全轨道绿** |

**评审准入数据包**（本 RFC 的验收物）：§3 方案对比结论 + §3.3 门槛实测（M3b 后补）
+ 现有体积 baseline（embedded.md §3.4）+ 碎片率度量方法。数据不达标 → 回 §3.1
升级方案 D 重新评审，**不带病开工**。

## 7. 风险

| 风险 | 缓解 |
| ---- | ---- |
| 内部碎片（上取整 ≤50%）在小池上放大 | **M3b 实测校准（§3.4b）**：真实类型分布负载放大 247%（中点冻结）达标；均匀随机最坏 308%——64KB 临界。注意 TLSF 同为 segregated 分级、**不解决多级备货**——真解是「块内头布局 + 按需尾切拆分」（高级块切给低级请求、剩余入链），升级为 M3a.1 候选；短期容量按公式 ×3.1 放大 |
| 数组高频搬移拖慢长跑 | 大块区水位线 + 指数扩容（现 runtime 行为一致，非回归） |
| RC 峰值估计偏低 | 余量系数 1.5 + 运行期水位线 panic 先于静默损坏（池满即 panic 口径） |
| 板级差异（RAM 基址/MPU） | 全部收敛链接脚本与宿主注入宏，runtime 零板级分支 |

## 8. 非目标

- 引用 embedded.md §7 全部条目（hard real-time、多核、解释器、牺牲安全检查）；
- 本机内存保护（MPU 分区）——超出分配模型范畴，板级议题；
- 垃圾回收/压缩——与 AOT+RC 定位冲突（清单既有非目标）。

---

内容由AI生成

---
AIGC:
  Label: "1"
  ContentProducer: 001191340100MA8QP9WJ5400000
  ProduceID: 36007741-05bc-4aff-999b-025848041b88:3774fd4c-7727-42e0-9d2e-3d574502b6bd
  ReservedCode1: ""
  ContentPropagator: 001191340100MA8QP9WJ5400000
  PropagateID: 36007741-05bc-4aff-999b-025848041b88:3774fd4c-7727-42e0-9d2e-3d574502b6bd
  ReservedCode2: ""
---
