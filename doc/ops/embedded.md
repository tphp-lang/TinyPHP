# 嵌入式集成参考

> TinyPHP 嵌入式支持的使用说明：三档定位、runtime 注入接口、freestanding 变体、
> RTOS 宿主约定、裸机板级约定、体积预算与测试轨道。工程改造已完成，本文是
> 稳定参考文档；runtime 符号以 v0.3.3 为准（行号仅作定位线索，以符号名为准）。
> 关联文档：[memory.md](../guide/memory.md)（RC 内存模型）、[compiler.md](compiler.md)
> （编译器旗标）、[bare-metal-rfc.md](bare-metal-rfc.md)（裸机分配模型 RFC）、
> 规范 18 章（C 互操作）。

---

## 1. 三档定位

| 路线 | 目标场景 | 支持状态 | 前置工作 |
| ---- | ---- | ---- | ---- |
| 一：嵌入式 Linux | 树莓派 / 工控板 / 网关 / 边缘小工具 | 设计目标内，现在就能用——musl 静态 arm64 ELF 直接上板 | 无（生产建议 `--cc gcc/clang`，见 §2.4） |
| 二：RTOS / 嵌入宿主 C | FreeRTOS（含 ESP-IDF）等带 OS 的 MCU，C 宿主内嵌 TinyPHP 模块 | 三宏注入 + 双轨道参考工程（FreeRTOS mps2 QEMU + POSIX 本机） | 无；freestanding 为去 libc/体积增强（§4） |
| 三：裸机 MCU | STM32 等无 OS 裸机（ESP32 经 ESP-IDF 归档二） | 分级池分配器 + 板级样板，vexpress-a9 / mps2-an385 双板 QEMU 全轨道验证 | 板级差异全部收敛 `board.ld`（ORIGIN/LENGTH/UART 注入），runtime 零板级分支（§6） |

**为什么档二只需三宏注入**：`arm-none-eabi` 工具链默认 **newlib**——malloc/printf/
exit/atexit 均链接得过，三宏注入（分配接 `heap_4`、panic 接复位、`TPHP_NO_TLS`
去 pthread——newlib 默认无 pthread）即可跑通；freestanding（§4）是无 newlib
工具链与体积/启动时间优化的增强项，不阻塞档二首个可用版本。

**定位声明（对外口径）**：

- TinyPHP 的 RC 模型适合 **soft real-time**（无 tracing GC、无 STW 暂停）；
  **hard real-time 不承诺**（RC 的 free 时刻由编译器插桩决定，不在代码作者控制内）。
- 嵌入宿主模式下 TinyPHP 作为**任务级**语言使用，不用于 ISR 上下文（§8 硬限制）。
- 交叉编译现役目标：`windows-x86_64 / windows-i386 / linux-x86_64 / linux-arm64`
  （`tests/cross.php` 校验产物 magic；arm64 产物为 musl 静态 ELF）。

---

## 2. runtime 注入接口

生成 C 只 `#include "prelude.h"`，其余运行时头由 prelude 按序引入；全部实现为
static inline / static 函数，零链接依赖。宿主通过编译旗标 `-D` 注入以下接口，
**默认值 = 原生行为，逐字节不变**。

### 2.1 分配器：`TPHP_ALLOC / TPHP_REALLOC / TPHP_FREE`

runtime 共 9 处堆分配点（对象、枚举单例、C 数据区、堆串 slot、数组结构体与
数据区、数组扩容、闭包环境块、线程状态），全部收敛到三个宏，释放点与分配宏同源。

```c
#include <stdlib.h>    /* 无论是否覆盖 TPHP_ALLOC 都要引入：exit/atexit 等仍依赖 */
#ifndef TPHP_ALLOC
#define TPHP_ALLOC(n)        calloc(1, (n))   /* 零初始化语义 */
#define TPHP_REALLOC(p, n)   realloc((p), (n))
#define TPHP_FREE(p)         free((p))
#endif
```

**注入合同（池实现必须遵守）**：

- `TPHP_ALLOC` 保持 **零初始化契约**——runtime 依赖"分配即零值"（对象头、数组、
  SSO 判定 `data=NULL`），池实现必须清零；
