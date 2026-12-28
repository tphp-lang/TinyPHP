/*
 * String：不可变值类型（doc/guide/type.md）。
 *
 * SSO：≤23 字节内联在结构体内，零分配零计数；超长走堆 slot（malloc 逐串分配）。
 * 堆串引用计数在 slot 头（data 前 8 字节）：结构体位拷贝共享 slot → 计数天然共享，
 * 与 PHP zval / 对象模型同构。is_lit 指向 .rodata 永不释放；SSO 内联随栈帧消亡。
 * unref 归零回收 slot（mem report strings 行可见 A/F 平衡）。
 *
 * 计数 API 一律**按值**（String 位拷贝携带 data 指针，堆头操作与左值等价），
 * 右值表达式（函数返回值/数组元素拷贝）可直接参与插桩。
 *
 * 注：联合使用具名成员 u——匿名联合是 C11 特性，TCC 0.9.x 不支持。
 */
#ifndef TPHP_STRING_H
#define TPHP_STRING_H

#define STR_SSO_MAX 23

/* 堆 slot 头大小：rc(int32) + 对齐填充，data 从头后开始（保持 16 对齐） */
#define TPHP_STR_HDR 8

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
#if defined(TPHP_PANIC_HANDLER)
    /* 宿主接管（M1，doc/ops/embedded.md §2.2）：记日志/复位/喂狗，不得返回 */
    TPHP_PANIC_HANDLER(msg);
    for (;;) { } /* 兜底死循环：handler 违约返回时防 UB */
#else
    /* 统一 panic 风格（规范 15 章：panic: <msg> + exit(1)，与 tphp_err_uncaught 一致）。
     * exit 会执行 main 注入的 atexit(tphp_mem_report)——panic 路径同样打印
     * --mem-stats 统计（且晚于 atexit(tphp_env_free_all)，计数含环境回收）。 */
    fprintf(stderr, "panic: %s\n", msg);
    exit(1);
#endif
}

/* ------------------------------------------------- 内存统计（--mem-stats） */

static int64_t tphp_mem_str_allocs = 0;
static int64_t tphp_mem_str_frees = 0;

/* ------------------------------------------------------- 堆 slot（堆头计数） */

/* 堆串是否成立（SSO 内联与 .rodata 字面量免计数；calloc 零值字段 data=NULL 不算堆串） */
static bool tphp_str_is_heap(const String *s)
{
    return !s->is_local && !s->is_lit && s->u.data != NULL;
}

/* 堆串的 rc 槽地址（data 前 TPHP_STR_HDR 字节） */
static int32_t *tphp_str_rcslot(const String *s)
{
    return (int32_t *)(s->u.data - TPHP_STR_HDR);
}

static void tphp_str_ref(String s)
{
    if (tphp_str_is_heap(&s)) {
        tphp_atomic_add32(tphp_str_rcslot(&s), 1); /* 并发共享堆串：原子 +1（P1 根因） */
    }
}

static void tphp_str_unref(String s)
{
    if (!tphp_str_is_heap(&s)) {
        return;
    }
    int32_t *rc = tphp_str_rcslot(&s);
    if (tphp_atomic_add32(rc, -1) != 1) {
        return; /* 旧值≠1 → 减完仍 >0，有人持有 */
    }
    TPHP_FREE((char *)rc);
    tphp_atomic_add64(&tphp_mem_str_frees, 1);
}

/* 左值覆盖赋值：先放旧串再位拷贝（runtime 内部 / dump 助手的 s = concat(s,x) 形态） */
static void tphp_str_reassign(String *dst, String v)
{
    tphp_str_unref(*dst);
    *dst = v;
}

/*
 * dst 尾部追加 part：part 的所有权**移交**给本函数放掉（owned 表达式直接作实参，
 * 免去临时变量）；dst 旧值放掉、新串 move 进 dst。lit/SSO part 的 unref 为 no-op，
 * 借用与 owned 两种实参形态统一安全（dump/encode 等拼接助手的统一形态）。
 */
static String tphp_str_concat(String a, String b); /* 前置声明：TCC 单遍解析，append 先于定义使用 */

static void tphp_str_append(String *dst, String part)
{
    String r = tphp_str_concat(*dst, part);
    tphp_str_unref(part);
    tphp_str_reassign(dst, r);
}

/* ------------------------------------------------------- 构造 */

static String tphp_str_lit(const char *lit, int32_t length)
{
    String s;
    s.u.data = (char *)lit;
    s.length = length;
    s.is_local = false;
    s.is_lit = true;
    return s;
}

/* 零值字符串（未初始化变量的默认值；SSO 内联免计数） */
static String tphp_str_empty(void)
{
    String s;
    memset(&s, 0, sizeof(s));
    s.is_local = true;
    s.is_lit = true;
    return s;
}

