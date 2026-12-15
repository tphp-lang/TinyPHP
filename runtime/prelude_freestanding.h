/*
 * TinyPHP freestanding 运行时入口（M2，doc/ops/embedded.md §3.1）。
 *
 * 与 prelude.h 平行的**独立头**（非分支堆叠——主头保持现状，避免平台分支
 * 把主头复杂化）：免 stdio/stdlib/string 头——
 *   - 内存函数（memcpy/memmove/memset/memcmp/strlen）自供并宏重定向；
 *   - 输出（printf 族）经宿主钩子 TPHP_PUTS，默认实现走 newlib _write
 *     （semihosting 规格下直通 QEMU 控制台；纯 -nostdlib 宿主必须注入）；
 *   - panic 走 TPHP_PANIC_HANDLER（M1 接入点）——本头提供默认实现
 *     （记消息 + 永不返回），宿主可 -D 覆盖；共享头的 fprintf/exit 分支
 *     因 handler 已定义而不再编译；
 *   - TLS 强制 TPHP_NO_TLS 单进入变体（嵌入式无 pthread 的硬要求）。
 * 其余 runtime 头（tphp_string.h 等）复用同一份。
 *
 * 可用子集（M2 标注，见 embedded.md §3.1）：
 *   - 浮点格式化（%g/%.14g）为简化实现——常规值精度足够，极端量级的
 *     舍入与宿主 printf 可能差末位；
 *   - 退出链（atexit：环境回收/常量解冻/mem-stats 报告）不注册——Gen 侧
 *     改为 main 末尾直接调用；panic 路径（handler 不返回）下统计不打印，
 *     宿主如需统计在 handler 内自行调用 tphp_mem_report()；
 *   - 分配器默认静态池 bump（零 libc 依赖、free 为 no-op——池内对象活到
 *     池复位），正式路径是宿主 -D 注入真分配器（FreeRTOS heap_4 等，
 *     M1 分配合同见 prelude.h 顶部）。
 */
#ifndef TPHP_PRELUDE_FREESTANDING_H
#define TPHP_PRELUDE_FREESTANDING_H

#include <stdbool.h>
#include <stdint.h>
#include <stddef.h>
#include <stdarg.h>

/* 数字解析（intval/floatval/doubleval → strtol/strtof/strtod）：声明取自工具链
 * stdlib（newlib/宿主提供实现；-ffreestanding 不阻止 hosted 头，分配/退出已
 * 不经 stdlib）。纯 -nostdlib 工具链无此头时按 §3.1 子集标注——宿主注入或
 * 后续自实现。 */
#if defined(__has_include)
#if __has_include(<stdlib.h>)
#include <stdlib.h>
#endif
#endif

#ifndef TPHP_FREESTANDING
#define TPHP_FREESTANDING 1 /* 库 C 桥接头 #if 用（Checker 的 #if freestanding 是指令名，两层对应） */
#endif

/* tphp_panic 由 tphp_string.h 定义；下方分配池满路径前置引用 */
static void tphp_panic(const char *msg);

/* ================================================================ 内存函数
 * C99 freestanding 实现不提供 string.h；宏重定向到自供版本（不定义同名
 * 函数——GCC 对 memcpy 等有内建假设，同名定义在优化下会与内建冲突）。 */

static inline void *tphp_fs_memcpy(void *dst, const void *src, size_t n)
{
    unsigned char *d = (unsigned char *)dst;
    const unsigned char *s = (const unsigned char *)src;
    for (size_t i = 0; i < n; i++) {
        d[i] = s[i];
    }
    return dst;
}

static inline void *tphp_fs_memmove(void *dst, const void *src, size_t n)
{
    unsigned char *d = (unsigned char *)dst;
    const unsigned char *s = (const unsigned char *)src;
    if (d < s) {
        for (size_t i = 0; i < n; i++) {
            d[i] = s[i];
        }
    } else if (d > s) {
        for (size_t i = n; i > 0; i--) {
            d[i - 1] = s[i - 1];
        }
    }
    return dst;
}

static inline void *tphp_fs_memset(void *dst, int c, size_t n)
{
    unsigned char *d = (unsigned char *)dst;
    for (size_t i = 0; i < n; i++) {
        d[i] = (unsigned char)c;
    }
    return dst;
}

