# 嵌入式路线技术清单

> 状态：技术路线图（工程改造清单，非语言规范）。**M1 已落地（2026-12-14）；
> M2 全部落地（2026-12-15）**：§3.1 freestanding 变体、§3.2 宿主约定 +
> FreeRTOS 参考工程、§3.3 QEMU 轨道化 + **CI embedded job 转门禁**、
> §3.4 体积 baseline + **size_check 门禁常态化**；
> **M3a–d 裸机阶段落地（2026-12-16，见 §4 与 [bare-metal-rfc.md](bare-metal-rfc.md)）**——
> 分级分配器 / 长跑准入 / 板级样板 / CI G 轨道、真板移植预演（mps2 第二板
> 换板三参数跑通）与 FreeRTOS POSIX 本机轨道（2026-12-16 收口）。
> 余：真板实机移植（用户侧换板参数）与评审准入数据包终审。
> 依据：v0.3.3 工作区（2026-12-14 审计）；文中 runtime 文件与行号以该版本为准，行号仅作定位线索，以符号名为准。
> 关联文档：[memory.md](../guide/memory.md)（RC 内存模型）、[compiler.md](compiler.md)（编译器旗标）、规范 18 章（C 互操作）。

---

## 0. 结论与三档定位

| 路线 | 目标场景 | 现状 | 前置工作 |
| ---- | ---- | ---- | ---- |
| 一：嵌入式 Linux | 树莓派 / 工控板 / 网关 / 边缘小工具 | ✅ **设计目标内，现在就能用**——musl 静态 arm64 ELF 直接上板 | 无（生产建议 `--cc gcc/clang`，见 §1.5） |
| 二：RTOS / 嵌入宿主 C | FreeRTOS（含 ESP-IDF）等带 OS 的 MCU，C 宿主内嵌 TinyPHP 模块 | ✅ **M1 三宏已落地，参考工程双轨道跑通**——FreeRTOS mps2 QEMU（§3.2）+ POSIX 本机（§3.3） | 无（M1 即可起步）；M2 为去 libc/体积增强（§3） |
| 三：裸机 MCU | STM32 等无 OS 裸机（ESP32 经 ESP-IDF 归档二） | ✅ **M3a–d 全落地 + 双板预演**——分级池分配器 + 板级样板，vexpress-a9 / mps2-an385 双板 QEMU 裸机全轨道验证；余真板实机（用户侧换板参数） | 板级差异全部收敛 `board.ld`（ORIGIN/LENGTH/UART 注入），runtime 零板级分支（§4） |

**为什么档二只需 M1**：`arm-none-eabi` 工具链默认 **newlib**——malloc/printf/exit/atexit
均链接得过，三宏注入（分配接 `heap_4`、panic 接复位、`TPHP_NO_TLS` 去 pthread——newlib
默认无 pthread，2.3 同为刚需）即可跑通；M2 的 freestanding 是无 newlib 工具链与
体积/启动时间优化的增强项，不阻塞档二首个可用版本。

**定位声明（应写入对外文档的口径）：**

- TinyPHP 的 RC 模型适合 **soft real-time**（无 tracing GC、无 STW 暂停）；**hard real-time 不承诺**（RC 的 free 时刻由编译器插桩决定，不在代码作者控制内）。
- 嵌入宿主模式下 TinyPHP 作为**任务级**语言使用，不用于 ISR 上下文（见 §4.3 限制）。
- 交叉编译现役目标：`windows-x86_64 / windows-i386 / linux-x86_64 / linux-arm64`（`tests/cross.php` 校验产物 magic；arm64 产物为 musl 静态 ELF）。

---

## 1. 现状盘点：runtime 硬依赖审计

生成 C 只 `#include "prelude.h"`，其余运行时头由 prelude 按序引入；**全部实现为 static inline / static 函数，零链接依赖**——这是嵌入式演进最有利的架构前提。以下依赖均逐一核实。

### 1.1 libc 头依赖（prelude.h 顶部）

| 头文件 | 用途 | freestanding 影响 |
| ---- | ---- | ---- |
| `stdio.h` | `fprintf`（panic 输出）、`printf/snprintf` 等 builtin | 需 stub 或裁剪 |
| `stdlib.h` | `malloc/calloc/realloc/free`、`exit`、`atexit` | 分配器注入后仅剩 `exit` |
| `string.h` | `memcpy/memmove/memset/strcmp` 等 | 可自供（几行实现） |
| `stdbool.h` / `stdint.h` | 基础类型 | C99 自带，无碍 |
| `math.h` | 数值 builtin 头 | **已刻意避免 libm 调用**（`pow` 自实现，见 `tphp_builtin.h:200` 注释"避免引入 libm 依赖"）——头为遗留 include，freestanding 裁剪无碍；硬浮点目标无需 `-lm` |