- 释放点必须与分配宏同源，否则自定义池无法配对；
- 不提供 `realloc` 的池在宏包装层实现搬移语义（新分配 + 拷贝旧数据 + 释放旧块），
  `TPHP_REALLOC(p, 0)` 的 free 语义要与其对齐；
- `tphp_object.h` 的 `TphpCAllocHead` 头记录块大小，自定义池需尊重它。

注入示例（FreeRTOS `heap_4`）：

```c
#define TPHP_ALLOC(n)        tphp_host_calloc(n)  /* pvPortMalloc 后 memset 0 */
#define TPHP_REALLOC(p, n)   tphp_host_realloc(p, n)
#define TPHP_FREE(p)         vPortFree(p)
#define TPHP_HEAP_SIZE       (32 * 1024)          /* 未注入分配器时的静态池上限 */
```

### 2.2 panic 接管：`TPHP_PANIC_HANDLER`

panic 家族（`tphp_panic` C 串版、`tphp_panic_str` String 版、`tphp_err_uncaught`
顶层未处理错误）默认 `fprintf(stderr) + exit(1)`；嵌入式下 `exit` 无处可退，注入接管：

```c
#define TPHP_PANIC_HANDLER(msg)  host_panic(msg)   /* 记日志 → 复位/喂狗 */
```

**合同**：handler **不得返回**（喂狗/复位必须在 handler 内完成）——违约返回进
兜底死循环防 UB。注入后 `atexit` 统计链不再经由 `exit` 触发，宿主如需统计
（`--mem-stats` 的 `tphp_mem_report()`）在 handler 内自行调用。

### 2.3 单线程变体：`TPHP_NO_TLS`

定义后：错误通道、递归深度等 TLS 状态退化为普通全局变量，`tphp_atomic_add32`
走朴素 `+=`（不再需要 pthread），产物可无 pthread 链接——RTOS/裸机工具链的硬要求。

**正确性前提：宿主保证 runtime「单进入」**——单线程程序天然成立；多任务 RTOS
下宿主侧串行化后同样成立。非单进入场景禁用本变体（RC 计数丢更新 →
use-after-free）。多线程 Http 库不可用于该变体。

### 2.4 输出与睡眠钩子

```c
#define TPHP_PUTS(fd, p, n)  uart_write((fd), (p), (n))  /* 输出底座（freestanding） */
#define TPHP_SLEEP_MS(ms)    vTaskDelay(pdMS_TO_TICKS(ms)) /* RTOS 时基；未注入时 sleep 为空操作 */
```

### 2.5 嵌入式 Linux 的两个注意点（现有行为，非缺陷）

1. **原子计数近似**：arm64 tcc 路径的 RC 计数走非原子/互斥后备，多线程下仅统计
   近似——并发计数正确性不依赖它即可；生产上板建议 `--cc gcc/clang`。
2. **RC 峰值不确定**：free 时刻不等于最后一个引用消失的时刻；长驻进程用
   `--mem-stats` 长跑验证峰值内存。

---

## 3. RTOS 宿主集成约定（FreeRTOS 为例）

**注入宏速查**（宿主编译旗标 `-D` 传递，参照 `tests/embedded/freertos/host_hooks.h`）：

| 事项 | 约定 |
| ---- | ---- |
| 堆 | FreeRTOS `heap_4` 或 newlib arena 接入 `TPHP_ALLOC/TPHP_FREE`；池大小按 `--mem-stats` 实测峰值 × 余量 |
| 任务 | TinyPHP 代码运行在单任务上下文；如多任务调用，需宿主侧串行化（`TPHP_NO_TLS` 的「单进入」前提见 §2.3） |
| 输出 | newlib `printf` 需 retarget（实现 `_write` 钩子 → UART/日志）；panic 输出同路；freestanding 变体直接注入 `TPHP_PUTS` |
| panic | `TPHP_PANIC_HANDLER` 内记日志 → 复位/喂狗；**不得返回**（§2.2） |
| 栈 | 任务栈深度按 `--mem-stats` 递归深度上限与最大局部占用评估；递归上限有 per-thread 跟踪 |
| 交付形态 | A：`--no-main` 只出 C，宿主 `tp_main()` 拉起；B：`-shared` + `#[export]` 出 `.a/.o` 供固件链接（规范 18 章）；C：`-os freestanding -arch arm` 整程序 ELF（§4） |
| 工具链 | `arm-none-eabi-gcc`（newlib）；链接脚本/启动代码由宿主工程提供 |
| 睡眠 | `TPHP_SLEEP_MS` 注入 RTOS 时基；未注入时 sleep 为空操作（不忙等） |

