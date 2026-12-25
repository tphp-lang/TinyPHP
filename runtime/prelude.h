/*
 * TinyPHP 运行时总入口。
 *
 * 生成的 C 代码只 #include "prelude.h"，其余运行时头文件由此按序引入。
 * 全部实现为 static inline / static 函数，零链接依赖（C99 + 语句表达式扩展）。
 */
#ifndef TPHP_PRELUDE_H
#define TPHP_PRELUDE_H

#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <stdbool.h>
#include <stdint.h>
#include <math.h>

/* 随包 tcc 跑 Linux/macOS（非 Windows）：libtcc1.a 不提供 __dso_handle
 * （GCC crtbegin 里静态析构的锚点），链接期 unresolved。弱定义兜底——
 * 若工具链自己带了就用它的。 */
#if defined(__TINYC__) && !defined(_WIN32)
__attribute__((weak)) void *__dso_handle = 0;
#endif

/* 进程参数暂存（Os\args；生成的 main(int,char**) 开头调用 tphp_set_args）。
 * argv 指针由 CRT 持有、进程期有效——本处只存不拷，Os\args 读出时 strFromC。
 * freestanding / --no-main 不经此处：args() 拿到空数组。 */
static int tphp_argc_ = 0;
static char **tphp_argv_ = 0;

static void tphp_set_args(int argc, char **argv)
{
    tphp_argc_ = argc;
    tphp_argv_ = argv;
}

static int tphp_args_count(void)
{
    return tphp_argc_;
}

static char *tphp_args_get(int i)
{
    if (i < 0 || i >= tphp_argc_ || tphp_argv_ == 0) {
        return 0;
    }
    return tphp_argv_[i];
}

/* 分配器注入（M1，doc/ops/embedded.md §2.1）：宿主/编译器可 -D 覆盖。
 * 默认 = 现行为；TPHP_ALLOC 保持 calloc 的零初始化契约——runtime 依赖
 * "分配即零值"（对象头、数组、SSO 判定 data=NULL），自定义池必须清零。
 * 释放点必须与分配宏同源，否则自定义池无法配对。 */
#ifndef TPHP_ALLOC
#define TPHP_ALLOC(n)        calloc(1, (n))
#define TPHP_REALLOC(p, n)   realloc((p), (n))
#define TPHP_FREE(p)         free((p))
#endif

/* ---------------------------------------------- 并发基础设施（civetweb 工作线程并发执行 TPHP 代码） */

/* 线程局部存储：错误通道 / 递归深度必须按线程隔离（原「单线程」假设在
 * Http 等并发场景下不成立）。
 *   Windows：__thread（tcc-win / gcc-win / clang-win 实测可用）。
 *   POSIX（Linux/macOS）：**tcc ELF 不支持 __thread**（0.9.27/0.28-mob 实测
 *   解析报错）——改用 pthread_key 按线程隔离（见本文件末尾 tphp_tls_state）。
 *   新 glibc 已将 pthread 符号并入 libc；老平台/交叉工具链若报未定义，
 *   用 `--cflag -pthread` 透传。 */
#if defined(TPHP_NO_TLS)
/* 单进入变体（M1，doc/ops/embedded.md §2.3）：宿主保证 runtime 单进入
 * （单线程或多任务串行化）时 TLS 状态退化为普通全局，且不引入 pthread.h
 * （RTOS/newlib 工具链无 pthread 的硬要求）。 */
#define TPHP_TLS
#elif defined(_MSC_VER)
#define TPHP_TLS __declspec(thread)
#elif defined(_WIN32)
#define TPHP_TLS __thread
#else
#define TPHP_TLS_PTHREAD 1
/* 提前引入 pthread.h：TLS 分支与下方 RC 互斥后备（tphp_atomic_add32）共用 */
#include <pthread.h>
#endif

/* 并发原子加（64 位）：内存统计计数器的共享递增必须原子，否则并发丢计数
 * → leaks 误报。
 *   tcc：无 __atomic/__sync 内建（win64 实测 unresolved）——x86_64 用内联
 *        汇编 lock addq（PE/ELF 通用）；i386/arm64 无内联路径 → 非原子后备
 *        （统计近似，见 doc/guide/memory.md）。
 *   gcc/clang：__atomic（全平台含 arm64）。 */
