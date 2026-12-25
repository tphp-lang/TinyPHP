/*
 * Threads 桥实现（doc/modules/Threads.md）——唯一 C TU。
 *
 * 结构：
 *   1. 平台原子原语（三级：gcc/clang __atomic → tcc x86_64 内联汇编 → pthread 兜底）
 *   2. 资源槽表（固定 4096；槽条目 alloc 时一次写就、free 清空——指针稳定，
 *      atomic 热路径免锁读；thread/mutex/cond 低频路径「锁内解析、锁外操作」）
 *   3. Thread（Task 由 trampoline 尾部统一 free——收尾路径无竞争）
 *   4. Mutex / CondVar（CRITICAL_SECTION+CONDITION_VARIABLE ↔ pthread）
 *   5. 退出检查（atexit：未 join/detach 句柄 > 0 → panic，Threads.md 使用须知）
 *
 * TPHP 约束（18 章 §6）：资源不借指针进 TPHP，槽表内 i64 id 引用。
 */

#include "Threads/bridge.h"

#include <stdlib.h>
#include <string.h>
#include <stdio.h>

#if defined(_WIN32)
#include <windows.h>
#include <process.h> /* _beginthreadex */
#else
#include <pthread.h>
#include <time.h>   /* clock_gettime：cond timedwait 绝对时间 */
#include <unistd.h> /* _exit：活线程 panic 立即死（不跑 atexit 清理） */
#endif

/* 任务专属 env 的最终释放由生成 C TU 导出的包装函数执行：
 * env 块在生成 C 中经 prelude.h 的 TPHP_ALLOC 分配，释放必须回到同一 TU 的 TPHP_FREE
 *（旧实现本 TU 自带 malloc/free 宏包含 tphp_callable.h，自定义分配器下跨堆释放）。 */
extern void tphp_task_env_release(void *env);

/* 与生成 C 的 Callable{fn, env} 同布局（仅在调用期间同步借用读取，不持有指针） */
typedef struct {
    void *fn;
    void *env;
} TphpCallableView;

/* ============================================================
 * 1. 平台原子原语（int64）
 *    语义对齐 C11 seq_cst；tcc x86_64 走内联汇编（prelude.h 同范式，
 *    tcc 无 __atomic/__sync 内建）。
 * ============================================================ */

#if (defined(__GNUC__) || defined(__clang__)) && !defined(__TINYC__)

static int64_t tatomic_load(int64_t *p)
{
    return __atomic_load_n(p, __ATOMIC_SEQ_CST);
}
static void tatomic_store(int64_t *p, int64_t v)
{
    __atomic_store_n(p, v, __ATOMIC_SEQ_CST);
}
static int64_t tatomic_swap(int64_t *p, int64_t v)
{
    return __atomic_exchange_n(p, v, __ATOMIC_SEQ_CST);
}
static int64_t tatomic_add(int64_t *p, int64_t d)
{
    return __atomic_add_fetch(p, d, __ATOMIC_SEQ_CST);
}
/* 真比较交换（对齐 expect 而非快照——expect 不匹配时不得写入）：
 * 仅当前值 == expect 才写 v；返回操作时实际旧值（成功 ⇔ 旧值 == expect）。 */
static int64_t tatomic_rmw_cas(int64_t *p, int64_t expect, int64_t v)
{
    int64_t old = expect;
    (void)__atomic_compare_exchange_n(p, &old, v, false, __ATOMIC_SEQ_CST, __ATOMIC_SEQ_CST);
    return old; /* 失败时 __atomic 回写实际旧值 */
}

#elif defined(__TINYC__) && (defined(__x86_64__) || defined(_WIN64))

/* tcc x86_64：对齐 8 字节 load 天然原子；xchgq 天然全屏障（SEQ_CST）。 */
static int64_t tatomic_load(int64_t *p)
{
    int64_t v = *(volatile int64_t *)p;
    __asm__ volatile("" : : : "memory");
    return v;
}
static int64_t tatomic_swap(int64_t *p, int64_t v)
{
    int64_t old = v;
    __asm__ volatile("xchgq (%1), %0" : "+r"(old) : "r"(p) : "memory");
    return old;
}
static void tatomic_store(int64_t *p, int64_t v)
{
    (void)tatomic_swap(p, v); /* xchgq 承担 SEQ_CST store */
}
/* 真比较交换（lock cmpxchgq；rax 入参 expect，硬件保证 expect 不匹配时不写入）。 */
static int64_t tatomic_rmw_cas(int64_t *p, int64_t expect, int64_t v)
{
    int64_t old = expect;
    __asm__ volatile("lock cmpxchgq %2, (%1)"
                     : "+a"(old)
                     : "r"(p), "r"(v)
                     : "memory", "cc");
    return old;
}
static int64_t tatomic_add(int64_t *p, int64_t d)
{
    /* cas 循环拿「新值」（xaddq 取不回旧值，两步读改写有竞态） */
    int64_t old, nv;
    do {
        old = tatomic_load(p);
        nv = old + d;
    } while (tatomic_rmw_cas(p, old, nv) != old);
    return nv;
}

#else
/* 兜底（tcc 非 x86_64 / exotic 编译器）：一把互斥保正确性（正确性优先）。
 * pthread 互斥仅 POSIX 可用；Windows 轨道（tcc/gcc/clang x86_64）不会落此。 */
#if !defined(_WIN32)
static pthread_mutex_t tatomic_fallback_lock = PTHREAD_MUTEX_INITIALIZER;
#endif