**参考工程**：`tests/embedded/freertos/`（`startup_cm3.s` + `mps2_cm3.ld` +
`FreeRTOSConfig.h` + `main.c` + `host_hooks.h` + `build.sh`/`build_posix.sh`）——
mps2-an385（QEMU）跑通交付形态 A：`--no-main --emit-c` 生成 C 经
`-include host_hooks.h` 注入四宏，FreeRTOS 任务拉起 `tphp_main()`，
hello/calc 两用例 UART 输出全对。

用法：内核按需浅克隆
`git clone --depth 1 https://github.com/FreeRTOS/FreeRTOS-Kernel.git build/freertos/Kernel`
（不进仓库）→ `sh tests/embedded/freertos/build.sh [hello|calc]` 一键构建+运行；
POSIX 本机轨道 `build_posix.sh`（pthread 调度 + hosted tphp_app 零注入）为无 QEMU
最快反馈层。

---

## 4. freestanding 变体（`-os freestanding`）

独立头 `runtime/prelude_freestanding.h`（免 stdio/stdlib，`memcpy/memset` 等自供），
主 `prelude.h` 保持不动。hello + 纯计算用例在 QEMU vexpress-a9 实测通过。

要点：

1. **输出底座**：`TPHP_PUTS(fd, p, n)` 钩子，默认声明 newlib `_write`
   （`--specs=rdimon.specs` semihosting → QEMU 控制台）；纯 `-nostdlib` 宿主 `-D` 注入。
2. **printf 族宏替身**（`printf/snprintf/fprintf/fputs/fwrite/putchar/fflush/stdout/stderr`）
   在 include 共享头之前定义——builtin/Gen 生成代码零改动；mini 格式化覆盖
   `%d %u %lld %llu %x %X %o %g %.14g %s %c %.*s %%`，浮点为简化实现（截断舍入，
   常规值够用）。**不支持** `%e` 与宽度/对齐标志（`%5d`、`%-5d`、`%05d`）——
   落到原样输出分支且不消费对应实参，后续转换会错位；宿主代码在 freestanding
   下只用上列子集。
3. **panic 接入点 = `TPHP_PANIC_HANDLER`**：freestanding 头提供默认 handler
   （打印 + 永不返回），共享头的 `fprintf/exit` 分支不再编译。注意 `TPHP_TLS`
   必须配套定义为空（`tphp_builtin.h` 的 TLS 错误消息变量依赖该宏）。
4. **分配器默认分级空闲链表池**（M3a，`runtime/tphp_pool.h`：真 free + 同级合并
   + 尾部回退；`TPHP_HEAP_SIZE` 默认 256KB，池满 panic；见 §5 与
   [bare-metal-rfc.md](bare-metal-rfc.md)）；正式路径宿主 `-D` 注入分配器。
5. **链接参数**（QEMU 冒烟默认，`--cflag` 后者覆盖）：`-mcpu=cortex-a9`（GCC 默认
   目标无独占指令 → `__atomic` 落 libatomic 链不过）+ `-Wl,-Ttext=0x60000000`
   （QEMU vexpress-a9 的 RAM 是 `vexpress.highmem` 0x60000000，与真实板
   0x80000000 不同——monitor `info mtree` 实测）。
6. **库层适配**：`lib/Sleep/sleep_impl.h` 有 `TPHP_FREESTANDING` 分支（默认空实现 +
   `-D TPHP_SLEEP_MS` 注入）；路径常量的 `readlink` 改名宏 + 恒失败定义（回退
   编译期值）；`strtol/strtof/strtod`（intval/floatval 路径）经 `__has_include`
   取声明（newlib 提供实现——纯 `-nostdlib` 按子集标注）。
7. **退出链**：无 `atexit`——Gen 侧 freestanding 分支在 main 末尾直接调用
   `tphp_env_free_all → tphp_consts_cleanup → tphp_mem_report`；panic 路径
   （handler 不返回）不经过此处，宿主 handler 内自行调用统计。