#if defined(__TINYC__) && (defined(__x86_64__) || defined(_WIN64))
static void tphp_atomic_add64(int64_t *p, long long v)
{
    __asm__ volatile("lock addq %1, (%0)" : : "r"(p), "r"(v) : "memory");
}
/* macOS tcc 定义 __GNUC__（Darwin 目标兼容 Apple 头文件）但无 __atomic 内建——
 * 必须排除 __TINYC__，否则落入本分支报 __ATOMIC_RELAXED 未声明（CI macos-aarch64）。 */
#elif (defined(__GNUC__) || defined(__clang__)) && !defined(__TINYC__)
static void tphp_atomic_add64(int64_t *p, long long v)
{
    __atomic_add_fetch(p, v, __ATOMIC_RELAXED);
}
#else
static void tphp_atomic_add64(int64_t *p, long long v)
{
    *p += v; /* 非原子后备：并发下统计近似 */
}
#endif

/*
 * 32 位原子加（引用计数专用）：返回**旧值**。
 * RC 的 ++/-- 必须原子——civetweb 工作线程并发读共享堆对象（静态路由表等），
 * 非原子增量丢更新 → 引用计数提前归零 → 对象被 free → use-after-free 段错误
 *（TODO P1：Linux 并发每数千请求 SIGSEGV；gdb 坐实 routes 数组 fastbin 特征）。
 *   tcc x86（win/linux/mac-x86 及 32 位目标）：lock xaddl 内联汇编
 *   gcc/clang：__atomic_fetch_add（排除 __TINYC__——macOS tcc 定义 __GNUC__ 但无内建）
 *   其余 tcc（arm64 等）：pthread 互斥（TPHP_TLS_PTHREAD 已引入 pthread.h）
 *   兜底：非原子（exotic 编译器；RC 近似，见 doc/guide/memory.md）
 */
#if defined(__TINYC__) && (defined(__x86_64__) || defined(__i386__) || defined(_WIN32))
static int32_t tphp_atomic_add32(int32_t *p, int32_t v)
{
    int32_t old;
    __asm__ volatile("lock xaddl %0, %1" : "=r"(old), "+m"(*p) : "0"(v) : "memory");
    return old;
}
static int32_t tphp_atomic_load32(const int32_t *p)
{
    int32_t v = *(volatile const int32_t *)p;
    __asm__ volatile("" ::: "memory");
    return v;
}
static bool tphp_atomic_cas32(int32_t *p, int32_t expected, int32_t desired)
{
    int32_t old = expected;
    __asm__ volatile("lock cmpxchgl %2, (%1)"
                     : "+a"(old)
                     : "r"(p), "r"(desired)
                     : "memory", "cc");
    return old == expected;
}
#elif (defined(__GNUC__) || defined(__clang__)) && !defined(__TINYC__)
static int32_t tphp_atomic_add32(int32_t *p, int32_t v)
{
    return __atomic_fetch_add(p, v, __ATOMIC_ACQ_REL);
}
static int32_t tphp_atomic_load32(const int32_t *p)
{
    return __atomic_load_n(p, __ATOMIC_ACQUIRE);
}
static bool tphp_atomic_cas32(int32_t *p, int32_t expected, int32_t desired)
{
    return __atomic_compare_exchange_n(p, &expected, desired, false, __ATOMIC_ACQ_REL, __ATOMIC_ACQUIRE);
}
#elif defined(TPHP_TLS_PTHREAD)
static pthread_mutex_t tphp_rc_lock = PTHREAD_MUTEX_INITIALIZER;
static int32_t tphp_atomic_add32(int32_t *p, int32_t v)
{
    int32_t old;
    pthread_mutex_lock(&tphp_rc_lock);
    old = *p;
    *p += v;
    pthread_mutex_unlock(&tphp_rc_lock);
    return old;
}
static int32_t tphp_atomic_load32(const int32_t *p)
{
    int32_t v;
    pthread_mutex_lock(&tphp_rc_lock);
    v = *p;
    pthread_mutex_unlock(&tphp_rc_lock);
    return v;
}
static bool tphp_atomic_cas32(int32_t *p, int32_t expected, int32_t desired)
{
    bool ok;
    pthread_mutex_lock(&tphp_rc_lock);
    ok = (*p == expected);
    if (ok) {
        *p = desired;
    }
    pthread_mutex_unlock(&tphp_rc_lock);
    return ok;
}
#else
static int32_t tphp_atomic_add32(int32_t *p, int32_t v)
{
    int32_t old = *p;
    *p += v; /* 非原子兜底：仅 NO_TLS 单进入或 exotic 编译器路径 */
    return old;
}
static int32_t tphp_atomic_load32(const int32_t *p)
{
    return *p;
}
static bool tphp_atomic_cas32(int32_t *p, int32_t expected, int32_t desired)
{
    if (*p != expected) {
        return false;
    }
    *p = desired;
    return true;
}
#endif

