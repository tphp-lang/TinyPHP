/*
 * 对象：编译期单态化的 C struct。头三字段为引用计数、vtable、析构指针。
 * 引用计数归零时先调用 dtor 释放堆字段，再释放对象本身。
 * weak_count：弱引用观察数（weak<T> 赋值/形参/捕获持有）；refcount 归零但
 * weak_count > 0 时保留僵尸壳（dtor 已清堆字段，rc=0 标记），最后一个
 * weak 持有 drop 归零后才 free——weak<T> 读壳安全（upgrade/live 判 rc）。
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
    /* 原子减：旧值==1 → 减完归零 → 本线程独占释放（丢更新会提前 free → UAF，P1） */
    if (obj && tphp_atomic_add32(&((TphpObjHead *)obj)->refcount, -1) == 1) {
        TphpObjHead *h = (TphpObjHead *)obj;
        void (*dtor)(void *) = h->dtor;
        h->refcount = -1; /* dtoring 标记：dtor 递归链中子孙的 weak_drop 不得 free 本壳 */
        if (dtor) {
            dtor(obj); /* 先释放字段（可能递归触发子孙 dtor 与对 self 的 weak_drop） */
        }
        if (h->weak_count > 0) {
            h->refcount = 0; /* 僵尸态（rc=0）：堆字段已清，等最后一个观察者 drop 时 free */
            return;
        }
        TPHP_FREE(obj);
        tphp_mem_track_object(-1);
    }
}

/* ------------------------------------------------- weak<T> 弱引用 */

/* 弱持有：weak<T> 赋值/形参/捕获 +1（不持有强引用，仅钉住壳） */
static void tphp_weak_hold(void *obj)
{
    if (obj) {
        tphp_atomic_add32(&((TphpObjHead *)obj)->weak_count, 1);
    }
}

/*
 * 放弃弱持有：壳的最后一个观察者离开且对象处于僵尸态（rc=0）→ free。
 * 活对象（rc>0）不 free；dtor 执行中（rc=-1，释放中标记）绝不 free——
 * 此刻子孙 dtor 可能正沿引用链 drop 对 self 的观察，self 栈帧仍在使用。
 */
static void tphp_weak_drop(void *obj)
{
    if (!obj) {
        return;
    }
    TphpObjHead *h = (TphpObjHead *)obj;
    if (tphp_atomic_add32(&h->weak_count, -1) == 1 && h->refcount == 0) {
        TPHP_FREE(obj);
        tphp_mem_track_object(-1);
    }
}

/* weak 指向的对象是否存活（rc > 0；僵尸壳 rc=0 视为死） */
static bool tphp_weak_live(const void *obj)
{
    return obj != NULL && ((const TphpObjHead *)obj)->refcount > 0;
}

/* upgrade：活对象强引用 +1 返回（?T），死/null 返回 NULL。
 * 注意 live 检查与递增之间存在 TOCTOU 窗口（并发下对象可能恰被释放）——
 * 弱引用并发 upgrade 的完整语义需 CAS，见 TODO P3 共享状态条目；此处先原子化防丢更新。 */
static void *tphp_weak_upgrade(void *obj)
{
    if (!tphp_weak_live(obj)) {
        return NULL;
    }
    tphp_atomic_add32(&((TphpObjHead *)obj)->refcount, 1);
    return obj;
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
 * 进 --mem-stats 泄漏统计（忘 cFree → leaks>0，测试基线直接失败）；
 * 头部魔数拦截野指针 free 与双重 free（显式 panic，不做静默 UB）。 */

#define TPHP_CALLOC_MAGIC ((int64_t)0x54504850434C4F43) /* "TPHPCLOC" */

typedef struct {
    int64_t magic;
} TphpCAllocHead;

static void *tphp_c_alloc(int64_t n)
{
    if (n <= 0) {
        tphp_panic("cAlloc(): size must be > 0");
    }
    TphpCAllocHead *h = (TphpCAllocHead *)TPHP_ALLOC(sizeof(TphpCAllocHead) + (size_t)n);
    if (!h) {
        tphp_panic("out of memory");
    }
    h->magic = TPHP_CALLOC_MAGIC;
    tphp_mem_track_c(1);
    return (void *)(h + 1);
}

static void tphp_c_free(void *p)
{
    if (!p) {
        return; /* C free(NULL) 惯例：no-op */
    }
    TphpCAllocHead *h = (TphpCAllocHead *)p - 1;
    if (h->magic != TPHP_CALLOC_MAGIC) {
        tphp_panic("cFree(): pointer is not a live cAlloc() allocation (double free or foreign pointer)");
    }
    h->magic = 0; /* 双重 free 在此被拦截 */
    tphp_mem_track_c(-1);
    TPHP_FREE(h);
}

#endif /* TPHP_OBJECT_H */
