/* 分配器注入测试池（M1，doc/ops/embedded.md §2.1 轨道）。
 * 经 -include 前置于生成 C——本头的宏定义先于 prelude.h 的 #ifndef TPHP_ALLOC
 * 生效，从而整条分配/释放链（9 分配点 + 全部释放点）改走计数池。
 * 断言口径：alloc>0 且 free>0（宏路径全覆盖）+ mem-stats leaks=0（配平由
 * 运行时对账佐证）；报告行 "alloc-pool: alloc=N free=M" 供脚本解析。 */
#ifndef TPHP_ALLOC_POOL_H
#define TPHP_ALLOC_POOL_H

#include <stddef.h>
#include <stdio.h>
#include <stdlib.h>

static long long tphp_pool_allocs = 0;
static long long tphp_pool_frees = 0;
static int tphp_pool_hooked = 0;

static void tphp_pool_report(void)
{
    fprintf(stderr, "alloc-pool: alloc=%lld free=%lld\n", tphp_pool_allocs, tphp_pool_frees);
}

static void *tphp_pool_alloc(size_t n)
{
    if (!tphp_pool_hooked) {
        tphp_pool_hooked = 1;
        atexit(tphp_pool_report); /* 首次分配时注册一次——退出打印计数 */
    }
    tphp_pool_allocs++;
    return calloc(1, n); /* 保持 TPHP_ALLOC 的零初始化契约 */
}

static void tphp_pool_free(void *p)
{
    if (p != NULL) {
        tphp_pool_frees++;
    }
    free(p);
}

static void *tphp_pool_realloc(void *p, size_t n)
{
    if (p == NULL && n > 0) {
        tphp_pool_allocs++;
    }
    if (p != NULL && n == 0) {
        tphp_pool_frees++;
    }
    return realloc(p, n);
}

#define TPHP_ALLOC(n)        tphp_pool_alloc(n)
#define TPHP_REALLOC(p, n)   tphp_pool_realloc((p), (n))
#define TPHP_FREE(p)         tphp_pool_free(p)

#endif /* TPHP_ALLOC_POOL_H */