static int64_t tatomic_load(int64_t *p)
{
#if !defined(_WIN32)
    pthread_mutex_lock(&tatomic_fallback_lock);
#endif
    int64_t v = *p;
#if !defined(_WIN32)
    pthread_mutex_unlock(&tatomic_fallback_lock);
#endif
    return v;
}
static int64_t tatomic_swap(int64_t *p, int64_t v)
{
#if !defined(_WIN32)
    pthread_mutex_lock(&tatomic_fallback_lock);
#endif
    int64_t old = *p;
    *p = v;
#if !defined(_WIN32)
    pthread_mutex_unlock(&tatomic_fallback_lock);
#endif
    return old;
}
static void tatomic_store(int64_t *p, int64_t v)
{
    (void)tatomic_swap(p, v);
}
static int64_t tatomic_rmw_cas(int64_t *p, int64_t expect, int64_t v)
{
#if !defined(_WIN32)
    pthread_mutex_lock(&tatomic_fallback_lock);
#endif
    int64_t old = *p;
    if (old == expect) {
        *p = v; /* 真语义：expect 不匹配时不写入 */
    }
#if !defined(_WIN32)
    pthread_mutex_unlock(&tatomic_fallback_lock);
#endif
    return old;
}
static int64_t tatomic_add(int64_t *p, int64_t d)
{
#if !defined(_WIN32)
    pthread_mutex_lock(&tatomic_fallback_lock);
#endif
    *p = *p + d;
    int64_t nv = *p;
#if !defined(_WIN32)
    pthread_mutex_unlock(&tatomic_fallback_lock);
#endif
    return nv;
}
#endif

/* ============================================================
 * 2. 资源槽表（固定 4096；alloc 一次写就、free 清空，指针稳定）
 *    atomic 热路径免锁直读槽条目——固定表消除 realloc 迁移 UAF。
 * ============================================================ */

#define TPHP_THREADS_SLOT_MAX 4096

enum { SLOT_THREAD = 1, SLOT_MUTEX = 2, SLOT_COND = 3, SLOT_ATOMIC = 4, SLOT_POOL = 5 };

typedef struct {
    int used;
    int kind;
    void *res;   /* MutexStruct / CondStruct / int64_t* / Pool*（Thread 槽恒 NULL，不存已释放 Task） */
    int state;   /* thread 专用：0 = active（未 join/detach），1 = joined，2 = detached，3 = join 执行中 */
    int running; /* thread 专用：trampoline 尚未完成收尾（spawn 置 1，trampoline 尾在槽锁内清 0） */
    int refs;    /* thread 专用：TPHP Thread 句柄引用（spawn=1，release/析构清 0）；仅槽锁内访问 */
    int64_t handle; /* thread 专用：OS 线程句柄（Win HANDLE / pthread_t 位转），join/detach 后清零 */
} Slot;

static Slot slots[TPHP_THREADS_SLOT_MAX];
static int64_t slot_next = 1; /* 0 = 无效槽；slot 0 保留 */

/* 槽分配/回收互斥（Win32 初始化用 Interlocked 引导，避免双 Initialize） */
#if defined(_WIN32)
static CRITICAL_SECTION slot_lock;
static volatile LONG slot_lock_state = 0; /* 0=未初始化 1=初始化中 2=就绪 */
#define SLOT_LOCK_ENTER()                                                  \
    do {                                                                   \
        if (InterlockedCompareExchange(&slot_lock_state, 1, 0) == 0) {     \
            InitializeCriticalSection(&slot_lock);                         \
            InterlockedExchange(&slot_lock_state, 2);                      \
        } else {                                                           \
            while (InterlockedCompareExchange(&slot_lock_state, 0, 0) != 2) { \
                Sleep(0);                                                  \
            }                                                              \
        }                                                                  \
        EnterCriticalSection(&slot_lock);                                  \
    } while (0)
#define SLOT_LOCK_LEAVE() LeaveCriticalSection(&slot_lock)
#else
static pthread_mutex_t slot_lock = PTHREAD_MUTEX_INITIALIZER;
#define SLOT_LOCK_ENTER() pthread_mutex_lock(&slot_lock)
#define SLOT_LOCK_LEAVE() pthread_mutex_unlock(&slot_lock)
#endif

static void slot_nomem(void)
{
    fprintf(stderr, "panic: Threads: out of memory\n");
    exit(1);
}

static int64_t slot_alloc(int kind, void *res)
{
    SLOT_LOCK_ENTER();
    int64_t id = 0;
    for (int64_t i = 1; i < TPHP_THREADS_SLOT_MAX; i++) {
        if (!slots[i].used) {
            id = i;
            break;
        }
    }
    if (id == 0) {
        SLOT_LOCK_LEAVE();
        fprintf(stderr,
                "panic: Threads: slot table exhausted (%d) - release handles or raise TPHP_THREADS_SLOT_MAX\n",
                TPHP_THREADS_SLOT_MAX);
        exit(1);
    }
    Slot *s = &slots[id];
    s->used = 1;
    s->kind = kind;
    s->res = res;
    s->state = 0;
    s->running = 0;
    s->refs = 1;
    s->handle = 0;
    SLOT_LOCK_LEAVE();
    return id;
}

/* 取槽（校验 kind）；无效返回 NULL。
 * 注意：仅不加锁读取的单线程/已同步路径可直接调用；Thread 生命周期路径一律在 SLOT_LOCK 内调用。 */
static Slot *slot_get(int64_t id, int kind)
{
    if (id <= 0 || id >= TPHP_THREADS_SLOT_MAX) {
        return NULL;
    }
    Slot *s = &slots[id];
    if (!s->used || s->kind != kind) {
        return NULL;
    }
    return s;
}

/* 调用方须已持有 SLOT_LOCK。 */
static void slot_free_locked(int64_t id)
{
    if (id > 0 && id < TPHP_THREADS_SLOT_MAX) {
        slots[id].used = 0;
        slots[id].kind = 0;
        slots[id].res = NULL;
        slots[id].state = 0;
        slots[id].running = 0;
        slots[id].refs = 0;
        slots[id].handle = 0;
    }
}

