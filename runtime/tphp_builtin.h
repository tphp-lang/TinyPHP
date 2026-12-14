/*
 * 内置极小函数集的 C 实现：echo / len / dump / 类型转换。
 * echo 与 dump 按静态类型单态化调用（Gen 依 Checker 标注选择）。
 */
#ifndef TPHP_BUILTIN_H
#define TPHP_BUILTIN_H

/* ---------------------------------------------- 递归深度（栈溢出保护） */

#ifndef TPHP_MAX_DEPTH
#define TPHP_MAX_DEPTH 2000 /* Windows 默认 1MB 栈下的保守深度；-DTPHP_MAX_DEPTH=n 可调 */
#endif

#if defined(TPHP_TLS_PTHREAD)
/* POSIX（tcc ELF 无 __thread，实测 0.9.27/0.28-mob）：深度存于
 * prelude.h tphp_tls_state 的每线程状态（pthread_key）。 */
#define tphp_depth_enter() \
    do { \
        if (++tphp_tls_state()->depth > TPHP_MAX_DEPTH) { \
            tphp_panic("stack overflow (recursion too deep)"); \
        } \
    } while (0)

#define tphp_depth_leave() \
    do { \
        tphp_tls_state()->depth--; \
    } while (0)
#else
static TPHP_TLS int32_t tphp_depth = 0; /* 按线程隔离：工作线程并发递归各自计数 */

/* 宏而非 static 函数：TCC 不做跨函数内联，函数调用形态会让
 * 调用密集程序（每次调用 2 次 call）付出 ~80% 开销（实测 fib +81%）；
 * 宏展开后仅 ++/cmp/-- 三条指令。 */
#define tphp_depth_enter() \
    do { \
        if (++tphp_depth > TPHP_MAX_DEPTH) { \
            tphp_panic("stack overflow (recursion too deep)"); \
        } \
    } while (0)

#define tphp_depth_leave() \
    do { \
        tphp_depth--; \
    } while (0)
#endif

/* ---------------------------------------------------------------- echo */

/* 整值浮点补 ".0"（规范 04/17 章：println(7.0) → 7.0、5.0 → 5.0；NaN/Inf 不补） */
static bool tphp_fmt_needs_dot0(double v, const char *buf)
{
    return v == v && v > -1e308 && v < 1e308 && strpbrk(buf, ".eE") == NULL;
}

static void tphp_echo_int(int32_t v) { printf("%d", v); }
static void tphp_echo_float(float v)
{
    char buf[32];
    snprintf(buf, sizeof(buf), "%g", (double)v);
    fputs(buf, stdout);
    if (tphp_fmt_needs_dot0((double)v, buf)) {
        fputs(".0", stdout);
    }
}
static void tphp_echo_double(double v)
{
    char buf[40];
    snprintf(buf, sizeof(buf), "%.14g", v);
    fputs(buf, stdout);
    if (tphp_fmt_needs_dot0(v, buf)) {
        fputs(".0", stdout);
    }
}
static void tphp_echo_bool(bool v) { fputs(v ? "true" : "false", stdout); }

static void tphp_echo_str(String s)
{
    if (s.length > 0) {
        fwrite(tphp_str_cref(&s), 1, (size_t)s.length, stdout);
    }
}

/* ---------------------------------------------------------------- implode */

/* implode(sep, parts)：两次遍历（求总长 → 一次分配一次拷贝），O(n)。
 * 字符串累加 `$s = $s . x` 是 O(n²)（每次全量拷贝），集合型拼接用它。 */