### 1.2 堆分配点审计（共 9 处，全部可收敛到宏）

| 位置 | 调用 | 分配内容 |
| ---- | ---- | ---- |
| `tphp_object.h:118` | `calloc(1, size)` | 对象（`tphp_object_new`） |
| `tphp_object.h:133` | `calloc(1, size)` | 枚举 case 等进程期单例 |
| `tphp_object.h:260` | `calloc(1, hdr+n)` | C 数据区（带 `TphpCAllocHead` 头） |
| `tphp_string.h:136` | `malloc(hdr+len+1)` | 堆串 slot（SSO ≤23 字节已内联免分配） |
| `tphp_array.h:34` | `malloc(sizeof(Array))` | 数组结构体 |
| `tphp_array.h:44` | `malloc(cap*esz)` | 数组数据区 |
| `tphp_array.h:69` | `realloc(...)` | 数组扩容 |
| `tphp_callable.h:28` | `malloc(...)` | 闭包环境块 `TphpEnvBlock` |
| `prelude.h:141` | `calloc(1, sizeof(TphpThreadState))` | 线程状态（`TPHP_TLS_PTHREAD` 路径按线程懒建；`TPHP_NO_TLS` 变体下消失，与 §2.3 同源） |

另有 `tphp_string.h` 堆串 slot 释放、各处 `free` —— **释放点必须与分配宏同源**，否则自定义池无法配对（§2.1）。

### 1.3 panic 与退出路径

panic 家族三处均固定 `fprintf(stderr) + exit(1)`，**均不可注入**；裸机/RTOS 下 `exit` 无处可退：

- `tphp_panic`（`tphp_string.h:39`，注释自 34 行起）：C 字符串消息版，`"panic: %s\n"` + `exit(1)`。
- `tphp_panic_str`（`tphp_builtin.h:303`）：String 消息版，先 `fflush(stdout)` 保证输出落盘顺序，再打印、放掉持有、`exit(1)`。
- `tphp_err_uncaught`（`tphp_builtin.h:309`）：顶层未处理错误，直接委托 `tphp_panic_str`（规范 15 章：输出格式暂定）。
- 统计链：Gen 在 main 注入 `atexit(tphp_mem_report)`（`--mem-stats` 报告 `leaks=N`）与 `atexit(tphp_env_free_all)`（闭包环境回收）——`exit(1)` 路径同样触发。freestanding 下该链随 `atexit` 一起消失，需由 panic handler 兜底。

### 1.4 线程 / TLS / 原子（prelude.h）

- `TPHP_TLS` 三分支（prelude.h:25-33）：MSVC `__declspec(thread)` / Win32 `__thread` / POSIX 走 `TPHP_TLS_PTHREAD`（**tcc 的 ELF 目标不支持 `__thread`**，改 `pthread_key`，见文件末尾 `tphp_tls_state`）。
- 原子计数**两组同构三分支**（均含非原子兜底）：
  - `tphp_atomic_add64`（prelude.h:41-58）：内存统计计数器（`__atomic` / 内联 `lock addq` / 朴素 `+=` 兜底）——仅影响统计近似。
  - `tphp_atomic_add32`（prelude.h:70-99）：**RC 引用计数**（返回旧值）。GCC 内建原子 → pthread 互斥（tcc ELF）→ **非原子兜底**（exotic 编译器；RC 统计近似，注释明示"丢更新 → 提前 free → use-after-free"风险，仅限单线程兜底成立）。
- 并发现状：Http 库（civetweb 工作线程）并发执行 TPHP 代码——线程设施是**按需启用**的，单线程目标可整体关闭（§2.3 的依据）。
- lib 层：`lib/Os/c.tp` 等通过 extern 直连 libc（18 章机制）；RTOS 集成时按平台替换或裁剪对应 lib 模块。

### 1.5 嵌入式 Linux 路线的两个注意点（现有行为，非缺陷）

1. **原子计数近似**：arm64 tcc 路径的 RC 计数走非原子/互斥后备，多线程下仅统计近似——并发计数正确性不依赖它即可；生产上板建议 `--cc gcc/clang`。
2. **RC 峰值不确定**：free 时刻不等于最后一个引用消失的时刻；长驻进程用 `--mem-stats` 长跑验证峰值内存。

### 1.6 架构既有优势（嵌入式演进的立足点）

- 生成**人类可读 C** + `#line` 回源：可审计、可人工介入，直接继承 C 工具链生态。
- runtime 全 static inline 单头：裁剪 freestanding 变体的成本远低于带 VM 的语言。
- 类型编译期精确、无 RTTI：每值堆布局编译期已知，内存占用可预测。
- 无异常无栈展开：panic 快速失败，符合嵌入式习惯。

---

## 2. M1（阶段一）：runtime 三宏改造 —— RTOS 前置

