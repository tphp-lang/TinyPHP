/*
 * String：不可变值类型（doc/type.md）。
 *
 * SSO：≤23 字节内联在结构体内，零分配；超长走 bump 字符串池。
 * 字符串内容永不修改，赋值即结构体拷贝（共享池内存是安全的）。
 * 字面量 is_lit 标记指向 .rodata，永不释放。
 * v0.1 池内存随进程回收；v0.1 不做逐串 free（见 README 内存模型一节）。
 *
 * 注：联合使用具名成员 u——匿名联合是 C11 特性，TCC 0.9.x 不支持。
 */
#ifndef TPHP_STRING_H
#define TPHP_STRING_H

#define STR_SSO_MAX 23

typedef struct {
    union {
        char *data;
        char local[STR_SSO_MAX + 1]; /* is_local 时使用 */
    } u;
    int32_t length;
    bool is_local;
    bool is_lit; /* .rodata 字面量，永不 free */
} String;

/* ---------------------------------------------------------------- 致命错误 */

static void tphp_panic(const char *msg)
{
    fprintf(stderr, "TinyPHP runtime error: %s\n", msg);
    exit(1);
}

/* ------------------------------------------------- 字符串池（bump 分配器） */

typedef struct TphpStrChunk {
    struct TphpStrChunk *next;
    size_t used;
    size_t cap;
    char bytes[];
} TphpStrChunk;

static TphpStrChunk *tphp_str_chunk = NULL;

static char *tphp_str_pool_alloc(size_t n)
{
    n = (n + 15u) & ~(size_t)15u;
    if (!tphp_str_chunk || tphp_str_chunk->used + n > tphp_str_chunk->cap) {
        size_t cap = 65536;
        if (cap < n) {
            cap = n;
        }
        TphpStrChunk *c = (TphpStrChunk *)malloc(sizeof(TphpStrChunk) + cap);
        if (!c) {
            tphp_panic("out of memory");
        }
        c->next = tphp_str_chunk;
        c->used = 0;
        c->cap = cap;
        tphp_str_chunk = c;
    }
    char *p = tphp_str_chunk->bytes + tphp_str_chunk->used;
    tphp_str_chunk->used += n;
    return p;
}

/* ---------------------------------------------------------------- 构造 */

static String tphp_str_lit(const char *lit, int32_t length)
{
    String s;
    s.u.data = (char *)lit;
    s.length = length;
    s.is_local = false;
    s.is_lit = true;
    return s;
}

/* 零值字符串（未初始化变量的默认值） */
static String tphp_str_empty(void)
{
    String s;
    memset(&s, 0, sizeof(s));
    s.is_local = true;
    s.is_lit = true;
    return s;
}

/* 分配 length 字节并保证 NUL 结尾 */
static String tphp_str_alloc(int32_t length)
{
    String s;
    if (length <= STR_SSO_MAX) {
        s.length = length;
        s.is_local = true;
        s.is_lit = false;
        s.u.local[length] = '\0';
        return s;
    }
    char *p = tphp_str_pool_alloc((size_t)length + 1u);
    p[length] = '\0';
    s.u.data = p;
    s.length = length;
    s.is_local = false;
    s.is_lit = false;
    return s;
}

static String tphp_str_copy(const char *bytes, int32_t length)
{
    String s = tphp_str_alloc(length);
    char *dst = s.is_local ? s.u.local : s.u.data;
    if (length > 0) {
        memcpy(dst, bytes, (size_t)length);
    }
    return s;
}

/* ---------------------------------------------------------------- 操作 */

/*
 * 取 String 的 C 字符串指针。两条路径的安全边界完全不同：
 *  - tphp_str_cref(&s)：指向调用方对象，调用期间始终有效——任何 String 都可用；
 *  - tphp_str_c(s)（按值）：仅限 .rodata 字面量（is_lit，u.data 指向静态存储，
 *    副本销毁无影响）。SSO 值经按值传参返回 u.local 会指向已销毁的参数副本。
 */
static const char *tphp_str_cref(const String *s)
{
    return s->is_local ? s->u.local : s->u.data;
}

/* 仅用于 .rodata 字面量（见 tphp_str_cref 注释）。
 * clang 静态分析不知道 is_local 恒为 false 这一调用约定，保守告警，压制。 */
#if defined(__clang__)
#pragma clang diagnostic push
#pragma clang diagnostic ignored "-Wreturn-stack-address"
#endif
static const char *tphp_str_c(const String s)
{
    return s.is_local ? s.u.local : s.u.data;
}
#if defined(__clang__)
#pragma clang diagnostic pop
#endif

