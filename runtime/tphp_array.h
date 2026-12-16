/*
 * Array：纯列表（0 基连续、整数下标、越界检查），单一泛型结构
 * （voidptr + element_size 方案，见 doc/guide/type.md）。
 *
 * 引用语义（赋值共享指针）；v0.1 不主动回收（refcount 基础设施为后续版本就位）。
 * elem_flags 供运行时释放嵌套引用时使用：
 *   0 = 裸值  1 = 元素是 Array*  2 = 元素是对象指针
 */
#ifndef TPHP_ARRAY_H
#define TPHP_ARRAY_H

#define TPHP_ELEM_RAW 0
#define TPHP_ELEM_ARRAY 1
#define TPHP_ELEM_OBJECT 2
#define TPHP_ELEM_IFACE 3 /* 元素是 TphpIface 胖指针（16 字节），按 obj 字段释放 */
#define TPHP_ELEM_STR 4   /* 元素是 String 值结构（32 字节），堆串按 slot 头计数 */

typedef struct {
    int32_t length;
    int32_t capacity;
    int32_t refcount;
    int32_t element_size;
    int32_t elem_flags;
    int32_t frozen; /* 只读标记：常量数组为 1，写操作 panic（规范 07 章） */
    void *data;
    /* 带堆字段的 struct 元素（TPHP_ELEM_RAW + 编译期助手，doc/guide/type.md）：
     * 编译器在创建点写入两个字段，运行时按元素调用（先于 flags 分支）。
     * elem_ref = 字段级 incref；elem_dtor = 字段级 unref。 */
    void (*elem_ref)(void *item);
    void (*elem_dtor)(void *item);
} Array;

/* 前置声明：push_* 会引用文件末尾的引用计数函数 */
static void tphp_arr_ref(Array *a);
static void tphp_arr_unref(Array *a);

static Array *tphp_arr_new(int32_t element_size, int32_t capacity, int32_t elem_flags)
{
    Array *a = (Array *)TPHP_ALLOC(sizeof(Array));
    if (!a) {
        tphp_panic("out of memory");
    }
    a->length = 0;
    a->capacity = capacity > 0 ? capacity : 4; /* 容量从字面量个数起（规范 08 章：3 → push → 6） */
    a->refcount = 1;
    a->element_size = element_size;
    a->elem_flags = elem_flags;
    a->frozen = 0;
    a->elem_ref = NULL;
    a->elem_dtor = NULL;
    a->data = TPHP_ALLOC((size_t)a->capacity * (size_t)a->element_size);
    if (!a->data) {
        tphp_panic("out of memory");
    }
    tphp_mem_track_array(1);
    return a;
}

/* 常量数组只读检查（写入口统一调用，规范 07 章） */
static void tphp_arr_write_check(Array *a)
{
    if (a && a->frozen) {
        tphp_panic("cannot modify a constant array");
    }
}

static Array *tphp_arr_grow(Array *a, int32_t needed)
{
    if (needed <= a->capacity) {
        return a;
    }
    int32_t cap = a->capacity * 2;
    if (cap < needed) {
        cap = needed;
    }
    void *d = TPHP_REALLOC(a->data, (size_t)cap * (size_t)a->element_size);
    if (!d) {
        tphp_panic("out of memory");
    }
    a->data = d;
    a->capacity = cap;
    return a;
}

/* 追加：可能扩容并返回新数组指针，调用侧必须重新赋值变量 */
static Array *tphp_arr_push(Array *a, const void *value)
{
    tphp_arr_write_check(a);
    a = tphp_arr_grow(a, a->length + 1);
    memcpy((char *)a->data + (size_t)a->length * (size_t)a->element_size,
           value, (size_t)a->element_size);
    a->length++;
    return a;
}

static void tphp_arr_bounds(Array *a, int32_t i)
{
    if (!a) {
        tphp_panic("Accessing an index of a null array");
    }
    if (i < 0 || i >= a->length) {
        tphp_panic("array index out of bounds");
    }
}

/* 元素存储地址（引用参数 f($arr[i]) 用，规范 16 章）：越界 panic，与读写入口同一检查。
 * 调用方写穿只读标记的风险由调用点的 tphp_arr_write_check 前置拦截（规范 07 章）。 */