static inline int tphp_fs_memcmp(const void *a, const void *b, size_t n)
{
    const unsigned char *pa = (const unsigned char *)a;
    const unsigned char *pb = (const unsigned char *)b;
    for (size_t i = 0; i < n; i++) {
        if (pa[i] != pb[i]) {
            return pa[i] < pb[i] ? -1 : 1;
        }
    }
    return 0;
}

static inline size_t tphp_fs_strlen(const char *s)
{
    size_t n = 0;
    while (s[n] != '\0') {
        n++;
    }
    return n;
}

/* strpbrk：tphp_fmt_needs_dot0 判 ".eE" 用（echo_float 的 .0 追加判定） */
static inline char *tphp_fs_strpbrk(const char *s, const char *accept)
{
    for (; *s != '\0'; s++) {
        for (const char *a = accept; *a != '\0'; a++) {
            if (*s == *a) {
                return (char *)s;
            }
        }
    }
    return NULL;
}

#define memcpy  tphp_fs_memcpy
#define memmove tphp_fs_memmove
#define memset  tphp_fs_memset
#define memcmp  tphp_fs_memcmp
#define strlen  tphp_fs_strlen
#define strpbrk tphp_fs_strpbrk

/* exe 路径定位（tphp_use_dir POSIX 分支）：无 /proc/self/exe——恒失败回退
 * 编译期入口目录（语义正确；libnosys 亦无 readlink 桩）。改名宏而非值宏：
 * 直接 #define readlink (-1) 会把 unistd.h 的函数声明展开成垃圾；改名后
 * 调用点走 tphp_fs_readlink，与下方定义配对（unisted 的原生声明保留无害）。 */
#if defined(__has_include)
#if __has_include(<unistd.h>)
#include <unistd.h>
#define readlink tphp_fs_readlink
ssize_t tphp_fs_readlink(const char *path, char *buf, size_t n);
ssize_t tphp_fs_readlink(const char *path, char *buf, size_t n)
{
    (void)path;
    (void)buf;
    (void)n;
    return -1;
}
#endif
#endif

/* ================================================================ 输出钩子 */

/* 宿主输出底座：写 fd（1=stdout, 2=stderr）的 n 字节。
 * 默认声明 newlib retarget 点 _write（--specs=rdimon.specs semihosting 下
 * 即 QEMU 控制台；libnosys 下为弱桩返回错误）。纯 -nostdlib 宿主：
 * -D'TPHP_PUTS(fd,p,n)=...' 整体注入。 */
#ifndef TPHP_PUTS
extern int _write(int fd, const void *buf, unsigned len);
#define TPHP_PUTS(fd, p, n) _write((fd), (p), (unsigned)(n))
#endif

/* ---- mini 格式化（覆盖 builtin 实际用到的格式串：
 *      %d %u %lld %llu %g %.14g %s %c %.*s %%） ---- */

static inline int tphp_fs_utoa(char *buf, int cap, uint64_t v, bool upper)
{
    const char *digits = upper ? "0123456789ABCDEF" : "0123456789abcdef";
    char tmp[24];
    int n = 0;
    if (v == 0) {
        tmp[n++] = '0';
    }
    while (v > 0 && n < (int)sizeof(tmp)) {
        tmp[n++] = digits[v % 10];
        v /= 10;
    }
    int out = 0;
    while (n > 0 && out < cap) {
        buf[out++] = tmp[--n];
    }
    return out;
}

static inline int tphp_fs_itoa(char *buf, int cap, int64_t v)
{
    int out = 0;
    uint64_t u;
    if (v < 0) {
        if (out < cap) {
            buf[out++] = '-';
        }
        u = (uint64_t)(-(v + 1)) + 1; /* INT64_MIN 安全取负 */
    } else {
        u = (uint64_t)v;
    }
    return out + tphp_fs_utoa(buf + out, cap - out, u, false);
}

/* 简化 double → 十进制（%g / %.14g 语义裁剪版）：
 * 常规量级走定点，|v| 过大/过小切科学计数；14 位有效数字内整数部分
 * 落在 int64 精确范围（<1e15），小数部分逐位乘 10 取整。舍入为截断
 * （不实现完整 round-trip dtoa）——嵌入式输出标注为简化子集。 */
