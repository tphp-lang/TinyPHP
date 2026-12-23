# Threads

线程与同步标准库（`lib/Threads/`，安装库——`use Threads\Mutex;` 等按命名空间激活）。

> **状态：设计定案 v2.1；P0 + P1 + P2 + P3 线程池已实现**（2026-12-23，tcc/gcc/clang-win 三轨全绿，
> 200 线程压测 + TSan 轨道入 CI；P1 五构件、P2 Channel/返回值通道/env 任务回收、
> P3 ThreadPool（含 submit 字面量 env 任务化 + 有界背压）各随用例进 run.php 全量；
> P3 余命名与 RTOS 后端不预设计）。
> v1 被否的点：C 辅助当架构中心（`threads_impl.h` 大而全）、WaitGroup/Once 这类
> 纯组合也沉进 C、缺 Go/Rust 的 `WaitGroup`/`scope`、API 面贪多。
> v2 原则：**语义层全写 TP，C 只留「平台不同名 + 原子」那一刀**。
>
> **v2.1 修订**（对照 Rust / Go / V / Zig / C++ / Swift 六语评审，V/Zig 事实
> 联网核实 2026-12）：
> ① 新增 **内存安全模型**（§8，三层：原子 RC / 库模式互斥 / Sendable 类比 RFC）——
>   v2 只说「共享要加锁」，没说清**什么已安全、什么需防护、谁来兜底**；
> ② 新增 **退出与 panic 语义**（§9）——main 返回时有活线程、线程内 panic，
>   v2 完全未定，这两处是实现期必然撞上的决策点；
> ③ 修正 V 事实：`spawn` 是 **OS 线程（1:1）**，`go` 才是 V runtime 轻量线程；
> ④ 吸收 Zig `timedWait` 超时等待与 `ResetEvent` → `Event`；
> ⑤ `AtomicBool` 进 P0（协作取消标配，C++ `stop_token` 同思想的轻量版）；
> ⑥ 具名 Channel 给出 API 骨架（§10.1）；spawn env 进程期存活的累积限制写明（§7.1）；
> ⑦ 测试计划补 TSan 轨道（§12）；freestanding 留 RTOS 后端口子（§5.1）。

## 0. 设计原则

| # | 原则 | 来源 | 落到本库 |
| --- | --- | --- | --- |
| 1 | **TP 优先**：能写 `.tp` 就不写 C | 语言立场 | WaitGroup / Once / Semaphore / scope / Event 全是 TP |
| 2 | **C 只在不得不或显著更快** | 用户约束 | 仅 9 类调用进桥（见 §4）；每条附理由 |
| 3 | **API 小而稳** | Go `sync` | P0 只有 5 个名字：`spawn` / `Mutex` / `WaitGroup` / `AtomicInt` / `AtomicBool` |
| 4 | **安全路径是主路径** | Rust `Mutex::lock()`→Guard | `Mutex::with(fn)` 为主，`lock/unlock` 是底层出口 |
| 5 | **显式收尾，不假装 RAII** | Zig | `release()`/`join()` 语义清楚；不发明假析构 |
| 6 | **错误走 TP 通道** | TP | `!` 返回 + `or{}`，不引入 Result/exception |
| 7 | **无类型擦除** | AOT 约束 | 不做泛型 Channel / 装箱 `any` |
| 8 | **共享显式化** | §8 三层模型 | 引用共享合法（原子 RC 兜底），写共享必须过锁/原子；引用捕获跨线程禁止 |

## 1. 为什么要这个库

runtime 已按多线程宿主设计（TLS 错误通道、原子 RC、闭包登记并发安全、
Http 工作线程实测 200 并发零串扰）。缺的是**用户可用的同步原语**——
`doc/modules/Http.md` 明确写着共享可变状态是数据竞争，因为「TPHP 无锁原语」。

## 2. 多维语言对比（2026-12 核实）

### 2.1 横向矩阵