static void *tphp_arr_elem_ptr(Array *a, int32_t i)
{
    tphp_arr_bounds(a, i);
    return (char *)a->data + (size_t)i * (size_t)a->element_size;
}

/* ---------------------------------------------------------------- 追加 */

static Array *tphp_arr_push_int(Array *a, int32_t v) { return tphp_arr_push(a, &v); }
static Array *tphp_arr_push_double(Array *a, double v) { return tphp_arr_push(a, &v); }
static Array *tphp_arr_push_float(Array *a, float v) { return tphp_arr_push(a, &v); }
static Array *tphp_arr_push_bool(Array *a, bool v) { return tphp_arr_push(a, &v); }
static Array *tphp_arr_push_str(Array *a, String v)
{
    tphp_str_ref(v); /* 新元素的堆串引用归数组所有（R4） */
    return tphp_arr_push(a, &v);
}
static Array *tphp_arr_push_raw(Array *a, const void *v) { return tphp_arr_push(a, v); }

static Array *tphp_arr_push_arr(Array *a, Array *v)
{
    tphp_arr_ref(v);
    return tphp_arr_push(a, &v);
}

static Array *tphp_arr_push_obj(Array *a, void *v)
{
    tphp_object_ref(v);
    return tphp_arr_push(a, &v);
}

/* ---------------------------------------------------------------- 读取 */

static int32_t tphp_arr_get_int(Array *a, int32_t i)
{
    tphp_arr_bounds(a, i);
    return ((int32_t *)a->data)[i];
}

static double tphp_arr_get_double(Array *a, int32_t i)
{
    tphp_arr_bounds(a, i);
    return ((double *)a->data)[i];
}

static float tphp_arr_get_float(Array *a, int32_t i)
{
    tphp_arr_bounds(a, i);
    return ((float *)a->data)[i];
}

static bool tphp_arr_get_bool(Array *a, int32_t i)
{
    tphp_arr_bounds(a, i);
    return ((bool *)a->data)[i];
}

static String tphp_arr_get_str(Array *a, int32_t i)
{
    tphp_arr_bounds(a, i);
    return ((String *)a->data)[i];
}

static Array *tphp_arr_get_arr(Array *a, int32_t i)
{
    tphp_arr_bounds(a, i);
    return ((Array **)a->data)[i];
}

static void *tphp_arr_get_obj(Array *a, int32_t i)
{
    tphp_arr_bounds(a, i);
    return ((void **)a->data)[i];
}

/* c.* 元素按原始字节读取 */
static void tphp_arr_get_raw(Array *a, int32_t i, void *out)
{
    tphp_arr_bounds(a, i);
    memcpy(out, (char *)a->data + (size_t)i * (size_t)a->element_size, (size_t)a->element_size);
}

/* ---------------------------------------------------------------- 写入 */

static void tphp_arr_set_int(Array *a, int32_t i, int32_t v)
{
    tphp_arr_write_check(a);
    tphp_arr_bounds(a, i);
    ((int32_t *)a->data)[i] = v;
}

static void tphp_arr_set_double(Array *a, int32_t i, double v)
{
    tphp_arr_write_check(a);
    tphp_arr_bounds(a, i);
    ((double *)a->data)[i] = v;
}

static void tphp_arr_set_float(Array *a, int32_t i, float v)
{
    tphp_arr_write_check(a);
    tphp_arr_bounds(a, i);
    ((float *)a->data)[i] = v;
}

static void tphp_arr_set_bool(Array *a, int32_t i, bool v)
{
    tphp_arr_write_check(a);
    tphp_arr_bounds(a, i);
    ((bool *)a->data)[i] = v;
}

static void tphp_arr_set_str(Array *a, int32_t i, String v)
{
    tphp_arr_write_check(a);
    tphp_arr_bounds(a, i);
    tphp_str_ref(v); /* 新元素引用归数组（R4） */
    String *slot = (String *)a->data + i;
    tphp_str_unref(*slot); /* 释放被覆盖的旧元素 */
    *slot = v;
}

static void tphp_arr_set_raw(Array *a, int32_t i, const void *v)
{
    tphp_arr_write_check(a);
    tphp_arr_bounds(a, i);
    memcpy((char *)a->data + (size_t)i * (size_t)a->element_size, v, (size_t)a->element_size);
}

