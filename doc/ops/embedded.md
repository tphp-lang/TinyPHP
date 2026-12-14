# 嵌入式路线技术清单

> 状态：技术路线图（工程改造清单，非语言规范）。
> 依据：v0.3.3 工作区（2026-12-14 审计）；文中 runtime 文件与行号以该版本为准，行号仅作定位线索，以符号名为准。
> 关联文档：[memory.md](../guide/memory.md)（RC 内存模型）、[compiler.md](compiler.md)（编译器旗标）、规范 18 章（C 互操作）。

---

## 0. 结论与三档定位

| 路线 | 目标场景 | 现状 | 前置工作 |
| ---- | ---- | ---- | ---- |
| 一：嵌入式 Linux | 树莓派 / 工控板 / 网关 / 边缘小工具 | ✅ **设计目标内，现在就能用**——musl 静态 arm64 ELF 直接上板 | 无（生产建议 `--cc gcc/clang`，见 §1.5） |
| 二：RTOS / 嵌入宿主 C | FreeRTOS 等带 OS 的 MCU，C 宿主内嵌 TinyPHP 模块 | ⚠️ **方向对路，差 runtime 三块适配**（阶段一三宏 + 阶段二 freestanding 变体） | M1 + M2（§2、§3） |
| 三：裸机 MCU | STM32 / ESP32 无 OS 裸机 | ❌ **暂不支持**，差距硬性（分配模型、无 libc、exit 无处可退） | M1 + M2 后独立立项（§4） |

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
| `math.h` | 数值 builtin（浮点运算） | 编译器内置时无碍；硬浮点目标需确认 |

### 1.2 堆分配点审计（共 8 处，全部可收敛到宏）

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

另有 `tphp_string.h` 堆串 slot 释放、各处 `free` —— **释放点必须与分配宏同源**，否则自定义池无法配对（§2.1）。

### 1.3 panic 与退出路径

panic 家族三处均固定 `fprintf(stderr) + exit(1)`，**均不可注入**；裸机/RTOS 下 `exit` 无处可退：

- `tphp_panic`（`tphp_string.h:34`）：C 字符串消息版，`"panic: %s\n"` + `exit(1)`。
- `tphp_panic_str`（`tphp_builtin.h:303`）：String 消息版，先 `fflush(stdout)` 保证输出落盘顺序，再打印、放掉持有、`exit(1)`。
- `tphp_err_uncaught`（`tphp_builtin.h:309`）：顶层未处理错误，直接委托 `tphp_panic_str`（规范 15 章：输出格式暂定）。
- 统计链：Gen 在 main 注入 `atexit(tphp_mem_report)`（`--mem-stats` 报告 `leaks=N`）与 `atexit(tphp_env_free_all)`（闭包环境回收）——`exit(1)` 路径同样触发。freestanding 下该链随 `atexit` 一起消失，需由 panic handler 兜底。

### 1.4 线程 / TLS / 原子（prelude.h）

- `TPHP_TLS` 三分支（prelude.h:26-30）：MSVC `__declspec(thread)` / Win32 `__thread` / POSIX 走 `TPHP_TLS_PTHREAD`（**tcc 的 ELF 目标不支持 `__thread`**，改 `pthread_key`，见文件末尾 `tphp_tls_state`）。
- `tphp_atomic_add32`（prelude.h:71-97）多分支：GCC 内建原子 → pthread 互斥（tcc ELF）→ **非原子兜底**（exotic 编译器；RC 统计近似，注释明示"丢更新 → 提前 free → use-after-free"风险，仅限单线程兜底成立）。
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

**现状**：§1.2 的 8 处分配 + 各释放点直呼 `malloc/calloc/realloc/free`。

**改造**：

1. prelude.h 顶部加默认定义（编译器/宿主可 `-D` 覆盖）：

```c
#ifndef TPHP_ALLOC
#include <stdlib.h>
#define TPHP_ALLOC(n)        calloc(1, (n))   /* 保持"零初始化"语义不变 */
#define TPHP_REALLOC(p, n)   realloc((p), (n))
#define TPHP_FREE(p)         free((p))
#endif
```

2. §1.2 全部 8 处分配点与全部对应释放点改走宏。注意：
   - `tphp_object.h:260` 的 `TphpCAllocHead` 头记录了块大小，自定义池需尊重它（或提供 `TPHP_USABLE_SIZE` 钩子）；文档写明。
   - 不提供 `realloc` 的池（如简单 bump allocator）在宏包装层实现搬移语义，`TPHP_REALLOC(p, 0)` 的 free 语义要与其对齐。
   - `TPHP_ALLOC` 保持 `calloc` 的**零初始化契约**：runtime 依赖"分配即零值"（对象头、数组、SSO 判定 `data=NULL`），池实现必须清零——这是容易踩的坑，写进接口注释。