| 维度 | Go | Rust | V | Zig | C/C++ | Swift | **TP 本库** |
| --- | --- | --- | --- | --- | --- | --- | --- |
| 调度 | M:N goroutine | 1:1 | 1:1（`spawn`）/ M:N（`go`） | 1:1 | 1:1 | 1:1 | **1:1**（OS 线程，协程另立） |
| 创建 | `go f()` 闭包引用捕获 | `spawn` 需 `'static`；scoped 借用栈 | `spawn f(args)` 参数值传 | `spawn(cfg, fn, args)` args 拷贝 | `std::thread` 拷贝/移动 | Thread / Task | **spawn 闭包**（Callable 双字，已验证） |
| 共享内存 | GC 兜底 | 所有权编译期 | `shared` 对象（隐藏 mutex + `lock`/`rlock`）；普通引用共享**无保护**（文档明示 up to you） | 裸共享 + 手动同步 | 裸共享 + atomic/memory_order | ARC 原子 RC + Sendable/actor | **原子 RC 兜底（现成）+ 库模式互斥 + Sendable 类比 RFC** |
| 通信 | channel 一等 + `select` | mpsc channel | `chan` + `or{}` + `select` | 无（自搭） | 无标准 queue | actor 邮箱 / AsyncStream | **具名 Channel**（§10.1，P2） |
| 同步 | `sync` 包小而够 | Mutex→Guard RAII | `sync` 模块 | Mutex/Condition/RwLock/Semaphore/WaitGroup/**ResetEvent** | std::mutex + cv | 锁 + actor 隔离 | **Mutex::with 主路径 + WaitGroup + Atomic** |
| 竞态防线 | `-race`（TSan） | 编译器（Send/Sync） | `-race`（TSan） | 无内置 | TSan（外部工具） | Swift 6 strict concurrency 编译期 | **TSan 轨道**（§12）+ L3 RFC |
| 取消 | context 协作 | 无内置（flag 协作） | 无 | 无 | jthread `stop_token` 协作 | Task 取消协作 | **AtomicBool 协作**（P0） |
| 退出 | main 返回杀全部 goroutine | main 返回杀 detached 外全部 | 丢弃 handle = detach | 必须 join 或 detach（文档明示） | 析构未 join → terminate | 进程退出 | **活线程未 join/detach → panic**（§9，显式哲学） |

### 2.2 吸收什么、不吸收什么

| 语言 | 吸收 | 不吸收 | 原因 |
| --- | --- | --- | --- |
| **Go** | `spawn` 一行起任务；`WaitGroup`；`Mutex` 小而够用；错误即值；`-race` 文化 | goroutine 调度器、泛型 channel、`select` | 要运行时；TP 无泛型 |
| **Rust** | `thread::scope`（出作用域自动 join）；`join` 传播失败；锁的「主 API 返回守卫」→ `with`；AtomicBool | `Send`/`Sync` 类型系统（→ §8 L3 RFC）、`Arc` 语法糖 | 需语言特性，非库能做 |
| **V** | `spawn` 的轻量感；`lock x { }` 块语义 → `with(fn)`；chan 的 `or{}` 接收语义 → `recv(): ?T`；`-race` = TSan 轨道 | `shared` 关键字（编译器特性）、`go` 轻量线程 | 编译器/运行时特性 |
| **Zig** | 显式 `release`/`join`；无隐藏分配；**`timedWait` 超时等待标配**；**ResetEvent → `Event`** | error union（TP 已有 `error()`）、futex 自组锁 | 自组锁 bug 面大 |
| **C++** | jthread 的协作取消**思想** → AtomicBool 配方；timed wait | 裸共享无防线、terminate 隐式杀 | TP 要可预测的退出语义 |
| **Swift** | **原子 ARC = runtime 同款**（佐证 L1 路线）；Sendable/strict concurrency = §8 L3 蓝图 | actor 运行时（另一调度体系） | 模型同源，演进路可循 |
| **TP** | `error()`/`or{}`、`Callable` 带捕获、槽表、strict AOT | — | 本库母语 |

> V 事实修正（对照 v2）：`spawn` 起的是 **OS 线程**（文档原文 "runs foo()
> concurrently in a different thread"），`go` 才是 V runtime 的 M:N 轻量线程；
> 且 V 文档明示**普通引用跨线程共享无保护**（"a reference passed to several
> threads is up to you"）——与本库 §8 的分层立场一致，V 的 `shared` 只是
> 编译器给特定变量塞了隐藏锁，TP 用「Mutex::with 主路径」达到同等效果。

## 3. 分层架构

```
┌──────────────────────────────────────────────┐
│  TP 语义层（纯 .tp，本库的主体）                  │
│    spawn / scope / WaitGroup / Once /          │
│    Semaphore / Mutex::with / Event /           │
│    具名 Channel / 错误传播                       │
├──────────────────────────────────────────────┤
│  TP 实体层（类，句柄只持 i64 槽 id）              │
│    Thread / Mutex / AtomicInt / AtomicBool     │
│    CondVar                                     │
├──────────────────────────────────────────────┤
│  薄 C 内核 bridge.c（唯一 C 文件，§4）            │
│    spawn/join · mutex · cond(+timed) · atomic  │
│    · 槽表 · 活线程计数 · trampoline             │
│    平台分叉只在这一层（pthread ↔ Win32）          │
├──────────────────────────────────────────────┤
│  平台 API：pthread_* / _beginthreadex / ...     │
└──────────────────────────────────────────────┘
```

**对比 v1**：v1 把 `threads_impl.h` 当地基，三十来个 `threads_*` 原语从槽表到原子到
错误缓冲全是 C；v2 的 C 只做**平台名字对不上的那几个调用**，其余语义（等待组、
作用域汇合、信号量、一次初始化、一次性事件）都是几十行 TP。

## 4. C 内核边界（允许进 C 的清单，逐条理由）

规范 18 章两条硬约束决定了**平台分叉必须落在 C**：

1. 函数体只能引用两平台**同名**的 C 符号；
2. `#if` 块内只允许预处理指令与 `extern fn`，**不能放 TPHP 声明**
   （无法写 `#if windows { function lock() ... } #else { ... }`）。

于是 `EnterCriticalSection` ↔ `pthread_mutex_lock` 这类**不同名**调用，
只能经同名 C 包装——这是「不得不使用」。

| 能力 | 进 C？ | 理由 |
| --- | --- | --- |
| 线程 create/join/detach/alive | ✅ | 不得不：`pthread_*` ↔ `_beginthreadex`/`WaitForSingleObject` 无同名交集 |
| Mutex | ✅ | 不得不：同上 |
| CondVar（含 **timedWait**） | ✅ | 不得不：`pthread_cond_wait/timedwait` ↔ `SleepConditionVariableCS` 无同名交集；超时等待是 §6.6 刚需（Zig `timedWait`、C++ `wait_for` 同款） |
| AtomicInt / AtomicBool 的 load/store/add/swap/cas | ✅ | 性能：单指令原子 vs 互斥三步，争用下差 1–2 个数量级（Http 计数器是真实场景） |
| 句柄槽表 + 活线程计数 | ✅ | 不得不：18 章 §6 禁止借出指针存属性，句柄只能活 C 侧（与 `Db` 同款）；活线程计数供 §9 退出语义检查 |
| 线程入口 trampoline | ✅ | 不得不：`fn(env)` 调用约定要有人调；TLS 初始化、错误收割要贴在线程收尾 |
| WaitGroup | ❌ 纯 TP | Mutex+CondVar+计数，可组合 |
| Once / Semaphore / Event | ❌ 纯 TP | 同上（Event = Mutex+CondVar+state，Zig ResetEvent 同构） |
| `Thread::scope` 注册表 | ❌ 纯 TP | Mutex+数组 |
| `Mutex::with` | ❌ 纯 TP | 语义糖 |
| Channel | ❌ 纯 TP | §10.1：Mutex+CondVar+环形数组 |

**形态**：一个 `bridge.c` + `bridge.h`（仿 `lib/Http/http_opt.c` 的「单 C 岛」，
`.o` 走既有源旁缓存），**不是** `threads_impl.h` 那种散进每个生成 TU 的 static 头。
`c.tp` 只有 `#flag "bridge.c"` / `#include "Threads/bridge.h"` / `#if` 链接旗标。

预估 220 行 C 以内。超过就说明 TP 侧漏了。

**Win32 实现注记**（实现期照做，避免踩坑）：
- 线程用 **`_beginthreadex`** 不用 `CreateThread`——后者与 CRT 的 `errno`/
  多字节 locale 冲突（CRT 文档明示）；
- Mutex 用 **`CRITICAL_SECTION`**（用户态自旋回退，微秒级）不用 `CreateMutex`
  （内核对象，一次锁定一次内核切换）；
- Atomic 底层 `Interlocked*` 系列；**AtomicBool 以 32 位原子承载（值域 0/1）**，
  避开 1 字节 `InterlockedExchange8` 的对齐坑；
- 64 位原子在 x86_64/arm64 宿主全部原生指令（32 位目标不在宿主平台范围）；
- `SleepConditionVariableCS` 需 Vista+（项目基线远高于此）。

## 5. 目录格式

对齐 `lib/Os`（`c.tp` 只放 extern 面、自由函数与实体类分文件）与
`lib/Http`（单 C 岛 + `#flag "x.c"`）：

```
lib/Threads/
  c.tp              # namespace Threads; #flag/#include/#if/extern —— 零 TPHP 逻辑
  bridge.c          # 唯一 C：槽表 + thread/mutex/cond/atomic + trampoline
  bridge.h          # 原型（仅此一份）
  threads.tp        # 自由函数：spawn() / scope() / currentId()（Os 的 os.tp 同位）
  Thread.tp         # class Thread：join / detach / isAlive / release
  Mutex.tp          # class Mutex：with（主）/ lock / unlock / tryLock / release
  WaitGroup.tp      # class WaitGroup —— 纯 TP
  AtomicInt.tp      # class AtomicInt
  AtomicBool.tp     # class AtomicBool（协作取消，P0）
  CondVar.tp        # class CondVar（P0 作内部构件，P1 对外稳定）
  # ── P1（已实现） ──
  RwLock.tp / Once.tp / Semaphore.tp / Event.tp
  # ── P2（已实现） ──
  IntChan.tp / StrChan.tp / IntTask.tp / StrTask.tp
  # ── P3（线程池已实现；命名/RTOS 不预设计） ──
  ThreadPool.tp
```

约定：

- **一个实体类一个文件**，文件名 = 类名；
- **自由函数进 `threads.tp`**（与 `Os\readFile` 等同款）；
- **命名空间 = 目录名**：`use Threads\Mutex; use function Threads\spawn;`
- 链接旗标按目标走 `#flag windows -lkernel32` / `#flag linux -pthread` 等，
  不引第三方线程库（不用 winpthreads、libuv）；
- `TPHP_NO_TLS` / freestanding 下 **`use Threads\...` 编译错**（多线程与单进入冲突）。

### 5.1 freestanding 口子（远景）

`TPHP_NO_TLS` 单进入场景维持编译错；但 M2 RTOS（FreeRTOS）上**多任务是嵌入式
常态**，一刀禁死不合嵌入式定位。远景 P3：**RTOS 后端**——`bridge.c` 增
`#if TPHP_RTOS` 分支，pthread 层走 ESP-IDF 等提供的 pthread shim，或直映射
`xTaskCreate`/任务通知；TLS 走 FreeRTOS 的 thread-local storage pointer。
本库 P0–P2 不覆盖，实现前另立小节定案（内存池配 M3 裸机分配器的约束要一并核）。

## 6. API 定案

### 6.1 `spawn` / `scope`（threads.tp）——Go 的简洁 + Rust 的作用域

```php
use function Threads\spawn;
use Threads\Thread;

function worker(int $id): void {
    println("job " + strval($id));
}

function main(): void {
    // 带捕获闭包（Callable 双字过桥，§7）；返回实体以便 join
    $t = spawn(function () use ($id): void {
        worker($id);
    }) or { error(ERR); };
    $t->join() or { println("failed: " + ERR); };
}
```

| 函数 | 签名 | 语义 |
| --- | --- | --- |
| `spawn(fn (): void $work)` | `!Thread` | 起线程跑 `$work`（**可带捕获**）；系统失败 → error |
| `scope(fn (): void $body)` | `void` | 跑 `$body`；其内 `spawn` 的线程**在返回前全部 join**（含 body error 路径——body 与主线程同规则）。**P0 实现注记**：签名是 `void` 非 `!void`——`fn` 类型不支持 `!void`（实测 2026-12-23）；子线程错误重放同限制，见 §6.2 注记 |
| `currentId()` | `i64` | 诊断用线程 id（非 OS tid） |

`scope` 是本库的安全主路径（Rust `thread::scope` 同款）：

```php
use function Threads\scope;

function main(): void {
    scope(function (): void {
        spawn(fn () => a()) or { error(ERR); };
        spawn(fn () => b()) or { error(ERR); };
        // 此处返回前两个都已 join——忘 join 这类错误不可能发生
    }) or { println("scope: " + ERR); };
}
```

实现是纯 TP：静态 `Thread[]` 注册表 + `Mutex`；`spawn` 见 scope 栈非空则登记。
不依赖语言 `defer`。

**scope 语义细化（v2.1）**：

- **错误路径不悬空**：`$body` 内 `error()` → 先 join 全部子线程（等待收尾；
  其间收割的子线程错误**丢弃**），再传播 body 的错误——清理路径同样汇合；
- **嵌套 scope**：spawn 登记**最内层** scope 的注册表（scope 栈顶）；
- scope 栈是静态 `Mutex` 保护的结构，spawn 一次 O(1) 登记。

### 6.2 `Thread`（Thread.tp）——实体层

| 成员 | 签名 | 语义 |
| --- | --- | --- |
| `join()` | `!void` | 等待；幂等。**P0 实现注记**：无错误重放——`fn (): !void` 不可声明（实测），线程体错误与主线程同规则（未 `or{}` 即 panic，§9.3/§9.4 修订）；语言支持 `fn !void` 后可演进为重放 |
| `detach()` | `!void` | 转分离（守护任务语义，§9）；已 join → error |
| `isAlive()` | `!bool` | join/detach 后恒 false |
| `id()` | `i64` | 任务 id |
| `release()` | `void` | 清任务登记；须在 join/detach 后（否则泄漏登记）。幂等 |

`join()` 传播错误（对齐 Rust `handle.join() -> Result`，落在 TP 通道上）：

```php
$t = spawn(function () use ($p): void {
    Os\readFile($p) or { error(ERR); };
}) or { error(ERR); };

$t->join() or { println("worker died: " + ERR); };
```

### 6.3 `Mutex`（Mutex.tp）——主 API 是 `with`

非递归（递归锁藏 bug；**同线程重入 = 死锁挂起**——`with` 内再 `with` 同一把锁
就是典型，文档明示）。假性唤醒（spurious wakeup）真实存在（Zig/PThread 文档
均警示）：**条件等待一律 `while (谓词) { $cv->wait($m); }`**，示例代码必须示范。

| 成员 | 签名 | 语义 |
| --- | --- | --- |
| `__construct()` | — | 创建 |
| **`with(fn (): void $body)`** | `!void` | **主路径**：持锁调 `$body`，**任何出口（含 body 内 `error()`）都放锁** |
| `lock()` | `!void` | 底层；已释放 → error |
| `unlock()` | `!void` | 底层 |
| `tryLock()` | `!bool` | 非阻塞 |
| `release()` | `void` | 毁锁清槽；幂等 |

```php
use Threads\Mutex;

class Counter {
    public static Mutex $m;
    public static int $n = 0;
}

// 多线程里：
Counter::$m->with(function (): void {
    Counter::$n = Counter::$n + 1;
}) or { error(ERR); };
```

`lock`/`unlock` 留给需要「锁跨越多个语句/跨函数」的高级场景；
文档明示：**能用 `with` 就别用 lock/unlock**。

### 6.4 `WaitGroup`（WaitGroup.tp）——Go 原样，纯 TP

```php
use Threads\WaitGroup;
use function Threads\spawn;

$wg = new WaitGroup();
$wg->add(3);
for (0..2 as $i) {
    spawn(function () use ($wg, $i): void {
        work($i);
        $wg->done();
    }) or { error(ERR); };
}
$wg->wait() or { error(ERR); };
```

| 成员 | 签名 | 语义 |
| --- | --- | --- |
| `add(int $n)` | `!void` | 计数 `+= n`。**P0 实现注记**：下穿/负数 = Go 同款未定义（不加检测分支，复用场景合法） |
| `done()` | `!void` | `add(-1)` |
| `wait()` | `!void` | 阻塞至计数归零 |

实现：`Mutex` + `CondVar` + `int`，~30 行 TP。计数归零后可复用（新一轮 `add`）。

### 6.5 `AtomicInt` / `AtomicBool`——真原子（P0）

**AtomicInt**：

| 成员 | 签名 | 语义 |
| --- | --- | --- |
| `__construct(i64 $init = 0)` | — | 创建 |
| `load()` / `store(i64)` | `i64` / `void` | 原子读写 |
| `add(i64 $d)` | `i64` | 原子 `+=`，返回**新值** |
| `inc()` / `dec()` | `i64` | `add(±1)` |
| `swap(i64 $v)` | `i64` | 原子交换，返回**旧值**（exchange） |
| `cas(i64 $expect, i64 $v)` | `bool` | **真比较交换**：仅当前值 `== expect` 才写 `$v`（CAS 循环安全；expect 入桥，硬件级 cmpxchg） |
| `release()` | `void` | 清槽；幂等 |

**AtomicBool**（v2.1 新增进 P0；协作取消的标配——C++ `stop_token`、Rust
`AtomicBool` flag、V/Zig 同款场景）：

| 成员 | 签名 | 语义 |
| --- | --- | --- |
| `__construct(bool $init = false)` | — | 创建（C 侧 32 位原子承载，值域 0/1，§4 注记） |
| `load()` / `store(bool)` | `bool` / `void` | 原子读写 |
| `swap(bool $v)` | `bool` | 原子交换，返回旧值 |
| `cas(bool $expect, bool $v)` | `bool` | 比较交换 |
| `release()` | `void` | 清槽；幂等 |

取消配方（文档示例，替代被否的强杀，§10）：

```php
class Job {
    public static Threads\AtomicBool $done;
}

// 工作线程：循环内查标志，协作退出
spawn(function () use ($job): void {
    while (!Job::$done->load()) {
        step($job);
    }
}) or { error(ERR); };

// 发起方：
Job::$done->store(true);
$t->join() or { error(ERR); };
```

HTTP 计数器从「近似值」变精确：

```php
class Hits {
    public static Threads\AtomicInt $count;
}
// 处理器里：Hits::$count->inc();
```

### 6.6 `CondVar`（CondVar.tp）——构件，不是入门 API

| 成员 | 签名 | 语义 |
| --- | --- | --- |
| `wait(Mutex $m)` | `!void` | 原子放锁等待，唤醒后重新持锁；须已持有 `$m`。**P0 实现形态**：入口在 `Mutex::waitFor($cv)`（锁持有方调用，语义同左） |
| **`timedWait(Mutex $m, int $ms)`** | `!bool` | 同上 + 超时；`false` = 超时（Zig `timedWait`/C++ `wait_for` 同款；生产者-消费者与超时守卫刚需，v2.1 增）**——P1 已实现**（入口 `CondVar::timedWait`，过桥 `threads_cond_timedwait`；超时按单次等待计） |
| `signal()` / `broadcast()` | `void` | 唤醒 ≥1 / 全部 |
| `release()` | `void` | 幂等 |

给自建队列/条件等待用（WaitGroup/Semaphore/Event 内部也用）。
入门路径是 `with` + `WaitGroup`，文档不把 CondVar 放示例区最前。

### 6.7 `Event`（Event.tp，P1 已实现）——一次性事件（Zig ResetEvent 同构，纯 TP）

比 CondVar 好用的「完成信号」：一次设值、多方等待、可复位。

| 成员 | 签名 | 语义 |
| --- | --- | --- |
| `set()` | `void` | 置位并唤醒全部等待者 |
| `wait()` | `!void` | 阻塞至置位（先查后等免锁快路径） |
| `timedWait(int $ms)` | `!bool` | 超时返回 `false`（超时前复查一次置位，避免假超时） |
| `reset()` | `void` | 复位 |
| `release()` | `void` | 幂等毁清 |

实现：`Mutex` + `CondVar` + `AtomicInt state`——**state 走原子**是免锁快路径的
前提（无锁读与 `set` 的写并发，普通字段即 data race，TSan 必抓）。

### 6.8 `RwLock`（RwLock.tp，P1）——读写锁（纯 TP）

读多写少场景的读者/写者互斥；**写者优先防饿**（写者等待期间新读者让路，
Go `sync.RWMutex` 的 writerPending 同思想）。

| 成员 | 签名 | 语义 |
| --- | --- | --- |
| `withRead(fn (): void $body)` | `void` | **主路径**：持读锁跑 body，出口放锁 |
| `withWrite(fn (): void $body)` | `void` | **主路径**：持写锁（独占）跑 body，出口放锁 |
| `readLock()` / `readUnlock()` | `void` | 低层：阻塞取读锁 / 放（最后读者唤醒写者） |
| `writeLock()` / `writeUnlock()` | `void` | 低层：阻塞取写锁（独占）/ 放（唤醒全部） |
| `release()` | `void` | 幂等毁清（要求无竞争方） |

实现：自持 `Mutex` + `CondVar` + 读者计数 + 写者/写等待标志；body 契约
`fn (): void`（同 `Mutex::with`）；谓词循环由本类负责（假性唤醒）。

### 6.9 `Once`（Once.tp，P1）——一次性初始化（Go `sync.Once` 同语义，纯 TP）

首调执行 body，其余调用**等到执行完成后**直接返回（幂等）。方法名 `run`
对应 Go 的 `Do`（`do` 是语言关键字不可作方法名）。

| 成员 | 签名 | 语义 |
| --- | --- | --- |
| `run(fn (): void $body)` | `void` | 首调执行；并发调用等待完成；后续调用直接返回 |
| `isDone()` | `bool` | 是否已执行（诊断级） |
| `release()` | `void` | 幂等毁清 |

实现：`Mutex` + `CondVar` + running/done 双标志——**占位在锁外、完成回锁内置位
并 broadcast**（执行期间的并发调用进谓词等待）。**同实例递归 `run` = 死锁**
（调用方契约，Go 同款）。

### 6.10 `Semaphore`（Semaphore.tp，P1）——计数信号量（POSIX sem 同语义，纯 TP）

| 成员 | 签名 | 语义 |
| --- | --- | --- |
| `__construct(int $permits)` | | 初始许可数（≤0 = 初始即阻塞，靠 release 放行） |
| `acquire()` | `void` | 阻塞取许可（拿到即减一） |
| `tryAcquire()` | `bool` | 非阻塞尝试；true = 拿到 |
| `release(int $n = 1)` | `void` | 归还 n 个许可并唤醒等待者 |
| `close()` | `void` | 幂等毁清（要求无等待者） |

**命名警示**：`release($n)` 是**归还许可**（`sem_post` 同款）——与
`Mutex.release`/`CondVar.release`（毁清槽）语义不同；本类毁清叫 `close()`。

### 6.11 `ThreadPool`（ThreadPool.tp，P3 已实现）——线程池

固定 N 工人常驻 + 任务队列（Go worker pool / Java ExecutorService 同位）。

| 成员 | 签名 | 语义 |
| --- | --- | --- |
| `__construct(int $workers, int $queueCap = 0)` | | 起 N 个工作线程（≥1）+ 任务队列；`queueCap <= 0` = 无界、`> 0` = 队列容量（满时 submit 阻塞，背压）；创建失败 C 侧 panic（构造器不能 `!T`，15 章） |
| `submit(fn (): void $task)` | `!void` | 提交任务：无界立即返回；**有界且队列满 → 阻塞至工人出队**（停收唤醒 → 拒收 error）。字面量闭包 env 任务专属（worker 收尾回收，§7.1）；已 shutdown → error |
| `shutdown()` | `!void` | 停止接收 + **等已提交任务全部完成** + 工人退出；幂等、阻塞至完成（同时广播唤醒被背压阻塞的 submit） |
| `waitIdle()` | `void` | 阻塞至队列与运行中任务全清（诊断/同步；不停止接收） |
| `activeCount()` | `i64` | 诊断：队列中 + 运行中任务数 |
| `release()` | `void` | 销毁（未 shutdown 则内部先停收——工人不悬空）；幂等 |

实现与限制：

- **队列与工人全在 C**（bridge pool 段）——**fn 类型不能作字段**（`$this->f()`
  被解析为方法调用）**也不能作数组元素**（`fn[]` 元素类型非法，实测），
  TPHP 层存不了闭包队列：此下沉是**语言边界所迫**，非平台分叉（与 Mutex 的
  性质不同）。TPHP 侧是薄封装；
- 任务契约与 `spawn` 相同：`fn (): void`、错误与主线程同规则（未 `or{}` 即
  panic）、任务内不得逃逸其入口闭包（§7.1 env 生命周期）；
- **忘记 shutdown**：池计入退出检查（§9.1）——main 返回时 panic 提示；
- **submit 字面量闭包 env 任务专属 ✅**（P3 收口）：Gen 置标接入方法调用形态
  （`Threads\ThreadPool::submit` + 首参字面量 → `tphp_env_alloc_task`，worker
  收尾 `tphp_env_on_task_exit` 回收；拒收路径 C 侧同步释放）——高频短命池任务
  不再累积到进程退出，与 §7.1 P2 旁路同机制；
- **有界背压 ✅**（P3 收口）：`queueCap > 0` 时队列满 → submit 阻塞于 `qNotFull`，
  工人出队 signal、shutdown/destroy 广播唤醒（见 shutting 拒收 error）；阻塞中的
  submit 不计入 pending（未入队），shutdown 等待不受影响；
- 结果返回用 `spawnInt`/`spawnStr` 或 `Channel` 组合（池不带返回值通道）。

## 7. 带捕获闭包作线程入口（已验证，零编译器改动）

闭包值是 `Callable { void *fn; void *env; }`，调用约定 `fn(env)`。
18 章禁 `fn` 进 extern 签名，但**取地址通路是开的**：

```php
function spawn(fn (): void $work): !Thread {
    // &$work → Callable* → voidptr；C 立即 memcpy 双字进任务槽（借用随调用结束）
    return C_threads_spawn(&$work);
}
```

实测（2026-12-21）：`&$fnVar` 得 `Callable*`，过 `voidptr` 形参，C 侧拷贝 `{fn,env}`
后再调 `((void(*)(void*))fn)(env)`，带捕获数据完好。

env 走 `tphp_env_alloc`（dtor 管捕获堆值的 RC）——线程稍后跑安全。
零捕获闭包是同一通路的退化（env=NULL），**不必**另开 API。

### 7.1 env 生命周期与累积限制（v2.1 写明）

事实（`doc/guide/closure.md` §5 / `runtime/tphp_callable.h` 核实）：
闭包 env 创建时登记全局链表，**随进程退出统一回收**（`atexit
tphp_env_free_all`）——`join()` **不**回收捕获 env。

- **短命程序零感知**：`--mem-stats` 统计晚于 env 回收（prelude.h 注记），
  `leaks=0` 含 env 回收——测试不炸；
- **常驻服务是真实限制**：每任务一 `spawn` → 每任务的 env + 捕获堆值存活到
  进程退出 → 长时间运行累积增长；
- **P0 契约**：文档明示 + 配方——常驻循环任务写成**单 spawn 内 `while` 循环**
  （一次 env 服务整个生命周期），而非每轮循环一 spawn；
- **P2 改进 ✅ 已落地**（2026-12-23）：**任务专属 env 旁路**——`spawn` /
  `spawnInt` / `spawnStr` **直传闭包字面量**的 env 走 `tphp_env_alloc_task`
  （不入全局链，块标 `taskOwned`），trampoline 尾部 `tphp_env_on_task_exit`
  按 env 反查释放（dtor 存块内，免任务槽挂指针、免摘链）。
  - **覆盖主场景**：高频短命任务的入口都是字面量（`spawn(function(){...})`、
    循环内字面量）——每任务 env 即刻回收，不再累积到进程退出；
  - **共享场景安全**：`f = function(){}; spawn($f); spawn($f)`——实参是
    变量非字面量 → 仍走全局链（atexit 统一回收，多次 spawn 同 env 无 double-free）；
  - **限制（捕获契约）**：任务专属 env 的生命周期 = 任务——**任务内不得逃逸
    其入口闭包**（存静态字段/全局再用 = UAF；与 Go goroutine 入口闭包同约束）；
  - **置标通路（P3 收口时修正）**：裸名调用解析为 **CallExpr**（Parser
    `resolveFunctionName` 取 FQ 名），置标在 **genCall** 按 `Threads\spawn*`
    FQ 名判定——P2 原置标写在 genInvoke（`$f(...)` 变量调用形态）**到不了
    裸名调用，实为死代码**（32 循环泄漏断言当时靠 atexit 回收空过）；已修复
    并同步移除 genInvoke 按 callee 名的误判（`$spawn` 变量名会误标）。方法调用
    形态由 genMethodCall 覆盖（`submit`，见 §6.11）；
  - **误判注记**：genCall 按 FQ 函数名、genMethodCall 按「方法名 submit +
    接收者类 `Threads\ThreadPool`」双重判定——用户自定义同名符号传字面量
    会误判为任务化 → 该闭包 env 不回收仅泄漏，低概率。

## 8. 内存安全模型（v2.1 新增——本库的「话说清楚」章）

多线程正确性 = **三个独立的问题**，混为一谈是常见设计错误。TP 分三层回答：

| 层 | 回答的问题 | 机制 | 状态 |
| --- | --- | --- | --- |
| **L1 引用有效** | 跨线程传引用会悬空/UAF 吗？ | **原子 RC**：`refcount`/`weak_count` 全原子（`tphp_object.h` 已就绪；Http/civetweb 200 线程实测）——最后一个引用放哪儿都行，计数归零才释放 | ✅ **runtime 现成** |
| **L2 访问互斥** | 两个字段/元素并发读写怎么办？ | **本库**：`Mutex::with` 主路径 / `AtomicInt`·`AtomicBool` 计数与标志 / struct 值捕获 = 真副本 | 本库交付 |
| **L3 编译期强制** | 忘加锁能被编译器拦住吗？ | **Sendable 类比 RFC**（Swift 6 strict concurrency 有完整先例：`@Sendable` 闭包标注 + 数据隔离检查；TP checker 两遍标注可承载） | 另立 RFC |

一句话：**L1 保「不死」，L2 保「不乱」，L3 保「不忘」**。本库做 L2，
消费 L1，为 L3 铺路（本库 API 即 L3 的检查面）。

### 8.1 捕获契约（从 `doc/guide/closure.md` 语义推出）

| 捕获形态 | 实际语义 | 跨线程 |
| --- | --- | --- |
| struct 值捕获 `use ($s)` | 值语义拷贝（堆字段经字段级 incref，独立计数） | ✅ **免锁**（独立存储） |
| string | 不可变（SSO 内联 / 堆串 slot 共享，串无写操作） | ✅ **免锁** |
| 对象/接口/数组按值捕获 `use ($o)` | **共享引用**（RC+1，指向同一存储） | ⚠️ 引用有效（L1）；**写字段/元素必须过 L2**（Mutex/Atomic）或保持只读 |
| 箭头函数 `fn () => ...` | 自动按值捕获（创建时值快照） | 按形态套上三行 |
| 引用捕获 `use (&$a)` | 堆盒子，外层与闭包共享同一存储 | ❌ **跨线程禁止**（写竞争同一盒子；文档明令，L3 RFC 拦截） |

v2 只在 §2 说「Send/Sync 是语言特性单独 RFC」，没说**现在**哪些安全哪些不安全——
本节即答案：**struct/string 免锁共享、对象引用合法但写要过锁、引用捕获禁跨线程**。
`doc/guide/memory.md` 并发节与 `Http.md` 计数器示例按此改写（§13）。

## 9. 退出与 panic 语义（v2.1 新增——实现期必然撞上的决策点）

### 9.1 main 返回时有活线程

| 语言 | 行为 | 评价 |
| --- | --- | --- |
| Rust | 静默杀掉全部线程 | 丢失尾部工作，难察觉 |
| Go | 杀全部 goroutine | 同上 |
| Zig | 文档明示「必须 join 或 detach」 | 显式，但编译器不管 |
| C++ | 析构未 join → `terminate` | 隐式且暴力 |

**TP 定案：显式 panic**——`main` 返回时存在未 join 且未 detach 的线程 → 运行期
panic（`N thread(s) still running at exit - join or detach first`）。
生命周期错配是 bug，报出来；与「越界即 panic」「显式收尾」哲学一致。
实现：bridge 槽表的活线程计数，main 收尾检查（§4）。

### 9.2 detach = 守护任务

`detach()` 后线程脱离管理，进程终止时**可能被截断**（写一半的文件、锁着的
Mutex——文档警示）。只用于引用**进程期存活资源**（日志、监控、信号处理）的
任务；持有堆数据的守护任务其资源由 env 统一回收兜底（§7.1）。

### 9.3 线程内 panic

TP `panic` = `exit(1)` 立即、无栈展开 → **线程内 panic 同样立即终止整个进程**
（不转 join 错误——panic 是 bug，`error` 才是数据；Rust panic=abort 模式同款）。

### 9.4 线程内未捕获 error

被 trampoline 收割存入任务槽 → `join()` 在调用方 TLS 重放（v2 已定 ✓）；
`detach` 的线程其错误丢弃（无人等它）。

## 10. 明确不做

| 非目标 | 原因 |
| --- | --- |
| 泛型 Channel / 装箱 `any` | 类型擦除，违反 AOT |
| 协程 / async-await | 另一套调度器 |
| 可取消/强杀线程 | 破坏 RC 不变量；C 无安全取消点——**协作取消**用 AtomicBool 配方（§6.5） |
| `shared`/`Send`/`Sync` 编译器强制 | 语言特性 → §8 L3 RFC |
| 自组 futex 锁 | 比直接用 OS mutex 代码更多、更易错 |
| 跨进程锁、优先级调参 | 另一库 / 可移植性差 |
| 改 runtime（RC/TLS） | 已正确，本库只消费 |
| 线程池 | P3，需求驱动（`Thread::Pool` 或作业队列配方） |

### 10.1 具名 Channel 与返回值通道（P2 已实现）

无泛型下的 message passing（Go/V 的 channel 是共享内存之外的另一条安全路径）：

```php
use Threads\IntChan;

$ch = new IntChan(16);              // 有界
spawn(function () use ($ch): void {
    $ch->send($x) or { error(ERR); };   // 满 → 阻塞；closed → error
}) or { error(ERR); };

$v = $ch->recv();                   // 空 → 阻塞；closed 且空 → null
if ($v == null) { /* closed */ }
$ch->close();
```

| 成员（IntChan / StrChan 同形） | 签名 | 语义 |
| --- | --- | --- |
| `__construct(int $cap)` | — | 有界队列（cap ≥ 1） |
| `send(v)` | `!void` | 阻塞入队；**closed → error** |
| `trySend(v)` | `!bool` | 满 → `false` |
| `recv()` | `?int` / `?string` | 阻塞出队；**closed 且空 → `null`**（`or{}` 同款体验，V `<-ch or {}` 对齐） |
| `close()` | `void` | 关闭；唤醒全部等待者 |

实现：`Mutex` + `CondVar`×2（非满/非空）+ 环形数组，纯 TP ~60 行。
**为什么具名**：无类型擦除（原则 7）；真实需求出现两类以上再扩（Str/Int 已覆盖
Http 计数、任务队列两大场景）。

**返回值通道**（Rust `JoinHandle<T>` / V spawn 返回值的功能位）**P2 已实现**：
具名变体 `spawnInt(fn (): int): !IntTask` / `spawnStr(fn (): string): !StrTask`
——`$task->join()` 返回 `?int`/`?string`（无值 → null）。实现为 `IntTask`/
`StrTask` 类（Mutex + has/val 字段，线程体内 `store`、join 锁内取——纯 TP，
免动任务槽 C 布局）。并行计算聚合场景免锁拿结果。

## 11. 分期

| 期 | 交付 | 说明 |
| --- | --- | --- |
| **P0** | `bridge.c` + `spawn`/`scope` + `Mutex::with` + `WaitGroup` + `AtomicInt` + **`AtomicBool`** + `Thread` + **退出语义检查** | ✅ **已实现**（2026-12-23；7 用例进 run.php 全量，三编译轨道 Windows 全绿，200 线程压测精确，TSan 轨道 `tests/threads_tsan.sh` 入 CI linux-x86_64·clang） |
| **P1** ✅ | `CondVar` 对外稳定（含 `timedWait`）、`RwLock`、`Once`、`Semaphore`、**`Event`** | ✅ **已实现**（2026-12-23；5 用例进 run.php 全量，phpstan 清零；§6.6–6.10 API 定案随实现入档） |
| **P2** ✅ | `IntChan`/`StrChan` + `spawnInt`/`spawnStr`、**env 按线程回收**、真原子快路径调优 | ✅ **已实现**（2026-12-23；2 用例进全量、phpstan 清零。env 回收走 §7.1 任务专属旁路（spawn* 直传字面量不入链、trampoline 收尾释放），spawn 用例含 32 次循环泄漏断言；原子调优评估：load/store 已是三级 seq_cst 真原子，槽表定位为 18 章约束必经开销——无明显慢路径，按需求驱动不动） |
| **P3** 部分 ✅ | 线程池（**已实现** 2026-12-23；env 置标 + 有界背压收口同日）、命名、**RTOS 后端**（§5.1） | 线程池见 §6.11（C 队列+工人 + TP 薄封装，submit 字面量 env 任务化 + `queueCap` 背压，1 用例进全量；fn 语言边界记档）；命名/RTOS 不预设计 |

## 12. 测试计划

`tests/cases/lib_threads_*.tp`（15 用例已落地，run.php 自动收集），`// expect:` 头断言
+ `--mem-stats` 下 `leaks=0`：