8. **可用子集（对外口径）**：浮点格式化简化实现；printf 不支持 `%e` 与宽度/
   对齐标志（见第 2 点）；数字解析依赖工具链 stdlib；`lib/Os`、`lib/Http`
   不可用；`Json`（yyjson C 源）未评估。
9. **溢出检查助手与宿主头同构**：`tphp_add/sub/mul_i64` 等与 `prelude.h` 逐字
   对应（曾因手抄偏差把 i64 复合赋值 `-= 负数`、负数 `*= 负数` 误判溢出）；
   `tests/embedded/i64ops.tp` 在轨道 E 守住这一段。

---

## 5. 裸机 MCU

分配模型与阶段决策见 [bare-metal-rfc.md](bare-metal-rfc.md)。要点：

- **分级空闲链表池** `runtime/tphp_pool.h`：真 free / 同级合并 / 尾部链式回退 /
  统计钩子，替换 freestanding bump 池；碎片化经 10⁵ 轮长跑准入实测
  （真实分布 247% ≤ 300% 容量放大、水位线中点冻结、结束归零）。
- **板级四件**：`startup.s`（向量表 + Reset_Handler）/ `board.ld`（ORIGIN/LENGTH +
  `TPHP_HEAP` 独立段）/ UART 注入（`TPHP_PUTS`）/ `board_main`（拉起 `tphp_main`）。
  参照 `tests/embedded/board/`（vexpress-a9）与 `tests/embedded/board_mps2/`
  （mps2-an385 换板三参数：向量表 / CMSDK UART / 0x0 单区）。
- **真板移植**：按板级改 `board.ld` 的 ORIGIN/LENGTH、换 UART 驱动注入、
  对接启动文件三参数即可，runtime 零板级分支；RTT 形态按 `board_uart.h`
  注释换注入实现。
- **池配置推导**：`php tests/embedded/size_hist.php <入口.tp>`——静态扫描分配点 +
  clang record-layout 取 arm32 尺寸出直方图（依赖 clang +
  `tests/embedded/shim/`）；容量按存活峰值 × ~2.5–3.1 放大。
- **硬限制**：ISR 上下文禁止进入 TinyPHP 代码（RC 非重入、有锁路径）；
  hard real-time 不承诺；堆耗尽 = panic，无 GC 兜底。

---

## 6. 体积预算

实测（arm-none-eabi-gcc 14.2 / `-ffreestanding -O2`，`arm-none-eabi-size`，
2026-12-16 按 M3a 分级分配器复测；数值与 `tests/embedded/size_baseline.tsv` 同步）：

| 用例 | text | data | bss | 静态占用 dec | 说明 |
| ---- | ---- | ---- | ---- | ---- | ---- |
| hello（echo/strval） | 19992 | 263844 | 3272 | 287108 | 单进入朴素计数 + 分级池 |
| calc（递归/数组/循环） | 15512 | 263844 | 3304 | 282660 | 同上 |

- **text 15.5–20KB**：生成代码 + runtime 全 static inline + mini 格式化 + 分级池；
- **data ≈ 264KB 被静态池主导**（`TPHP_HEAP_SIZE` 默认 256KB）：池段 `TPHP_HEAP`
  在默认链接脚本下归 data（PROGBITS，镜像含池初值）——flash 预算紧张的目标
  `-DTPHP_HEAP_SIZE` 按 `--mem-stats` 实测峰值收缩；真实烧录以板级形态为准
  （`board.ld` 把池隔离为独立段）；
- **bss ≈ 3.3KB**（其余全局）；
- RSS：guest 侧 = 映像 + 任务栈（QEMU 宿主进程 RSS 含模拟器开销，不具参考性）。

**体积门禁**（CI 常态化）：`tests/embedded/size_baseline.tsv` 入仓 +
`tests/embedded/size_check.sh`——text 增长 > 10%（`SIZE_TEXT_TOLERANCE` 可调）即
失败；新用例未录 baseline 仅警告；data/bss 只打印不设门禁（配置影响大）。
**有意增长的更新流程**：功能导致的 text 增长确认后，把 tsv 对应行改为新实测值
并随功能同一提交入库（本文上表同步更新）。

---

## 7. 测试轨道与 CI