#include "tphp_string.h"
#include "tphp_object.h"
#include "tphp_callable.h"
#include "tphp_array.h"

#if defined(TPHP_TLS_PTHREAD)
/* POSIX 按线程隔离（tcc ELF 无 __thread）：pthread_key 承载每线程状态。
 * 依赖 String（tphp_string.h 已引入），供 tphp_builtin.h 的错误通道与
 * 递归深度使用；线程退出时释放持有的未取走错误。 */
#include <pthread.h>

typedef struct {
    bool err_flag;      /* 错误槽：error() 软 raise 置位，or{} take 清位 */
    String err_msg;     /* 持有的错误消息（引用计数归本槽） */
    int32_t depth;      /* 递归深度（栈溢出保护） */
} TphpThreadState;

static pthread_key_t tphp_state_key;
static pthread_once_t tphp_state_once = PTHREAD_ONCE_INIT;

static void tphp_state_destructor(void *p)
{
    TphpThreadState *s = (TphpThreadState *)p;
    if (s->err_flag) {
        tphp_str_unref(s->err_msg); /* 线程持有的未取走错误 */
    }
    TPHP_FREE(s);
}

static void tphp_state_key_init(void)
{
    pthread_key_create(&tphp_state_key, tphp_state_destructor);
}

static TphpThreadState *tphp_tls_state(void)
{
    pthread_once(&tphp_state_once, tphp_state_key_init);
    TphpThreadState *s = (TphpThreadState *)pthread_getspecific(tphp_state_key);
    if (s == NULL) {
        s = (TphpThreadState *)TPHP_ALLOC(sizeof(TphpThreadState));
        if (s == NULL) {
            tphp_panic("out of memory");
        }
        pthread_setspecific(tphp_state_key, s);
    }
    return s;
}
#elif defined(TPHP_NO_TLS)
/* 单进入变体（M1，doc/ops/embedded.md §2.3）：TLS 状态退化为普通全局——
 * 无 pthread、无该路径分配；正确性前提是宿主保证 runtime 单进入。 */
typedef struct {
    bool err_flag;      /* 错误槽：error() 轮 raise 置位，err{} take 清位 */
    String err_msg;     /* 持有的错误消息（引用计数归本槽） */
    int32_t depth;      /* 递归深度（栈溢出保护） */
} TphpThreadState;
static TphpThreadState tphp_state_global;
static TphpThreadState *tphp_tls_state(void)
{
    return &tphp_state_global;
}
#endif
#include "tphp_builtin.h"

/*
 * 可空基本类型的 tag 结构（规范 14/17 章：值类型的 ?T = { ok, v } 内联标签）。
 * 引用类型的 ?T 是同一指针（null = NULL），无需结构。
 * ok=false 表示 null；读取 .v 前必须经编译期判空收窄（阶段 6）。
 */
typedef struct { bool ok; int8_t v; } tphp_opt_int8_t;
typedef struct { bool ok; int16_t v; } tphp_opt_int16_t;
typedef struct { bool ok; int32_t v; } tphp_opt_int32_t;
typedef struct { bool ok; int64_t v; } tphp_opt_int64_t;
typedef struct { bool ok; uint8_t v; } tphp_opt_uint8_t;
typedef struct { bool ok; uint16_t v; } tphp_opt_uint16_t;
typedef struct { bool ok; uint32_t v; } tphp_opt_uint32_t;
typedef struct { bool ok; uint64_t v; } tphp_opt_uint64_t;
typedef struct { bool ok; float v; } tphp_opt_float;
typedef struct { bool ok; double v; } tphp_opt_double;
typedef struct { bool ok; bool v; } tphp_opt_bool;
typedef struct { bool ok; String v; } tphp_opt_String;

/* ?int 包装助手：v < 0 视为「无值」（indexOf/findIndex 等 -1 约定 → null） */
static tphp_opt_int32_t tphp_opt_i32(int32_t v)
{
    tphp_opt_int32_t r;
    if (v < 0) {
        r.ok = false;
        r.v = 0;
    } else {
        r.ok = true;
        r.v = v;
    }
    return r;
}

/* ?String tag 的堆串计数（值型可空：计数挂 v 的 slot 头；ok=false 无串免计） */
static void tphp_opt_str_ref(tphp_opt_String v)
{
    if (v.ok) {
        tphp_str_ref(v.v);
    }
}