| 用例 | 覆盖 |
| --- | --- |
| `lib_threads_spawn.tp` | 带捕获入口、join 传播 error、`join() or{}`、scope 自动 join（含 body error 路径先 join）、嵌套 scope、id/isAlive |
| `lib_threads_mutex.tp` | `with` 覆盖 body 内 `error()` 不漏解锁；tryLock；release 后再用 → error；`with` 内 `with` 同锁 → 死锁演示（仅文档，不进自动测试） |
| `lib_threads_waitgroup.tp` | N 任务汇合、add/done 配平、下穿 error、复用 |
| `lib_threads_atomic.tp` | 多线程 `inc`/`swap`/`cas` 计数精确；AtomicBool 取消配方（store → worker 退出） |
| `lib_threads_shared.tp` | Http 形态：静态计数器 + Mutex，200 线程×inc 精确 |
| `lib_threads_slots.tp` | 槽满 → error；take 后不撞旧句柄 |
| `lib_threads_exit.tp` | **main 活线程退出 → panic（`// expect-panic: still running`）**；detach 后退出正常 |
| `lib_threads_condvar.tp`（P1） | timedWait 超时 `false`、signal/broadcast、假性唤醒下谓词循环正确 |
| `lib_threads_event.tp`（P1） | set 前 wait 阻塞、set 后多方放行、reset 复用、timedWait |
| `lib_threads_rwlock.tp`（P1） | 读并发峰值 2、写独占（写期间读者被挡）、写者等待期间新读者让路 |
| `lib_threads_once.tp`（P1） | 并发 5 线程只执行一次、done 后再 run 直接返回 |
| `lib_threads_semaphore.tp`（P1） | permits=2 限流峰值、tryAcquire 三态、acquire 阻塞 + release 唤醒 |
| `lib_threads_chan.tp`（P2） | 基本收发、StrChan 同形、trySend 三态、满阻塞被 recv 放行、close 排空→null 且 send→error 兜底 |
| `lib_threads_ret.tp`（P2） | spawnInt 并行分片求和聚合、spawnStr、多任务独立 |
| `lib_threads_pool.tp`（P3） | 4 工人 32 任务精确汇合（shutdown 返回即全完成）、waitIdle 同步、shutdown 后 submit→error 兜底 + 幂等、**有界背压**（queueCap=1 满 → submit 阻塞，停收广播唤醒拒收 error、被拒任务不执行） |

