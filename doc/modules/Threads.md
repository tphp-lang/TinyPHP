# Threads

线程与同步标准库（`lib/Threads/`，安装库——`use Threads\Mutex;` 等按命名空间激活）。

> **状态：设计定案 v2，未实现（2026-12-21）**。
> v1 被否的点：C 辅助当架构中心（`threads_impl.h` 大而全）、WaitGroup/Once 这类
> 纯组合也沉进 C、缺 Go/Rust 的 `WaitGroup`/`scope`、API 面贪多。
> v2 原则：**语义层全写 TP，C 只留「平台不同名 + 原子」那一刀**。

## 0. 设计原则

| # | 原则 | 来源 | 落到本库 |
| --- | --- | --- | --- |
| 1 | **TP 优先**：能写 `.tp` 就不写 C | 语言立场 | WaitGroup / Once / Semaphore / scope 全是 TP |
| 2 | **C 只在不得不或显著更快** | 用户约束 | 仅 7 类调用进桥（见 §4）；每条附理由 |
| 3 | **API 小而稳** | Go `sync` | P0 只有 4 个名字：`spawn` / `Mutex` / `WaitGroup` / `AtomicInt` |
| 4 | **安全路径是主路径** | Rust `Mutex::lock()`→Guard | `Mutex::with(fn)` 为主，`lock/unlock` 是底层出口 |
| 5 | **显式收尾，不假装 RAII** | Zig | `release()`/`join()` 语义清楚；不发明假析构 |
| 6 | **错误走 TP 通道** | TP | `!` 返回 + `or{}`，不引入 Result/exception |
| 7 | **无类型擦除** | AOT 约束 | 不做泛型 Channel / 装箱 `any` |

## 1. 为什么要这个库

runtime 已按多线程宿主设计（TLS 错误通道、原子 RC、闭包登记并发安全、
Http 工作线程实测 200 并发零串扰）。缺的是**用户可用的同步原语**——
`doc/modules/Http.md` 明确写着共享可变状态是数据竞争，因为「TPHP 无锁原语」。

## 2. 语言对照（吸收什么、不吸收什么）

| 语言 | 吸收 | 不吸收 | 原因 |
| --- | --- | --- | --- |
| **Go** | `spawn` 一行起任务；`WaitGroup`；`Mutex` 小而够用；错误即值 | goroutine 调度器、泛型 channel、`select` | 要运行时；TP 无泛型 |
| **Rust** | `thread::scope`（出作用域自动 join）；`join` 传播失败；锁的「主 API 返回守卫」 | `Send`/`Sync` 类型系统、`Arc` 语法糖 | 需语言特性，非库能做 |
| **V** | `spawn` 的轻量感；`lock x { }` 块语义 → `with(fn)` | `shared` 关键字 | 编译器特性 |
| **Zig** | 显式 `release`/`join`；无隐藏分配；Mutex/Condition/WaitGroup 三件套 | error union、futex 自组锁 | TP 已有 `error()`；自组锁 bug 面大 |
| **TP** | `error()`/`or{}`、`Callable` 带捕获、槽表、strict AOT | — | 本库母语 |

## 3. 分层架构

```
┌──────────────────────────────────────────────┐
│  TP 语义层（纯 .tp，本库的主体）                  │
│    spawn / scope / WaitGroup / Once /          │
│    Semaphore / Mutex::with / 错误传播           │
├──────────────────────────────────────────────┤
│  TP 实体层（类，句柄只持 i64 槽 id）              │
│    Thread / Mutex / AtomicInt / CondVar        │
├──────────────────────────────────────────────┤
│  薄 C 内核 bridge.c（唯一 C 文件，§4）            │
│    spawn/join · mutex · cond · atomic · 槽表   │
│    平台分叉只在这一层（pthread ↔ Win32）          │
├──────────────────────────────────────────────┤
│  平台 API：pthread_* / CreateThread / ...       │
└──────────────────────────────────────────────┘
```

**对比 v1**：v1 把 `threads_impl.h` 当地基，三十来个 `threads_*` 原语从槽表到原子到
错误缓冲全是 C；v2 的 C 只做**平台名字对不上的那几个调用**，其余语义（等待组、
作用域汇合、信号量、一次初始化）都是几十行 TP。

## 4. C 内核边界（允许进 C 的清单，逐条理由）

规范 18 章两条硬约束决定了**平台分叉必须落在 C**：

