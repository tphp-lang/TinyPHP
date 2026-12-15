/*
 * TinyPHP 裸机分级空闲链表分配器（M3a，doc/ops/bare-metal-rfc.md §3.2 主案）。
 *
 * 替换 M2 的 bump 池（free = no-op 不可持续）：RC 长驻下分配/释放持续发生，
 * 本池以「水位线顺序切块 + 分级 freelist 复用 + 同级相邻合并 + 尾部回退」
 * 提供真 free 且碎片有界：
 *
 *   - 分级：载荷级 0..8 = 16<<cls（16..4096 字节，2^n），级 9 = 大块（>4096）。
 *     请求上取整到级 → 内部碎片 ≤50%（2^n 上取整平均 ~25%）。
 *   - 分配：该级 freelist（LIFO，空闲块载荷头存 fd/bk 双向链）非空则弹出
 *     （O(1)），否则水位线切新块（只前进；切点前邻恒为占用块——贴尾空闲块
 *     在 free 时已尾部回退）。池满 → tphp_panic（堆耗尽 = panic 口径，§5.3）。
 *   - 释放：按级归链；**同级**相邻块合并（16 头 + 2^n 载荷的恒等式：
 *     两同级块合并恰为上级形状 → cls++），前邻信息经块头 prevTotal 免扫描；
 *     贴水位线的尾部空闲块循环回退（摘链 + 退 used + 经前邻 prevTotal 续推）。
 *   - 零初始化契约（M1 分配合同）：alloc 对用户字节 memset 0——runtime
 *     依赖"分配即零值"（对象头/数组/SSO 判定），级复用块必须清。
 *   - realloc：放得下原地（更新 userSize），否则新块 + 拷 min(old,n) + free；
 *     realloc(NULL,n)=alloc，realloc(p,0)=free 返回 NULL。
 *
 * 环境约定：本头不 include <string.h>——memset/memcpy 由调用环境提供
 * （freestanding：prelude_freestanding.h 已宏重定向自供版本；宿主单测：
 * tests/embedded/pool_test.c 先 include <string.h>）。池满 panic 经
 * tphp_panic（freestanding 头前向声明；单测提供桩）。
 *
 * 统计钩子（M3b 长跑度量，bare-metal-rfc.md §3.2）：tphp_pool_peak（水位线
 * 峰值）、tphp_pool_used（当前水位线）、tphp_pool_free_n[]（各级空闲块数
 * → 碎片率可由级计数离线计算）。
 */
#ifndef TPHP_POOL_H
#define TPHP_POOL_H

#include <stdint.h>
#include <stddef.h>

#ifndef TPHP_HEAP_SIZE
#define TPHP_HEAP_SIZE (256 * 1024) /* 静态池默认 256KB；-DTPHP_HEAP_SIZE 调整 */
#endif

#define TPHP_POOL_HDR 16u                 /* 块头：恒 16 字节（返回指针 16 对齐） */
#define TPHP_POOL_NCLS 10                 /* 级 0..8 载荷 16..4096；9 = 大块 */
#define TPHP_POOL_BIG (TPHP_POOL_NCLS - 1)

typedef struct {
    uint32_t userSize;  /* 用户字节数（realloc 拷贝旧数据用） */
    uint32_t totalSize; /* 本块总尺寸 = 头 + 载荷，16 对齐 */
    uint32_t prevTotal; /* 前邻总尺寸——恒存（前邻存在时），供回退循环定位；
                         * 仅当前邻空闲（flags bit1）时语义有效 */
    uint16_t cls;       /* 级号 */
    uint16_t flags;     /* bit0 = occupied, bit1 = prevFree（前邻存在且空闲） */
} TphpPoolHdr;          /* 16B：4+4+4+2+2 */

typedef struct {
    void *fd;
    void *bk;
} TphpPoolNode; /* 空闲块载荷头（最小载荷 16B ≥ 两指针：arm32 8B / arm64 16B） */

/* 池本体：16 对齐——块头 16B + 载荷 2^n 保证块内指针恒 16 对齐。
 * 独立段 TPHP_HEAP（RFC §4 堆池段约定）：板级链接脚本可将池隔离审视
 * （board/board.ld 收入该段）；无脚本匹配时按目标默认归并 .bss（宿主单测/
 * 常规链接零影响）。 */
static _Alignas(16) unsigned char tphp_pool_heap[TPHP_HEAP_SIZE]
    __attribute__((section("TPHP_HEAP")));