**TSan 轨道**（v2.1 新增，对齐 Go `-race`/V `-race` 的文化）：
gcc/clang `-fsanitize=thread` 编译生成的 C + `bridge.c` 全量插桩跑 threads 套件
（linux/mac CI job；tcc 无 TSan → SKIP；Http 预编译 `.o` 不入轨，纯 Threads
测试入轨）。TSan 检测出的 race 即设计或实现 bug——P0 验收门槛之一。

稳定性：双平台 + tcc/gcc/clang；200 线程 spawn/join 压测；`release` 配平句柄；
退出语义用例必须覆盖 detach/未 detach 两分支。

## 13. 文档同步（实现时）

- `doc/modules/Http.md`：「无锁原语」→ 指 `Threads`，处理器计数器示例换
  `AtomicInt`/`Mutex::with`；
- `doc/guide/memory.md`：并发节按 §8 三层模型改写（原子 RC 现状、捕获契约表、
  L3 RFC 指向）；
- `doc/guide/closure.md`：捕获语义表加「跨线程」列（§8.1 同表）；
- `README.md`：库列表；
- 本库文档：取消配方、守护任务警示、env 累积限制与配方（§7.1）。

## 14. 实现顺序

1. ✅ `bridge.c`（槽表 + 活线程计数 + mutex + cond + atomic + trampoline + atexit 退出检查；
   三级原子：gcc/clang `__atomic` → tcc x86_64 内联汇编 → pthread 互斥兜底）→
   `Mutex.tp`/`AtomicInt.tp`/`AtomicBool.tp` → 测试绿；