static void tphp_arr_set_obj(Array *a, int32_t i, void *v)
{
    tphp_arr_write_check(a);
    tphp_arr_bounds(a, i);
    tphp_object_ref(v);
    void **slot = (void **)a->data + i;
    if (*slot) {
        tphp_object_unref(*slot); /* 释放被覆盖的旧元素 */
    }
    *slot = v;
}

static void tphp_arr_set_arr(Array *a, int32_t i, Array *v)
{
    tphp_arr_write_check(a);
    tphp_arr_bounds(a, i);
    tphp_arr_ref(v);
    Array **slot = (Array **)a->data + i;
    if (*slot) {
        tphp_arr_unref(*slot); /* 释放被覆盖的旧元素 */
    }
    *slot = v;
}

/* ---------------------------------------------------------------- 其他 */

/* in 成员判断（规范 16 章）：按元素值比较（数组/类元素按指针恒等） */
static bool tphp_arr_contains_int(Array *a, int32_t v)
{
    if (!a) { tphp_panic("in applied to a null array"); }
    for (int32_t i = 0; i < a->length; i++) {
        if (((int32_t *)a->data)[i] == v) { return true; }
    }
    return false;
}

static bool tphp_arr_contains_double(Array *a, double v)
{
    if (!a) { tphp_panic("in applied to a null array"); }
    for (int32_t i = 0; i < a->length; i++) {
        if (((double *)a->data)[i] == v) { return true; }
    }
    return false;
}

static bool tphp_arr_contains_float(Array *a, float v)
{
    if (!a) { tphp_panic("in applied to a null array"); }
    for (int32_t i = 0; i < a->length; i++) {
        if (((float *)a->data)[i] == v) { return true; }
    }
    return false;
}

static bool tphp_arr_contains_bool(Array *a, bool v)
{
    if (!a) { tphp_panic("in applied to a null array"); }
    for (int32_t i = 0; i < a->length; i++) {
        if (((bool *)a->data)[i] == v) { return true; }
    }
    return false;
}

static bool tphp_arr_contains_str(Array *a, String v)
{
    if (!a) { tphp_panic("in applied to a null array"); }
    for (int32_t i = 0; i < a->length; i++) {
        if (tphp_str_eq(((String *)a->data)[i], v)) { return true; }
    }
    return false;
}

static bool tphp_arr_contains_ptr(Array *a, const void *v)
{
    if (!a) { tphp_panic("in applied to a null array"); }
    for (int32_t i = 0; i < a->length; i++) {
        if (((void **)a->data)[i] == v) { return true; }
    }
    return false;
}

static int32_t tphp_len_arr(Array *a)
{
    if (!a) {
        tphp_panic("len() applied to a null array");
    }
    return a->length;
}

static void tphp_arr_ref(Array *a)
{
    if (a) {
        tphp_atomic_add32(&a->refcount, 1); /* 并发共享数组：原子 +1（P1 根因） */
    }
}

static void tphp_arr_unref(Array *a)
{
    /* 原子减：旧值==1 → 减完归零 → 本线程独占释放（丢更新会提前 free → UAF，P1） */
    if (a && tphp_atomic_add32(&a->refcount, -1) == 1) {
        if (a->elem_dtor) {
            /* 带堆字段的 struct 元素：逐元素字段级 unref（编译器写入的助手） */
            for (int32_t i = 0; i < a->length; i++) {
                a->elem_dtor((char *)a->data + (size_t)i * (size_t)a->element_size);
            }
        } else if (a->elem_flags == TPHP_ELEM_ARRAY) {
            Array **items = (Array **)a->data;
            for (int32_t i = 0; i < a->length; i++) {
                tphp_arr_unref(items[i]);
            }
        } else if (a->elem_flags == TPHP_ELEM_OBJECT) {
            void **items = (void **)a->data;
            for (int32_t i = 0; i < a->length; i++) {
                tphp_object_unref(items[i]);
            }
        } else if (a->elem_flags == TPHP_ELEM_IFACE) {
            /* 元素是 TphpIface（obj+itab 两个指针）：步长 = element_size/8，
             * 只释放每个元素的 obj 字段 */
            int32_t stride = a->element_size / (int32_t)sizeof(void *);
            void **items = (void **)a->data;
            for (int32_t i = 0; i < a->length; i++) {
                tphp_object_unref(items[i * stride]);
            }
        } else if (a->elem_flags == TPHP_ELEM_STR) {
            String *items = (String *)a->data;
            for (int32_t i = 0; i < a->length; i++) {
                tphp_str_unref(items[i]);
            }
        }
        TPHP_FREE(a->data);
        TPHP_FREE(a);
        tphp_mem_track_array(-1);
    }
}