static String tphp_str_implode(String sep, Array *a)
{
    if (!a) {
        tphp_panic("implode() applied to a null array");
    }
    int32_t total = 0;
    for (int32_t i = 0; i < a->length; i++) {
        String v = ((String *)a->data)[i];
        total += v.length;
        if (i > 0) {
            total += sep.length;
        }
    }
    String r = tphp_str_alloc(total);
    char *dst = r.is_local ? r.u.local : r.u.data; /* 自有可写缓冲，不经 cref（返回 const） */
    int32_t off = 0;
    for (int32_t i = 0; i < a->length; i++) {
        String v = ((String *)a->data)[i];
        if (i > 0 && sep.length > 0) {
            memcpy(dst + off, tphp_str_cref(&sep), (size_t)sep.length);
            off += sep.length;
        }
        if (v.length > 0) {
            memcpy(dst + off, tphp_str_cref(&v), (size_t)v.length);
            off += v.length;
        }
    }
    return r;
}

/* ---------------------------------------------------------------- dump */

static void tphp_dump_int(int32_t v) { printf("int(%d)\n", v); }
static void tphp_dump_float(float v) { printf("c.f32(%g)\n", (double)v); }
static void tphp_dump_double(double v) { printf("float(%.14g)\n", v); }
static void tphp_dump_bool(bool v) { printf("bool(%s)\n", v ? "true" : "false"); }

static void tphp_dump_str(String s)
{
    printf("string(%d) \"%.*s\"\n", s.length, (int)s.length, tphp_str_cref(&s));
}

/* ---------------------------------------------------------------- 标量 → 字符串 */

static String tphp_str_of_int(int32_t v)
{
    char buf[16];
    int n = snprintf(buf, sizeof(buf), "%d", v);
    return tphp_str_copy(buf, (int32_t)n);
}

static String tphp_str_of_float(float v)
{
    char buf[40];
    int n = snprintf(buf, sizeof(buf), "%g", (double)v);
    if (tphp_fmt_needs_dot0((double)v, buf)) {
        buf[n++] = '.';
        buf[n++] = '0';
        buf[n] = '\0';
    }
    return tphp_str_copy(buf, (int32_t)n);
}

static String tphp_str_of_double(double v)
{
    char buf[48];
    int n = snprintf(buf, sizeof(buf), "%.14g", v);
    if (tphp_fmt_needs_dot0(v, buf)) {
        buf[n++] = '.';
        buf[n++] = '0';
        buf[n] = '\0';
    }
    return tphp_str_copy(buf, (int32_t)n);
}

static String tphp_str_of_bool(bool v)
{
    return v ? tphp_str_lit("true", 4) : tphp_str_lit("false", 5);
}

static String tphp_str_of_long(long long v)
{
    char buf[24];
    int n = snprintf(buf, sizeof(buf), "%lld", v);
    return tphp_str_copy(buf, (int32_t)n);
}

static String tphp_str_of_ulong(unsigned long long v)
{
    char buf[24];
    int n = snprintf(buf, sizeof(buf), "%llu", v);
    return tphp_str_copy(buf, (int32_t)n);
}

/* ---------------------------------------------------------------- 字符串 → 标量（显式强转） */

static int32_t tphp_str_to_int(String s)
{
    return (int32_t)strtol(tphp_str_cref(&s), NULL, 10);
}

static float tphp_str_to_float(String s)
{
    return strtof(tphp_str_cref(&s), NULL);
}

static double tphp_str_to_double(String s)
{
    return strtod(tphp_str_cref(&s), NULL);
}

/* ---------------------------------------------------------------- 幂 */

static int32_t tphp_int_pow(int32_t base, int32_t exp)
{
    if (exp < 0) {
        // 负次幂：整数域 1 / |base|^|exp|（|base|>=2 时结果为 0，base=±1 时为 ±1）。
        // 不复用 pow()：避免引入 libm 依赖（Linux/macOS 默认不链接 -lm，会导致每个程序链接失败），
        // 且 double 中转对大整数有精度损失、base=0 的负次幂是 UB。
        if (base == 0) {
            return 0; /* 0 的负次幂数学上未定义，整数域按 0 处理 */
        }
        uint32_t b = (uint32_t)(base < 0 ? -(uint32_t)base : (uint32_t)base);
        uint32_t r = 1u;
        int ae = -exp; /* exp<0 → ae>0 */
        while (ae > 0) {
            if (ae & 1) {
                r *= b;
            }
            b *= b;
            ae >>= 1;
        }
        if (r == 0) {
            return 0;
        }
        int32_t inv = (int32_t)(1u / r);     /* r>=1：r==1 → 1，r>=2 → 0 */
        if (base < 0 && (exp & 1)) {          /* 负底且 |exp| 为奇数 → 结果取负 */
            inv = -inv;
        }
        return inv;
    }
    uint32_t b = (uint32_t)base;
    uint32_t r = 1u;
    while (exp > 0) {
        if (exp & 1) {
            r *= b;
        }
        b *= b;
        exp >>= 1;
    }
    return (int32_t)r; /* 溢出按 C 语义回绕 */
}

