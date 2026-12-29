# Threads

线程与同步标准库（`lib/Threads/`，安装库）——`use Threads\Mutex;`、
`use function Threads\spawn;` 按命名空间激活。提供 OS 线程（1:1）、锁与
条件同步、原子操作、具名 Channel 与线程池；全部 API 可用，使用上无平台感知。

## 使用须知

- **线程入口**：`fn (): void`，可带 `use` 捕获；错误与主线程同规则——
  函数体内未 `or{}` 的 `error()` 即 panic 进程。
- **join 不重放错误**：工作线程内未捕获的 `error()` 已直接 panic 整个进程；
  `join()` 返回 `!void` 只报告「已 detach / 句柄已释放，无法 join」。
- **退出**：`main` 返回时还有未 `join`/`detach` 的线程 → panic
  （`join or detach first`）；线程内 panic 直接终止整个进程。
  `detach()` = 守护任务，进程退出时其工作可能被截断。
- **资源回收**：`Mutex` / `CondVar` / `AtomicInt`（以及基于它们组合的
  `AtomicBool` / `Event` / `RwLock` / `Once` / `Semaphore` / `IntChan` / `StrChan`）
  在对象析构时自动释放原生资源；`release()` / `close()` 仍可显式提前释放。
  `Thread` 在 `join`/`detach` 后随对象析构回收 C 槽位（也可显式 `release()`），
  循环 `spawn + join` 不会累积/耗尽槽表；`ThreadPool` 析构时会先停收并等工人退出。
- **共享规则**（写多线程代码必须遵守）：

  | 捕获 / 共享形态 | 跨线程 |
  | --- | --- |
  | struct 值捕获、string | ✅ 免锁（独立存储 / 不可变） |
  | 对象、接口、数组按值捕获 | ⚠️ 引用共享——**写必须过 `Mutex::with` 或原子**，只读安全 |
  | `weak<T>` 并发判活/升级 | ✅ `upgrade()` 与 `?->` 为原子状态机（先钉住强引用再访问，死对象返回 null） |
  | `use (&$a)` 引用捕获 | ❌ 禁止跨线程（双方共享同一盒子，写即竞争） |

- **闭包 env**：入口写**字面量闭包**时捕获环境随任务回收（高频短命任务
  不累积；`spawnInt`/`spawnStr` 的外层字面量闭包也由包装闭包在结果入库后释放）；
  常驻循环任务写成**单个 spawn 内 `for (true)` 循环**（一次捕获服务全程）；
  任务内不得把入口闭包存进静态字段/全局再用（逃逸 = 悬垂）。
- **协作取消**：没有强杀线程——`AtomicBool` 标志 + 循环检查（示例见
  AtomicInt 节）。
- **freestanding / `TPHP_NO_TLS`** 下不能使用 Threads（编译期拦截）。
- 语言边界：数组下标写仅限已有元素（不自动扩容）；`??` 不支持（用
  `!= null` 收窄）；`or` 块末须 void 表达式。

## spawn / scope / currentId

```php
use function Threads\spawn;
use Threads\Thread;

function worker($id: int): void {
    println("job " + strval($id));
}

function main(): void {
    $id = 7;
    $t = spawn(function () use ($id): void {
        worker($id);
    }) or { error(ERR); };
    $t->join() or { println("cannot join: " + ERR); };
}
```

| 函数 | 签名 | 语义 |
| --- | --- | --- |
| `spawn($work: fn(): void)` | `!Thread` | 起线程跑 `$work`（可带捕获）；系统失败 → error |
| `spawnDetached($work: fn(): void)` | `void` | 起线程跑 `$work` 并**即忘**（detach 守护）：无需 join、main 返回不检查收尾——fire-and-forget 一行起线程；创建失败 → panic（断言语义，15 章） |
| `scope($body: fn(): void)` | `void` | 跑 `$body`；其内 `spawn` 的线程**在返回前全部 join**（含 body 内 error 路径） |
| `currentId()` | `i64` | 诊断用线程 id |

`scope` 是防「忘 join」的安全主路径：

```php
use function Threads\scope;

scope(function (): void {
    spawn(fn () => a()) or { error(ERR); };
    spawn(fn () => b()) or { error(ERR); };
    // 返回前两个都已 join
}) or { println("scope: " + ERR); };
```

- `scope` 可嵌套，`spawn` 登记最内层；body 出错也先 join 全部子线程再传播。
- `scope`/`spawn` 的签名是 `void`/`!Thread`——`fn` 类型不支持 `!void`，
  线程内错误直接 panic 进程（不经 `join()` 重放）。

## Thread

