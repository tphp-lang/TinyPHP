/*
 * TinyPHP 杩愯鏃舵€诲叆鍙ｃ€?
 *
 * 鐢熸垚鐨?C 浠ｇ爜鍙?#include "prelude.h"锛屽叾浣欒繍琛屾椂澶存枃浠剁敱姝ゆ寜搴忓紩鍏ャ€?
 * 鍏ㄩ儴瀹炵幇涓?static inline / static 鍑芥暟锛岄浂閾炬帴渚濊禆锛圕99 + 璇彞琛ㄨ揪寮忔墿灞曪級銆?
 */
#ifndef TPHP_PRELUDE_H
#define TPHP_PRELUDE_H

#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <stdbool.h>
#include <stdint.h>
#include <math.h>

/* 分配器注入（M1，doc/ops/embedded.md §2.1）：宿主/编译器可 -D 覆盖。
 * 默认 = 现行为；TPHP_ALLOC 保持 calloc 的零初始化契约——runtime 依赖
 * "分配即零值"（对象头、数组、SSO 判定 data=NULL），自定义池必须清零。
 * 释放点必须与分配宏同源，否则自定义池无法配对。 */
#ifndef TPHP_ALLOC
#define TPHP_ALLOC(n)        calloc(1, (n))
#define TPHP_REALLOC(p, n)   realloc((p), (n))
#define TPHP_FREE(p)         free((p))
#endif

/* ---------------------------------------------- 骞跺彂鍩虹璁炬柦锛坈ivetweb 宸ヤ綔绾跨▼骞跺彂鎵ц TPHP 浠ｇ爜锛?*/

/* 绾跨▼灞€閮ㄥ瓨鍌細閿欒閫氶亾 / 閫掑綊娣卞害蹇呴』鎸夌嚎绋嬮殧绂伙紙鍘熴€屽崟绾跨▼銆嶅亣璁惧湪
 * Http 绛夊苟鍙戝満鏅笅涓嶆垚绔嬶級銆?
 *   Windows锛歘_thread锛坱cc-win / gcc-win / clang-win 瀹炴祴鍙敤锛夈€?
 *   POSIX锛圠inux/macOS锛夛細**tcc ELF 涓嶆敮鎸?__thread**锛?.9.27/0.28-mob 瀹炴祴
 *   瑙ｆ瀽鎶ラ敊锛夆€斺€旀敼鐢?pthread_key 鎸夌嚎绋嬮殧绂伙紙瑙佹湰鏂囦欢鏈熬 tphp_tls_state锛?
 *   Cc 瀵?linux 鐩爣缁熶竴琛?-pthread锛夈€?*/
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