**验收（DoD）**：
- [ ] tcc / gcc / clang 三编译器全量 158 用例不变（含 `--mem-stats` 全绿）。
- [ ] 新增注入轨道：`-DTPHP_ALLOC=...` 指向测试用计数池，全量用例通过且分配/释放计数配平。
- [ ] 文档：`memory.md` 增补分配器注入一节。

**工作量**：0.5–1 天。

### 2.2 panic 注入 `TPHP_PANIC_HANDLER`

**现状**：panic 家族三处均固定 `fprintf + exit(1)`——`tphp_panic`（`tphp_string.h:34`）、`tphp_panic_str`（`tphp_builtin.h:303`，含 `fflush(stdout)` 输出保序）、`tphp_err_uncaught`（`tphp_builtin.h:309`，委托 panic_str）。

**改造**：

```c
/* 默认实现 = 现行为；定义 TPHP_PANIC_HANDLER 时整段替换 */
void tphp_panic(const char *msg)
{
#if defined(TPHP_PANIC_HANDLER)
    TPHP_PANIC_HANDLER(msg);           /* 宿主接管：不返回（重启/记日志/喂狗） */
#else
    fprintf(stderr, "panic: %s\n", msg);
    exit(1);                            /* 嵌入式下该路径不可用 → 必须注入 */
#endif
}
```

- 注入模式下 `tphp_panic` 与 `tphp_panic_str` 均改走 handler；`atexit(tphp_mem_report)` 统计链不再经由 `exit` 触发，宿主如需统计改在 handler 内调用 `tphp_mem_report()`（导出说明写清）。
- `tphp_panic_str` 同款处理（String 消息版 panic 也走 handler；`tphp_err_uncaught` 委托 panic_str 自动覆盖）。

**验收（DoD）**：
- [ ] 默认行为逐字节不变（含 panic 文案 `panic: <msg>`、退出码 1）。
- [ ] 注入 handler 的测试用例：panic 后宿主状态正确（新增 `expect-panic-hook` 测试轨道或 C 侧单测）。
- [ ] 规范 15 章补一句"宿主环境可经 `TPHP_PANIC_HANDLER` 接管 panic"。

**工作量**：0.5 天。

### 2.3 单线程变体 `TPHP_NO_TLS`（并发设施可关）

**现状**：`TPHP_TLS` 三分支 + `tphp_atomic_add32` 多分支 + `pthread_key`；非原子兜底分支注释已明示仅单线程安全。

**改造**：

1. 定义 `TPHP_NO_TLS` 时：错误通道、递归深度等 TLS 状态退化为普通全局变量；`tphp_atomic_add32` 走朴素 `*p += v`（单线程下正确，且不再需要 pthread）。
2. 该变体**不引入 `pthread.h`**，产物可无 pthread 链接——这是 RTOS/裸机工具链的硬要求。
3. 编译器侧配套：`Cc` 支持目标级注入 `-DTPHP_NO_TLS`（与 `--cflag` 透传并存；文档写明"多线程 Http 库不可用于该变体"）。

**验收（DoD）**：
- [ ] 单线程变体全量用例通过（普通 Linux + 交叉 arm64）。
- [ ] 多线程路径（Http 相关用例）回归不受影响。
- [ ] `doc/guide/memory.md` 注明：非原子兜底仅限 `TPHP_NO_TLS`（原"exotic 编译器"口径收敛）。

**工作量**：0.5–1 天。

### 2.4 M1 汇总

| 项 | 交付物 | 工作量 |
| ---- | ---- | ---- |
| 2.1 | 分配宏 + 8 分配点/全部释放点收敛 + 注入测试轨道 | 0.5–1 天 |
| 2.2 | panic 宏 + 文档 | 0.5 天 |
| 2.3 | `TPHP_NO_TLS` 单线程变体 + Cc 配套 | 0.5–1 天 |
| 合计 | runtime freestanding-friendly | **约 2–3 天** |

---

## 3. M2（阶段二）：freestanding runtime 变体与 RTOS 集成

前置：M1 全部落地。

### 3.1 freestanding 变体（`prelude_freestanding.h`）

- **独立头而非分支堆叠**：新建 `runtime/prelude_freestanding.h`，免 stdio/stdlib（`memcpy/memset` 等自供），panic 走 `TPHP_PANIC_HANDLER`；主 `prelude.h` 保持现状不动，避免平台分支把主头复杂化。
- builtin 依赖裁剪：盘点 `tphp_builtin.h` 对 `snprintf/printf` 的依赖（数值/字符串格式化 builtin），改内部实现或标注该变体可用子集。
- Gen 侧新增目标：`-os freestanding`（配合 `-arch armv7/arm` 等按需）；`Cc` 对接 `arm-none-eabi-gcc` 纯 C 语言标准（无 OS 头）。
- lib 层：`lib/Os`、`lib/Http` 在该变体下不可用（extern libc / pthread），文档列明可用 lib 子集（Json 基于 yyjson，其 C 源码 freestanding 兼容性需单独评估）。