static size_t tphp_pool_used = 0;                             /* 当前水位线 */
static size_t tphp_pool_peak = 0;                             /* 水位线峰值 */
static TphpPoolHdr *tphp_pool_last = NULL;                    /* 水位线前最后切出的块 */
static unsigned tphp_pool_free_n[TPHP_POOL_NCLS];             /* 各级空闲块数 */
static TphpPoolNode *tphp_pool_head[TPHP_POOL_NCLS];          /* 各级链头 */

static size_t tphp_pool_class_size(int cls)
{
    return (size_t)16 << cls; /* cls 0..8 → 16..4096 */
}

static int tphp_pool_class_of(size_t n)
{
    int cls = 0;
    size_t s = 16;
    while (cls < TPHP_POOL_BIG && n > s) {
        s <<= 1;
        cls++;
    }
    return cls; /* 到 BIG 仍未满足 = 大块 */
}

static TphpPoolHdr *tphp_pool_hdr(void *p)
{
    return (TphpPoolHdr *)((unsigned char *)p - TPHP_POOL_HDR);
}

static TphpPoolNode *tphp_pool_node(TphpPoolHdr *h)
{
    return (TphpPoolNode *)((unsigned char *)h + TPHP_POOL_HDR);
}

static void tphp_pool_unlink(int cls, TphpPoolHdr *h)
{
    TphpPoolNode *n = tphp_pool_node(h);
    TphpPoolNode *fd = (TphpPoolNode *)n->fd;
    TphpPoolNode *bk = (TphpPoolNode *)n->bk;
    if (bk != NULL) {
        bk->fd = fd;
    } else {
        tphp_pool_head[cls] = fd; /* 链头 */
    }
    if (fd != NULL) {
        fd->bk = bk;
    }
    tphp_pool_free_n[cls]--;
}

static void tphp_pool_push(int cls, TphpPoolHdr *h)
{
    TphpPoolNode *n = tphp_pool_node(h);
    n->fd = tphp_pool_head[cls];
    n->bk = NULL;
    if (tphp_pool_head[cls] != NULL) {
        tphp_pool_head[cls]->bk = n;
    }
    tphp_pool_head[cls] = n;
    tphp_pool_free_n[cls]++;
}

/* 尾部回退：从水位线前块（last）起循环摘链退水位线——推进经 prevTotal 恒存
 * 定位、前邻空闲经 prevFree 位判定。free 末尾与 alloc 切块前共用（后者保证
 * 切点前邻恒占用，prevFree=0 标记为真）。 */
static void tphp_pool_trim_tail(void)
{
    while (tphp_pool_last != NULL
           && (unsigned char *)tphp_pool_last + tphp_pool_last->totalSize
               == tphp_pool_heap + tphp_pool_used
           && (tphp_pool_last->flags & 1u) == 0) {
        TphpPoolHdr *lb = tphp_pool_last;
        tphp_pool_unlink((int)lb->cls, lb);
        tphp_pool_used -= lb->totalSize;
        tphp_pool_last = lb->prevTotal == 0
            ? NULL
            : (TphpPoolHdr *)((unsigned char *)lb - lb->prevTotal);
        if ((lb->flags & 2u) == 0 || tphp_pool_last == NULL) {
            break; /* 前邻占用 / 池首 */
        }
        /* 前邻空闲——循环顶继续判定（与回退段相邻则恒贴尾） */
    }
}

static void *tphp_pool_do_alloc(size_t n)
{
    if (n == 0) {
        n = 1;
    }
    int cls = tphp_pool_class_of(n);
    uint32_t total;
    if (cls < TPHP_POOL_BIG) {
        total = (uint32_t)(TPHP_POOL_HDR + tphp_pool_class_size(cls));
    } else {
        total = (uint32_t)(TPHP_POOL_HDR + ((n + 15u) & ~(size_t)15u));
    }

    TphpPoolHdr *h = NULL;
    if (tphp_pool_head[cls] != NULL) {
        /* 级链 LIFO 弹出（O(1)） */
        h = (TphpPoolHdr *)((unsigned char *)tphp_pool_head[cls] - TPHP_POOL_HDR);
        tphp_pool_unlink(cls, h);
        h->flags |= 1u; /* 置占用；prevFree/prevTotal 保留（前邻状态未变） */
        /* 我变占用 → 后邻的前邻空闲标记失效 */
        TphpPoolHdr *nb = (TphpPoolHdr *)((unsigned char *)h + h->totalSize);
        if ((unsigned char *)nb < tphp_pool_heap + tphp_pool_used) {
            nb->flags &= ~2u;
        }
    } else {
        /* 切块前回退贴尾空闲块——保证切点前邻恒占用（prevFree=0 标记为真） */
        tphp_pool_trim_tail();
        /* 水位线切新块；prevTotal 经 last 恒存（回退推进定位依赖） */
        if (tphp_pool_used + total > (size_t)TPHP_HEAP_SIZE) {
            tphp_panic("out of memory: freestanding heap exhausted"); /* §5.3 口径 */
        }
        h = (TphpPoolHdr *)(tphp_pool_heap + tphp_pool_used);
        tphp_pool_used += total;
        h->totalSize = total;
        h->prevTotal = tphp_pool_last != NULL ? tphp_pool_last->totalSize : 0;
        h->cls = (uint16_t)cls;
        h->flags = 1u; /* occupied, prevFree=0 */
        tphp_pool_last = h;
        if (tphp_pool_used > tphp_pool_peak) {
            tphp_pool_peak = tphp_pool_used;
        }
    }
    h->userSize = (uint32_t)n;
    /* 零初始化契约（M1）：只清用户字节——级复用块必须清 */
    memset((unsigned char *)h + TPHP_POOL_HDR, 0, n);
    return (unsigned char *)h + TPHP_POOL_HDR;
}