static String tphp_str_concat(String a, String b)
{
    String s = tphp_str_alloc(a.length + b.length);
    char *dst = s.is_local ? s.u.local : s.u.data;
    if (a.length > 0) {
        memcpy(dst, tphp_str_cref(&a), (size_t)a.length);
    }
    if (b.length > 0) {
        memcpy(dst + a.length, tphp_str_cref(&b), (size_t)b.length);
    }
    return s;
}

static bool tphp_str_eq(String a, String b)
{
    if (a.length != b.length) {
        return false;
    }
    if (a.length == 0) {
        return true;
    }
    /* 不要写 memcmp(tphp_str_c(a), tphp_str_c(b), ...)：
     * tphp_str_c 返回指向"按值参数副本内联存储"的指针，同一表达式里出现
     * 第二次结构体按值调用时，TCC(Win64) 会复用前一个临时槽，第一个指针悬空。
     * 直接访问参数字段——参数是调用方实参临时，本调用期间稳定。 */
    const char *pa = a.is_local ? a.u.local : a.u.data;
    const char *pb = b.is_local ? b.u.local : b.u.data;
    return memcmp(pa, pb, (size_t)a.length) == 0;
}

static int tphp_str_cmp(String a, String b)
{
    int32_t n = a.length < b.length ? a.length : b.length;
    if (n > 0) {
        /* 同 tphp_str_eq：避免同表达式两次结构体按值调用 */
        const char *pa = a.is_local ? a.u.local : a.u.data;
        const char *pb = b.is_local ? b.u.local : b.u.data;
        int c = memcmp(pa, pb, (size_t)n);
        if (c != 0) {
            return c;
        }
    }
    return a.length < b.length ? -1 : (a.length > b.length ? 1 : 0);
}

/* $s[i]：按字符取（规范 06 章——下标单位是字符，i 越界 panic） */
static String tphp_str_char(String s, int32_t i)
{
    const char *p = tphp_str_cref(&s);
    int32_t off = 0;
    int32_t ci = 0;
    while (off < s.length) {
        if (ci == i) {
            break;
        }
        unsigned char b = (unsigned char)p[off];
        off += (b & 0xC0u) == 0x80u ? 1 : ((b >= 0xF0u) ? 4 : ((b >= 0xE0u) ? 3 : ((b >= 0xC0u) ? 2 : 1)));
        ci++;
    }
    if (i < 0 || ci != i || off >= s.length) {
        tphp_panic("string index out of bounds");
    }
    unsigned char b = (unsigned char)p[off];
    int32_t n = (b & 0xC0u) == 0x80u ? 1 : ((b >= 0xF0u) ? 4 : ((b >= 0xE0u) ? 3 : ((b >= 0xC0u) ? 2 : 1)));
    if (off + n > s.length) {
        n = 1; /* 非法 UTF-8 尾部：退化按字节，保证不越界 */
    }
    return tphp_str_copy(p + off, n);
}

/* 字符（Unicode 标量值）个数：数非续字节（规范 06 章 charLength） */
static int32_t tphp_str_charlength(String s)
{
    const char *p = tphp_str_cref(&s);
    int32_t n = 0;
    for (int32_t i = 0; i < s.length; i++) {
        if (((unsigned char)p[i] & 0xC0u) != 0x80u) {
            n++;
        }
    }
    return n;
}

/* 字节下标 → 字符下标（不存在的字符边界按前一个字符计） */
static int32_t tphp_str_charindex_at(String s, int32_t byteOff)
{
    const char *p = tphp_str_cref(&s);
    int32_t ci = 0;
    for (int32_t i = 0; i < byteOff && i < s.length; i++) {
        if (((unsigned char)p[i] & 0xC0u) != 0x80u) {
            ci++;
        }
    }
    return ci;
}

/* 字符下标 → 字节偏移；越界返回 -1 */
static int32_t tphp_str_byteoff_at(String s, int32_t ci)
{
    if (ci < 0) {
        return -1;
    }
    const char *p = tphp_str_cref(&s);
    int32_t off = 0;
    int32_t cur = 0;
    while (off < s.length) {
        if (cur == ci) {
            return off;
        }
        unsigned char b = (unsigned char)p[off];
        off += (b & 0xC0u) == 0x80u ? 1 : ((b >= 0xF0u) ? 4 : ((b >= 0xE0u) ? 3 : ((b >= 0xC0u) ? 2 : 1)));
        cur++;
    }
    return cur == ci ? off : -1;
}

/* byteAt：单字节视图（规范 06 章，u8；越界 panic） */
static uint8_t tphp_str_byteat(String s, int32_t i)
{
    if (i < 0 || i >= s.length) {
        tphp_panic("string index out of bounds");
    }
    return (uint8_t)(unsigned char)tphp_str_cref(&s)[i];
}