/* 分配 length 字节并保证 NUL 结尾；堆串走 slot（头 8 字节 rc，计数从 1 起步） */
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
    char *p = (char *)TPHP_ALLOC((size_t)TPHP_STR_HDR + (size_t)length + 1u);
    if (!p) {
        tphp_panic("out of memory");
    }
    *(int32_t *)p = 1; /* rc 起步 */
    memset(p + 4, 0, 4); /* 头对齐填充 */
    p += TPHP_STR_HDR;
    p[length] = '\0';
    s.u.data = p;
    s.length = length;
    s.is_local = false;
    s.is_lit = false;
    tphp_atomic_add64(&tphp_mem_str_allocs, 1);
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
 * 取 String 的 C 字符串指针：指向调用方对象，调用期间始终有效——任何 String 都可用。
 * 注意不要对「按值参数」的 SSO 内联存储取指针：按值传参的 u.local 指向已销毁的
 * 参数副本（见下方 tphp_str_eq 的注释）。
 */
static const char *tphp_str_cref(const String *s)
{
    return s->is_local ? s->u.local : s->u.data;
}

/*
 * 从 C 的 NUL 结尾字符串拷贝构造（strFromC，规范 18 章 §5）：
 * NULL 时 panic；拷贝结果与源指针生命周期无关。
 */
static String tphp_str_from_c(const char *p)
{
    if (p == NULL) {
        tphp_panic("strFromC: null pointer");
    }
    return tphp_str_copy(p, (int32_t)strlen(p));
}

/* strFromC(p, len)：按显式长度拷贝（二进制安全，保留嵌入 NUL；规范 18 章 §5）。
 * 负长度或 NULL 指针 panic。 */
static String tphp_str_from_c_len(const char *p, int32_t length)
{
    if (p == NULL) {
        tphp_panic("strFromC: null pointer");
    }
    if (length < 0) {
        tphp_panic("strFromC: negative length");
    }
    return tphp_str_copy(p, length);
}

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
    /* 不要写 memcmp(按值参数内联指针, ...)：
     * 按值传参的 u.local 指向"参数副本"的内联存储，同一表达式里出现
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
        tphp_str_ref(s); /* 借用返回 → 持有（R6：调用方按 owned 处理） */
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
        tphp_str_ref(s); /* 借用返回 → 持有 */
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
        tphp_str_ref(s); /* 借用返回 → 持有 */
        return s;
    }
    int32_t need = len - cl;
    String fix = tphp_str_empty();
    const char *pp = tphp_str_cref(&pad);
    int32_t filled = 0;
    while (filled < need) {
        String part = tphp_str_copy(pp, pad.length);
        filled += tphp_str_charlength(part); /* 先算长度：append 会放掉 part */
        tphp_str_append(&fix, part);
    }
    String padPart = tphp_str_substr_chars(fix, 0, need);
    if (start) {
        String r = tphp_str_concat(padPart, s);
        tphp_str_unref(padPart); /* padPart 所有权放掉（concat 只借用） */
        return r;
    }
    String r = tphp_str_concat(s, padPart);
    tphp_str_unref(padPart);
    return r;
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

/* ------------------------------------------------------------------
 * 预定义路径常量的运行期取值（规范 07 章）
 *
 * 编译产物不再绑定编译机路径：
 *   TPHP_USE  → 可执行文件所在目录（部署根视角），获取失败回退编译期入口目录
 *   TPHP_ROOT → 环境变量 TPHP，未设置回退编译期安装根
 *   TPHP_LIB  → TPHP_ROOT + PATH_SEP + "lib"（与 PATH_SEP 同一目标平台分隔符），
 *               TPHP_ROOT 回退时整体回退编译期字面量
 *
 * 实现约束：静态缓冲 + tphp_str_lit 包装（is_lit 永不释放、零堆分配），
 * 不参与 mem-stats 泄漏统计；首次调用由 main 在主线程预热，工作线程只读缓存。
 * ------------------------------------------------------------------ */
#if defined(_WIN32)
#define WIN32_LEAN_AND_MEAN
#include <windows.h>
#elif defined(__APPLE__)
#include <mach-o/dyld.h>
#else
#include <unistd.h>
#endif

/** exe 路径写入 buf（返回长度；取不到返回 0）。 */
static int32_t tphp_exe_path(char *buf, int32_t cap)
{
#if defined(_WIN32)
    DWORD len = GetModuleFileNameA(NULL, buf, (DWORD)cap);
    if (len > 0 && len < (DWORD)cap) {
        return (int32_t)len;
    }
    return 0;
#elif defined(__APPLE__)
    uint32_t size = (uint32_t)cap;
    if (_NSGetExecutablePath(buf, &size) == 0) {
        return (int32_t)strlen(buf);
    }
    return 0;
#else
    ssize_t len = readlink("/proc/self/exe", buf, (size_t)cap - 1);
    if (len > 0) {
        buf[len] = '\0';
        return (int32_t)len;
    }
    return 0;
#endif
}

/** 截去最后一段文件名 → 目录长度（就地写结尾 NUL；兼容 / 与 \ 分隔符；
 *  无分隔符返回 -1；根目录保留分隔符）。 */