static void tphp_pool_do_free(void *p)
{
    if (p == NULL) {
        return;
    }
    TphpPoolHdr *h = tphp_pool_hdr(p);
    if ((h->flags & 1u) == 0) {
        tphp_panic("double free"); /* RC 不应出现——抓生成代码缺陷 */
    }
    h->flags &= ~1u;

    /* 吸收基点：前邻存在且空闲（prevFree 位）且同级 → 并入前邻
     * （同级合并恒等式：两同级块 = 上级形状 → cls++） */
    TphpPoolHdr *base = h;
    if ((h->flags & 2u) != 0) {
        TphpPoolHdr *prev = (TphpPoolHdr *)((unsigned char *)h - h->prevTotal);
        if ((prev->flags & 1u) == 0 && prev->cls == h->cls && h->cls < TPHP_POOL_BIG) {
            tphp_pool_unlink((int)prev->cls, prev);
            prev->totalSize += h->totalSize;
            prev->cls++;
            base = prev; /* h 并入前邻，不进链 */
        }
    }

    /* 向后吸收同级空闲块（循环——连续同级段并成一块） */
    for (;;) {
        TphpPoolHdr *next = (TphpPoolHdr *)((unsigned char *)base + base->totalSize);
        if ((unsigned char *)next >= tphp_pool_heap + tphp_pool_used) {
            break; /* 贴水位线/未分配区——不可读 */
        }
        if ((next->flags & 1u) != 0 || next->cls != base->cls || base->cls >= TPHP_POOL_BIG) {
            break;
        }
        tphp_pool_unlink((int)next->cls, next);
        base->totalSize += next->totalSize;
        base->cls++;
    }

    /* 维护再后邻的前邻信息（prevFree=1 + 恒存尺寸） */
    TphpPoolHdr *tail = (TphpPoolHdr *)((unsigned char *)base + base->totalSize);
    if ((unsigned char *)tail < tphp_pool_heap + tphp_pool_used) {
        tail->prevTotal = base->totalSize;
        tail->flags |= 2u;
    }

    /* base 进本级链（不变量：空闲块恒在链上——前邻吸收场景 prev 已摘出，
     * 须按新级号重新入链；尾部回退的 unlink 依赖该不变量） */
    tphp_pool_push((int)base->cls, base);
    /* last 归位：base 贴尾时它就是水位线前块 */
    if ((unsigned char *)base + base->totalSize == tphp_pool_heap + tphp_pool_used) {
        tphp_pool_last = base;
    }
    tphp_pool_trim_tail(); /* 贴尾空闲段（含链式续推）摘链回退 */
}

static void *tphp_pool_do_realloc(void *p, size_t n)
{
    if (p == NULL) {
        return n == 0 ? NULL : tphp_pool_do_alloc(n); /* realloc(NULL,0) = NULL（不分配） */
    }
    if (n == 0) {
        tphp_pool_do_free(p);
        return NULL;
    }
    TphpPoolHdr *h = tphp_pool_hdr(p);
    if (h->totalSize - TPHP_POOL_HDR >= n) {
        h->userSize = (uint32_t)n; /* 载荷放得下（同级扩容/缩容、大块内调整）——原地 */
        return p;
    }
    void *q = tphp_pool_do_alloc(n);
    memcpy(q, p, h->userSize); /* 旧用户字节搬运 */
    tphp_pool_do_free(p);
    return q;
}

#define TPHP_ALLOC(n)      tphp_pool_do_alloc((size_t)(n))
#define TPHP_REALLOC(p, n) tphp_pool_do_realloc((p), (size_t)(n))
#define TPHP_FREE(p)       tphp_pool_do_free((p))

#endif /* TPHP_POOL_H */