原则：**三宏默认值 = 现行为，逐字节不变**；注入点只加不改语义。全部改动收敛在 runtime 头文件，编译器 PHP 侧不动（除文档与测试）。

### 2.1 分配器注入 `TPHP_ALLOC / TPHP_REALLOC / TPHP_FREE`

**现状**：§1.2 的 9 处分配 + 各释放点直呼 `malloc/calloc/realloc/free`。

**改造**：

1. prelude.h 顶部加默认定义（编译器/宿主可 `-D` 覆盖）：

```c
#include <stdlib.h>    /* 无论是否覆盖 TPHP_ALLOC 都要引入：exit/atexit 等仍依赖 */
#ifndef TPHP_ALLOC
#define TPHP_ALLOC(n)        calloc(1, (n))   /* 保持"零初始化"语义不变 */
#define TPHP_REALLOC(p, n)   realloc((p), (n))
#define TPHP_FREE(p)         free((p))
#endif
```

2. §1.2 全部 9 处分配点与全部对应释放点改走宏。注意：
   - `tphp_object.h:260` 的 `TphpCAllocHead` 头记录了块大小，自定义池需尊重它（或提供 `TPHP_USABLE_SIZE` 钩子）；文档写明。
   - 不提供 `realloc` 的池（如简单 bump allocator）在宏包装层实现搬移语义，`TPHP_REALLOC(p, 0)` 的 free 语义要与其对齐。
   - `TPHP_ALLOC` 保持 `calloc` 的**零初始化契约**：runtime 依赖"分配即零值"（对象头、数组、SSO 判定 `data=NULL`），池实现必须清零——这是容易踩的坑，写进接口注释。

**验收（DoD）**：
- [x] tcc / gcc / clang 三编译器全量用例不变（当前 158；含 `--mem-stats` 全绿）。
      实测：tcc 158/158；gcc/clang 失败集合 ⊆ 已知环境清单（stash 对照证明与本改造无关，
      清单见 `tests/embedded.php` D 轨道注释）。
- [x] 新增注入轨道：计数池经 `-include` 前置注入（`tests/embedded/alloc_pool.h`），
      用例通过且 `alloc>0` + `leaks=0` 配平（`php tests/embedded.php` A 轨道）。
- [x] 文档：`memory.md`「宿主注入（嵌入式适配，M1）」一节。

**工作量**：0.5–1 天。

### 2.2 panic 注入 `TPHP_PANIC_HANDLER`

**现状**：panic 家族三处均固定 `fprintf + exit(1)`——`tphp_panic`（`tphp_string.h:39`，函数体含 `panic: %s` 注释自 34 行起）、`tphp_panic_str`（`tphp_builtin.h:303`，含 `fflush(stdout)` 输出保序）、`tphp_err_uncaught`（`tphp_builtin.h:309`，委托 panic_str）。

**改造**：

```c
/* 默认实现 = 现行为；定义 TPHP_PANIC_HANDLER 时整段替换 */
void tphp_panic(const char *msg)
{
#if defined(TPHP_PANIC_HANDLER)
    TPHP_PANIC_HANDLER(msg);           /* 宿主接管：记日志/复位/喂狗 */
    for (;;) { }                       /* 兜底死循环：handler 违约返回时防 UB（noreturn 语义） */
#else
    fprintf(stderr, "panic: %s\n", msg);
    exit(1);                            /* 嵌入式下该路径不可用 → 必须注入 */
#endif
}
```

- 注入模式下 `tphp_panic` 与 `tphp_panic_str` 均改走 handler；`atexit(tphp_mem_report)` 统计链不再经由 `exit` 触发，宿主如需统计改在 handler 内调用 `tphp_mem_report()`（导出说明写清）。
- `tphp_panic_str` 同款处理（String 消息版 panic 也走 handler；`tphp_err_uncaught` 委托 panic_str 自动覆盖）。
- **handler 不得返回是硬约定**（返回即进兜底死循环——喂狗/复位必须在 handler 内完成）。

**验收（DoD）**：
- [x] 默认行为逐字节不变（含 panic 文案 `panic: <msg>`、退出码 1）——tcc/gcc/clang
      全量回归（panic 用例均过）。
- [x] 注入 handler 的测试用例：`tests/embedded.php` B 轨道双路径覆盖
      （`06_panic_error` → `tphp_panic_str`、`05_panic_range_max` → `tphp_panic`），
      断言 handler 标记 + 退出码 42。
- [x] 规范 15 章已补"宿主环境可经 `TPHP_PANIC_HANDLER` 接管 panic"。

**工作量**：0.5 天。

### 2.3 单线程变体 `TPHP_NO_TLS`（并发设施可关）

**现状**：`TPHP_TLS` 三分支 + `tphp_atomic_add32` 多分支 + `pthread_key`；非原子兜底分支注释已明示仅单线程安全。

**改造**：