/* ------------------------------------------------- 字符串 → 数组（规范 06 章）
 * fresh 片段经 push_str 入容器（数组按 R4 持自己的引用）后随即放掉原持有——堆串 RC 平衡。 */

/* 按分隔符拆分；sep 为空时不拆（返回单元素数组）。拆分点是字节偏移，天然不切碎 UTF-8。 */
static Array *tphp_str_split(String s, String sep)
{
    Array *r = tphp_arr_new((int32_t)sizeof(String), 8, TPHP_ELEM_STR);
    if (sep.length == 0 || sep.length > s.length) {
        r = tphp_arr_push_str(r, s);
        return r;
    }
    const char *p = tphp_str_cref(&s);
    const char *ps = tphp_str_cref(&sep);
    int32_t start = 0;
    for (int32_t i = 0; i <= s.length - sep.length;) {
        if (memcmp(p + i, ps, (size_t)sep.length) == 0) {
            String part = tphp_str_copy(p + start, i - start);
            r = tphp_arr_push_str(r, part);
            tphp_str_unref(part);
            i += sep.length;
            start = i;
        } else {
            i++;
        }
    }
    String tail = tphp_str_copy(p + start, s.length - start);
    r = tphp_arr_push_str(r, tail);
    tphp_str_unref(tail);
    return r;
}

/* 拆成单字符数组（按 UTF-8 字符边界） */
static Array *tphp_str_chars(String s)
{
    Array *r = tphp_arr_new((int32_t)sizeof(String), 8, TPHP_ELEM_STR);
    const char *p = tphp_str_cref(&s);
    int32_t i = 0;
    while (i < s.length) {
        unsigned char b = (unsigned char)p[i];
        int32_t n = (b & 0xC0u) == 0x80u ? 1 : ((b >= 0xF0u) ? 4 : ((b >= 0xE0u) ? 3 : ((b >= 0xC0u) ? 2 : 1)));
        if (i + n > s.length) {
            n = 1;
        }
        String ch = tphp_str_copy(p + i, n);
        r = tphp_arr_push_str(r, ch);
        tphp_str_unref(ch);
        i += n;
    }
    return r;
}

/* 按 \n 拆行，保留原有换行符（规范 06 章：["a\n", "b\n", "c"]） */
static Array *tphp_str_lines(String s)
{
    Array *r = tphp_arr_new((int32_t)sizeof(String), 8, TPHP_ELEM_STR);
    const char *p = tphp_str_cref(&s);
    int32_t start = 0;
    for (int32_t i = 0; i < s.length; i++) {
        if (p[i] == '\n') {
            String ln = tphp_str_copy(p + start, i - start + 1);
            r = tphp_arr_push_str(r, ln);
            tphp_str_unref(ln);
            start = i + 1;
        }
    }
    if (start < s.length) {
        String rest = tphp_str_copy(p + start, s.length - start);
        r = tphp_arr_push_str(r, rest);
        tphp_str_unref(rest);
    } else if (s.length == 0) {
        r = tphp_arr_push_str(r, tphp_str_empty());
    }
    return r;
}

/* ---------------------------------------------------------- 数组复制 */

/*
 * clone（规范 08 章）：深拷贝数组结构本身——嵌套数组逐层复制、
 * 对象/接口元素共享并 incref（两个数组仍指向同一对象）、其余元素 memcpy。
 */