/* 骞跺彂鍘熷瓙鍔狅紙64 浣嶏級锛氬唴瀛樼粺璁¤鏁板櫒鐨勫叡浜€掑蹇呴』鍘熷瓙锛屽惁鍒欏苟鍙戜涪璁℃暟
 * 鈫?leaks 璇姤銆?
 *   tcc锛氭棤 __atomic/__sync 鍐呭缓锛坵in64 瀹炴祴 unresolved锛夆€斺€攛86_64 鐢ㄥ唴鑱?
 *        姹囩紪 lock addq锛圥E/ELF 閫氱敤锛夛紱i386/arm64 鏃犲唴鑱旇矾寰?鈫?闈炲師瀛愬悗澶?
 *        锛堢粺璁¤繎浼硷紝瑙?doc/guide/memory.md锛夈€?
 *   gcc/clang锛歘_atomic锛堝叏骞冲彴鍚?arm64锛夈€?*/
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
    *p += v; /* 闈炲師瀛愬悗澶囷細骞跺彂涓嬬粺璁¤繎浼?*/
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
#elif (defined(__GNUC__) || defined(__clang__)) && !defined(__TINYC__)
static int32_t tphp_atomic_add32(int32_t *p, int32_t v)
{
    return __atomic_fetch_add(p, v, __ATOMIC_ACQ_REL);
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
#else
static int32_t tphp_atomic_add32(int32_t *p, int32_t v)
{
    int32_t old = *p;
    *p += v; /* 非原子兜底：仅 exotic 编译器路径 */
    return old;
}
#endif

#include "tphp_string.h"
#include "tphp_object.h"
#include "tphp_callable.h"
#include "tphp_array.h"

#if defined(TPHP_TLS_PTHREAD)
/* POSIX 鎸夌嚎绋嬮殧绂伙紙tcc ELF 鏃?__thread锛夛細pthread_key 鎵胯浇姣忕嚎绋嬬姸鎬併€?
 * 渚濊禆 String锛坱php_string.h 宸插紩鍏ワ級锛屼緵 tphp_builtin.h 鐨勯敊璇€氶亾涓?
 * 閫掑綊娣卞害浣跨敤锛涚嚎绋嬮€€鍑烘椂閲婃斁鎸佹湁鐨勬湭鍙栬蛋閿欒銆?*/
#include <pthread.h>

typedef struct {
    bool err_flag;      /* 閿欒妲斤細error() 杞?raise 缃綅锛宱r{} take 娓呬綅 */
    String err_msg;     /* 鎸佹湁鐨勯敊璇秷鎭紙寮曠敤璁℃暟褰掓湰妲斤級 */
    int32_t depth;      /* 閫掑綊娣卞害锛堟爤婧㈠嚭淇濇姢锛?*/
} TphpThreadState;

static pthread_key_t tphp_state_key;
static pthread_once_t tphp_state_once = PTHREAD_ONCE_INIT;

static void tphp_state_destructor(void *p)
{
    TphpThreadState *s = (TphpThreadState *)p;
    if (s->err_flag) {
        tphp_str_unref(s->err_msg); /* 绾跨▼鎸佹湁鐨勬湭鍙栬蛋閿欒 */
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
 * 鍙┖鍩烘湰绫诲瀷鐨?tag 缁撴瀯锛堣鑼?14/17 绔狅細鍊肩被鍨嬬殑 ?T = { ok, v } 鍐呰仈鏍囩锛夈€?
 * 寮曠敤绫诲瀷鐨??T 鏄悓涓€鎸囬拡锛坣ull = NULL锛夛紝鏃犻渶缁撴瀯銆?
 * ok=false 琛ㄧず null锛涜鍙?.v 鍓嶅繀椤荤粡缂栬瘧鏈熷垽绌烘敹绐勶紙闃舵 6锛夈€?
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

/* ?int 鍖呰鍔╂墜锛歷 < 0 瑙嗕负銆屾棤鍊笺€嶏紙indexOf/findIndex 绛?-1 绾﹀畾 鈫?null锛?*/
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

/* ?String tag 鐨勫爢涓茶鏁帮紙鍊煎瀷鍙┖锛氳鏁版寕 v 鐨?slot 澶达紱ok=false 鏃犱覆鍏嶈锛?*/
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

/* (T) 鏁村瀷杞崲鐨勬孩鍑烘鏌ワ紙瑙勮寖 16 绔狅細瓒呰寖鍥?panic锛屼笉闈欓粯鎴柇锛夈€?*/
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
/* 娴偣 鈫?鏁村瀷锛氬悜闆舵埅鏂悗鍋氳寖鍥存鏌ャ€?*/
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
 * ++/-- 涓庡鍚堣祴鍊肩殑鏁村瀷婧㈠嚭妫€鏌ワ紙瑙勮寖 16 绔狅細婧㈠嚭 panic锛屼笉闈欓粯鍥炵粫锛夈€?
 * 浠?i64/u64 闇€瑕佲€斺€旀洿绐勭殑绫诲瀷鍏堟嫇瀹藉埌 64 浣嶈绠楀啀鍋氱洰鏍囩被鍨嬭寖鍥存鏌ワ紝鏃犳孩鍑哄彲鑳姐€?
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