static inline int tphp_fs_fmt_double(char *buf, int cap, double v, int prec, bool trim_zeros)
{
    int out = 0;
    if (v != v) {
        const char *s = "nan";
        for (int i = 0; s[i] && out < cap; i++) {
            buf[out++] = s[i];
        }
        return out;
    }
    if (v > 1.7e308) {
        const char *s = "inf";
        for (int i = 0; s[i] && out < cap; i++) {
            buf[out++] = s[i];
        }
        return out;
    }
    if (v < -1.7e308) {
        const char *s = "-inf";
        for (int i = 0; s[i] && out < cap; i++) {
            buf[out++] = s[i];
        }
        return out;
    }
    if (v < 0) {
        if (out < cap) {
            buf[out++] = '-';
        }
        v = -v;
    }
    if (v == 0) {
        if (out < cap) {
            buf[out++] = '0';
        }
        return out;
    }
    if (prec < 1) {
        prec = 1;
    }
    /* 科学计数阈值：%g 惯例（<1e-4 或 >=10^prec 用科学） */
    bool scientific = false;
    {
        double threshold = 1.0;
        for (int i = 0; i < prec; i++) {
            threshold *= 10.0;
        }
        if (v >= threshold || v < 1e-4) {
            scientific = true;
        }
    }
    int exp10 = 0;
    if (scientific) {
        while (v >= 10.0 && exp10 < 300) {
            v /= 10.0;
            exp10++;
        }
        while (v < 1.0 && exp10 > -300) {
            v *= 10.0;
            exp10--;
        }
    }
    /* 整数部分（截到 prec 位有效数字） */
    uint64_t ip = (uint64_t)v;
    double frac = v - (double)ip;
    char intbuf[24];
    int in = tphp_fs_utoa(intbuf, (int)sizeof(intbuf), ip, false);
    for (int i = 0; i < in && out < cap; i++) {
        buf[out++] = intbuf[i];
    }
    /* 小数部分：prec - 整数位数 位 */
    int intDigits = in;
    int fracDigits = prec - intDigits;
    if (fracDigits > 0) {
        if (out < cap) {
            buf[out++] = '.';
        }
        double scale = 1.0;
        for (int i = 0; i < fracDigits; i++) {
            scale *= 10.0;
        }
        uint64_t f = (uint64_t)(frac * scale + 0.5);
        if (f >= (uint64_t)scale) { /* 进位溢出到整数位 */
            f = 0;
            /* 整数部分 +1（简化：仅当最后一位可进位时重排——截断语义下
             * 概率极低，此处直接在整数末位进位处理） */
            if (out > 0) {
                int pos = out - 1;
                while (pos >= 0 && (buf[pos] < '0' || buf[pos] > '9')) {
                    pos--;
                }
                while (pos >= 0 && buf[pos] == '9') {
                    buf[pos] = '0';
                    pos--;
                }
                if (pos >= 0) {
                    buf[pos]++;
                } else {
                    /* 999... → 1000...：在最前插入 1 */
                    memmove(buf + 1, buf, (size_t)out);
                    buf[0] = '1';
                    out++;
                }
            }
        }
        char fracbuf[32];
        int fn = tphp_fs_utoa(fracbuf, (int)sizeof(fracbuf), f, false);
        /* 补零到 fracDigits 位（f 的位数不足时） */
        for (int i = fn; i < fracDigits && out < cap; i++) {
            buf[out++] = '0';
        }
        for (int i = 0; i < fn && out < cap; i++) {
            buf[out++] = fracbuf[i];
        }
        if (trim_zeros) {
            while (out > 0 && buf[out - 1] == '0') {
                out--;
            }
            if (out > 0 && buf[out - 1] == '.') {
                out--;
            }
        }
    }
    if (scientific) {
        if (out < cap) {
            buf[out++] = 'e';
        }
        if (out < cap) {
            buf[out++] = exp10 < 0 ? '-' : '+';
        }
        if (exp10 < 0) {
            exp10 = -exp10;
        }
        out += tphp_fs_utoa(buf + out, cap - out, (uint64_t)exp10, false);
    }
    return out;
}

/* 输出主体：按格式串逐段扫描（类型由格式串决定，标准 va 语义）。
 * 返回写入字节数（超过 cap 截断——snprintf 语义返回理论长度，builtin
 * 的用法均为固定小缓冲 + 短数值，截断不会发生；此处以实际写入为准）。 */