/* 子串首次/最后出现的**字符下标**，不存在返回 -1（Gen 包装为 ?int） */
static int32_t tphp_str_indexof(String hay, String needle)
{
    if (needle.length == 0) {
        return 0;
    }
    if (needle.length > hay.length) {
        return -1;
    }
    const char *ph = tphp_str_cref(&hay);
    const char *pn = tphp_str_cref(&needle);
    for (int32_t i = 0; i <= hay.length - needle.length; i++) {
        if (memcmp(ph + i, pn, (size_t)needle.length) == 0) {
            return tphp_str_charindex_at(hay, i);
        }
    }
    return -1;
}
static int32_t tphp_str_lastindexof(String hay, String needle)
{
    if (needle.length == 0) {
        return tphp_str_charlength(hay);
    }
    if (needle.length > hay.length) {
        return -1;
    }
    const char *ph = tphp_str_cref(&hay);
    const char *pn = tphp_str_cref(&needle);
    for (int32_t i = hay.length - needle.length; i >= 0; i--) {
        if (memcmp(ph + i, pn, (size_t)needle.length) == 0) {
            return tphp_str_charindex_at(hay, i);
        }
    }
    return -1;
}

static bool tphp_str_startswith(String s, String prefix)
{
    if (prefix.length > s.length) {
        return false;
    }
    return memcmp(tphp_str_cref(&s), tphp_str_cref(&prefix), (size_t)prefix.length) == 0;
}
static bool tphp_str_endswith(String s, String suffix)
{
    if (suffix.length > s.length) {
        return false;
    }
    return memcmp(tphp_str_cref(&s) + (s.length - suffix.length), tphp_str_cref(&suffix),
        (size_t)suffix.length) == 0;
}

/*
 * 切片（规范 06 章边界规则）：substr/substrBytes/slice 越界**钳制**——
 * start 为负或超出长度返回 ""，len/end 为负返回 ""，超出末尾截到末尾。
 */
static String tphp_str_substr_bytes(String s, int32_t start, int32_t len)
{
    if (start < 0 || start > s.length || len < 0) {
        return tphp_str_empty();
    }
    int32_t end = start + len;
    if (end > s.length || end < start) {
        end = s.length;
    }
    return tphp_str_copy(tphp_str_cref(&s) + start, end - start);
}

/* 按字符截取：start 起始字符 + len 字符个数（不切碎 UTF-8 字符） */
static String tphp_str_substr_chars(String s, int32_t start, int32_t len)
{
    int32_t cl = tphp_str_charlength(s);
    if (start < 0 || start > cl || len < 0) {
        return tphp_str_empty();
    }
    int32_t b0 = tphp_str_byteoff_at(s, start);
    if (b0 < 0) {
        return tphp_str_empty();
    }
    int32_t b1 = tphp_str_byteoff_at(s, start + len);
    if (b1 < 0 || b1 > s.length) {
        b1 = s.length;
    }
    if (b1 < b0) {
        b1 = b0;
    }
    return tphp_str_copy(tphp_str_cref(&s) + b0, b1 - b0);
}

/* slice：按字符截取，end 不含，hasEnd=false 表示到末尾 */
static String tphp_str_slice_chars(String s, int32_t start, bool hasEnd, int32_t end)
{
    int32_t cl = tphp_str_charlength(s);
    if (start < 0 || start > cl) {
        return tphp_str_empty();
    }
    int32_t e = hasEnd ? end : cl;
    if (e > cl) {
        e = cl;
    }
    if (e < start) {
        return tphp_str_empty();
    }
    return tphp_str_substr_chars(s, start, e - start);
}

static bool tphp_str_is_space(char c)
{
    return c == ' ' || c == '\t' || c == '\n' || c == '\r' || c == '\f' || c == '\v';
}

static String tphp_str_trim_side(String s, bool left, bool right)
{
    int32_t a = 0;
    int32_t b = s.length;
    const char *p = tphp_str_cref(&s);
    if (left) {
        while (a < b && tphp_str_is_space(p[a])) {
            a++;
        }
    }
    if (right) {
        while (b > a && tphp_str_is_space(p[b - 1])) {
            b--;
        }
    }
    return tphp_str_copy(p + a, b - a);
}

/* ASCII 大小写（规范 06 章：仅处理 ASCII） */
static String tphp_str_case(String s, bool upper)
{
    String r = tphp_str_alloc(s.length);
    const char *p = tphp_str_cref(&s);
    char *d = r.is_local ? r.u.local : r.u.data;
    for (int32_t i = 0; i < s.length; i++) {
        char c = p[i];
        if (upper && c >= 'a' && c <= 'z') {
            c = (char)(c - 32);
        } else if (!upper && c >= 'A' && c <= 'Z') {
            c = (char)(c + 32);
        }
        d[i] = c;
    }
    return r;
}