2. ✅ `threads.tp` `spawn` + `Thread.tp` + `scope`（ScopeRegistry 纯 TP）→ 测试绿；
3. ✅ `WaitGroup.tp` → 测试绿；附：Checker 修「闭包内 for-init 局部变量误报
   nested closures」（2026-12-23，线程闭包入口刚需）；
4. ✅ TSan 轨道脚本 `tests/threads_tsan.sh` 入 CI（linux-x86_64·clang）——CI 首跑后转常绿；
5. ✅ P1 按 §11 顺序（`CondVar::timedWait` 过桥 + `Event`/`RwLock`/`Once`/
   `Semaphore` 四纯 TP 类 + 5 用例，2026-12-23）；文档同步随实现走。
   - 附带修复（P1 用例触发）：**Gen 嵌套闭包创建点**——外层 thunk 体内创建内层
     闭包时捕获源未走 `capLookup`（生成裸局部名 → C undeclared），且创建点局部
     `__env` 遮蔽外层 thunk 参数；已改走捕获链 + 创建点局部名 `_envc<id>`，
     byRef 补 box 指针形态（`raw`）。
6. ✅ P2（2026-12-23）：`IntChan`/`StrChan`（环形 + 双 CondVar）+
   `spawnInt`/`spawnStr`（`IntTask`/`StrTask` 纯 TP 返回值通道）+ **env 任务
   专属旁路**（`tphp_env_alloc_task` / `tphp_env_on_task_exit`，Gen 按
   spawn* 直传字面量置标——置标通路后经 P3 修正为 genCall（原 genInvoke
   写法是死代码，见第 7 条），trampoline 收尾释放——spawn 用例 32 次循环泄漏
   断言）+ 2 用例；原子快路径评估为已达标（三级 seq_cst 真原子）。
   - 实现期发现：**下标写仅限已有元素**（`tphp_arr_set` bounds 检查不扩容）——
     环形缓冲须构造时 push 预填；`??` 运算符不支持（14 章 null 语义）；
     `or` 块末须 void 表达式；`?int == 值` 须先判 null 收窄。