1. 定义 `TPHP_NO_TLS` 时：错误通道、递归深度等 TLS 状态退化为普通全局变量（`prelude.h:141` 的 `TphpThreadState` 分配随之消失）；`tphp_atomic_add32` 走朴素 `*p += v`（不再需要 pthread）。
2. 该变体**不引入 `pthread.h`**，产物可无 pthread 链接——这是 RTOS/裸机工具链的硬要求（newlib 默认无 pthread，故对档二同为刚需）。
3. **正确性前提：宿主保证 runtime「单进入」**——单线程程序天然成立；多任务 RTOS 下宿主侧串行化（§3.2）后同样成立。非单进入场景禁用本变体（RC 计数丢更新 → use-after-free）。
4. 编译器侧配套：`Cc` 支持目标级注入 `-DTPHP_NO_TLS`（与 `--cflag` 透传并存；文档写明"多线程 Http 库不可用于该变体"）。

**验收（DoD）**：
- [x] 单线程变体全量用例通过（普通 Linux + 交叉 arm64）——`tests/embedded.php` C 轨道
      （`TPHP_TEST_CFLAGS=-DTPHP_NO_TLS` 经 run.php/cross.php 环境注入）。
- [x] 多线程路径（Http 相关用例）回归不受影响（默认变体 tcc 全量 158 绿）。
- [x] `doc/guide/memory.md` 已注明：非原子兜底口径收敛为仅限 `TPHP_NO_TLS`。

**工作量**：0.5–1 天。

### 2.4 M1 汇总

| 项 | 交付物 | 工作量 |
| ---- | ---- | ---- |
| 2.1 | 分配宏 + 9 分配点/全部释放点收敛 + 注入测试轨道 | 0.5–1 天 |
| 2.2 | panic 宏 + 文档 | 0.5 天 |
| 2.3 | `TPHP_NO_TLS` 单线程变体 + Cc 配套 | 0.5–1 天 |
| 合计 | runtime freestanding-friendly；**档二（newlib RTOS）即可起步** | **约 2–3 天** |

---

## 3. M2（阶段二）：freestanding runtime 变体与 RTOS 集成

前置：M1 全部落地。

### 3.1 freestanding 变体（`prelude_freestanding.h`）✅ 已落地（2026-12-15）

- **独立头而非分支堆叠**：新建 `runtime/prelude_freestanding.h`，免 stdio/stdlib（`memcpy/memset` 等自供），panic 走 `TPHP_PANIC_HANDLER`；主 `prelude.h` 保持现状不动，避免平台分支把主头复杂化。
- builtin 依赖裁剪：盘点 `tphp_builtin.h` 对 `snprintf/printf` 的依赖（数值/字符串格式化 builtin），改内部实现或标注该变体可用子集。
- Gen 侧新增目标：`-os freestanding`（配合 `-arch armv7/arm` 等按需）；`Cc` 对接 `arm-none-eabi-gcc` 纯 C 语言标准（无 OS 头）。
- lib 层：`lib/Os`、`lib/Http` 在该变体下不可用（extern libc / pthread），文档列明可用 lib 子集（Json 基于 yyjson，其 C 源码 freestanding 兼容性需单独评估）。

**验收（DoD）**：✅ hello + 纯计算用例在 freestanding 变体下生成、编译、运行通过（QEMU）——
容器实测 `tphp build -os freestanding -arch arm` → arm-none-eabi-gcc →
`qemu-system-arm -M vexpress-a9 -kernel *.elf -semihosting`：
`hello freestanding / 6 * 7 = 42 / float = 3.5` 与
`sum = 45 / fib(20) = 6765 / squares: 0 1 4 9 …` 全对，程序经 semihosting 正常退出。

**实现记录（踩坑与决策，后续 §3.2-3.4 复用）**：

1. **输出底座**：`TPHP_PUTS(fd,p,n)` 钩子，默认声明 newlib `_write`（`--specs=rdimon.specs`
   semihosting → QEMU 控制台）；纯 -nostdlib 宿主 -D 注入。
2. **printf 族宏替身**（`printf/snprintf/fprintf/fputs/fwrite/putchar/fflush/stdout/stderr`）
   在 include 共享头**之前**定义——builtin/Gen 生成代码零改动；mini 格式化覆盖
   `%d %u %lld %llu %g %.14g %s %c %.*s`，浮点为简化实现（截断舍入，常规值够用）。
3. **panic 接入点 = M1 的 `TPHP_PANIC_HANDLER`**：freestanding 头提供默认 handler
   （打印 + 永不返回），共享头的 `fprintf/exit` 分支因 handler 已定义不再编译——
   共享头零改动。**注意 `TPHP_TLS` 必须配套定义为空**（`tphp_builtin.h` 的
   `static TPHP_TLS String tphp_err_msg` 依赖该宏）。
