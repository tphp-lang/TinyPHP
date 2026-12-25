/*
 * 对象：编译期单态化的 C struct。头字段为强引用计数、弱引用计数、vtable、析构指针。
 *
 * 并发状态机（refcount / weak_count 全部经原子 load/CAS/add 访问）：
 * - refcount > 0：强引用数；强引用归零不经 0 停顿，而是 CAS 原子地把 1 → -1
 *   （-1 = dtor 执行中），最后一名强引用持有者独占执行 dtor；dtor 完成后 CAS
 *   把 -1 → 0 发布「僵尸已收尾」，再释放下方隐式弱引用钉壳。
 * - weak_count：初始为 1（隐式壳钉，由对象头自身持有），显式 weak 观察者各 +1。
 *   显式 weak_drop 在隐式钉尚存时 old 必 ≥2，绝不会误 free；隐式钉只在 dtor 完成
 *   且 refcount=0 后释放。因此「把 weak_count 减到 0（old==1）」的唯一一线程负责
 *   TPHP_FREE 壳——既不提前释放、不漏释放，也无需普通非原子读写 refcount。
 * - weak<T> 变量本身持有 1 个显式 weak 引用，故 upgrade/live 执行期间壳恒在；
 *   upgrade 只用 CAS 从 rc>0 提升到 rc+1，rc≤0 立即失败返回 NULL，绝不复活死对象。
 *
 * weak_count 恰好填满原头部的对齐 padding，头大小不变（24 字节）。
 */
#ifndef TPHP_OBJECT_H
#define TPHP_OBJECT_H

#define TPHP_OBJECT_HEAD int32_t refcount; int32_t weak_count; void *vt; void (*dtor)(void *);

/* ------------------------------------------------- 内存统计（--mem-stats） */

static int64_t tphp_mem_arr_allocs = 0;
static int64_t tphp_mem_arr_frees = 0;
static int64_t tphp_mem_obj_allocs = 0;
static int64_t tphp_mem_obj_frees = 0;
static int64_t tphp_mem_c_allocs = 0;
static int64_t tphp_mem_c_frees = 0;
static bool tphp_mem_stats_on = false;

static void tphp_mem_track_array(int delta)
{
    if (delta > 0) {
        tphp_atomic_add64(&tphp_mem_arr_allocs, 1);
    } else if (delta < 0) {
        tphp_atomic_add64(&tphp_mem_arr_frees, 1);
    }
}
static void tphp_mem_track_object(int delta)
{
    if (delta > 0) {
        tphp_atomic_add64(&tphp_mem_obj_allocs, 1);
    } else if (delta < 0) {
        tphp_atomic_add64(&tphp_mem_obj_frees, 1);
    }
}
static void tphp_mem_track_c(int delta)
{
    if (delta > 0) {
        tphp_atomic_add64(&tphp_mem_c_allocs, 1);
    } else if (delta < 0) {
        tphp_atomic_add64(&tphp_mem_c_frees, 1);
    }
}

typedef struct {
    int32_t refcount;
    int32_t weak_count;
    void *vt;
    void (*dtor)(void *);
} TphpObjHead;

/*
 * vtable 头部：类型元信息（instanceof 判定用）。每个类的 vtable 结构首个字段，
 * 方法指针随其后——所有 vtable 同前缀，父类指针转型后方法偏移依然一致。
 *
 * chain  ：祖先类 id 链（自身 → 父 → 祖父 …，-1 结尾）
 * ifaces ：实现的全部接口 id（含经父类/接口继承的闭包，-1 结尾）
 *
 * 判定与 PHP 同构（zend_operators.c: instanceof_function_slow 的父链遍历与
 * 接口数组线性查），仅指针/整数比较，无哈希与反射。
 */
typedef struct {
    const int32_t *chain;
    const int32_t *ifaces;
    const char *name; /* 类名（println 接口值打运行时真实类名，规范 04 章） */
} TphpVTHead;

/* 运行时真实类名（规范 04 章：println 打印接口值的动态类型）；NULL → "null" 由调用方判 */
static const char *tphp_type_name(void *obj)
{
    if (!obj) {
        return NULL;
    }
    const TphpVTHead *h = (const TphpVTHead *)((TphpObjHead *)obj)->vt;
    return h && h->name ? h->name : "?";
}

static bool tphp_instanceof_class(void *obj, int32_t class_id)
{
    if (!obj) {
        return false; // null instanceof X = false（PHP 语义）
    }
    const TphpVTHead *h = (const TphpVTHead *)((TphpObjHead *)obj)->vt;
    if (!h || !h->chain) {
        return false;
    }
    for (int32_t i = 0; h->chain[i] >= 0; i++) {
        if (h->chain[i] == class_id) {
            return true;
        }
    }
    return false;
}

