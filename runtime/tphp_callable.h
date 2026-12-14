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
    /* 并发安全头插（工作线程可动态创建闭包，如处理器内的高阶函数）：
     * lock cmpxchg 重试循环（tcc x86_64 内联汇编 / GNUC __atomic / 后备非原子）。
     * GNUC 分支排除 __TINYC__：macOS tcc 定义 __GNUC__ 但无 __atomic 内建
     * （与 prelude.h tphp_atomic_add64 同因）。 */
#if defined(__TINYC__) && (defined(__x86_64__) || defined(_WIN64))
    long long old;
    do {
        old = (long long)tphp_env_blocks;
        b->next = (TphpEnvBlock *)old;
        __asm__ volatile("lock cmpxchgq %1, (%2)"
                         :
                         : "a"(old), "r"((long long)b), "r"(&tphp_env_blocks)
                         : "memory");
    } while (tphp_env_blocks != (TphpEnvBlock *)b);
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

#endif /* TPHP_CALLABLE_H */