static int32_t tphp_dir_of(char *buf, int32_t n)
{
    if (n <= 0) {
        return -1;
    }
    char *last = NULL;
    for (char *p = buf; *p != '\0'; p++) {
        if (*p == '/' || *p == '\\') {
            last = p;
        }
    }
    if (last == NULL) {
        return -1;
    }
    if (last == buf) {
        last[1] = '\0';
        return 1;
    }
    *last = '\0';
    return (int32_t)(last - buf);
}

static String tphp_path_cache(String compiled, int32_t n, char *buf)
{
    int32_t d = tphp_dir_of(buf, n);
    if (d < 0) {
        return compiled;
    }
    return tphp_str_lit(buf, d);
}

/** TPHP_USE：exe 所在目录优先，失败回退编译期入口目录。 */
static String tphp_use_dir(String compiled)
{
    static char buf[1024];
    static String cached;
    static int ready = 0;
    if (ready) {
        return cached;
    }
    cached = tphp_path_cache(compiled, tphp_exe_path(buf, (int32_t)sizeof(buf)), buf);
    ready = 1;
    return cached;
}

/** TPHP_ROOT：环境变量 TPHP 优先，未设置回退编译期安装根。 */
static String tphp_root_dir(String compiled)
{
    static char buf[1024];
    static String cached;
    static int ready = 0;
    if (ready) {
        return cached;
    }
    const char *env = getenv("TPHP");
    int32_t n = 0;
    if (env != NULL && env[0] != '\0') {
        size_t len = strlen(env);
        if (len < sizeof(buf)) {
            memcpy(buf, env, len + 1);
            n = (int32_t)len;
        }
    }
    if (n > 0) {
        cached = tphp_str_lit(buf, n);
    } else {
        cached = compiled;
    }
    ready = 1;
    return cached;
}

/** TPHP_LIB：TPHP_ROOT（运行期语义）+ PATH_SEP + "lib"；TPHP_ROOT 回退时整体回退编译期字面量。 */
static String tphp_lib_dir(String compiled)
{
    static char buf[1024 + 8];
    static String cached;
    static int ready = 0;
    if (ready) {
        return cached;
    }
    const char *env = getenv("TPHP");
    int32_t n = 0;
    if (env != NULL && env[0] != '\0') {
        size_t len = strlen(env);
        if (len < 1024) {
            memcpy(buf, env, len + 1);
#if defined(_WIN32)
            if (env[len - 1] != '\\') {
                buf[len] = '\\';
                buf[len + 1] = '\0';
                len++;
            }
#else
            if (env[len - 1] != '/') {
                buf[len] = '/';
                buf[len + 1] = '\0';
                len++;
            }
#endif
            memcpy(buf + len, "lib", 4);
            n = (int32_t)(len + 3);
            cached = tphp_str_lit(buf, n);
        }
    }
    if (n <= 0) {
        cached = compiled;
    }
    ready = 1;
    return cached;
}

/* ------------------------------------------------------------------ TPHP_VENDOR
 * 引用点包根（规范 07 章）：exe 所在目录 + 分隔符 + 包相对段（rel 为空 = 应用根），
 * 取不到 exe 目录回退编译期绝对路径。按 rel 惰性缓存（静态槽；tphp_str_lit 为
 * 字面量语义不计泄漏）；首次调用由 main 主线程预热，工作线程只读缓存。
 * ------------------------------------------------------------------ */
enum { TPHP_VENDOR_SLOTS = 8 };

static String tphp_vendor_dir(String rel, String compiled)
{
    static char bufs[TPHP_VENDOR_SLOTS][1024];
    static String vals[TPHP_VENDOR_SLOTS];
    static const char *rels[TPHP_VENDOR_SLOTS];
    static int32_t nslots = 0;

    for (int32_t i = 0; i < nslots; i++) {
        if ((int32_t)strlen(rels[i]) == rel.length
            && memcmp(rels[i], rel.u.data, (size_t)rel.length) == 0) {
            return vals[i];
        }
    }
    if (nslots >= TPHP_VENDOR_SLOTS) {
        return compiled; /* 槽满（包数远小于槽，防御）回退编译期值 */
    }
    char exebuf[1024];
    int32_t d = tphp_dir_of(exebuf, tphp_exe_path(exebuf, (int32_t)sizeof(exebuf)));
    if (d < 0) {
        return compiled;
    }
    int32_t slot = nslots;
    char *dst = bufs[slot];
    int32_t len;
    if (rel.length == 0) {
        if (d >= (int32_t)sizeof(bufs[0]) - 1) {
            return compiled;
        }
        memcpy(dst, exebuf, (size_t)d);
        len = d;
    } else {
        if (d + 1 + rel.length >= (int32_t)sizeof(bufs[0])) {
            return compiled;
        }
        memcpy(dst, exebuf, (size_t)d);
#if defined(_WIN32)
        dst[d] = '\\';
#else
        dst[d] = '/';
#endif
        memcpy(dst + d + 1, rel.u.data, (size_t)rel.length);
        len = d + 1 + rel.length;
    }
    dst[len] = '\0';
    rels[slot] = rel.u.data; /* 引用点 C 字面量，进程期存活 */
    vals[slot] = tphp_str_lit(dst, len);
    nslots++;
    return vals[slot];
}

#endif /* TPHP_STRING_H */