static bool tphp_instanceof_iface(void *obj, int32_t iface_id)
{
    if (!obj) {
        return false;
    }
    const TphpVTHead *h = (const TphpVTHead *)((TphpObjHead *)obj)->vt;
    if (!h || !h->ifaces) {
        return false;
    }
    for (int32_t i = 0; h->ifaces[i] >= 0; i++) {
        if (h->ifaces[i] == iface_id) {
            return true;
        }
    }
    return false;
}

static void *tphp_object_alloc(size_t size, void *vt, void (*dtor)(void *))
{
    TphpObjHead *o = (TphpObjHead *)TPHP_ALLOC(size);
    if (!o) {
        tphp_panic("out of memory");
    }
    o->refcount = 1;
    o->weak_count = 1; /* 隐式壳钉：dtor 完成后释放 */
    o->vt = vt;
    o->dtor = dtor;
    tphp_mem_track_object(1);
    return o;
}

/* 枚举 case 等进程期单例：巨量初始引用（借用者无法耗尽）、不进内存统计，
 * 生命周期 = 进程（doc/guide/grammar.md 枚举类一节）。 */
static void *tphp_object_alloc_static(size_t size, void *vt, void (*dtor)(void *))
{
    TphpObjHead *o = (TphpObjHead *)TPHP_ALLOC(size);
    if (!o) {
        tphp_panic("out of memory");
    }
    o->refcount = 1 << 30;
    o->weak_count = 1; /* 隐式壳钉常驻：静态单例永不 free，显式 weak_drop 不会误减穿 */
    o->vt = vt;
    o->dtor = dtor;
    return o;
}

static void tphp_object_ref(void *obj)
{
    if (obj) {
        tphp_atomic_add32(&((TphpObjHead *)obj)->refcount, 1); /* 并发共享对象：原子 +1（P1 根因） */
    }
}

static void tphp_object_unref(void *obj)
{
    if (!obj) {
        return;
    }
    TphpObjHead *h = (TphpObjHead *)obj;
    /* CAS 直接把 1 → -1（dtor 中）：中间不出现可被并发观察者误读的 0 窗口 */
    for (;;) {
        int32_t rc = tphp_atomic_load32(&h->refcount);
        if (rc <= 0) {
            return; /* 防御：已处析构/僵尸态不再重复放强引用 */
        }
        if (tphp_atomic_cas32(&h->refcount, rc, rc == 1 ? -1 : rc - 1)) {
            if (rc != 1) {
                return;
            }
            break;
        }
    }
    void (*dtor)(void *) = h->dtor;
    if (dtor) {
        dtor(obj); /* 先释放字段（期间隐式壳钉仍在，子孙 weak_drop 不会 free 本壳） */
    }
    tphp_atomic_cas32(&h->refcount, -1, 0); /* ACQ_REL 发布 dtor 已完成、进入僵尸态 */
    /* 释放隐式壳钉：只有显式观察者一个都不剩时 old==1，由本线程 free 壳 */
    if (tphp_atomic_add32(&h->weak_count, -1) == 1) {
        TPHP_FREE(obj);
        tphp_mem_track_object(-1);
    }
}

/* ------------------------------------------------- weak<T> 弱引用 */

/* 弱持有：weak<T> 赋值/形参/捕获 +1（不持有强引用，仅钉住壳；调用方持强引用或既有弱引用，壳恒在） */
static void tphp_weak_hold(void *obj)
{
    if (obj) {
        tphp_atomic_add32(&((TphpObjHead *)obj)->weak_count, 1);
    }
}

/*
 * 放弃弱持有：把 weak_count 减到 0（old==1）的唯一线程 free 壳。
 * 显式观察者 drop 时若隐式钉仍在则 old≥2 不 free；隐式钉释放（dtor 完成后）之后，
 * 最后一个显式观察者离开即得到 old==1 → free。全程无普通非原子字段读写。
 */
static void tphp_weak_drop(void *obj)
{
    if (!obj) {
        return;
    }
    if (tphp_atomic_add32(&((TphpObjHead *)obj)->weak_count, -1) == 1) {
        TPHP_FREE(obj);
        tphp_mem_track_object(-1);
    }
}

/* weak 指向的对象此刻是否存活（rc > 0；诊断快照，解引用请用 upgrade 或 ?->） */
static bool tphp_weak_live(const void *obj)
{
    return obj != NULL && tphp_atomic_load32(&((const TphpObjHead *)obj)->refcount) > 0;
}

/*
 * upgrade：CAS 将活对象强引用 rc → rc+1 并返回（?T 强持有），死/null 返回 NULL。
 * 调用方持有弱引用（隐式壳钉 + 显式弱钉均在）→ 壳在循环期间绝不释放；
 * 若最后一个强引用先 CAS 1→-1，则后续循环读到 rc≤0 直接返回 NULL，不会复活对象。
 */
static void *tphp_weak_upgrade(void *obj)
{
    if (!obj) {
        return NULL;
    }
    TphpObjHead *h = (TphpObjHead *)obj;
    for (;;) {
        int32_t rc = tphp_atomic_load32(&h->refcount);
        if (rc <= 0) {
            return NULL;
        }
        if (tphp_atomic_cas32(&h->refcount, rc, rc + 1)) {
            return obj;
        }
    }
}