1. 函数体只能引用两平台**同名**的 C 符号；
2. `#if` 块内只允许预处理指令与 `extern fn`，**不能放 TPHP 声明**
   （无法写 `#if windows { function lock() ... } #else { ... }`）。

于是 `EnterCriticalSection` ↔ `pthread_mutex_lock` 这类**不同名**调用，
只能经同名 C 包装——这是「不得不使用」。

| 能力 | 进 C？ | 理由 |
| --- | --- | --- |
| 线程 create/join/detach/alive | ✅ | 不得不：`pthread_*` ↔ `CreateThread`/`WaitForSingleObject` 无同名交集 |
| Mutex | ✅ | 不得不：同上 |
| CondVar | ✅ | 不得不：同上 |
| AtomicInt 的 load/add/cas | ✅ | 性能：单指令原子 vs 互斥三步，争用下差 1–2 个数量级（Http 计数器是真实场景） |
| 句柄槽表 | ✅ | 不得不：18 章 §6 禁止借出指针存属性，句柄只能活 C 侧（与 `Db` 同款） |
| 线程入口 trampoline | ✅ | 不得不：`fn(env)` 调用约定要有人调；错误收割要贴在线程收尾 |
| WaitGroup | ❌ 纯 TP | Mutex+CondVar+计数，可组合 |
| Once / Semaphore | ❌ 纯 TP | 同上 |
| `Thread::scope` 注册表 | ❌ 纯 TP | Mutex+数组 |
| `Mutex::with` | ❌ 纯 TP | 语义糖 |
| Channel | ❌ 不做泛型 | 见 §8 |

**形态**：一个 `bridge.c` + `bridge.h`（仿 `lib/Http/http_opt.c` 的「单 C 岛」，
`.o` 走既有源旁缓存），**不是** `threads_impl.h` 那种散进每个生成 TU 的 static 头。
`c.tp` 只有 `#flag "bridge.c"` / `#include "Threads/bridge.h"` / `#if` 链接旗标。

预估 200 行 C 以内。超过就说明 TP 侧漏了。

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
  CondVar.tp        # class CondVar
  # ── P1 ──
  # RwLock.tp / Once.tp / Semaphore.tp
```

约定：

- **一个实体类一个文件**，文件名 = 类名；
- **自由函数进 `threads.tp`**（与 `Os\readFile` 等同款）；
- **命名空间 = 目录名**：`use Threads\Mutex; use function Threads\spawn;`
- 链接旗标按目标走 `#flag windows -lkernel32` / `#flag linux -pthread` 等，
  不引第三方线程库（不用 winpthreads、libuv）；
- `TPHP_NO_TLS` / freestanding 下 **`use Threads\...` 编译错**（多线程与单进入冲突）。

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
| `scope(fn (): void $body)` | `!void` | 跑 `$body`；其内 `spawn` 的线程**在返回前全部 join**；子线程未捕获 error → 本函数 error（首个，其余丢弃） |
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

实现是纯 TP：静态 `Thread[]` 注册表 + `Mutex`；`spawn` 见栈非空则登记。
不依赖语言 `defer`。

### 6.2 `Thread`（Thread.tp）——实体层

| 成员 | 签名 | 语义 |
| --- | --- | --- |
| `join()` | `!void` | 等待；线程内未捕获 `error` 在**调用方 TLS** 重放；幂等 |
| `detach()` | `!void` | 转分离；已 join → error |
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

非递归（递归锁藏 bug；重入 = 未定义）。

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
| `add(int $n)` | `!void` | 计数 `+= n`（`$n < 0` 且下穿 → error） |
| `done()` | `!void` | `add(-1)` |
| `wait()` | `!void` | 阻塞至计数归零 |

实现：`Mutex` + `CondVar` + `int`，~30 行 TP。

### 6.5 `AtomicInt`（AtomicInt.tp）

| 成员 | 签名 | 语义 |
| --- | --- | --- |
| `__construct(i64 $init = 0)` | — | 创建 |
| `load()` / `store(i64)` | `i64` / `void` | 原子读写 |
| `add(i64 $d)` | `i64` | 原子 `+=`，返回**新值** |
| `inc()` / `dec()` | `i64` | `add(±1)` |
| `cas(i64 $expect, i64 $v)` | `bool` | 比较交换 |
| `release()` | `void` | 清槽；幂等 |

走 bridge 的真原子（性能理由，§4）。HTTP 计数器从「近似值」变精确：