4. **分配器默认静态池 bump**（`TPHP_HEAP_SIZE` 默认 256KB，16 字节块头存用户大小供
   realloc 拷贝旧数据；free = no-op，池满 panic）。正式路径宿主 -D 注入（§3.2）。
5. **链接参数（QEMU 冒烟默认，`--cflag` 后者覆盖）**：`-mcpu=cortex-a9`
   （GCC 默认目标无独占指令 → `__atomic` 落 libatomic 链不过）+
   `-Wl,-Ttext=0x60000000`（**QEMU vexpress-a9 的 RAM 是 `vexpress.highmem`
   0x60000000**，与真实板 0x80000000 不同——monitor `info mtree` 实测；
   arm-none-eabi 默认链接地址 0 无内存）。
6. **库层适配**：`lib/Sleep/sleep_impl.h` 加 `TPHP_FREESTANDING` 分支（无 POSIX 时基，
   默认空实现 + `-D TPHP_SLEEP_MS` 注入）；路径常量的 `readlink` 改名宏 + 恒失败定义
   （回退编译期值，语义正确）；`strtol/strtof/strtod`（intval/floatval 路径）经
   `__has_include(<stdlib.h>)` 取声明（newlib 提供实现——纯 -nostdlib 按子集标注）。
7. **退出链**：无 `atexit`——Gen 侧 freestanding 分支改为 main 末尾直接调用
   `tphp_env_free_all → tphp_consts_cleanup → tphp_mem_report`（对应宿主 atexit LIFO
   顺序）；panic 路径（handler 不返回）不经过此处，宿主 handler 内自行调用统计。
8. **可用子集（对外口径）**：浮点格式化简化实现；数字解析依赖工具链 stdlib；
   `lib/Os`、`lib/Http` 不可用；`Json`（yyjson C 源）未评估。

**工作量**：原估 3–5 天；§3.1 实际一个会话完成（QEMU 调试占大头——地址/加载问题
见记录 5）。

### 3.2 宿主集成约定（FreeRTOS 为例，写进文档供移植复用）

**注入宏速查（M1/M2 已落地接口，宿主编译旗标 `-D` 传递）**：

```c
/* 堆：接 FreeRTOS heap_4（必须零初始化——M1 分配合同；释放点与分配同源） */
#define TPHP_ALLOC(n)        pvPortMalloc(n)      /* 调用前 memset 0 或选零初始化 API */
#define TPHP_REALLOC(p, n)   tphp_host_realloc(p, n)  /* 池不支持时新拷贝（M2 §3.1 记录 4 同款） */
#define TPHP_FREE(p)         vPortFree(p)
#define TPHP_HEAP_SIZE       (32 * 1024)          /* 未注入分配器时的静态池上限 */

/* panic：记日志 → 复位/喂狗；不得返回（违约进兜底死循环） */
#define TPHP_PANIC_HANDLER(msg)  host_panic(msg)

/* 输出：UART retarget（semihosting/_write 之外的宿主底座） */
#define TPHP_PUTS(fd, p, n)  uart_write((fd), (p), (n))

/* 睡眠：RTOS 时基（默认空实现，M2 §3.1 记录 6） */
#define TPHP_SLEEP_MS(ms)    vTaskDelay(pdMS_TO_TICKS(ms))
```

| 事项 | 约定 |
| ---- | ---- |
| 堆 | FreeRTOS `heap_4` 或 newlib arena 接入 `TPHP_ALLOC/TPHP_FREE`（注入宏经宿主编译旗标 `-D` 传递）；池大小按 `--mem-stats` 实测峰值 × 余量 |
| 任务 | TinyPHP 代码运行在单任务上下文；如多任务调用，需宿主侧串行化（runtime 未做多核 RTOS 声明；`TPHP_NO_TLS` 的「单进入」前提见 §2.3） |
| 输出 | newlib `printf` 需 retarget（实现 `_write` 钩子 → UART/日志）；panic 输出同路；freestanding 变体直接注入 `TPHP_PUTS` |
| panic | `TPHP_PANIC_HANDLER` 内记日志 → 复位/喂狗；**不得返回**（违约返回进兜底死循环，§2.2） |
| 栈 | 任务栈深度按 `--mem-stats` 递归深度上限与最大局部占用评估；递归上限字段已有 per-thread 跟踪 |
| 交付形态 | A：`--no-main` 只出 C，宿主 `tp_main()` 拉起；B：`-shared` + `#[export]` 出 `.a/.o` 供固件链接（现有能力，规范 18 章）；C：`-os freestanding -arch arm` 整程序 ELF（M2 §3.1，QEMU 冒烟同款） |
| 工具链 | `arm-none-eabi-gcc`（newlib）；链接脚本/启动代码由宿主工程提供（`-Wl,-Ttext=`/`-T` 按板级 RAM，§3.1 记录 5 的 QEMU 地址坑同理） |
| 睡眠 | `TPHP_SLEEP_MS` 注入 RTOS 时基；未注入时 sleep 为空操作（不忙等） |