/* 经 vtable 分发方法调用：TPHP_VT(obj, tphp_vt_Animal)->speak(obj) */
#define TPHP_VT(obj, vttype) ((const vttype *)(obj)->vt)

/*
 * 接口胖指针（Go itab 风格）：所有接口共用此 struct。
 * obj 为对象指针；itab 指向 (类, 接口) 对应的静态方法表，
 * 调用侧按静态接口类型转型为 tphp_itab_<I>*。
 */
typedef struct {
    void *obj;
    const void *itab;
} TphpIface;

static void tphp_mem_report(void)
{
    if (!tphp_mem_stats_on) {
        return;
    }
    int64_t leaks = (tphp_mem_arr_allocs - tphp_mem_arr_frees)
        + (tphp_mem_obj_allocs - tphp_mem_obj_frees)
        + (tphp_mem_str_allocs - tphp_mem_str_frees)
        + (tphp_mem_c_allocs - tphp_mem_c_frees);
    printf("mem: arrays %lld/%lld objects %lld/%lld strings %lld/%lld c %lld/%lld leaks=%lld\n",
           (long long)tphp_mem_arr_allocs, (long long)tphp_mem_arr_frees,
           (long long)tphp_mem_obj_allocs, (long long)tphp_mem_obj_frees,
           (long long)tphp_mem_str_allocs, (long long)tphp_mem_str_frees,
           (long long)tphp_mem_c_allocs, (long long)tphp_mem_c_frees,
           (long long)leaks);
    fflush(stdout);
}

/* ------------------------------------------------- C 侧内存分配（cAlloc/cFree，规范 18 章 §5）
 * 进 --mem-stats 泄漏统计（忘 cFree → leaks>0，测试基线直接失败）。
 *
 * 双重释放 / 外来指针检测用**存活登记表**（固定桶哈希表 + 自旋锁），
 * 不再读已释放内存头：旧实现在 TPHP_FREE 后再读 magic 属 use-after-free，
 * 分配器复用该地址后可能误放行。cFree 只在登记表里按指针值查找——
 * 外来指针从不被解引用；同一指针并发二次 free 由锁串行化，后者查不到即 panic。 */

#define TPHP_C_ALLOC_BUCKETS 1024

typedef struct TphpCAllocHead {
    struct TphpCAllocHead *next;
} TphpCAllocHead;

static TphpCAllocHead *tphp_c_alloc_buckets[TPHP_C_ALLOC_BUCKETS];
static int32_t tphp_c_alloc_lock = 0;

static void tphp_c_alloc_lock_acquire(void)
{
    while (!tphp_atomic_cas32(&tphp_c_alloc_lock, 0, 1)) {
        /* 自旋：临界区只做哈希桶插入/摘除 */
    }
}

static void tphp_c_alloc_lock_release(void)
{
    (void)tphp_atomic_cas32(&tphp_c_alloc_lock, 1, 0);
}

static size_t tphp_c_alloc_bucket(const void *h)
{
    uintptr_t v = (uintptr_t)h;
    v ^= v >> 16;
    v ^= v >> 8;
    return (size_t)(v & (TPHP_C_ALLOC_BUCKETS - 1));
}

static void *tphp_c_alloc(int64_t n)
{
    if (n <= 0) {
        tphp_panic("cAlloc(): size must be > 0");
    }
    TphpCAllocHead *h = (TphpCAllocHead *)TPHP_ALLOC(sizeof(TphpCAllocHead) + (size_t)n);
    if (!h) {
        tphp_panic("out of memory");
    }
    size_t b = tphp_c_alloc_bucket(h);
    tphp_c_alloc_lock_acquire();
    h->next = tphp_c_alloc_buckets[b];
    tphp_c_alloc_buckets[b] = h;
    tphp_c_alloc_lock_release();
    tphp_mem_track_c(1);
    return (void *)(h + 1);
}

static void tphp_c_free(void *p)
{
    if (!p) {
        return; /* C free(NULL) 惯例：no-op */
    }
    TphpCAllocHead *h = (TphpCAllocHead *)p - 1;
    size_t b = tphp_c_alloc_bucket(h);
    int found = 0;
    tphp_c_alloc_lock_acquire();
    TphpCAllocHead **pp = &tphp_c_alloc_buckets[b];
    while (*pp != NULL) {
        if (*pp == h) {
            *pp = h->next;
            found = 1;
            break;
        }
        pp = &(*pp)->next;
    }
    tphp_c_alloc_lock_release();
    if (!found) {
        tphp_panic("cFree(): pointer is not a live cAlloc() allocation (double free or foreign pointer)");
    }
    tphp_mem_track_c(-1);
    TPHP_FREE(h);
}

#endif /* TPHP_OBJECT_H */
