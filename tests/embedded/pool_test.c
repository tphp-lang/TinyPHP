/*
 * 分级空闲链表分配器单测（M3a，doc/ops/bare-metal-rfc.md §6 M3a DoD）。
 * 宿主 gcc 直跑（无 QEMU 依赖）——freestanding 接入后的集成验证由 E 轨道
 * （QEMU）与 CI 覆盖。
 *
 * 编译：gcc -Wall -Wextra -o build/embedded/pool_test tests/embedded/pool_test.c
 * 覆盖：零初始化 / LIFO 复用 / 同级相邻合并 / 尾部回退 / realloc 四形态 /
 *       大块 / 满池 panic / double-free panic / 统计计数一致性。
 */
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <setjmp.h>

#define TPHP_HEAP_SIZE (64 * 1024) /* 小池：满池用例可控 */

static jmp_buf tpool_jbuf;
static const char *tpool_panic_msg = NULL;
static void tphp_panic(const char *m)
{
    tpool_panic_msg = m;
    longjmp(tpool_jbuf, 1); /* 单测桩：回主流程断言（池满 panic 在写状态前，安全） */
}

#include "../../runtime/tphp_pool.h"

static int failures = 0;
#define CHECK(c)                                                          \
    do {                                                                  \
        if (!(c)) {                                                       \
            fprintf(stderr, "FAIL %s:%d  %s\n", __FILE__, __LINE__, #c);  \
            failures++;                                                   \
        }                                                                 \
    } while (0)

int main(void)
{
    /* ---- 1. 基本分配 + 零初始化 ---- */
    unsigned char *a = tphp_pool_do_alloc(100);
    unsigned char *b = tphp_pool_do_alloc(100);
    unsigned char *c = tphp_pool_do_alloc(100);
    CHECK(a != NULL && b != NULL && c != NULL && a != b && b != c);
    int all0 = 1;
    for (int i = 0; i < 100; i++) {
        if (a[i] != 0 || b[i] != 0 || c[i] != 0) {
            all0 = 0;
        }
    }
    CHECK(all0); /* 零初始化契约（M1） */
    CHECK(tphp_pool_peak > 0 && tphp_pool_used == 3 * (TPHP_POOL_HDR + 128));

    /* ---- 2. LIFO 复用（中间块 free 不贴尾 → 留链复用） ---- */
    tphp_pool_do_free(b);
    CHECK(tphp_pool_free_n[3] == 1);
    unsigned char *b2 = tphp_pool_do_alloc(100);
    CHECK(b2 == b); /* LIFO 弹出 */
    CHECK(tphp_pool_free_n[3] == 0);

    /* ---- 3. 尾部回退（c 贴水位线 → free 后 used 回退） ---- */
    size_t used_before = tphp_pool_used;
    tphp_pool_do_free(c);
    CHECK(tphp_pool_used == used_before - (TPHP_POOL_HDR + 128));
    CHECK(tphp_pool_free_n[3] == 0); /* 回退块摘链 */

    /* ---- 4. 同级相邻合并 + 合并块复用 ---- */
    /* b2 与（回退后重新切出的）尾块相邻同级：free b2（不贴尾，a 在前）→
     * 切新尾块 d、free d（贴尾且 prevFree 同级 → 合并 → 回退）——
     * 简化路径：alloc d e（相邻），free d、free e 合并 → 再 alloc(200)
     * 应命中 256 级合并块（128+128 恒等式） */
    tphp_pool_do_free(b2); /* 中间块离场，池剩 a */
    unsigned char *d = tphp_pool_do_alloc(100);
    unsigned char *e = tphp_pool_do_alloc(100); /* d e 相邻，e 贴尾 */
    size_t used_mid = tphp_pool_used;
    tphp_pool_do_free(d); /* d 空闲在链，e 占用贴尾 */
    CHECK(tphp_pool_free_n[3] == 1);
    tphp_pool_do_free(e); /* prevFree 同级 → 并入 d → cls++ → 贴尾回退 */
    CHECK(tphp_pool_used == used_mid - 2 * (TPHP_POOL_HDR + 128));
    CHECK(tphp_pool_free_n[3] == 0 && tphp_pool_free_n[4] == 0);
    unsigned char *f = tphp_pool_do_alloc(200); /* 256 级：合并块回退后水位线重切同址 */
    CHECK(f == d); /* 合并 + 回退 → 复用同一起点 */

    /* ---- 5. realloc 四形态 ---- */
    unsigned char *r0 = tphp_pool_do_realloc(NULL, 50);
    CHECK(r0 != NULL);
    unsigned char *r1 = tphp_pool_do_realloc(r0, 60); /* 同级（64 载荷放得下）原地 */
    CHECK(r1 == r0);
    memset(r1, 0x5A, 60);
    unsigned char *r2 = tphp_pool_do_realloc(r1, 200); /* 跨级 → 新块 + 拷贝 */
    CHECK(r2 != r1);
    int kept = 1;
    for (int i = 0; i < 60; i++) {
        if (r2[i] != 0x5A) {
            kept = 0;
        }
    }
    CHECK(kept); /* 旧数据保持 */
    tphp_pool_do_free(r2);
    CHECK(tphp_pool_do_realloc(NULL, 0) == NULL); /* realloc(NULL,0) */

    /* ---- 6. 大块（>4096 → cls 9） ---- */
    unsigned char *big = tphp_pool_do_alloc(8192);
    CHECK(big != NULL);
    size_t used_big = tphp_pool_used;
    tphp_pool_do_free(big); /* 贴尾 → 回退 */
    CHECK(tphp_pool_used == used_big - (TPHP_POOL_HDR + 8192));

    /* ---- 7. 贴尾回收验证与完全归零 ---- */
    /* r1（64 级）已在测试6 alloc 前被 trim_tail 贴尾回收——链上无暂存块 */
    unsigned total_free = 0;
    for (int i = 0; i < TPHP_POOL_NCLS; i++) {
        total_free += tphp_pool_free_n[i];
    }
    CHECK(total_free == 0);
    unsigned char *g = tphp_pool_do_alloc(50); /* 水位线重切（r1 原址复现） */
    CHECK(g == r1);
    tphp_pool_do_free(g); /* 贴尾 → 回退 */
    tphp_pool_do_free(f); /* 现贴尾 → 链式回退 */
    tphp_pool_do_free(a); /* 贴尾 → 回退至池首 */
    CHECK(tphp_pool_used == 0); /* 池完全归零（链式回退生效） */
    total_free = 0;
    for (int i = 0; i < TPHP_POOL_NCLS; i++) {
        total_free += tphp_pool_free_n[i];
    }
    CHECK(total_free == 0); /* 全部回退 → 链上无块 */

    /* ---- 8. 满池 panic（池满 = panic 口径，rfc §5.3） ---- */
    if (setjmp(tpool_jbuf) == 0) {
        for (int i = 0; i < 4096; i++) {
            tphp_pool_do_alloc(4096); /* 64KB 池 → 若干次后必满 */
        }
        CHECK(!"pool exhaustion must panic"); /* 不可达 */
    } else {
        CHECK(tpool_panic_msg != NULL
              && strstr(tpool_panic_msg, "out of memory") != NULL);
    }

    /* ---- 9. double free panic（RC 不应出现——抓生成代码缺陷） ---- */
    tpool_panic_msg = NULL;
    void *df = tphp_pool_do_alloc(32);
    tphp_pool_do_free(df);
    if (setjmp(tpool_jbuf) == 0) {
        tphp_pool_do_free(df);
        CHECK(!"double free must panic"); /* 不可达 */
    } else {
        CHECK(tpool_panic_msg != NULL && strstr(tpool_panic_msg, "double free") != NULL);
    }

    if (failures == 0) {
        printf("pool_test OK (peak=%zu)\n", tphp_pool_peak);
        return 0;
    }
    fprintf(stderr, "pool_test: %d failure(s)\n", failures);
    return 1;
}