/* ---------------------------------------------------------------- 错误通道 */

/* throw 设置；调用点自动传播（生成代码在每个调用后检查）；
 * 最近的 `f() or { ... }` 用 tphp_err_take() 取走并处理。
 * **按线程隔离**：Http 等并发场景下每个工作线程有独立错误槽，软 raise /
 * or{} 捕获互不干扰；线程内未捕获的失败传播到顶层 panic。
 *   Windows：TPHP_TLS（__thread）直读；POSIX（tcc ELF 无 __thread）：
 *   经 prelude.h tphp_tls_state（pthread_key）。
 * 持有语义：set 时引用计数归本线程槽，覆盖时放掉旧值；take 所有权转移给调用方。 */
#if defined(TPHP_TLS_PTHREAD)
static void tphp_err_set(String msg)
{
    TphpThreadState *s = tphp_tls_state();
    if (s->err_flag) {
        tphp_str_unref(s->err_msg); /* 覆盖：旧错误无人 take，放掉持有 */
    }
    tphp_str_ref(msg); /* 槽持有 +1 */
    s->err_flag = true;
    s->err_msg = msg;
}

static bool tphp_err_has(void)
{
    return tphp_tls_state()->err_flag;
}

static String tphp_err_take(void)
{
    TphpThreadState *s = tphp_tls_state();
    s->err_flag = false;
    return s->err_msg;
}
#else
static TPHP_TLS bool tphp_err_flag = false;
static TPHP_TLS String tphp_err_msg;

static void tphp_err_set(String msg)
{
    if (tphp_err_flag) {
        tphp_str_unref(tphp_err_msg); /* 覆盖：旧错误无人 take，放掉持有 */
    }
    tphp_str_ref(msg); /* 槽持有 +1 */
    tphp_err_flag = true;
    tphp_err_msg = msg;
}

static bool tphp_err_has(void)
{
    return tphp_err_flag;
}

static String tphp_err_take(void)
{
    tphp_err_flag = false;
    return tphp_err_msg;
}
#endif

/* 带 String 的 panic（消息可能是堆串）：打印 → 放掉持有 → 退出
 * （统计由 main 注入的 atexit(tphp_mem_report) 统一打印，覆盖 panic 路径）。 */
static void tphp_panic_str(String msg)
{
#if defined(TPHP_PANIC_HANDLER)
    fflush(stdout); /* 保证 stdout 先于 stderr 落盘，输出顺序确定 */
    /* 宿主接管（M1，doc/ops/embedded.md §2.2）：String 消息转 C 串交 handler，不得返回 */
    TPHP_PANIC_HANDLER(tphp_str_cref(&msg));
    tphp_str_unref(msg); /* 放掉持有（handler 违约返回也已归还） */
    for (;;) { }         /* 兜底死循环：防 UB */
#else
    fflush(stdout); /* 保证 stdout 先于 stderr 落盘，输出顺序确定 */
    fprintf(stderr, "panic: %.*s\n", (int)msg.length, tphp_str_cref(&msg));
    tphp_str_unref(msg);
    exit(1);
#endif
}

/* 顶层未处理的错误（panic 风格输出，规范 15 章待定项：格式暂定）。 */
static void tphp_err_uncaught(String msg)
{
    tphp_panic_str(msg); /* take 来的全局持有随退出放掉 */
}

#endif /* TPHP_BUILTIN_H */