```php
class Hits {
    public static Threads\AtomicInt $count;
}
// 处理器里：Hits::$count->inc();
```

### 6.6 `CondVar`（CondVar.tp）——构件，不是入门 API

| 成员 | 签名 | 语义 |
| --- | --- | --- |
| `wait(Mutex $m)` | `!void` | 原子放锁等待，唤醒后重新持锁；须已持有 `$m` |
| `signal()` / `broadcast()` | `void` | 唤醒 ≥1 / 全部 |
| `release()` | `void` | 幂等 |

给自建队列/条件等待用（WaitGroup/Semaphore 内部也用）。
入门路径是 `with` + `WaitGroup`，文档不把 CondVar 放示例区最前。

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

env 走 `tphp_env_alloc`（进程期存活，dtor 管捕获堆值的 RC）——线程稍后跑安全。
零捕获闭包是同一通路的退化（env=NULL），**不必**另开 API。

## 8. 明确不做

| 非目标 | 原因 |
| --- | --- |
| 泛型 Channel / 装箱 `any` | 类型擦除，违反 AOT |
| 协程 / async-await | 另一套调度器 |
| 可取消/强杀线程 | 破坏 RC 不变量；C 无安全取消点 |
| `shared`/`Send`/`Sync` 编译器强制 | 语言特性，单独 RFC |
| 自组 futex 锁 | 比直接用 OS mutex 代码更多、更易错 |
| 跨进程锁、优先级调参 | 另一库 / 可移植性差 |
| 改 runtime（RC/TLS） | 已正确，本库只消费 |
| 线程池 | P2，需求驱动（`Thread::Pool` 或作业队列配方） |

**Channel 怎么办**：TP 组合配方进文档（Mutex+CondVar+数组）；
若将来有真实需求，优先 `StrChannel` / `IntChannel` 具名类（AOT 干净），
不开 `any` 通道。

## 9. 分期

| 期 | 交付 | 说明 |
| --- | --- | --- |
| **P0** | `bridge.c` + `Mutex::with` + `spawn`/`scope` + `WaitGroup` + `AtomicInt` + `Thread` | 解锁 Http 共享状态与后台任务 |
| **P1** | `CondVar` 公开稳定、`RwLock`、`Once`、`Semaphore` | 构件与读多写少 |
| **P2** | 真原子快路径调优、作业队列配方、`StrChannel` | 需求驱动 |
| **P3** | 线程池、命名、取消 | 不预设计 |

P0 的 `CondVar` 可先作内部构件（WaitGroup 用），对外稳定放 P1——
减少「P0 要学四个锁概念」的心智负担（Go 的 `sync` 也是先 Mutex/WaitGroup）。

## 10. 测试计划

`tests/cases/lib_threads_*.tp`，`// expect:` 头断言 + `--mem-stats` 下 `leaks=0`：

| 用例 | 覆盖 |
| --- | --- |
| `lib_threads_spawn.tp` | 带捕获入口、join 传播 error、`join() or{}`、scope 自动 join、id/isAlive |
| `lib_threads_mutex.tp` | `with` 覆盖 body 内 `error()` 不漏解锁；tryLock；release 后再用 → error |
| `lib_threads_waitgroup.tp` | N 任务汇合、add/done 配平、下穿 error |
| `lib_threads_atomic.tp` | 多线程 `inc` 计数精确（对照无锁演示不做断言） |
| `lib_threads_shared.tp` | Http 形态：静态计数器 + Mutex，200 线程×inc 精确 |
| `lib_threads_slots.tp` | 槽满 → error；take 后不撞旧句柄 |

稳定性：双平台 + tcc/gcc/clang；200 线程 spawn/join 压测；`release` 配平句柄。

## 11. 文档同步（实现时）

- `doc/modules/Http.md`：「无锁原语」→ 指 `Threads`，处理器计数器示例
- `doc/guide/memory.md`：并发说明补线程库
- `README.md`：库列表

## 12. 实现顺序

1. `bridge.c`：槽表 + mutex + cond + atomic + spawn/join/trampoline（先 Mutex/Atomic 可测）
2. `Mutex.tp` / `AtomicInt.tp` → 测试绿
3. `threads.tp` `spawn` + `Thread.tp` + trampoline 错误收割 → 测试绿
4. `WaitGroup.tp` + `scope` → 测试绿
5. 文档与压测收尾