static void slot_free(int64_t id)
{
    SLOT_LOCK_ENTER();
    slot_free_locked(id);
    SLOT_LOCK_LEAVE();
}

/* 调用方须已持有 SLOT_LOCK：Thread 槽只有在「无句柄引用（refs=0）+ 已完成 join/detach
 *（state 1/2）+ trampoline 已清 running」三条件同时满足时才回收，杜绝 ABA 与 OS 句柄泄漏。 */
static void thread_slot_try_free_locked(int64_t id, Slot *s)
{
    if (s == NULL || !s->used || s->kind != SLOT_THREAD || s->refs > 0) {
        return;
    }
    if ((s->state == 1 || s->state == 2) && !s->running) {
        slot_free_locked(id);
    }
}

/* ============================================================
 * 3. Thread
 * ============================================================ */

typedef struct {
    void *fn;  /* TPHP 生成的 thunk */
    void *env; /* 捕获环境（可为 NULL）：taskOwned 尾释放，全局链不动 */
    int64_t slot_id; /* 归属槽（trampoline 尾在槽锁内清 running 并尝试回收） */
    /* OS 线程句柄不在 Task——trampoline 尾部 free(Task) 后 join/detach 仍要
     * 用句柄，存槽 Slot.handle（静态表），本结构只活在线程自己手里 */
} Task;

static int64_t pending_count = 0; /* spawn 起、join/detach 止（始终经原子原语访问） */

/* ---- 退出检查（Threads.md 使用须知）：main 返回时未收尾句柄 > 0 → panic ---- */

static void threads_exit_check(void)
{
    static int ran = 0;
    if (ran) {
        return; /* panic → exit → atexit 重入防护 */
    }
    ran = 1;
    int64_t pending = tatomic_load(&pending_count);
    if (pending > 0) {
        fprintf(stderr,
                "panic: %lld thread(s) still running at exit - join or detach first\n",
                (long long)pending);
        /* _exit 而非 exit：此刻必有活线程，跑 atexit 清理（静态属性/env 回收）
         * 会与它们并发竞争（TSan data race 实证）——panic 即死不清理（§9.3
         * 同哲学），进程由 OS 整体回收；stderr无缓冲，报告已刷出 */
        _exit(1);
    }
}

static void ensure_exit_check_registered(void)
{
    static int64_t registered = 0; /* int64：与原子原语宽度一致 */
    /* 首次 spawn 经槽锁串行到达——注册本身无并发 */
    if (tatomic_rmw_cas(&registered, 0, 1) == 0) {
        /* registered 0→1：本线程赢得注册权；atexit LIFO：后注册先跑
         * → 先于 env 回收/统计报告执行。 */
        atexit(threads_exit_check);
    }
}

/* trampoline：TPHP 闭包入口。错误模型与主线程一致（Threads.md 使用须知）：
 * !T 调用未 or{} 即 panic 进程；TLS 错误通道由 tphp_tls_state() 惰性建立。 */
#if defined(_WIN32)
static unsigned __stdcall trampoline(void *arg)
#else
static void *trampoline(void *arg)
#endif
{
    Task *t = (Task *)arg;
    ((void (*)(void *))t->fn)(t->env);
    /* 任务专属 env 收尾释放：回到生成 C TU 用匹配的分配器宏释放（fn panic 即进程终止，无此路径）。 */
    tphp_task_env_release(t->env);
    /* running 清零与槽回收判定放在同一槽锁临界区：解锁后除 free(t) 外不再访问
     * slots/slot_id，杜绝槽被回收复用后的 ABA 写入。 */
    SLOT_LOCK_ENTER();
    Slot *s = slot_get(t->slot_id, SLOT_THREAD);
    if (s != NULL) {
        s->running = 0;
        thread_slot_try_free_locked(t->slot_id, s);
    }
    SLOT_LOCK_LEAVE();
    free(t);
#if defined(_WIN32)
    return 0;
#else
    return NULL;
#endif
}

