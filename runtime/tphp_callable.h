/*
 * Callable：闭包 / C 函数指针（doc/guide/closure.md）。
 *
 * 闭包值 = {fn, env}：fn 指向生成的 thunk（末参数为环境指针），
 * env 为捕获环境 / 引用盒子（tphp_env_alloc 登记，进程退出统一回收，
 * 析构先于释放执行以递减捕获的堆值引用）。
 */
#ifndef TPHP_CALLABLE_H
#define TPHP_CALLABLE_H

typedef struct {
    void *fn;
    void *env;
} Callable;

/* ------------------------------------------------ 闭包环境 / 引用盒子登记表 */

typedef struct TphpEnvBlock {
    struct TphpEnvBlock *next;
    void (*dtor)(void *env); /* 可为 NULL */
    int taskOwned; /* 1 = spawn 任务专属（Threads.md 使用须知：不入链，
                   * trampoline 收尾按 env 反查释放——高频短命任务不累积） */
} TphpEnvBlock;

static TphpEnvBlock *tphp_env_blocks = NULL;

/** 分配闭包环境 / 引用盒子（零初始化），登记后于退出统一回收。 */
static void *tphp_env_alloc(size_t size, void (*dtor)(void *))
{
    TphpEnvBlock *b = (TphpEnvBlock *)TPHP_ALLOC(sizeof(TphpEnvBlock) + size);
    if (b == NULL) {
        tphp_panic("out of memory");
    }
    memset(b, 0, sizeof(TphpEnvBlock) + size);
    b->dtor = dtor;
    b->taskOwned = 0;
    /* 并发安全头插（工作线程可动态创建闭包，如处理器内的高阶函数）：
     * lock cmpxchg 重试循环（tcc x86_64 内联汇编 / GNUC __atomic / 后备非原子）。
     * GNUC 分支排除 __TINYC__：macOS tcc 定义 __GNUC__ 但无 __atomic 内建
     * （与 prelude.h tphp_atomic_add64 同因）。 */
#if defined(__TINYC__) && (defined(__x86_64__) || defined(_WIN64))
    long long old, expect;
    do {
        old = (long long)tphp_env_blocks;
        b->next = (TphpEnvBlock *)old;
        expect = old;
        /* cmpxchg 成功后 rax(=expect) 保持原期望值；失败返回实际头指针。
         * 不得用 tphp_env_blocks == b 判成功：成功后其它线程抢先头插会改走
         * 头指针，误判失败重试会把已入链的 b 再次头插并成环（退出清理双重 free）。 */
        __asm__ volatile("lock cmpxchgq %2, (%1)"
                         : "+a"(expect)
                         : "r"(&tphp_env_blocks), "r"((long long)b)
                         : "memory", "cc");
    } while (expect != old);
#elif (defined(__GNUC__) || defined(__clang__)) && !defined(__TINYC__)
    TphpEnvBlock *old;
    do {
        old = __atomic_load_n(&tphp_env_blocks, __ATOMIC_RELAXED);
        b->next = old;
    } while (!__atomic_compare_exchange_n(&tphp_env_blocks, &old, b, false,
                                          __ATOMIC_RELAXED, __ATOMIC_RELAXED));
#else
    b->next = tphp_env_blocks;
    tphp_env_blocks = b;
#endif
    return (char *)b + sizeof(TphpEnvBlock);
}

/** atexit 回调：先执行各环境析构（递减捕获的堆值引用），再释放。 */
static void tphp_env_free_all(void)
{
    TphpEnvBlock *b = tphp_env_blocks;
    while (b != NULL) {
        TphpEnvBlock *next = b->next;
        if (b->dtor != NULL) {
            b->dtor((char *)b + sizeof(TphpEnvBlock));
        }
        TPHP_FREE(b);
        b = next;
    }
    tphp_env_blocks = NULL;
}

/** 任务专属分配（Threads.md 使用须知）：不入全局链，块标 taskOwned——
 *  spawn* 直传闭包字面量用（env 生命周期 = 任务生命周期，唯一使用者是该任务，
 *  无共享故无引用计数）。dtor 存块内，收尾经 env 反查。 */
static void *tphp_env_alloc_task(size_t size, void (*dtor)(void *))
{
    TphpEnvBlock *b = (TphpEnvBlock *)TPHP_ALLOC(sizeof(TphpEnvBlock) + size);
    if (b == NULL) {
        tphp_panic("out of memory");
    }
    memset(b, 0, sizeof(TphpEnvBlock) + size);
    b->dtor = dtor;
    b->taskOwned = 1;
    return (char *)b + sizeof(TphpEnvBlock);
}

/** 任务收尾（trampoline 尾调）：任务专属 → dtor + free；全局链上的不动
 *（创建者持有，atexit 统一回收——闭包值 $f 多次 spawn 的共享场景走此路径）。 */
static void tphp_env_on_task_exit(void *env)
{
    if (env == NULL) {
        return;
    }
    TphpEnvBlock *b = (TphpEnvBlock *)((char *)env - sizeof(TphpEnvBlock));
    if (!b->taskOwned) {
        return;
    }
    if (b->dtor != NULL) {
        b->dtor(env);
    }
    TPHP_FREE(b);
}

#endif /* TPHP_CALLABLE_H */