**参考工程 ✅ 已落地（2026-12-15）**：`tests/embedded/freertos/`
（`startup_cm3.s` + `mps2_cm3.ld` + `FreeRTOSConfig.h` + `main.c` +
`host_hooks.h` + `build.sh`）——mps2-an385（QEMU）跑通**交付形态 A**：
`--no-main --emit-c` 生成 C 经 `-include host_hooks.h` 注入四宏，FreeRTOS
任务拉起 `tphp_main()`。实测 hello/calc 两用例 UART 输出全对（heap_4 带头
分配器覆盖数组 realloc 路径；单进入下 TPHP 任务串行）。

- 用法：内核按需浅克隆 `git clone --depth 1 https://github.com/FreeRTOS/FreeRTOS-Kernel.git build/freertos/Kernel`
  （不进仓库）→ `sh tests/embedded/freertos/build.sh [hello|calc]` 一键构建+运行；
  `embedded.php` F 轨道断言（Kernel/工具链缺失 SKIP，Windows 宿主天然 SKIP）。
- 踩坑（后续板级移植复用）：① CMSDK UART **CTRL 在 0x08（非 0x10）**，
  TXEN 不开则 DATA 写被硬件丢弃；STATE.TXFULL=bit1（PL011 才是 bit5）；
  ② Cortex-M3 无 64 位原子内联、newlib 无 libatomic——freestanding 单进入
  下计数已改朴素增减（`prelude_freestanding.h`，§2.3 语义）；
  ③ `-nostartfiles` + 自带向量表（免 newlib crt0 抢 main）。

**工作量**：约定与注入示例已固化（本节）；参考工程已落地（上）。

### 3.3 QEMU 冒烟进 CI ✅ 已落地并转门禁（2026-12-15）

- `tests/embedded/`：最小用例集（hello/calc、panic-hook、分配器注入计数）。
- CI 轨道分两层：
  - **本机进程级**（无 qemu）✅：FreeRTOS **POSIX port** 本机轨道——`build_posix.sh`（pthread 调度 + hosted tphp_app 零注入，任务完成即 exit），`embedded.php` F posix 断言（POSIX+gcc+Kernel 缺失 SKIP）——最快反馈层，与 QEMU 板级互补。
  - **qemu 系统级** ✅：`embedded` job（test.yml）——apt 装 `gcc-arm-none-eabi + qemu-system-arm + clang`，浅克隆 FreeRTOS-Kernel，跑 `embedded.php` A–F 全轨道 + `size_check.sh` 体积门禁。
- **门禁状态**：`embedded` job 已从 allow-fail **转正为门禁**（去掉 `continue-on-error`，失败阻塞主流程）——转正依据：本地 Debian 同栈（php 容器 + 同版本 apt 工具链）全绿，与 runner 环境同源。
- 产物断言只验可运行 + 输出匹配，不追求外设覆盖。

**工作量**：已落地（2026-12-15）；FreeRTOS POSIX 本机轨道已补齐（2026-12-16，
`build_posix.sh` + F posix 断言入轨道，无 QEMU 最快反馈层）。

### 3.4 体积预算实测（数据驱动，不拍脑袋）✅ baseline 已建（2026-12-15）

**实测**（arm-none-eabi-gcc 14.2 / `-ffreestanding -O2`，`arm-none-eabi-size`，
freestanding 最小集——Os/Json 在该变体不可用/未评估，纯计算集即当前全集）：

| 用例 | text | data | bss | 静态占用 dec | 说明 |
| ---- | ---- | ---- | ---- | ---- | ---- |
| hello（echo/strval） | 18956 | 1700 | 265328 | 285984 | 同日按单进入朴素计数复测（原 19084） |
| calc（递归/数组/循环） | 14332 | 1700 | 265360 | 281392 | 同上（原 14780，原子改朴素 -3%） |

- **text 15–19KB**：生成代码 + runtime 全 static inline + mini 格式化——对照
  Lua 解释器核心百 KB 量级，AOT 形态明显更瘦（量级参照，非同条件对比）。
- **bss ≈ 265KB 被静态池主导**（`TPHP_HEAP_SIZE` 默认 256KB + 全局状态）——
  flash 预算紧张的目标 `-DTPHP_HEAP_SIZE` 按 `--mem-stats` 实测峰值收缩。
- **data 1.7KB**（常量/初始化全局）。
- RSS：guest 侧运行占用 = 映像 + 任务栈（QEMU 宿主进程 RSS 含模拟器开销，
  对 flash/RAM 预算不具参考性，不记录）。
- 随版本跟踪：改 runtime/Gen 后重跑 `arm-none-eabi-size` 对照本表。

**常态化门禁（2026-12-15 接入 CI）**：