static void tphp_opt_str_unref(tphp_opt_String v)
{
    if (v.ok) {
        tphp_str_unref(v.v);
    }
}

/* (T) 整型转换的溢出检查（规范 16 章：超范围 panic，不静默截断）。 */
static int8_t tphp_cast_i8(int64_t v)
{
    if (v < INT8_MIN || v > INT8_MAX) {
        tphp_panic("cast overflow: value out of i8 range");
    }
    return (int8_t)v;
}
static int16_t tphp_cast_i16(int64_t v)
{
    if (v < INT16_MIN || v > INT16_MAX) {
        tphp_panic("cast overflow: value out of i16 range");
    }
    return (int16_t)v;
}
static int32_t tphp_cast_i32(int64_t v)
{
    if (v < INT32_MIN || v > INT32_MAX) {
        tphp_panic("cast overflow: value out of i32 range");
    }
    return (int32_t)v;
}
static int64_t tphp_cast_i64(int64_t v)
{
    return v;
}
static uint8_t tphp_cast_u8(int64_t v)
{
    if (v < 0 || v > UINT8_MAX) {
        tphp_panic("cast overflow: value out of u8 range");
    }
    return (uint8_t)v;
}
static uint16_t tphp_cast_u16(int64_t v)
{
    if (v < 0 || v > UINT16_MAX) {
        tphp_panic("cast overflow: value out of u16 range");
    }
    return (uint16_t)v;
}
static uint32_t tphp_cast_u32(int64_t v)
{
    if (v < 0 || v > UINT32_MAX) {
        tphp_panic("cast overflow: value out of u32 range");
    }
    return (uint32_t)v;
}
static uint64_t tphp_cast_u64(int64_t v)
{
    if (v < 0) {
        tphp_panic("cast overflow: negative value cannot convert to u64");
    }
    return (uint64_t)v;
}
/* 浮点 → 整型：向零截断后做范围检查。 */
static int64_t tphp_cast_ifromf(double v, int64_t lo, int64_t hi)
{
    if (v != v || v <= (double)lo - 1.0 || v >= (double)hi + 1.0) {
        tphp_panic("cast overflow: float value out of range");
    }
    if (v >= 0) {
        int64_t t = (int64_t)v;
        if (t > hi) tphp_panic("cast overflow: float value out of range");
        return t;
    }
    int64_t t = (int64_t)v;
    if (t < lo) tphp_panic("cast overflow: float value out of range");
    return t;
}

/*
 * ++/-- 与复合赋值的整型溢出检查（规范 16 章：溢出 panic，不静默回绕）。
 * 仅 i64/u64 需要——更窄的类型先拓宽到 64 位计算再做目标类型范围检查，无溢出可能。
 */
static int64_t tphp_add_i64(int64_t a, int64_t b)
{
    if ((b > 0 && a > INT64_MAX - b) || (b < 0 && a < INT64_MIN - b)) {
        tphp_panic("integer overflow: value out of i64 range");
    }
    return a + b;
}
static int64_t tphp_sub_i64(int64_t a, int64_t b)
{
    if ((b > 0 && a < INT64_MIN + b) || (b < 0 && a > INT64_MAX + b)) {
        tphp_panic("integer overflow: value out of i64 range");
    }
    return a - b;
}
static int64_t tphp_mul_i64(int64_t a, int64_t b)
{
    if (a == 0 || b == 0) {
        return 0;
    }
    if (b == -1) {
        if (a == INT64_MIN) tphp_panic("integer overflow: value out of i64 range");
        return -a;
    }
    if (a > 0) {
        if (b > 0 ? a > INT64_MAX / b : b < INT64_MIN / a) {
            tphp_panic("integer overflow: value out of i64 range");
        }
    } else {
        if (b > 0 ? a < INT64_MIN / b : b < INT64_MAX / a) {
            tphp_panic("integer overflow: value out of i64 range");
        }
    }
    return a * b;
}
static uint64_t tphp_add_u64(uint64_t a, uint64_t b)
{
    if (a > UINT64_MAX - b) {
        tphp_panic("integer overflow: value out of u64 range");
    }
    return a + b;
}
static uint64_t tphp_sub_u64(uint64_t a, uint64_t b)
{
    if (a < b) {
        tphp_panic("integer overflow: value out of u64 range");
    }
    return a - b;
}
static uint64_t tphp_mul_u64(uint64_t a, uint64_t b)
{
    if (b != 0 && a > UINT64_MAX / b) {
        tphp_panic("integer overflow: value out of u64 range");
    }
    return a * b;
}

#endif /* TPHP_PRELUDE_H */