| 成员 | 签名 | 语义 |
| --- | --- | --- |
| `join()` | `!void` | 等待；幂等。已 detach / 句柄已释放 → error |
| `detach()` | `!void` | 转守护任务；已 join/detach 或已释放 → error |
| `isAlive()` | `bool` | 诊断快照：未 join/detach 且线程体仍在运行；已释放 → false |
| `id()` | `i64` | 诊断句柄编号（0 = 已释放） |
| `release()` | `void` | 显式释放句柄引用（幂等）：已 join/detach 后立即回收 C 槽位；不调用则由析构兜底 |

```php
$t = spawn(function () use ($p): void {
    Os\readFile($p) or { error(ERR); };
}) or { error(ERR); };

$t->join() or { println("cannot join: " + ERR); };
```

## Mutex

**非递归**：同线程重入（`with` 内再 `with` 同一把锁）= 死锁挂起。
条件等待一律 `for (谓词) { $cv->wait($m); }`（假性唤醒真实存在；TPHP 条件循环写 `for(expr)`）。

| 成员 | 签名 | 语义 |
| --- | --- | --- |
| `__construct()` | — | 创建 |
| **`with($body: fn(): void)`** | `!void` | **主路径**：持锁跑 `$body`，任何出口（含 `error()`）都放锁 |
| `lock()` / `unlock()` | `!void` | 底层出口（跨多语句/跨函数的高级场景） |
| `tryLock()` | `!bool` | 非阻塞 |
| `release()` | `void` | 提前毁锁清槽（幂等）；析构自动调用 |

```php
use Threads\Mutex;

class Counter {
    public static $m: Mutex;
    public static $n: int = 0;
}

Counter::$m->with(function (): void {
    Counter::$n = Counter::$n + 1;
}) or { error(ERR); };
```

**能用 `with` 就别用 `lock`/`unlock`**。

## WaitGroup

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
| `add($n: int)` | `!void` | 计数 `+= n`（下穿/负数 = 未定义） |
| `done()` | `!void` | `add(-1)` |
| `wait()` | `!void` | 阻塞至计数归零 |

计数归零后可复用（新一轮 `add`）。

## AtomicInt / AtomicBool

**AtomicInt**：

| 成员 | 签名 | 语义 |
| --- | --- | --- |
| `__construct($init: i64 = 0)` | — | 创建 |
| `load()` / `store(i64)` | `i64` / `void` | 原子读写 |
| `add($d: i64)` | `i64` | 原子 `+=`，返回**新值** |
| `inc()` / `dec()` | `i64` | `add(±1)` |
| `swap($v: i64)` | `i64` | 原子交换，返回**旧值** |
| `cas($expect: i64, $v: i64)` | `bool` | 真比较交换（仅当前值 `== expect` 才写） |
| `release()` | `void` | 提前清槽（幂等）；析构自动调用 |

**AtomicBool**（协作取消标配）：

| 成员 | 签名 | 语义 |
| --- | --- | --- |
| `__construct($init: bool = false)` | — | 创建 |
| `load()` / `store(bool)` | `bool` / `void` | 原子读写 |
| `swap($v: bool)` | `bool` | 原子交换，返回旧值 |
| `cas($expect: bool, $v: bool)` | `bool` | 比较交换 |
| `release()` | `void` | 提前清槽（幂等）；析构自动调用 |

取消配方：

```php
class Job {
    public static $done: Threads\AtomicBool;
}

// 工作线程：循环内查标志，协作退出
spawn(function () use ($job): void {
    for (!Job::$done->load()) {
        step($job);
    }
}) or { error(ERR); };

// 发起方：
Job::$done->store(true);
$t->join() or { error(ERR); };
```

## CondVar

自建队列/条件等待用的构件（WaitGroup/Semaphore/Event 内部也用它）；
入门路径是 `Mutex::with` + `WaitGroup`。

| 成员 | 签名 | 语义 |
| --- | --- | --- |
| `wait($m: Mutex)` | `!void` | 原子放锁等待，唤醒后重新持锁；须已持有 `$m` |
| **`timedWait($m: Mutex, $ms: int)`** | `!bool` | 同上 + 超时；`false` = 超时 |
| `signal()` / `broadcast()` | `void` | 唤醒 ≥1 / 全部 |
| `release()` | `void` | 提前毁清（幂等）；析构自动调用 |

等待必须写成谓词循环：`for (!cond) { $cv->wait($m); }`。

## Event

比 CondVar 好用的「完成信号」：一次设值、多方等待、可复位。

| 成员 | 签名 | 语义 |
| --- | --- | --- |
| `set()` | `void` | 置位并唤醒全部等待者 |
| `wait()` | `!void` | 阻塞至置位 |
| `timedWait($ms: int)` | `!bool` | 超时返回 `false` |
| `reset()` | `void` | 复位 |
| `release()` | `void` | 提前毁清（幂等）；析构自动调用 |

## RwLock

读多写少场景的读者/写者互斥；**写者优先防饿**（写者等待期间新读者让路）。