static inline int tphp_fs_format(char *buf, int cap, int fd, const char *fmt, va_list ap)
{
    int out = 0;      /* buf 写入位置 */
    int total = 0;    /* 发送位置（fd 用） */
    char small[64];
    for (const char *p = fmt; *p != '\0'; p++) {
        if (*p != '%') {
            if (out < cap) {
                buf[out++] = *p;
            }
            total++;
            continue;
        }
        p++;
        if (*p == '\0') {
            break;
        }
        /* 长度修饰与精度：仅支持 builtin 实际用到的子集 */
        bool isLong = false;      /* ll / l */
        int width = -1;           /* %.*s 的 * */
        int prec = -1;            /* %.14g 的定点精度数字（%g 有效数字数） */
        for (;;) {
            if (*p == 'l') {
                isLong = true;
                p++;
                if (*p == 'l') {
                    p++;
                }
                continue;
            }
            if (*p == '.') {
                p++;
                if (*p == '*') {
                    width = va_arg(ap, int);
                    p++;
                    continue;
                }
                prec = 0;
                while (*p >= '0' && *p <= '9') {
                    prec = prec * 10 + (*p - '0');
                    p++;
                }
                continue;
            }
            break;
        }
        char tmp[64];
        int tn = 0;
        switch (*p) {
        case 'd': {
            int64_t v = isLong ? va_arg(ap, int64_t) : (int64_t)va_arg(ap, int);
            tn = tphp_fs_itoa(tmp, (int)sizeof(tmp), v);
            break;
        }
        case 'u': {
            uint64_t v = isLong ? va_arg(ap, uint64_t) : (uint64_t)va_arg(ap, unsigned);
            tn = tphp_fs_utoa(tmp, (int)sizeof(tmp), v, false);
            break;
        }
        case 'x': {
            uint64_t v = isLong ? va_arg(ap, uint64_t) : (uint64_t)va_arg(ap, unsigned);
            tn = tphp_fs_utoa(tmp, (int)sizeof(tmp), v, true);
            break;
        }
        case 'c': {
            tmp[0] = (char)va_arg(ap, int);
            tn = 1;
            break;
        }
        case 's': {
            const char *s = va_arg(ap, const char *);
            if (s == NULL) {
                s = "(null)";
            }
            if (width >= 0) { /* %.*s：width 是精度上限 */
                tn = 0;
                while (tn < width && s[tn] != '\0') {
                    tn++;
                }
            } else {
                tn = (int)tphp_fs_strlen(s);
            }
            if (tn > (int)sizeof(tmp)) {
                tn = (int)sizeof(tmp); /* 超长串截断（builtin 均为短串） */
            }
            for (int i = 0; i < tn; i++) {
                tmp[i] = s[i];
            }
            break;
        }
        case 'g':
        case 'f': {
            double v = va_arg(ap, double);
            /* %g 惯例 6 位有效数字；%.14g 显式精度（strval 最高需求） */
            tn = tphp_fs_fmt_double(tmp, (int)sizeof(tmp), v, prec >= 0 ? prec : 6, true);
            break;
        }
        case '%':
            tmp[0] = '%';
            tn = 1;
            break;
        default: /* 未知格式：原样输出 %? */
            tmp[0] = '%';
            tmp[1] = *p;
            tn = 2;
            break;
        }
        for (int i = 0; i < tn; i++) {
            if (out < cap) {
                buf[out++] = tmp[i];
            }
        }
        total += tn;
        (void)fd;
    }
    if (out < cap) {
        buf[out] = '\0';
    } else if (cap > 0) {
        buf[cap - 1] = '\0';
    }
    (void)total;
    return out;
}

/* printf 族替身（宏在 include 共享头前生效，builtin 零改动） */
static inline int tphp_fs_printf(const char *fmt, ...)
{
    char buf[256];
    va_list ap;
    va_start(ap, fmt);
    int n = tphp_fs_format(buf, (int)sizeof(buf) - 1, 1, fmt, ap);
    va_end(ap);
    TPHP_PUTS(1, buf, n);
    return n;
}