/* 全部替换（from 为空时原样返回，避免死循环） */
static String tphp_str_replace(String s, String from, String to)
{
    if (from.length == 0 || from.length > s.length) {
        return s;
    }
    const char *p = tphp_str_cref(&s);
    const char *pf = tphp_str_cref(&from);
    int32_t count = 0;
    for (int32_t i = 0; i <= s.length - from.length;) {
        if (memcmp(p + i, pf, (size_t)from.length) == 0) {
            count++;
            i += from.length;
        } else {
            i++;
        }
    }
    if (count == 0) {
        return s;
    }
    int32_t total = s.length + count * (to.length - from.length);
    if (total < 0) {
        total = 0;
    }
    String r = tphp_str_alloc(total);
    char *d = r.is_local ? r.u.local : r.u.data;
    const char *pt = tphp_str_cref(&to);
    int32_t o = 0;
    int32_t i = 0;
    while (i < s.length) {
        if (i <= s.length - from.length && memcmp(p + i, pf, (size_t)from.length) == 0) {
            if (to.length > 0) {
                memcpy(d + o, pt, (size_t)to.length);
            }
            o += to.length;
            i += from.length;
        } else {
            d[o++] = p[i++];
        }
    }
    return r;
}

static String tphp_str_repeat(String s, int32_t n)
{
    if (n <= 0 || s.length == 0) {
        return tphp_str_empty();
    }
    if (s.length > 0 && n > 0x7fffffff / s.length) {
        tphp_panic("string too large");
    }
    int32_t total = s.length * n;
    String r = tphp_str_alloc(total);
    char *d = r.is_local ? r.u.local : r.u.data;
    const char *p = tphp_str_cref(&s);
    for (int32_t i = 0; i < n; i++) {
        memcpy(d + (size_t)i * (size_t)s.length, p, (size_t)s.length);
    }
    return r;
}

/* 填充到目标**字符**长度；pad 为空或已够长时原样返回 */
static String tphp_str_pad(String s, int32_t len, String pad, bool start)
{
    int32_t cl = tphp_str_charlength(s);
    if (pad.length == 0 || cl >= len) {
        return s;
    }
    int32_t need = len - cl;
    String fix = tphp_str_empty();
    const char *pp = tphp_str_cref(&pad);
    int32_t filled = 0;
    while (filled < need) {
        String part = tphp_str_copy(pp, pad.length);
        fix = tphp_str_concat(fix, part);
        filled += tphp_str_charlength(part);
    }
    String padPart = tphp_str_substr_chars(fix, 0, need);
    return start ? tphp_str_concat(padPart, s) : tphp_str_concat(s, padPart);
}

/* C 字符串 → String（运行时类名等，规范 04 章 println 接口值） */
static String tphp_str_from_cstr(const char *c)
{
    if (!c) {
        return tphp_str_empty();
    }
    return tphp_str_copy(c, (int32_t)strlen(c));
}

/* dump 字符串字段（规范 12 章）：双引号包裹并转义 \" \\ \n \r \t */
static String tphp_str_quoted(String s)
{
    int32_t n = 2;
    const char *p = tphp_str_cref(&s);
    for (int32_t i = 0; i < s.length; i++) {
        char c = p[i];
        n += (c == '"' || c == '\\' || c == '\n' || c == '\r' || c == '\t') ? 2 : 1;
    }
    String r = tphp_str_alloc(n);
    char *d = r.is_local ? r.u.local : r.u.data;
    int32_t o = 0;
    d[o++] = '"';
    for (int32_t i = 0; i < s.length; i++) {
        char c = p[i];
        if (c == '"') { d[o++] = '\\'; d[o++] = '"'; }
        else if (c == '\\') { d[o++] = '\\'; d[o++] = '\\'; }
        else if (c == '\n') { d[o++] = '\\'; d[o++] = 'n'; }
        else if (c == '\r') { d[o++] = '\\'; d[o++] = 'r'; }
        else if (c == '\t') { d[o++] = '\\'; d[o++] = 't'; }
        else { d[o++] = c; }
    }
    d[o++] = '"';
    return r;
}

/* 子串包含（in 运算符，规范 16 章）：needle 为空恒真 */
static bool tphp_str_contains(String hay, String needle){
    if (needle.length == 0) {
        return true;
    }
    if (needle.length > hay.length) {
        return false;
    }
    const char *ph = tphp_str_cref(&hay);
    const char *pn = tphp_str_cref(&needle);
    for (int32_t i = 0; i <= hay.length - needle.length; i++) {
        if (memcmp(ph + i, pn, (size_t)needle.length) == 0) {
            return true;
        }
    }
    return false;
}

#endif /* TPHP_STRING_H */
