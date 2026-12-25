/*
 * 测试专用宿主分配器注入钩子（-include tests/threads_alloc_hook.h）：
 * 覆盖 prelude.h 的 TPHP_ALLOC / TPHP_REALLOC / TPHP_FREE，在每次分配前写入
 * 魔数头并在 free 时校验魔数。任何「跨 TU 用错 free / 对非本分配器指针 free」
 * 都会立刻触发 magic mismatch + abort（非零退出），测试架随即判失败。
 *
 * 无共享可变计数器，本身线程安全；TPHP_ALLOC 保持零初始化契约。
 */
#ifndef TPHP_TEST_THREADS_ALLOC_HOOK_H
#define TPHP_TEST_THREADS_ALLOC_HOOK_H

#include <stdint.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>

#define TPHP_TEST_HOOK_MAGIC ((uint64_t)0x54504A4F42454E56ULL) /* "TPJOBENV" */

typedef struct {
    uint64_t magic;
    uint64_t size;
} TphpTestHookHead;

static void *tphp_test_hook_alloc(size_t n)
{
    TphpTestHookHead *h = (TphpTestHookHead *)malloc(sizeof(TphpTestHookHead) + n);
    if (h == NULL) {
        abort();
    }
    h->magic = TPHP_TEST_HOOK_MAGIC;
    h->size = (uint64_t)n;
    void *p = (void *)(h + 1);
    memset(p, 0, n);
    return p;
}

static void *tphp_test_hook_realloc(void *p, size_t n)
{
    if (p == NULL) {
        return tphp_test_hook_alloc(n);
    }
    TphpTestHookHead *h = ((TphpTestHookHead *)p) - 1;
    if (h->magic != TPHP_TEST_HOOK_MAGIC) {
        fprintf(stderr, "threads_alloc_hook: foreign/mismatched realloc\n");
        abort();
    }
    TphpTestHookHead *nh = (TphpTestHookHead *)realloc(h, sizeof(TphpTestHookHead) + n);
    if (nh == NULL) {
        abort();
    }
    nh->magic = TPHP_TEST_HOOK_MAGIC;
    nh->size = (uint64_t)n;
    void *np = (void *)(nh + 1);
    memset(np, 0, n);
    return np;
}

static void tphp_test_hook_free(void *p)
{
    if (p == NULL) {
        return;
    }
    TphpTestHookHead *h = ((TphpTestHookHead *)p) - 1;
    if (h->magic != TPHP_TEST_HOOK_MAGIC) {
        fprintf(stderr, "threads_alloc_hook: foreign/double free caught\n");
        abort();
    }
    h->magic = 0;
    free(h);
}

#define TPHP_ALLOC(n)        tphp_test_hook_alloc((size_t)(n))
#define TPHP_REALLOC(p, n)   tphp_test_hook_realloc((p), (size_t)(n))
#define TPHP_FREE(p)         tphp_test_hook_free((p))

#endif /* TPHP_TEST_THREADS_ALLOC_HOOK_H */