7. ✅ P3 线程池（2026-12-23）：`ThreadPool`（§6.11）——**C 队列 + N 工人**
   （fn 类型不能作字段/数组元素的语言边界所迫，记档 §6.11）+ TP 薄封装
   （submit / shutdown 停收等完成 / waitIdle / activeCount /
   release 幂等销毁）+ 1 用例；池计入退出检查（未 shutdown 忘了 → main
   返回 panic）。**收口（同日）**：① submit 字面量闭包 env 的 taskEnv 置标
   ——genMethodCall 按「submit + `Threads\ThreadPool` 接收者」判定（readonly
   `$args` 须读入局部再打标），拒收路径 C 侧同步 `tphp_env_on_task_exit`；
   顺带修复 P2 遗留：spawn* 置标原写在 genInvoke（裸名走 CallExpr 到不了，
   **死代码**）→ 移入 genCall 按 FQ 名判定（§7.1）；② 有界背压——`queueCap`
   参数 + `qNotFull` 条件变量（满阻塞 submit、出队 signal、停收广播唤醒拒收），
   用例补阻塞唤醒场景。**余**：命名/RTOS 不预设计。

---

### 参考（2026-12 核实）

- V concurrency（`spawn`/`go` 语义、chan、`shared`、`-race` = TSan）：
  docs.vlang.io/concurrency.html；modules.vlang.io/sync.html
- Zig 0.14 std.Thread（`timedWait`、ResetEvent、假性唤醒警示）：
  ziglang.org/documentation/0.14.0/std
- Swift strict concurrency / ARC（L3 蓝图与 L1 同源佐证）：swift.org
- C++ jthread / `stop_token`：cppreference（协作取消思想 → §6.5 配方）
- Rust `thread::scope` / `JoinHandle`：doc.rust-lang.org