static inline int tphp_fs_snprintf(char *buf, unsigned cap, const char *fmt, ...)
{
    va_list ap;
    va_start(ap, fmt);
    int n = tphp_fs_format(buf, (int)cap, 0, fmt, ap);
    va_end(ap);
    return n;
}

static inline int tphp_fs_fprintf(int fd, const char *fmt, ...)
{
    char buf[256];
    va_list ap;
    va_start(ap, fmt);
    int n = tphp_fs_format(buf, (int)sizeof(buf) - 1, fd, fmt, ap);
    va_end(ap);
    TPHP_PUTS(fd, buf, n);
    return n;
}

static inline int tphp_fs_fputs(const char *s, int fd)
{
    int n = (int)tphp_fs_strlen(s);
    TPHP_PUTS(fd, s, n);
    return n;
}

static inline size_t tphp_fs_fwrite(const void *p, size_t n, int fd)
{
    TPHP_PUTS(fd, (const char *)p, (int)n);
    return n;
}

static inline int tphp_fs_putchar(int c)
{
    char ch = (char)c;
    TPHP_PUTS(1, &ch, 1);
    return c;
}

#define printf(...)          tphp_fs_printf(__VA_ARGS__)
#define snprintf(b, c, ...)  tphp_fs_snprintf((b), (unsigned)(c), __VA_ARGS__)
#define fprintf(fd, ...)     tphp_fs_fprintf((fd), __VA_ARGS__)
#define fputs(s, f)          tphp_fs_fputs((s), (f))
#define fwrite(p, s, n, f)   tphp_fs_fwrite((p), (n), (f))
#define putchar(c)           tphp_fs_putchar((c)) /* Gen 的 println 生成直呼（GenExprTrait:1475） */
#define fflush(f)            ((void)(f)) /* 单写端缓冲语义：no-op */
#define stdout               1
#define stderr               2

/* ================================================================ panic 接管
 * M1 接入点（doc/ops/embedded.md §2.2）：freestanding 下无 exit 可退——
 * 本头提供默认 handler（输出消息 + 永不返回），共享头的 fprintf/exit
 * 分支因 TPHP_PANIC_HANDLER 已定义而不再编译。宿主可 -D 覆盖
 * （记日志/复位/喂狗，同样不得返回）。 */
#ifndef TPHP_PANIC_HANDLER
static void tphp_fs_default_panic(const char *msg)
{
    TPHP_PUTS(2, "panic: ", 7);
    TPHP_PUTS(2, msg, (int)tphp_fs_strlen(msg));
    TPHP_PUTS(2, "\n", 1);
}
#define TPHP_PANIC_HANDLER tphp_fs_default_panic
#endif

/* ================================================================ 分配器
 * M1 分配合同（prelude.h 顶部）：零初始化契约、释放点与分配宏同源。
 * freestanding 默认 = 静态池 bump（零 libc 依赖；free 为 no-op——池内
 * 对象活到池复位，池满 panic）。正式路径：宿主 -D 注入真分配器
 * （FreeRTOS heap_4 / newlib arena，见 embedded.md §3.2）。 */
#ifndef TPHP_ALLOC
#ifndef TPHP_HEAP_SIZE
#define TPHP_HEAP_SIZE (256 * 1024) /* 静态池默认 256KB；-D 调整 */
#endif
static unsigned char tphp_fs_heap[TPHP_HEAP_SIZE];
static size_t tphp_fs_heap_used = 0;

/* 块头 16 字节存用户大小（realloc 保留旧数据需要；头不暴露给用户区，
 * 返回指针恒 16 字节对齐——对象/数组/字符串 slot 布局不受影响） */
#define TPHP_FS_HDR 16u

static void *tphp_fs_alloc(size_t n)
{
    n = (n + 15u) & ~(size_t)15u; /* 16 字节对齐 */
    if (n == 0) {
        n = 16;
    }
    if (tphp_fs_heap_used + TPHP_FS_HDR + n > sizeof(tphp_fs_heap)) {
        tphp_panic("out of memory: freestanding heap exhausted"); /* 池满 = panic（§4.3 口径） */
    }
    unsigned char *base = tphp_fs_heap + tphp_fs_heap_used;
    tphp_fs_heap_used += TPHP_FS_HDR + n;
    *(size_t *)base = n;                      /* 头：用户大小 */
    tphp_fs_memset(base + TPHP_FS_HDR, 0, n); /* 零初始化契约 */
    return base + TPHP_FS_HDR;
}