| 成员 | 签名 | 语义 |
| --- | --- | --- |
| `withRead($body: fn(): void)` | `void` | **主路径**：持读锁跑 body，出口放锁 |
| `withWrite($body: fn(): void)` | `void` | **主路径**：持写锁（独占）跑 body，出口放锁 |
| `readLock()` / `readUnlock()` | `void` | 低层：阻塞取读锁 / 放 |
| `writeLock()` / `writeUnlock()` | `void` | 低层：阻塞取写锁（独占）/ 放 |
| `release()` | `void` | 提前毁清（幂等，要求无竞争方）；析构自动调用 |

## Once

首调执行 body，其余调用**等到执行完成后**直接返回（幂等）。
**同实例递归 `run` = 死锁**（调用方契约）。

| 成员 | 签名 | 语义 |
| --- | --- | --- |
| `run($body: fn(): void)` | `void` | 首调执行；并发调用等待完成；后续调用直接返回 |
| `isDone()` | `bool` | 是否已执行（诊断级） |
| `release()` | `void` | 提前毁清（幂等）；析构自动调用 |

## Semaphore

计数信号量（POSIX sem 同语义）。

| 成员 | 签名 | 语义 |
| --- | --- | --- |
| `__construct($permits: int)` | | 初始许可数（≤0 = 初始即阻塞，靠 release 放行） |
| `acquire()` | `void` | 阻塞取许可（拿到即减一） |
| `tryAcquire()` | `bool` | 非阻塞尝试；true = 拿到 |
| `release($n: int = 1)` | `void` | **归还 n 个许可**并唤醒等待者（`sem_post` 同款） |
| `close()` | `void` | 幂等毁清（要求无等待者） |

**命名警示**：`release($n)` 是归还许可，**不是**毁清——本类毁清叫 `close()`
（与 `Mutex.release` 语义不同）。

## Channel（IntChan / StrChan）

无泛型下的有界消息通道（同形：`IntChan` 收 `int`、`StrChan` 收 `string`）。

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

| 成员 | 签名 | 语义 |
| --- | --- | --- |
| `__construct($cap: int)` | — | 有界队列（cap ≥ 1） |
| `send(v)` | `!void` | 阻塞入队；**closed → error** |
| `trySend(v)` | `!bool` | 满 → `false` |
| `recv()` | `?int` / `?string` | 阻塞出队；**closed 且空 → `null`** |
| `close()` | `void` | 关闭；唤醒全部等待者 |

## spawnInt / spawnStr（返回值通道）

并行计算聚合场景免锁拿结果：

```php
use function Threads\spawnInt;

$t = spawnInt(function (): int {
    return shardSum();
}) or { error(ERR); };
$total = $t->join();               // ?int（无值 → null）
```

| 函数 | 签名 | 语义 |
| --- | --- | --- |
| `spawnInt($task: fn(): int)` | `!IntTask` | 起线程；`$t->join()` 返回 `?int` |
| `spawnStr($task: fn(): string)` | `!StrTask` | 起线程；`$t->join()` 返回 `?string` |

## ThreadPool

固定 N 工人常驻 + 任务队列。

```php
use Threads\ThreadPool;

$pool = new ThreadPool(4);              // 4 工人；可选 queueCap 背压
$pool->submit(function () use ($n): void {
    $n->inc();
}) or { error(ERR); };
$pool->waitIdle();                     // 队列与运行中任务全清后返回
$pool->shutdown();                     // 停收 + 等全部完成 + 工人退出
$pool->release();                      // 销毁（幂等）
```

| 成员 | 签名 | 语义 |
| --- | --- | --- |
| `__construct($workers: int, $queueCap: int = 0)` | | 起 N 个工作线程（≥1）；`queueCap <= 0` = 无界，`> 0` = 队列容量（满时 submit 阻塞，背压） |
| `submit($task: fn(): void)` | `!void` | 提交任务：无界立即返回；有界且满 → 阻塞至出队（停收唤醒 → 拒收 error）。已 shutdown → error |
| `shutdown()` | `!void` | 停止接收 + 等已提交任务全部完成 + 工人退出；幂等、阻塞至完成 |
| `waitIdle()` | `void` | 阻塞至队列与运行中任务全清（不停止接收） |
| `activeCount()` | `i64` | 诊断：队列中 + 运行中任务数 |
| `release()` | `void` | 销毁（未 shutdown 则内部先停收并等工人退出）；幂等；析构自动调用 |

- 任务契约与 `spawn` 相同：`fn (): void`、错误与主线程同规则；
  字面量任务的捕获环境随任务回收（见「使用须知」）。
- **忘记 shutdown**：池计入退出检查——main 返回时 panic 提示。
- 结果返回用 `spawnInt`/`spawnStr` 或 Channel 组合（池不带返回值通道）。