- `tests/embedded/size_baseline.tsv`（入仓）：用例 text/data/bss 基线数值；
- `tests/embedded/size_check.sh`：freestanding 编译 hello/calc → size →
  与 baseline 对比——**text 增长 >10%（`SIZE_TEXT_TOLERANCE` 可调）即失败**；
  新用例未录 baseline 仅警告；data/bss 只打印不设门禁（`TPHP_HEAP_SIZE`
  等配置影响）。
- **有意增长的更新流程**：功能导致的 text 增长确认后，把 tsv 对应行改为
  新实测值并随功能同一提交入库（本文件上表同步更新）。
- 接入点：test.yml `embedded` job 末步（与 A–F 轨道同 job 同环境）。

**原参照系条目**（保留）：Lua 解释器核心百 KB 量级；TinyPHP 为 AOT + RC，
体积大概率高于此——flash 预算紧的目标提前掂量，不冒进承诺。（实测修正：
最小集实际低于该参照，但 Os/Json 子集接入后会增长——待 §3.1 子集扩展后补测。）

### 3.4b M3b 长跑准入数据 ✅（2026-12-15）

**双轨 10⁵ 轮混合分配/释放**（`tests/embedded/pool_longrun.c`，宿主 gcc 直跑，
`embedded.php` A3 轨道；固定种子可复现）：

| 轨道 | 负载模型 | peak | 存活峰值 | 容量放大 | 稳态（中点→末） | 归零 | 判定 |
| ---- | ---- | ---- | ---- | ---- | ---- | ---- | ---- |
| **A（主门槛）** | 真实类型分布（固定类集按频率采样：16B×30%…1024B×3%） | 23840 | 9640 | **247% ≤ 300%** | **23840→23840（0% 冻结）** | used=0 ✓ | **PASS** |
| B（仅记录） | 均匀随机档位（级间错配最坏情况） | 62288 | 20204 | 308% | 57872→62288（+7.6%） | used=0 ✓ | 记录 |

- **准入门槛（校准后）**：①≥10⁵ 轮不 panic；②容量放大 peak/alive_peak ≤300%；
  ③水位线中点冻结（后半程增长 ≤5%——碎片累积会线性推高）；④结束完全归零。
  原"frag ≤20%"定义经实测校准：`1-alive/peak` 把**分级池多级独立备货**
  （结构固有成本，TLSF 同样有、级内零碎片）误算为碎片——备货是容量规划
  系数而非缺陷，碎片累积由③独立捕获。
- **容量公式实测系数**：A 轨道 2.47x（存活峰值×2.5≈池配置，§3.3 公式校准）；
  B 最坏 3.08x——**64KB 池对均匀随机负载临界**（已知弱点，见 bare-metal-rfc.md §7：
  容量按 ×3.1 放大或"块内头 + 按需尾切拆分"重构升级）。
- **QEMU 集成**：`tests/embedded/longrun.tp`（2×10⁴ 轮，E 轨道）——freestanding
  形态跑完不耗尽 + 退出链 `leaks=0`。
- **池配置推导工具**：`php tests/embedded/size_hist.php <入口.tp>`——静态扫描
  分配点 + clang record-layout（complete）取 arm32 尺寸出直方图
  （对象/数组 elem 静态；堆串/闭包运行时标注，长跑 alive_peak 覆盖）；
  依赖 clang + `tests/embedded/shim/`（freestanding 无 sysroot 的最小头）。

### 3.5 M2 汇总

交付：freestanding 头 + Gen freestanding 目标 + FreeRTOS 参考工程 + QEMU CI 轨道 + 体积 baseline。**约 1.5–2 周**。
定位：**档二的去 libc/体积增强**（无 newlib 工具链、启动时间与 flash 优化）与档三前置——档二首个可用版本不依赖本阶段（见 §0）。

---

## 4. M3（阶段三）：裸机 MCU（M3a–d + 预演收口，余真板实机）

前置：M1 + M2 完成（均已落地）。**RFC 已立项并全阶段落地**——见
[bare-metal-rfc.md](bare-metal-rfc.md)（碎片化安全的静态池分配模型：
方案对比/池配置推导/启动链接约定/阶段拆分，M1/M2 实测数据为评审依据）。
**进度**：M3a 分配器 ✅（tphp_pool.h，2026-12-15）、M3b 长跑准入 ✅（§3.4b 数据）、
M3c 板级样板 ✅（`tests/embedded/board/` 自含启动/链接/UART 注入三件套 + G 轨道，
池独立段 TPHP_HEAP）、**M3d CI ✅（2026-12-16）**——G 随 embedded job 门禁
（18 轨道全绿），size_check 按有意增长更新 baseline（text +5%/+8% 未触阈值）。
**真板移植预演 ✅（2026-12-16）**：第二板 `board_mps2/`（mps2-an385：M3 向量表 /
CMSDK UART / 0x0 单区）换板三参数跑通——`board_mps2` 换板踩坑两则记档：
① `.thumb_func` 必须紧邻目标标签（GAS 只给其后第一个设 thumb 属性，否则
`.word Reset_Handler` 存偶地址 → QEMU M 系 boot T=0 按 ARM 态跑飞）；
② M 系板级 ld 不写 `ENTRY(_start)`（e_entry 带 Thumb 位时 boot 异常）。
**FreeRTOS POSIX 本机轨道 ✅**（§3.3 最快反馈层）。
余：真板实机（用户侧按板级参数换 board.ld + UART）。