static Array *tphp_arr_clone(Array *a)
{
    if (!a) {
        return NULL;
    }
    Array *r = tphp_arr_new(a->element_size, a->capacity, a->elem_flags);
    r->elem_ref = a->elem_ref;
    r->elem_dtor = a->elem_dtor;
    r->length = a->length;
    if (a->length > 0) {
        memcpy(r->data, a->data, (size_t)a->length * (size_t)a->element_size);
    }
    if (a->elem_ref) {
        /* 带堆字段的 struct 元素：副本补字段级 incref（两个数组各自持引用） */
        for (int32_t i = 0; i < r->length; i++) {
            r->elem_ref((char *)r->data + (size_t)i * (size_t)r->element_size);
        }
    } else if (a->elem_flags == TPHP_ELEM_ARRAY) {
        Array **items = (Array **)r->data;
        for (int32_t i = 0; i < r->length; i++) {
            items[i] = tphp_arr_clone(items[i]);
        }
    } else if (a->elem_flags == TPHP_ELEM_OBJECT) {
        void **items = (void **)r->data;
        for (int32_t i = 0; i < r->length; i++) {
            tphp_object_ref(items[i]);
        }
    } else if (a->elem_flags == TPHP_ELEM_IFACE) {
        int32_t stride = r->element_size / (int32_t)sizeof(void *);
        void **items = (void **)r->data;
        for (int32_t i = 0; i < r->length; i++) {
            tphp_object_ref(items[i * stride]);
        }
    } else if (a->elem_flags == TPHP_ELEM_STR) {
        String *items = (String *)r->data;
        for (int32_t i = 0; i < r->length; i++) {
            tphp_str_ref(items[i]);
        }
    }
    return r;
}

/* ------------------------------------------------- 原地修改（规范 08 章方法） */

/* 预分配容量（reserve）：容量按倍增长策略，grow 单步不足时直接取 needed */
static void tphp_arr_reserve(Array *a, int32_t n)
{
    if (!a) {
        tphp_panic("Accessing an index of a null array");
    }
    tphp_arr_write_check(a);
    if (n > a->capacity) {
        tphp_arr_grow(a, n);
    }
}

/* 按元素存储标志把 src[i] 的所有权引用加到 dst（push/slice/concat 共用） */
static void tphp_arr_ref_elem(Array *src, int32_t i)
{
    void *p = (char *)src->data + (size_t)i * (size_t)src->element_size;
    if (src->elem_ref) {
        src->elem_ref(p); /* 带堆字段的 struct 元素：字段级 incref */
        return;
    }
    if (src->elem_flags == TPHP_ELEM_ARRAY) {
        tphp_arr_ref(*(Array **)p);
    } else if (src->elem_flags == TPHP_ELEM_OBJECT) {
        tphp_object_ref(*(void **)p);
    } else if (src->elem_flags == TPHP_ELEM_STR) {
        tphp_str_ref(*(String *)p);
    } else if (src->elem_flags == TPHP_ELEM_IFACE) {
        int32_t stride = src->element_size / (int32_t)sizeof(void *);
        tphp_object_ref(*(void **)((char *)p + (size_t)(stride - 1) * sizeof(void *)));
    }
}

/* dst 追加 src 的单个元素（浅拷贝字节 + 按标志补引用） */
static void tphp_arr_push_elem(Array *dst, Array *src, int32_t i)
{
    if (!src || i < 0 || i >= src->length) {
        tphp_panic("array index out of bounds");
    }
    tphp_arr_ref_elem(src, i);
    tphp_arr_push(dst, (char *)src->data + (size_t)i * (size_t)src->element_size);
}

/* dst 整体追加 src（pushAll；dst 冻结则 panic） */
static void tphp_arr_push_all(Array *dst, Array *src)
{
    if (!src) {
        return;
    }
    tphp_arr_write_check(dst);
    for (int32_t i = 0; i < src->length; i++) {
        tphp_arr_ref_elem(src, i);
        tphp_arr_push(dst, (char *)src->data + (size_t)i * (size_t)src->element_size);
    }
}