int64_t threads_thread_spawn(void *callable)
{
    /* callable 指向 TPHP 栈上的 Callable{fn, env}（借用）——立即拷贝双字。 */
    TphpCallableView *c = (TphpCallableView *)callable;
    Task *t = (Task *)malloc(sizeof(Task));
    if (t == NULL) {
        slot_nomem();
    }
    t->fn = c->fn;
    t->env = c->env;
    t->slot_id = 0;

    /* 槽内不存 Task 指针（trampoline 会 free(t)），只存静态槽元数据与 OS 句柄 */
    int64_t id = slot_alloc(SLOT_THREAD, NULL);
    t->slot_id = id;

    SLOT_LOCK_ENTER();
    Slot *s0 = slot_get(id, SLOT_THREAD);
    if (s0 != NULL) {
        s0->running = 1; /* 先置运行态再起线程，isAlive 启动窗口不假阴性 */
    }
    SLOT_LOCK_LEAVE();

    ensure_exit_check_registered();
    tatomic_add(&pending_count, 1);

#if defined(_WIN32)
    uintptr_t h = _beginthreadex(NULL, 0, trampoline, t, 0, NULL);
    if (h == 0) {
#else
    pthread_t h;
    if (pthread_create(&h, NULL, trampoline, t) != 0) {
#endif
        /* 创建失败：回滚槽与计数，任务专属 env 也须释放（否则未起跑即漏 env） */
        tatomic_add(&pending_count, -1);
        SLOT_LOCK_ENTER();
        Slot *sf = slot_get(id, SLOT_THREAD);
        if (sf != NULL) {
            sf->running = 0;
            sf->refs = 0;
        }
        slot_free_locked(id);
        SLOT_LOCK_LEAVE();
        tphp_task_env_release(t->env);
        free(t);
        return 0;
    }
    /* 句柄入槽（锁内写）：C spawn 返回后才构造 TPHP Thread 对象并暴露 id */
    SLOT_LOCK_ENTER();
    Slot *s = slot_get(id, SLOT_THREAD);
    if (s != NULL) {
        s->handle = (int64_t)h;
    }
    SLOT_LOCK_LEAVE();
    return id;
}

void threads_thread_handle_drop(int64_t slot)
{
    SLOT_LOCK_ENTER();
    Slot *s = slot_get(slot, SLOT_THREAD);
    if (s != NULL) {
        if (s->refs > 0) {
            s->refs--;
        }
        thread_slot_try_free_locked(slot, s);
    }
    SLOT_LOCK_LEAVE();
}

void threads_callable_env_release(void *callable)
{
    if (callable == NULL) {
        return;
    }
    TphpCallableView *c = (TphpCallableView *)callable;
    tphp_task_env_release(c->env);
}

int64_t threads_thread_join(int64_t slot)
{
    for (;;) {
        SLOT_LOCK_ENTER();
        Slot *s = slot_get(slot, SLOT_THREAD);
        if (s == NULL || s->state == 2) {
            SLOT_LOCK_LEAVE();
            return 1; /* 无效/已 detach：不可 join */
        }
        if (s->state == 1) {
            SLOT_LOCK_LEAVE();
            return 0; /* 幂等：已 join */
        }
        if (s->state == 3) {
            /* 另一线程正在 join 同一槽：锁外短暂等待后复查（防双重 pthread_join/CloseHandle） */
            SLOT_LOCK_LEAVE();
#if defined(_WIN32)
            Sleep(1);
#else
            usleep(1000);
#endif
            continue;
        }
        if (s->handle == 0) {
            SLOT_LOCK_LEAVE();
            return 1;
        }
        s->state = 3; /* join 执行中：阻止并发 detach/join 与槽回收 */
        int64_t h = s->handle;
        SLOT_LOCK_LEAVE();

        /* 阻塞等待期间绝不持 SLOT_LOCK——trampoline 尾清 running 需要拿同一把锁，持锁等待必死锁 */
#if defined(_WIN32)
        DWORD wrc = WaitForSingleObject((HANDLE)h, INFINITE);
        if (wrc == WAIT_FAILED) {
            SLOT_LOCK_ENTER();
            Slot *sr = slot_get(slot, SLOT_THREAD);
            if (sr != NULL && sr->state == 3) {
                sr->state = 0;
            }
            SLOT_LOCK_LEAVE();
            return 1;
        }
        CloseHandle((HANDLE)h);
#else
        int prc = pthread_join((pthread_t)h, NULL);
        if (prc != 0) {
            SLOT_LOCK_ENTER();
            Slot *sr = slot_get(slot, SLOT_THREAD);
            if (sr != NULL && sr->state == 3) {
                sr->state = 0;
            }
            SLOT_LOCK_LEAVE();
            return 1;
        }
#endif

        SLOT_LOCK_ENTER();
        Slot *s2 = slot_get(slot, SLOT_THREAD);
        if (s2 != NULL) {
            s2->handle = 0;
            s2->running = 0;
            s2->state = 1;
            tatomic_add(&pending_count, -1);
            thread_slot_try_free_locked(slot, s2);
        }
        SLOT_LOCK_LEAVE();
        return 0;
    }
}

int64_t threads_thread_detach(int64_t slot)
{
    int64_t h;
    SLOT_LOCK_ENTER();
    Slot *s = slot_get(slot, SLOT_THREAD);
    if (s == NULL || s->state != 0 || s->handle == 0) {
        SLOT_LOCK_LEAVE();
        return 1; /* 已 join/detach/join 中/无效 */
    }
    h = s->handle;
    s->state = 2; /* 先占状态位，阻止并发 join 同时进入 OS 等待 */
    SLOT_LOCK_LEAVE();

#if defined(_WIN32)
    int ok = (CloseHandle((HANDLE)h) != 0); /* Close = 分离，线程照跑 */
#else
    int ok = (pthread_detach((pthread_t)h) == 0);
#endif

    SLOT_LOCK_ENTER();
    Slot *s2 = slot_get(slot, SLOT_THREAD);
    if (!ok) {
        if (s2 != NULL && s2->state == 2) {
            s2->state = 0;
        }
        SLOT_LOCK_LEAVE();
        return 1;
    }
    if (s2 != NULL) {
        s2->handle = 0;
        tatomic_add(&pending_count, -1);
        /* 若句柄已释放且线程也已收尾，立即回收槽；否则留给 trampoline 尾/析构尾回收 */
        thread_slot_try_free_locked(slot, s2);
    }
    SLOT_LOCK_LEAVE();
    return 0;
}

int threads_thread_alive(int64_t slot)
{
    SLOT_LOCK_ENTER();
    Slot *s = slot_get(slot, SLOT_THREAD);
    int alive = (s != NULL && s->state == 0 && s->running != 0) ? 1 : 0;
    SLOT_LOCK_LEAVE();
    return alive;
}

int64_t threads_thread_pending(void)
{
    return tatomic_load(&pending_count);
}

int64_t threads_current_id(void)
{
#if defined(_WIN32)
    return (int64_t)GetCurrentThreadId();
#else
    return (int64_t)(intptr_t)pthread_self();
#endif
}

/* ============================================================
 * 4. Mutex / CondVar（低频路径：锁内解析、锁外操作——无死锁风险）
 * ============================================================ */

#if defined(_WIN32)
typedef CRITICAL_SECTION TphpMutex;

/* tcc 自带 win32 头无 Vista+ 条件变量（Sqlite c.tp 同款处境）——
 * 统一 GetProcAddress 动态加载（gcc/clang-win 也走同一路径，忽略链接器差异）。 */
typedef struct { void *ptr; } TphpCond;
static void (WINAPI *tp_InitializeConditionVariable)(TphpCond *) = NULL;
static BOOL (WINAPI *tp_SleepConditionVariableCS)(TphpCond *, CRITICAL_SECTION *, DWORD) = NULL;
static void (WINAPI *tp_WakeConditionVariable)(TphpCond *) = NULL;
static void (WINAPI *tp_WakeAllConditionVariable)(TphpCond *) = NULL;

static void threads_cond_api_init(void)
{
    static int done = 0;
    if (done) {
        return;
    }
    HMODULE k = GetModuleHandleA("kernel32.dll");
    if (k == NULL) {
        fprintf(stderr, "panic: Threads: kernel32 not loaded\n");
        exit(1);
    }
    tp_InitializeConditionVariable = (void (WINAPI *)(TphpCond *))GetProcAddress(k, "InitializeConditionVariable");
    tp_SleepConditionVariableCS = (BOOL (WINAPI *)(TphpCond *, CRITICAL_SECTION *, DWORD))GetProcAddress(k, "SleepConditionVariableCS");
    tp_WakeConditionVariable = (void (WINAPI *)(TphpCond *))GetProcAddress(k, "WakeConditionVariable");
    tp_WakeAllConditionVariable = (void (WINAPI *)(TphpCond *))GetProcAddress(k, "WakeAllConditionVariable");
    if (tp_InitializeConditionVariable == NULL || tp_SleepConditionVariableCS == NULL
        || tp_WakeConditionVariable == NULL || tp_WakeAllConditionVariable == NULL) {
        fprintf(stderr, "panic: Threads: Windows Vista+ required (condition variables)\n");
        exit(1);
    }
    done = 1;
}

#define TMUTEX_INIT(m) InitializeCriticalSection(m)
#define TMUTEX_DESTROY(m) DeleteCriticalSection(m)
#define TMUTEX_LOCK(m) EnterCriticalSection(m)
#define TMUTEX_UNLOCK(m) LeaveCriticalSection(m)
#define TMUTEX_TRY(m) (TryEnterCriticalSection(m) ? 1 : 0)
#define TCOND_INIT(c) (threads_cond_api_init(), tp_InitializeConditionVariable((TphpCond *)(c)))
#define TCOND_DESTROY(c) ((void)0) /* CONDITION_VARIABLE 无销毁（Vista 语义） */
#define TCOND_WAIT(c, m) tp_SleepConditionVariableCS((TphpCond *)(c), (m), INFINITE)
/* 0 = 唤醒；1 = 超时（SleepConditionVariableCS FALSE 且唯一常见失败即
 * WAIT_TIMEOUT——其余错误按超时上报，TPHP 侧谓词复查兜底）。 */
#define TCOND_TIMEDWAIT(c, m, ms) (tp_SleepConditionVariableCS((TphpCond *)(c), (m), (DWORD)(ms)) ? 0 : 1)
#define TCOND_SIGNAL(c) tp_WakeConditionVariable((TphpCond *)(c))
#define TCOND_BROADCAST(c) tp_WakeAllConditionVariable((TphpCond *)(c))
#else
typedef pthread_mutex_t TphpMutex;
typedef pthread_cond_t TphpCond;
#define TMUTEX_INIT(m) pthread_mutex_init(m, NULL)
#define TMUTEX_DESTROY(m) pthread_mutex_destroy(m)
#define TMUTEX_LOCK(m) pthread_mutex_lock(m)
#define TMUTEX_UNLOCK(m) pthread_mutex_unlock(m)
#define TMUTEX_TRY(m) (pthread_mutex_trylock(m) == 0 ? 1 : 0)
#define TCOND_INIT(c) pthread_cond_init(c, NULL)
#define TCOND_DESTROY(c) pthread_cond_destroy(c)
#define TCOND_WAIT(c, m) pthread_cond_wait(c, m)
/* pthread_cond_timedwait 要绝对时间——CLOCK_REALTIME + 相对 ms（0=唤醒,1=超时） */
static int tcond_timedwait_posix(TphpCond *c, TphpMutex *m, long long ms)
{
    struct timespec ts;
    if (clock_gettime(CLOCK_REALTIME, &ts) != 0) {
        return 1;
    }
    ts.tv_sec += (time_t)(ms / 1000);
    ts.tv_nsec += (long)(ms % 1000) * 1000000L;
    if (ts.tv_nsec >= 1000000000L) {
        ts.tv_sec += 1;
        ts.tv_nsec -= 1000000000L;
    }
    return pthread_cond_timedwait(c, m, &ts) == 0 ? 0 : 1;
}
#define TCOND_TIMEDWAIT(c, m, ms) tcond_timedwait_posix((c), (m), (ms))
#define TCOND_SIGNAL(c) pthread_cond_signal(c)
#define TCOND_BROADCAST(c) pthread_cond_broadcast(c)
#endif

int64_t threads_mutex_new(void)
{
    TphpMutex *m = (TphpMutex *)malloc(sizeof(TphpMutex));
    if (m == NULL) {
        slot_nomem();
    }
    TMUTEX_INIT(m);
    return slot_alloc(SLOT_MUTEX, m);
}

void threads_mutex_destroy(int64_t slot)
{
    SLOT_LOCK_ENTER();
    Slot *s = slot_get(slot, SLOT_MUTEX);
    if (s != NULL && s->res != NULL) {
        TMUTEX_DESTROY((TphpMutex *)s->res);
        free(s->res);
        s->res = NULL;
    }
    SLOT_LOCK_LEAVE();
    slot_free(slot);
}

/* 锁内解析（错误：槽已释放 → panic，与越界即 panic 同哲学）。 */
static TphpMutex *mutex_of_locked(int64_t slot)
{
    Slot *s = slot_get(slot, SLOT_MUTEX);
    if (s == NULL) {
        fprintf(stderr, "panic: Threads: mutex slot %lld is released\n", (long long)slot);
        exit(1);
    }
    return (TphpMutex *)s->res;
}

void threads_mutex_lock(int64_t slot)
{
    SLOT_LOCK_ENTER();
    TphpMutex *m = mutex_of_locked(slot);
    SLOT_LOCK_LEAVE();
    TMUTEX_LOCK(m);
}

void threads_mutex_unlock(int64_t slot)
{
    SLOT_LOCK_ENTER();
    TphpMutex *m = mutex_of_locked(slot);
    SLOT_LOCK_LEAVE();
    TMUTEX_UNLOCK(m);
}

int threads_mutex_trylock(int64_t slot)
{
    SLOT_LOCK_ENTER();
    TphpMutex *m = mutex_of_locked(slot);
    SLOT_LOCK_LEAVE();
    return TMUTEX_TRY(m);
}

int64_t threads_cond_new(void)
{
    TphpCond *c = (TphpCond *)malloc(sizeof(TphpCond));
    if (c == NULL) {
        slot_nomem();
    }
    TCOND_INIT(c);
    return slot_alloc(SLOT_COND, c);
}

void threads_cond_destroy(int64_t slot)
{
    SLOT_LOCK_ENTER();
    Slot *s = slot_get(slot, SLOT_COND);
    if (s != NULL && s->res != NULL) {
        TCOND_DESTROY((TphpCond *)s->res);
        free(s->res);
        s->res = NULL;
    }
    SLOT_LOCK_LEAVE();
    slot_free(slot);
}

static TphpCond *cond_of_locked(int64_t slot)
{
    Slot *s = slot_get(slot, SLOT_COND);
    if (s == NULL) {
        fprintf(stderr, "panic: Threads: cond slot %lld is released\n", (long long)slot);
        exit(1);
    }
    return (TphpCond *)s->res;
}

void threads_cond_wait(int64_t cond_slot, int64_t mutex_slot)
{
    SLOT_LOCK_ENTER();
    TphpCond *c = cond_of_locked(cond_slot);
    TphpMutex *m = mutex_of_locked(mutex_slot);
    SLOT_LOCK_LEAVE();
    TCOND_WAIT(c, m);
}

int threads_cond_timedwait(int64_t cond_slot, int64_t mutex_slot, int64_t ms)
{
    SLOT_LOCK_ENTER();
    TphpCond *c = cond_of_locked(cond_slot);
    TphpMutex *m = mutex_of_locked(mutex_slot);
    SLOT_LOCK_LEAVE();
    return TCOND_TIMEDWAIT(c, m, (long long)ms);
}

void threads_cond_signal(int64_t slot)
{
    SLOT_LOCK_ENTER();
    TphpCond *c = cond_of_locked(slot);
    SLOT_LOCK_LEAVE();
    TCOND_SIGNAL(c);
}

void threads_cond_broadcast(int64_t slot)
{
    SLOT_LOCK_ENTER();
    TphpCond *c = cond_of_locked(slot);
    SLOT_LOCK_LEAVE();
    TCOND_BROADCAST(c);
}

/* ============================================================
 * 5. Atomic（int64 承载；AtomicBool 值域 0/1 复用同套）
 *    热路径：槽条目免锁直读（固定表保证指针稳定）。
 * ============================================================ */

int64_t threads_atomic_new(int64_t init)
{
    int64_t *v = (int64_t *)malloc(sizeof(int64_t));
    if (v == NULL) {
        slot_nomem();
    }
    *v = init;
    return slot_alloc(SLOT_ATOMIC, v);
}

void threads_atomic_destroy(int64_t slot)
{
    SLOT_LOCK_ENTER();
    Slot *s = slot_get(slot, SLOT_ATOMIC);
    if (s != NULL && s->res != NULL) {
        free(s->res);
        s->res = NULL;
    }
    SLOT_LOCK_LEAVE();
    slot_free(slot);
}

static int64_t *atomic_of(int64_t slot)
{
    /* 免锁：固定槽表 + res alloc 时一次写就 */
    Slot *s = slot_get(slot, SLOT_ATOMIC);
    if (s == NULL) {
        fprintf(stderr, "panic: Threads: atomic slot %lld is released\n", (long long)slot);
        exit(1);
    }
    return (int64_t *)s->res;
}

int64_t threads_atomic_load(int64_t slot)
{
    return tatomic_load(atomic_of(slot));
}

void threads_atomic_store(int64_t slot, int64_t v)
{
    tatomic_store(atomic_of(slot), v);
}

int64_t threads_atomic_add(int64_t slot, int64_t d)
{
    return tatomic_add(atomic_of(slot), d);
}

int64_t threads_atomic_swap(int64_t slot, int64_t v)
{
    return tatomic_swap(atomic_of(slot), v);
}

int64_t threads_atomic_cas(int64_t slot, int64_t expect, int64_t v)
{
    return tatomic_rmw_cas(atomic_of(slot), expect, v);
}

/* ============================================================
 * 5. ThreadPool（Threads.md ThreadPool）
 *    闭包任务队列 + N 工人线程。**队列与工人全在 C**——fn 类型不能作字段
 *    （$this->f() 解析为方法调用）也不能作数组元素（实测），TPHP 层存不了
 *    闭包队列，此 C 岛是语言边界所迫（非平台分叉）。TPHP 侧 ThreadPool 薄封装。
 * ============================================================ */

typedef struct PoolTask {
    void *fn;
    void *env;
    struct PoolTask *next;
} PoolTask;

typedef struct {
    TphpMutex qm;        /* 队列 + 状态锁 */
    TphpCond qNotEmpty;  /* 任务到达 → 唤醒工人 */
    TphpCond qNotFull;   /* 队列出队 → 唤醒被背压阻塞的 submit（cap > 0 才有等待方） */
    TphpCond qDrained;   /* pending 归零 → 唤醒 waitIdle/shutdown 等待方 */
    PoolTask *head;
    PoolTask *tail;
    int64_t pending;     /* 队列中 + 运行中（qm 保护） */
    int64_t queued;      /* 仅队列中（背压计数；pending 含运行中，二者语义不同） */
    int64_t cap;         /* 队列容量：<= 0 = 无界；> 0 = 满时 submit 阻塞（背压） */
    int shutting;        /* 1 = 停收（qm 保护） */
    int shut_state;      /* 0 = 运行中，1 = 停收/回收工人进行中，2 = 工人已全部 join（qm 保护） */
    int pending_counted; /* 1 = 本池仍计入全局 pending_count（qm 保护；首次 shutdown 清零并减计数） */
    int nworkers;
#if defined(_WIN32)
    uintptr_t *handles;
#else
    pthread_t *handles;
#endif
    int64_t slot_id;
} Pool;

/* 工人循环：取任务 → 跑 → env 收尾 → pending--。shutting 且队空 → 退出。 */
#if defined(_WIN32)
static unsigned __stdcall pool_worker(void *arg)
#else
static void *pool_worker(void *arg)
#endif
{
    Pool *p = (Pool *)arg;
    for (;;) {
        TMUTEX_LOCK(&p->qm);
        while (p->head == NULL && !p->shutting) {
            TCOND_WAIT(&p->qNotEmpty, &p->qm);
        }
        if (p->head == NULL) { /* shutting 且队空（pending>0 = 任务都在别的工人手里，本工人可退） */
            TMUTEX_UNLOCK(&p->qm);
            break;
        }
        PoolTask *t = p->head;
        p->head = t->next;
        if (p->head == NULL) {
            p->tail = NULL;
        }
        p->queued--; /* 出队即腾出队列位 → 放行被背压阻塞的 submit */
        if (p->cap > 0) {
            TCOND_SIGNAL(&p->qNotFull);
        }
        TMUTEX_UNLOCK(&p->qm);

        ((void (*)(void *))t->fn)(t->env); /* 线程体与主线程同规则（§9.3：未 or{} 即 panic） */
        tphp_task_env_release(t->env);      /* 任务型 env 经生成 C 分配器收尾；全局链 env no-op */
        free(t);

        TMUTEX_LOCK(&p->qm);
        p->pending--;
        if (p->pending == 0) {
            TCOND_SIGNAL(&p->qDrained);
        }
        TMUTEX_UNLOCK(&p->qm);
    }
#if defined(_WIN32)
    return 0;
#else
    return NULL;
#endif
}

static Pool *pool_of(int64_t slot)
{
    Pool *p = NULL;
    SLOT_LOCK_ENTER();
    Slot *s = slot_get(slot, SLOT_POOL);
    if (s != NULL) {
        p = (Pool *)s->res;
    }
    SLOT_LOCK_LEAVE();
    if (p == NULL) {
        fprintf(stderr, "panic: Threads: pool slot %lld is released\n", (long long)slot);
        exit(1);
    }
    return p;
}

int64_t threads_pool_new(int64_t workers, int64_t queueCap)
{
    if (workers < 1) {
        workers = 1;
    }
    Pool *p = (Pool *)malloc(sizeof(Pool));
    if (p == NULL) {
        goto fail_oom;
    }
    memset(p, 0, sizeof(Pool));
    TMUTEX_INIT(&p->qm);
    TCOND_INIT(&p->qNotEmpty);
    TCOND_INIT(&p->qNotFull);
    TCOND_INIT(&p->qDrained);
    p->cap = queueCap < 0 ? 0 : queueCap; /* <= 0 = 无界（负值按无界，免构造器 !T） */
    p->nworkers = (int)workers;
#if defined(_WIN32)
    p->handles = (uintptr_t *)malloc(sizeof(uintptr_t) * (size_t)workers);
#else
    p->handles = (pthread_t *)malloc(sizeof(pthread_t) * (size_t)workers);
#endif
    if (p->handles == NULL) {
        TCOND_DESTROY(&p->qDrained);
        TCOND_DESTROY(&p->qNotFull);
        TCOND_DESTROY(&p->qNotEmpty);
        TMUTEX_DESTROY(&p->qm);
        free(p);
        goto fail_oom;
    }
    for (int i = 0; i < p->nworkers; i++) {
#if defined(_WIN32)
        p->handles[i] = _beginthreadex(NULL, 0, pool_worker, p, 0, NULL);
        if (p->handles[i] == 0) {
#else
        if (pthread_create(&p->handles[i], NULL, pool_worker, p) != 0) {
#endif
            /* 起一半失败：停收 + join 已起工人 + 清理 → panic（构造器无 !T） */
            TMUTEX_LOCK(&p->qm);
            p->shutting = 1;
            TCOND_BROADCAST(&p->qNotEmpty);
            TMUTEX_UNLOCK(&p->qm);
            for (int j = 0; j < i; j++) {
#if defined(_WIN32)
                WaitForSingleObject((HANDLE)p->handles[j], INFINITE);
                CloseHandle((HANDLE)p->handles[j]);
#else
                pthread_join(p->handles[j], NULL);
#endif
            }
            TCOND_DESTROY(&p->qDrained);
            TCOND_DESTROY(&p->qNotFull);
            TCOND_DESTROY(&p->qNotEmpty);
            TMUTEX_DESTROY(&p->qm);
            free(p->handles);
            free(p);
            goto fail_oom;
        }
    }
    p->slot_id = slot_alloc(SLOT_POOL, p);
    /* 计入退出检查（§9.1）：首次 shutdown 完成停收即核减一次（destroy 不重复减） */
    p->pending_counted = 1;
    tatomic_add(&pending_count, 1);
    return p->slot_id;

fail_oom:
    fprintf(stderr, "panic: Threads: cannot create thread pool workers\n");
    exit(1);
}

int threads_pool_submit(int64_t slot, void *callable)
{
    void **c = (void **)callable;
    Pool *p = pool_of(slot);
    PoolTask *t = (PoolTask *)malloc(sizeof(PoolTask));
    if (t == NULL) {
        fprintf(stderr, "panic: Threads: pool task alloc failed\n");
        exit(1);
    }
    t->fn = c[0];
    t->env = c[1];
    t->next = NULL;
    TMUTEX_LOCK(&p->qm);
    /* 有界背压（cap > 0）：队列满 → 阻塞至工人出队或停收唤醒 */
    while (p->cap > 0 && p->queued >= p->cap && !p->shutting) {
        TCOND_WAIT(&p->qNotFull, &p->qm);
    }
    if (p->shutting) {
        TMUTEX_UNLOCK(&p->qm);
        /* 拒收时释放任务专属 env（字面量提交被拒 → 未入队无人收尾；全局链 env
         * 此处 no-op，仍由创建者持有到 atexit） */
        tphp_task_env_release(t->env);
        free(t);
        return 1; /* 停收 */
    }
    if (p->tail != NULL) {
        p->tail->next = t;
    } else {
        p->head = t;
    }
    p->tail = t;
    p->queued++;
    p->pending++;
    TCOND_SIGNAL(&p->qNotEmpty);
    TMUTEX_UNLOCK(&p->qm);
    return 0;
}

/* 停收 + 等任务排空 + join 全部工人（不持 SLOT_LOCK 执行，防与池操作/句柄操作锁序死锁）。
 * shut_state 1 期间其他 shutdown 调用方在 qDrained 上等 state=2，绝不重复 join 同一批工人。 */
static void pool_shutdown_inner(Pool *p)
{
    TMUTEX_LOCK(&p->qm);
    for (;;) {
        if (p->shut_state == 2) {
            TMUTEX_UNLOCK(&p->qm);
            return;
        }
        if (p->shut_state == 0) {
            break;
        }
        TCOND_WAIT(&p->qDrained, &p->qm);
    }
    p->shut_state = 1;
    p->shutting = 1;
    if (p->pending_counted) {
        p->pending_counted = 0;
        tatomic_add(&pending_count, -1);
    }
    TCOND_BROADCAST(&p->qNotEmpty);
    TCOND_BROADCAST(&p->qNotFull);
    while (p->pending > 0) {
        TCOND_WAIT(&p->qDrained, &p->qm);
    }
    TMUTEX_UNLOCK(&p->qm);

    for (int i = 0; i < p->nworkers; i++) {
#if defined(_WIN32)
        WaitForSingleObject((HANDLE)p->handles[i], INFINITE);
        CloseHandle((HANDLE)p->handles[i]);
#else
        pthread_join(p->handles[i], NULL);
#endif
    }

    TMUTEX_LOCK(&p->qm);
    p->shut_state = 2;
    TCOND_BROADCAST(&p->qDrained);
    TMUTEX_UNLOCK(&p->qm);
}

int threads_pool_shutdown(int64_t slot)
{
    Pool *p = pool_of(slot);
    pool_shutdown_inner(p);
    return 0;
}

void threads_pool_wait_idle(int64_t slot)
{
    Pool *p = pool_of(slot);
    TMUTEX_LOCK(&p->qm);
    while (p->pending > 0 && !p->shutting) {
        TCOND_WAIT(&p->qDrained, &p->qm);
    }
    TMUTEX_UNLOCK(&p->qm);
}

int64_t threads_pool_active(int64_t slot)
{
    Pool *p = pool_of(slot);
    TMUTEX_LOCK(&p->qm);
    int64_t n = p->pending;
    TMUTEX_UNLOCK(&p->qm);
    return n;
}

void threads_pool_destroy(int64_t slot)
{
    Pool *p = NULL;
    SLOT_LOCK_ENTER();
    Slot *s = slot_get(slot, SLOT_POOL);
    if (s != NULL && s->res != NULL) {
        p = (Pool *)s->res;
        s->res = NULL; /* 摘内指针但保持 used=1 占位：阻止并发重复进入，且槽不会被提前分配给他人 */
    }
    SLOT_LOCK_LEAVE();
    if (p == NULL) {
        return; /* 幂等：已释放/无效槽不再误减 pending_count */
    }

    pool_shutdown_inner(p); /* 内部先停收 + join 全部工人（未 shutdown 自动停收；已 shutdown 幂等） */

    /* 工人已全部 join，安全销毁内嵌同步原语（旧实现漏销毁 3 个 pthread_cond_t） */
    TCOND_DESTROY(&p->qDrained);
    TCOND_DESTROY(&p->qNotFull);
    TCOND_DESTROY(&p->qNotEmpty);
    TMUTEX_DESTROY(&p->qm);
    free(p->handles);
    free(p);
    slot_free(slot); /* 全程仅此一次释放槽占位 */
}