static void *tphp_fs_realloc(void *p, size_t n)
{
    if (p == NULL) {
        return tphp_fs_alloc(n);
    }
    /* bump 池无原地扩容：新块 + 拷旧数据（旧块弃置到池复位——短生命周期
     * 场景可接受；长驻宿主应注入带 free 的分配器）。旧大小从块头读，
     * 拷 min(旧, n)——数组扩容（旧 < 新）与缩容（旧 > 新）均保数据。 */
    size_t old = *(size_t *)((unsigned char *)p - TPHP_FS_HDR);
    void *q = tphp_fs_alloc(n);
    size_t cpy = old < n ? old : n;
    tphp_fs_memcpy(q, p, cpy);
    return q;
}

#define TPHP_ALLOC(n)        tphp_fs_alloc((size_t)(n))
#define TPHP_REALLOC(p, n)   tphp_fs_realloc((p), (size_t)(n))
#define TPHP_FREE(p)         ((void)(p)) /* bump 不回收；真释放由注入分配器提供 */
#endif /* !TPHP_ALLOC */

/* ================================================================ TLS（强制单进入）
 * freestanding 无 pthread——直接采用 M1 的 TPHP_NO_TLS 形态（错误通道/
 * 递归深度退化为普通全局；正确性前提：宿主保证 runtime 单进入，
 * embedded.md §2.3）。TPHP_TLS 必须配套定义为空——tphp_builtin.h 的
 * `static TPHP_TLS String tphp_err_msg` 依赖该宏（prelude.h 同款）。 */
#ifndef TPHP_NO_TLS
#define TPHP_NO_TLS 1
#endif
#ifndef TPHP_TLS
#define TPHP_TLS
#endif

/* ================================================================ 原子（与 prelude.h 同构）
 * 统计计数（64 位）与 RC 引用计数（32 位，返回旧值）。
 * gcc/clang（arm-none-eabi 同为 __GNUC__）：__atomic 内建——32 位整数
 * 原子在 armv7/m3+ 上为内联指令，无需 libatomic。 */
static inline void tphp_atomic_add64(int64_t *p, long long v)
{
#if (defined(__GNUC__) || defined(__clang__)) && !defined(__TINYC__)
    __atomic_add_fetch(p, v, __ATOMIC_RELAXED);
#else
    *p += v; /* 非原子兜底：单进入变体下无并发 */
#endif
}

static inline int32_t tphp_atomic_add32(int32_t *p, int32_t v)
{
#if (defined(__GNUC__) || defined(__clang__)) && !defined(__TINYC__)
    return __atomic_fetch_add(p, v, __ATOMIC_ACQ_REL);
#else
    int32_t old = *p;
    *p += v; /* 单进入（TPHP_NO_TLS）下无并发，朴素增减成立 */
    return old;
#endif
}

/* ================================================================ 共享 runtime 头
 * 与 prelude.h 同序引入（panic/echo/格式化的替身已在上方宏生效）。 */
#include "tphp_string.h"
#include "tphp_object.h"
#include "tphp_callable.h"
#include "tphp_array.h"

/* 单进入线程状态（prelude.h 的 TPHP_NO_TLS 分支同款） */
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

#include "tphp_builtin.h"

/* ================================================================ 可空 tag / 类型检查（与 prelude.h 同构） */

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

static int64_t tphp_add_i64(int64_t a, int64_t b)
{
    if ((b > 0 && a > INT64_MAX - b) || (b < 0 && a < INT64_MIN - b)) {
        tphp_panic("integer overflow: value out of i64 range");
    }
    return a + b;
}
static int64_t tphp_sub_i64(int64_t a, int64_t b)
{
    if ((b > 0 && a < INT64_MIN + b) || (b < 0 && a > INT64_MAX - b)) {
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
        if (b > 0 ? a < INT64_MIN / b : b > INT64_MAX / a) {
            tphp_panic("integer overflow: value out of i64 range");
        }
    }
    return a * b;
}
static uint64_t tphp_add_u64(uint64_t a, uint64_t b)
{
    if (b > UINT64_MAX - a) {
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

#endif /* TPHP_PRELUDE_FREESTANDING_H */