/* 在下标 i 处插入（0 <= i <= length；i == length 等价追加）。元素整体右移，无 unref。 */
static void tphp_arr_insert(Array *a, int32_t i, const void *v)
{
    if (!a) {
        tphp_panic("Accessing an index of a null array");
    }
    tphp_arr_write_check(a);
    if (i < 0 || i > a->length) {
        tphp_panic("array index out of bounds");
    }
    a = tphp_arr_grow(a, a->length + 1);
    memmove((char *)a->data + (size_t)(i + 1) * (size_t)a->element_size,
        (char *)a->data + (size_t)i * (size_t)a->element_size,
        (size_t)(a->length - i) * (size_t)a->element_size);
    memcpy((char *)a->data + (size_t)i * (size_t)a->element_size, v, (size_t)a->element_size);
    /* 新元素的引用归插入后的数组所有（调用方传入的是值副本语义） */
    if (a->elem_ref) {
        a->elem_ref((void *)v); /* 带堆字段的 struct 元素：字段级 incref */
    } else if (a->elem_flags == TPHP_ELEM_ARRAY) {
        tphp_arr_ref(*(Array **)v);
    } else if (a->elem_flags == TPHP_ELEM_OBJECT) {
        tphp_object_ref(*(void *const *)v);
    } else if (a->elem_flags == TPHP_ELEM_STR) {
        tphp_str_ref(*(const String *)v);
    }
    a->length++;
}

/* 移除下标 i 的元素并左移；元素所有权转出（不 unref，调用方负责）。 */
static void tphp_arr_remove_at(Array *a, int32_t i)
{
    tphp_arr_bounds(a, i);
    tphp_arr_write_check(a);
    memmove((char *)a->data + (size_t)i * (size_t)a->element_size,
        (char *)a->data + (size_t)(i + 1) * (size_t)a->element_size,
        (size_t)(a->length - i - 1) * (size_t)a->element_size);
    a->length--;
}

/* 清空（容量保留）：逐元素释放引用后 length 归零。 */
static void tphp_arr_clear(Array *a)
{
    if (!a) {
        return;
    }
    tphp_arr_write_check(a);
    if (a->elem_dtor) {
        for (int32_t i = 0; i < a->length; i++) {
            a->elem_dtor((char *)a->data + (size_t)i * (size_t)a->element_size);
        }
    } else if (a->elem_flags == TPHP_ELEM_ARRAY) {
        Array **items = (Array **)a->data;
        for (int32_t i = 0; i < a->length; i++) {
            tphp_arr_unref(items[i]);
        }
    } else if (a->elem_flags == TPHP_ELEM_OBJECT) {
        void **items = (void **)a->data;
        for (int32_t i = 0; i < a->length; i++) {
            tphp_object_unref(items[i]);
        }
    } else if (a->elem_flags == TPHP_ELEM_IFACE) {
        int32_t stride = a->element_size / (int32_t)sizeof(void *);
        void **items = (void **)a->data;
        for (int32_t i = 0; i < a->length; i++) {
            tphp_object_unref(items[i * stride]);
        }
    } else if (a->elem_flags == TPHP_ELEM_STR) {
        String *items = (String *)a->data;
        for (int32_t i = 0; i < a->length; i++) {
            tphp_str_unref(items[i]);
        }
    }
    a->length = 0;
}

/* 释放下标 i 的元素持有的堆引用（覆盖写/弹出槽位用；不动数组长度与字节）。
 * pop 的槽位所有权随移出转给结果（move-out），故 pop 不调此函数——仅覆盖写场景调用。 */
static void tphp_arr_release_slot(Array *a, int32_t i)
{
    if (!a) {
        tphp_panic("Accessing an index of a null array");
    }
    tphp_arr_bounds(a, i);
    void *p = (char *)a->data + (size_t)i * (size_t)a->element_size;
    if (a->elem_dtor) {
        a->elem_dtor(p);
        return;
    }
    if (a->elem_flags == TPHP_ELEM_ARRAY) {
        tphp_arr_unref(*(Array **)p);
    } else if (a->elem_flags == TPHP_ELEM_OBJECT) {
        tphp_object_unref(*(void **)p);
    } else if (a->elem_flags == TPHP_ELEM_IFACE) {
        int32_t stride = a->element_size / (int32_t)sizeof(void *);
        tphp_object_unref(*(void **)((char *)p + (size_t)(stride - 1) * sizeof(void *)));
    } else if (a->elem_flags == TPHP_ELEM_STR) {
        tphp_str_unref(*(String *)p);
    }
}

#endif /* TPHP_ARRAY_H */