**验收（DoD）**：hello + 纯计算用例在 freestanding 变体下生成、编译、运行通过（QEMU）。

**工作量**：3–5 天。

### 3.2 宿主集成约定（FreeRTOS 为例，写进文档供移植复用）

| 事项 | 约定 |
| ---- | ---- |
| 堆 | FreeRTOS `heap_4` 或 newlib arena 接入 `TPHP_ALLOC/TPHP_FREE`；池大小按 `--mem-stats` 实测峰值 × 余量 |
| 任务 | TinyPHP 代码运行在单任务上下文；如多任务调用，需宿主侧串行化（runtime 未做多核 RTOS 声明） |
| panic | `TPHP_PANIC_HANDLER` 内记日志 → 复位/喂狗；**不得返回** |
| 栈 | 任务栈深度按 `--mem-stats` 递归深度上限与最大局部占用评估；递归上限字段已有 per-thread 跟踪 |
| 交付形态 | A：`--no-main` 只出 C，宿主 `tp_main()` 拉起；B：`-shared` + `#[export]` 出 `.a/.o` 供固件链接（现有能力，规范 18 章） |
| 工具链 | `arm-none-eabi-gcc`；链接脚本/启动代码由宿主工程提供 |

**工作量**：2–3 天（含一个 FreeRTOS 参考工程）。

### 3.3 QEMU 冒烟进 CI

- `tests/embedded/`：最小用例集（hello、panic-hook、分配器注入计数）。
- CI 增轨道：`qemu-system-arm` 跑 FreeRTOS POSIX 移植或 armvirt；产物只验可运行 + 输出匹配，不追求外设覆盖。
- 矩阵扩展现有 `test.yml`：`embedded-qemu` 独立 job，失败不阻塞主矩阵（初期标记 allow-fail，稳定后转门禁）。

**工作量**：2–3 天。

### 3.4 体积预算实测（数据驱动，不拍脑袋）

- 采集 baseline：最小集（hello）与 Os/Json 子集的 `.text+.rodata+.data` 体积、RSS 峰值；随版本跟踪记录进本文档。
- 参照系（公开常识数据，仅作量级参照）：Lua 解释器核心百 KB 量级；TinyPHP 为 AOT + RC，体积大概率高于此——flash 预算紧的目标提前掂量，不冒进承诺。

### 3.5 M2 汇总

交付：freestanding 头 + Gen freestanding 目标 + FreeRTOS 参考工程 + QEMU CI 轨道 + 体积 baseline。**约 1.5–2 周**。

---

## 4. M3（阶段三）：裸机 MCU（远期，独立立项评估）

前置：M1 + M2 完成。差距为硬性，暂不排期，仅记录方案方向：

1. **无堆分配模型**：BSS 静态池 + 水位线分配器（`TPHP_ALLOC` 注入即位）；**碎片化**是 RC 长驻的真正风险，需评估段式池/尺寸分级池——这是本阶段的核心设计题，不解决不上裸机。
2. 启动代码与链接脚本约定：`.text/.data/.bss` 布局、向量表、堆池段（`TPHP_HEAP_SECTION`）。
3. 调试：semihosting / RTT 输出对接 panic 与 println。
4. **硬限制（对外口径）**：
   - ISR 上下文禁止进入 TinyPHP 代码（RC 非重入、有锁路径）；
   - hard real-time 不承诺；
   - 堆耗尽 = panic，无 GC 兜底。
5. 工作量：数周级，需实测数据支撑后另立 RFC。

---

## 5. 测试与 CI 扩展总表

| 轨道 | 内容 | 阶段 |
| ---- | ---- | ---- |
| 现有 158 用例 | 三宏默认值下全绿（回归基线） | M1 |
| 分配器注入轨道 | 计数池 + 配平断言 | M1 |
| panic-hook 轨道 | 注入 handler 的宿主测试 | M1 |
| 单线程变体轨道 | `TPHP_NO_TLS` 全量回归 | M1 |
| embedded-qemu | freestanding 最小集冒烟 | M2 |
| 体积跟踪 | baseline 随版本记录 | M2 起持续 |

---

## 6. 里程碑与工作量汇总

| 里程碑 | 内容 | 工作量 | 完成定义（DoD） |
| ---- | ---- | ---- | ---- |
| M1 | 三宏改造，runtime freestanding-friendly | 2–3 天 | 默认行为零差异 + 注入轨道全绿 + 文档 |
| M2 | freestanding 变体 + FreeRTOS 参考工程 + QEMU CI | 1.5–2 周 | QEMU 冒烟绿 + 体积 baseline 建立 |
| M3 | 裸机 MCU | 数周（另立 RFC） | 碎片化方案有数据支撑的立项评审通过 |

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