`php tests/embedded.php` 一键跑全部轨道（工具链缺失自动 SKIP，Windows 宿主
E/F/G 天然 SKIP）：

| 轨道 | 内容 |
| ---- | ---- |
| A | 分配器注入计数池（`-include alloc_pool.h`）+ 配平断言（alloc>0 + leaks=0）+ 长跑准入 |
| B | panic 注入钩子双路径（`tphp_panic` / `tphp_panic_str`，断言 handler 标记 + 退出码） |
| C | `TPHP_NO_TLS` 单线程变体全量 + 交叉编译 |
| D | 三编译器全量（tcc 基线 + gcc / clang，失败 ⊆ 已知环境清单） |
| E | freestanding QEMU 冒烟（arm-none-eabi + qemu-system-arm）：hello / calc / longrun / i64ops |
| F | FreeRTOS 参考工程（mps2 QEMU + POSIX 本机两形态） |
| G | 板级裸机双板（vexpress-a9 + mps2-an385 × hello/calc/panic） |
| 体积 | `size_check.sh` 门禁（text 回归 >10% 失败） |

CI `embedded` job 为门禁（失败阻塞主流程）：apt 装 `gcc-arm-none-eabi +
qemu-system-arm + clang`，浅克隆 FreeRTOS-Kernel，跑 A–G 全轨道 + 体积门禁。
全量用例在 `TPHP_NO_TLS` 宏与 gcc / clang 轨道下全绿（回归基线）；tcc 默认
配置（TLS 开启、无注入）的全量由 `test.yml` 矩阵的原生 tcc 格执行
（`tests/native.sh`，见 doc/ops/compiler.md「测试」节）。

---

## 8. 硬限制与非目标

**硬限制（对外口径，不变）**：

- ISR 上下文禁止进入 TinyPHP 代码（RC 非重入、有锁路径）；
- hard real-time 不承诺；
- 堆耗尽 = panic，无 GC 兜底；
- `TPHP_NO_TLS` 变体要求宿主保证单进入。

**非目标**：

- hard real-time 保证（RC 的 free 时刻不可控是本质约束）；
- 多核 SMP RTOS 下的并发执行语义（现状仅 Linux/Windows 主线 + civetweb）；
- 裸机上的解释器/热更新形态（与 AOT 定位冲突）；
- 为体积极限牺牲运行时安全检查（越界/空指针 panic 是底线）。

---

## 9. 移植要点与已知坑

板级/工具链移植中实测踩过的坑，换环境时优先核对：

| 坑 | 现象与解法 |
| ---- | ---- |
| QEMU vexpress-a9 RAM 地址 | RAM 是 `vexpress.highmem` 0x60000000（非真板 0x80000000），链接地址不对 → arm-none-eabi 默认链接地址 0 无内存跑飞；`-Wl,-Ttext=0x60000000` |
| CMSDK UART 寄存器 | CTRL 在 0x08（非 PL011 的 0x10），TXEN 不开则 DATA 写被硬件丢弃；STATE.TXFULL=bit1（PL011 才是 bit5） |
| `.thumb_func` 位置 | 必须紧邻目标标签——GAS 只给其后第一个标签设 thumb 属性，否则 `.word Reset_Handler` 存偶地址，M 系 boot T=0 按 ARM 态跑飞 |
| M 系板级 ld 的 ENTRY | 不写 `ENTRY(_start)`（e_entry 带 Thumb 位时 boot 异常） |
| Cortex-M3 原子 | 无 64 位原子内联、newlib 无 libatomic——freestanding 单进入下计数用朴素增减 |
| 启动文件 | `-nostartfiles` + 自带向量表，免 newlib crt0 抢 main |
| macOS tcc | 定义 `__GNUC__` 但无 `__atomic` 内建——GNUC 原子分支显式排除 `__TINYC__` |
| tcc ELF TLS | 不支持 `__thread`——POSIX 走 `pthread_key` 路径（prelude 既有分支） |
| prelude.h BOM | PowerShell `Set-Content` 引入 UTF-8 BOM 会导致 Linux tcc stddef.h 解析错位——保持无 BOM |
| civetweb 每请求 stat | 文件存在性探测不依赖 document_root（去除仅 +1.5%），vendored 上游不动 |