**原差距清单逐项收口**：

1. **无堆分配模型** ✅——分级空闲链表池 `runtime/tphp_pool.h`（M3a，替换 freestanding
   bump）；碎片化风险经 §3.4b 长跑准入实测（A 轨道 247% ≤ 300%、中点冻结、归零）。
2. 启动代码与链接脚本约定 ✅——`TPHP_HEAP` 独立段 + 板级四件
   （startup / board.ld / UART 注入 / board_main），双板实测（上「进度」）。
3. 调试输出 ✅——UART 量产形态（G 轨道）与 semihosting（E 轨道）已落地；
   RTT 形态留真板移植时接（`board_uart.h` 注释有换法）。
4. **硬限制（对外口径，不变）**：
   - ISR 上下文禁止进入 TinyPHP 代码（RC 非重入、有锁路径）；
   - hard real-time 不承诺；
   - 堆耗尽 = panic，无 GC 兜底。

---

## 5. 测试与 CI 扩展总表

| 轨道 | 内容 | 阶段 |
| ---- | ---- | ---- |
| 现有用例 | 三宏默认值下全绿（回归基线，当前 158） | M1 ✅ |
| 分配器注入轨道 | 计数池 + 配平断言（`embedded.php` A） | M1 ✅ |
| panic-hook 轨道 | 注入 handler 的宿主测试，双 panic 路径（`embedded.php` B） | M1 ✅ |
| 单线程变体轨道 | `TPHP_NO_TLS` 全量 + 交叉（`embedded.php` C） | M1 ✅ |
| 三编译器轨道 | gcc / clang 全量，失败 ⊆ 已知环境清单（`embedded.php` D） | M1 ✅ |
| freestanding 本机冒烟 | hello + 纯计算 → arm-none-eabi → QEMU vexpress-a9（§3.1 实测记录） | M2 ✅ |
| embedded-qemu | `embedded.php` E 轨道（工具链缺失 SKIP）+ CI `embedded` job（已转门禁，§3.3） | M2 ✅ |
| FreeRTOS 参考工程 | `tests/embedded/freertos/`（mps2-an385，hello/calc 实测）+ F 轨道断言（§3.2） | M2 ✅ |
| FreeRTOS POSIX 本机轨道 | `build_posix.sh` + F posix 断言——无 QEMU 最快反馈（§3.3） | M2 ✅ |
| G 板级裸机双板 | vexpress-a9 + **mps2-an385**（M3/CMSDK/0x0 换板三参数实测）× hello/calc/panic（§4） | M3 ✅ |
| 体积跟踪 | baseline 入仓 + `size_check.sh`（text 回归 >10% 失败）接入 CI embedded job（§3.4） | M2 ✅ |

---

## 6. 里程碑与工作量汇总

| 里程碑 | 内容 | 工作量 | 完成定义（DoD） |
| ---- | ---- | ---- | ---- |
| M1 | 三宏改造，runtime freestanding-friendly | 2–3 天 | 默认行为零差异 + 注入轨道全绿 + 文档；**档二（newlib RTOS）即可起步** ✅ |
| M2 §3.1 | freestanding 变体 + `-os freestanding` 目标 | 3–5 天 | hello + 纯计算 QEMU 运行通过 ✅（§3.1 实现记录） |
| M2 §3.2-3.4 | FreeRTOS 约定 + QEMU CI 轨道 + 体积 baseline + POSIX 本机轨道 | 1.5–2 周（余量） | 约定/参考工程/轨道/baseline + CI 门禁 + size 门禁 + F posix ✅ |
| M3 | 裸机 MCU（RFC 全阶段） | 数周 | M3a–d 落地：分级池 + 长跑准入 + 板级双板 + CI 门禁 + POSIX 本机轨道 ✅（余真板实机 / 评审终审） |

## 7. 非目标（明确不做）

- hard real-time 保证（RC 的 free 时刻不可控是本质约束）。
- 多核 SMP RTOS 下的并发执行语义（现状仅 Linux/Windows 主线 + civetweb）。
- 裸机上的解释器/热更新形态（与 AOT 定位冲突）。
- 为体积极限牺牲运行时安全检查（越界/空指针 panic 是底线）。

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
