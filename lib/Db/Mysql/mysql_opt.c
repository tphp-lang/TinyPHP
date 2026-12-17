/* Db\Mysql C 桥接助手实现（见 mysql_opt.h 注释）。
 * my_bool 兼容：MYSQL_BIND 标志字段在 MySQL 8.4+ 移除 my_bool——本文件统一用
 * char 变量 + 显式 (void*) 强转进 bind 字段，跨版本无警告无 ABI 差异。 */
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <mysql.h>
#include "mysql_compat.h"
#include "mysql_opt.h"

/* ---- 连接槽表：固定 64 槽线性查找 ---- */
#define TPHP_DB_MYSQL_SLOT_MAX 64

static struct {
    int64_t id;
    void *handle;
} tphp_db_mysql_slots[TPHP_DB_MYSQL_SLOT_MAX];

static char tphp_db_mysql_err[256];

char *tphp_db_mysql_last_error(void)
{
    return tphp_db_mysql_err;
}

int tphp_db_mysql_slot_set(int64_t id, void *handle)
{
    for (int i = 0; i < TPHP_DB_MYSQL_SLOT_MAX; i++) {
        if (tphp_db_mysql_slots[i].handle == NULL) {
            tphp_db_mysql_slots[i].id = id;
            tphp_db_mysql_slots[i].handle = handle;
            return 0;
        }
    }
    snprintf(tphp_db_mysql_err, sizeof(tphp_db_mysql_err), "connection slot table full");
    return -1;
}

void *tphp_db_mysql_slot_get(int64_t id)
{
    if (id == 0) {
        return NULL;
    }
    for (int i = 0; i < TPHP_DB_MYSQL_SLOT_MAX; i++) {
        if (tphp_db_mysql_slots[i].handle != NULL && tphp_db_mysql_slots[i].id == id) {
            return tphp_db_mysql_slots[i].handle;
        }
    }
    return NULL;
}

void *tphp_db_mysql_slot_take(int64_t id)
{
    for (int i = 0; i < TPHP_DB_MYSQL_SLOT_MAX; i++) {
        if (tphp_db_mysql_slots[i].handle != NULL && tphp_db_mysql_slots[i].id == id) {
            void *h = tphp_db_mysql_slots[i].handle;
            tphp_db_mysql_slots[i].handle = NULL;
            tphp_db_mysql_slots[i].id = 0;
            return h;
        }
    }
    return NULL;
}

/* ---- 连接 ---- */
void *tphp_db_mysql_open(const char *host, int port, const char *user,
                        const char *pass, const char *db, const char *charset)
{
    MYSQL *m = mysql_init(NULL);
    if (!m) {
        snprintf(tphp_db_mysql_err, sizeof(tphp_db_mysql_err), "mysql_init failed");
        return NULL;
    }
    if (charset != NULL && charset[0] != '\0') {
        mysql_options(m, MYSQL_SET_CHARSET_NAME, charset);
    }
    if (mysql_real_connect(m, host, user, pass, db, (unsigned int)port, NULL, 0) == NULL) {
        snprintf(tphp_db_mysql_err, sizeof(tphp_db_mysql_err), "%s", mysql_error(m));
        mysql_close(m);
        return NULL;
    }
    return m;
}

void tphp_db_mysql_close(void *db)
{
    if (db) {
        mysql_close((MYSQL *)db);
    }
}

int64_t tphp_db_mysql_insert_id(void *db)
{
    return (int64_t)mysql_insert_id((MYSQL *)db);
}

/* ---- prepared statement 包装体 ----
 * 输入侧：inbinds 持有 MYSQL_BIND 数组（要求 execute 前保持有效——本包装体即持有者）。
 * bind_text 把文本拷贝进 inbufs（execute 前由包装体持有）：TPHP 字符串多为 SSO，
 * cStr 借出的内联缓冲随 bindAll 返回即失效，不能直接存指针（公开 MySQL 实测变量参数
 * 绑定为空/垃圾的根因）；拷贝按 len 保留嵌入 NUL。
 * 输出侧：逐列可增长缓冲 + bind_result/fetch/截断补取。 */
struct tphp_db_mysql_stmt {
    /* text 模式（query_text）与 prepared 模式共用取行接口 */
    int text_mode;
    MYSQL *db;             /* text 模式：affected_rows 来源 */
    MYSQL_RES *tres;       /* text 模式：结果集 */
    MYSQL_ROW trow;        /* text 模式：当前行 */
    unsigned long *tlens;  /* text 模式：当前行长 */
    /* prepared 模式 */
    MYSQL_STMT *stmt;
    MYSQL_RES *meta;
    unsigned int ncol;
    char **names;
    /* 输入绑定 */
    unsigned long nin;
    MYSQL_BIND *inbinds;
    unsigned long *inlens;
    char *innul;
    char **inbufs;          /* 输入参数副本：bind 时拷贝（TPHP SSO 临时缓冲在 bindAll 返回后失效） */
    /* 输出绑定（取行） */
    MYSQL_BIND *outbinds;
    char **bufs;
    unsigned long *caps;
    unsigned long *lens;
    char *nul;
    char *trunc;
};

/* ---- 文本协议通道（无参语句：事务控制/SHOW/管理命令；见头文件注释） ---- */
tphp_db_mysql_stmt *tphp_db_mysql_query_text(void *db, const char *sql, int len)
{
    if (mysql_real_query((MYSQL *)db, sql, (unsigned long)len) != 0) {
        snprintf(tphp_db_mysql_err, sizeof(tphp_db_mysql_err), "%s", mysql_error((MYSQL *)db));
        return NULL;
    }
    tphp_db_mysql_stmt *w = (tphp_db_mysql_stmt *)calloc(1, sizeof(tphp_db_mysql_stmt));
    if (!w) {
        snprintf(tphp_db_mysql_err, sizeof(tphp_db_mysql_err), "out of memory");
        return NULL;
    }
    w->text_mode = 1;
    w->db = (MYSQL *)db;
    w->tres = mysql_store_result((MYSQL *)db);
    if (w->tres) {
        MYSQL_FIELD *fields = mysql_fetch_fields(w->tres);
        w->ncol = mysql_num_fields(w->tres);
        w->names = (char **)calloc(w->ncol, sizeof(char *));
        if (!w->names) {
            tphp_db_mysql_stmt_close(w);
            snprintf(tphp_db_mysql_err, sizeof(tphp_db_mysql_err), "out of memory");
            return NULL;
        }
        for (unsigned int i = 0; i < w->ncol; i++) {
            w->names[i] = fields[i].name;
        }
    }
    return w;
}

tphp_db_mysql_stmt *tphp_db_mysql_stmt_prepare(void *db, const char *sql, int len)
{
    MYSQL_STMT *st = mysql_stmt_init((MYSQL *)db);
    if (!st) {
        snprintf(tphp_db_mysql_err, sizeof(tphp_db_mysql_err), "%s", mysql_error((MYSQL *)db));
        return NULL;
    }
    if (mysql_stmt_prepare(st, sql, (unsigned long)len) != 0) {
        snprintf(tphp_db_mysql_err, sizeof(tphp_db_mysql_err), "%s", mysql_stmt_error(st));
        mysql_stmt_close(st);
        return NULL;
    }
    tphp_db_mysql_stmt *w = (tphp_db_mysql_stmt *)calloc(1, sizeof(tphp_db_mysql_stmt));
    if (!w) {
        mysql_stmt_close(st);
        snprintf(tphp_db_mysql_err, sizeof(tphp_db_mysql_err), "out of memory");
        return NULL;
    }
    w->stmt = st;
    w->nin = mysql_stmt_param_count(st);
    if (w->nin > 0) {
        w->inbinds = (MYSQL_BIND *)calloc(w->nin, sizeof(MYSQL_BIND));
        w->inlens = (unsigned long *)calloc(w->nin, sizeof(unsigned long));
        w->innul = (char *)calloc(w->nin, 1);
        w->inbufs = (char **)calloc(w->nin, sizeof(char *));
        if (!w->inbinds || !w->inlens || !w->innul || !w->inbufs) {
            tphp_db_mysql_stmt_close(w);
            snprintf(tphp_db_mysql_err, sizeof(tphp_db_mysql_err), "out of memory");
            return NULL;
        }
        for (unsigned long i = 0; i < w->nin; i++) {
            w->inbinds[i].buffer_type = MYSQL_TYPE_NULL; /* bind 时逐个覆写 */
            w->inbinds[i].length = &w->inlens[i];
            w->inbinds[i].is_null = (void *)&w->innul[i];
        }
    }
    return w;
}

int tphp_db_mysql_stmt_bind_text(tphp_db_mysql_stmt *s, int idx, const char *text, int len)
{
    if (!s || idx < 1 || (unsigned long)idx > s->nin) {
        snprintf(tphp_db_mysql_err, sizeof(tphp_db_mysql_err), "bind index out of range");
        return -1;
    }
    unsigned long i = (unsigned long)idx - 1;
    if (s->inbufs[i]) {
        free(s->inbufs[i]);
        s->inbufs[i] = NULL;
    }
    char *copy = (char *)malloc((size_t)len + 1);
    if (!copy) {
        snprintf(tphp_db_mysql_err, sizeof(tphp_db_mysql_err), "out of memory");
        return -1;
    }
    if (len > 0 && text != NULL) {
        memcpy(copy, text, (size_t)len);
    }
    copy[len] = '\0';
    s->inbufs[i] = copy;
    s->innul[i] = 0;
    s->inlens[i] = (unsigned long)len;
    s->inbinds[i].buffer_type = MYSQL_TYPE_STRING;
    s->inbinds[i].buffer = (void *)copy;
    s->inbinds[i].buffer_length = (unsigned long)len;
    return 0;
}

int tphp_db_mysql_stmt_bind_null(tphp_db_mysql_stmt *s, int idx)
{
    if (!s || idx < 1 || (unsigned long)idx > s->nin) {
        snprintf(tphp_db_mysql_err, sizeof(tphp_db_mysql_err), "bind index out of range");
        return -1;
    }
    unsigned long i = (unsigned long)idx - 1;
    if (s->inbufs[i]) {
        free(s->inbufs[i]);
        s->inbufs[i] = NULL;
    }
    s->innul[i] = 1;
    s->inbinds[i].buffer_type = MYSQL_TYPE_NULL;
    return 0;
}

int tphp_db_mysql_stmt_execute(tphp_db_mysql_stmt *s)
{
    if (!s) {
        return -1;
    }
    if (s->nin > 0 && mysql_stmt_bind_param(s->stmt, s->inbinds) != 0) {
        snprintf(tphp_db_mysql_err, sizeof(tphp_db_mysql_err), "%s", mysql_stmt_error(s->stmt));
        return -1;
    }
    if (mysql_stmt_execute(s->stmt) != 0) {
        snprintf(tphp_db_mysql_err, sizeof(tphp_db_mysql_err), "%s", mysql_stmt_error(s->stmt));
        return -1;
    }
    /* 结果集元信息（非 SELECT 返回 NULL → ncol=0） */
    s->meta = mysql_stmt_result_metadata(s->stmt);
    if (s->meta) {
        MYSQL_FIELD *fields = mysql_fetch_fields(s->meta);
        s->ncol = mysql_num_fields(s->meta);
        s->names = (char **)calloc(s->ncol, sizeof(char *));
        s->outbinds = (MYSQL_BIND *)calloc(s->ncol, sizeof(MYSQL_BIND));
        s->bufs = (char **)calloc(s->ncol, sizeof(char *));
        s->caps = (unsigned long *)calloc(s->ncol, sizeof(unsigned long));
        s->lens = (unsigned long *)calloc(s->ncol, sizeof(unsigned long));
        s->nul = (char *)calloc(s->ncol, 1);
        s->trunc = (char *)calloc(s->ncol, 1);
        if (!s->names || !s->outbinds || !s->bufs || !s->caps || !s->lens || !s->nul || !s->trunc) {
            snprintf(tphp_db_mysql_err, sizeof(tphp_db_mysql_err), "out of memory");
            return -1;
        }
        for (unsigned int i = 0; i < s->ncol; i++) {
            s->names[i] = fields[i].name;
            // +1：col_text 在数据末尾写 NUL；buffer_length 比容量少 1，
            // 保证任何长度的数据（含恰满缓冲）都留得下结尾 NUL（原实现 256 字节
            // 数据时 bufs[256]='\0' 越界写堆，1 字节溢出）
            s->caps[i] = 257;
            s->bufs[i] = (char *)malloc(s->caps[i]);
            if (!s->bufs[i]) {
                snprintf(tphp_db_mysql_err, sizeof(tphp_db_mysql_err), "out of memory");
                return -1;
            }
            s->outbinds[i].buffer_type = MYSQL_TYPE_STRING;
            s->outbinds[i].buffer = s->bufs[i];
            s->outbinds[i].buffer_length = s->caps[i] - 1;
            s->outbinds[i].length = &s->lens[i];
            s->outbinds[i].is_null = (void *)&s->nul[i];
            s->outbinds[i].error = (void *)&s->trunc[i];
        }
        if (mysql_stmt_bind_result(s->stmt, s->outbinds) != 0) {
            snprintf(tphp_db_mysql_err, sizeof(tphp_db_mysql_err), "%s", mysql_stmt_error(s->stmt));
            return -1;
        }
        if (mysql_stmt_store_result(s->stmt) != 0) {
            snprintf(tphp_db_mysql_err, sizeof(tphp_db_mysql_err), "%s", mysql_stmt_error(s->stmt));
            return -1;
        }
    }
    return 0;
}

int tphp_db_mysql_stmt_num_cols(tphp_db_mysql_stmt *s)
{
    return s ? (int)s->ncol : 0;
}

char *tphp_db_mysql_stmt_col_name(tphp_db_mysql_stmt *s, int i)
{
    if (!s || i < 0 || (unsigned int)i >= s->ncol) {
        return NULL;
    }
    return s->names[i];
}

int tphp_db_mysql_stmt_fetch_row(tphp_db_mysql_stmt *s)
{
    if (!s) {
        return -1;
    }
    if (s->text_mode) {
        if (s->tres == NULL) {
            return 0;
        }
        s->trow = mysql_fetch_row(s->tres);
        if (s->trow == NULL) {
            if (mysql_errno(s->db)) {
                snprintf(tphp_db_mysql_err, sizeof(tphp_db_mysql_err), "%s", mysql_error(s->db));
                return -1;
            }
            return 0;
        }
        s->tlens = mysql_fetch_lengths(s->tres);
        return 1;
    }
    if (s->ncol == 0) {
        return 0; /* 非结果集语句 */
    }
    int rc = mysql_stmt_fetch(s->stmt);
    if (rc == MYSQL_NO_DATA) {
        return 0;
    }
    if (rc != 0 && rc != MYSQL_DATA_TRUNCATED) {
        snprintf(tphp_db_mysql_err, sizeof(tphp_db_mysql_err), "%s", mysql_stmt_error(s->stmt));
        return -1;
    }
    /* 截断补取：按实长扩容缓冲后逐列重取（BLOB/长串全量传递） */
    if (rc == MYSQL_DATA_TRUNCATED) {
        for (unsigned int i = 0; i < s->ncol; i++) {
            if (!s->trunc[i] && s->lens[i] + 1 <= s->caps[i]) {
                continue;
            }
            unsigned long need = s->lens[i] + 1; /* 数据长度 + NUL 位 */
            if (need > s->caps[i]) {
                char *nb = (char *)realloc(s->bufs[i], need);
                if (!nb) {
                    snprintf(tphp_db_mysql_err, sizeof(tphp_db_mysql_err), "out of memory");
                    return -1;
                }
                s->bufs[i] = nb;
                s->caps[i] = need;
                s->outbinds[i].buffer = nb;
            }
            // 补取时 buffer_length 设为完整数据长度（NUL 位由 caps 的 +1 预留）
            s->outbinds[i].buffer_length = s->lens[i];
            s->trunc[i] = 0;
            if (mysql_stmt_fetch_column(s->stmt, &s->outbinds[i], i, 0) != 0) {
                snprintf(tphp_db_mysql_err, sizeof(tphp_db_mysql_err), "%s",
                         mysql_stmt_error(s->stmt));
                return -1;
            }
        }
    }
    return 1;
}

char *tphp_db_mysql_stmt_col_text(tphp_db_mysql_stmt *s, int i)
{
    if (!s || i < 0 || (unsigned int)i >= s->ncol) {
        return NULL;
    }
    if (s->text_mode) {
        return s->trow ? s->trow[i] : NULL; /* NULL = SQL NULL（同 prepared 语义） */
    }
    if (s->nul[i]) {
        return NULL;
    }
    s->bufs[i][s->lens[i]] = '\0'; /* 保证 NUL 结尾（strFromC 契约；内容仍按 len 语义） */
    return s->bufs[i];
}

int tphp_db_mysql_stmt_col_len(tphp_db_mysql_stmt *s, int i)
{
    if (!s || i < 0 || (unsigned int)i >= s->ncol) {
        return 0;
    }
    if (s->text_mode) {
        return s->trow && s->tlens ? (int)s->tlens[i] : 0;
    }
    return (int)s->lens[i];
}

int64_t tphp_db_mysql_stmt_affected_rows(tphp_db_mysql_stmt *s)
{
    if (!s) {
        return 0;
    }
    if (s->text_mode) {
        return (int64_t)mysql_affected_rows(s->db);
    }
    return (int64_t)mysql_stmt_affected_rows(s->stmt);
}

void tphp_db_mysql_stmt_close(tphp_db_mysql_stmt *s)
{
    if (!s) {
        return;
    }
    if (s->text_mode) {
        if (s->tres) {
            mysql_free_result(s->tres); /* tlens 指向 RES 内部，随结果集释放 */
        }
        free(s->names);
        free(s);
        return;
    }
    if (s->meta) {
        mysql_free_result(s->meta);
    }
    if (s->stmt) {
        mysql_stmt_close(s->stmt);
    }
    if (s->inbufs) {
        for (unsigned long i = 0; i < s->nin; i++) {
            free(s->inbufs[i]);
        }
    }
    free(s->inbufs);
    if (s->bufs) {
        for (unsigned int i = 0; i < s->ncol; i++) {
            free(s->bufs[i]);
        }
    }
    free(s->names);
    free(s->outbinds);
    free(s->bufs);
    free(s->caps);
    free(s->lens);
    free(s->nul);
    free(s->trunc);
    free(s->inbinds);
    free(s->inlens);
    free(s->innul);
    free(s);
}

int tphp_db_mysql_escape(void *db, const char *src, int srclen, char *dst, int dstcap)
{
    if (dstcap < srclen * 2 + 1) {
        snprintf(tphp_db_mysql_err, sizeof(tphp_db_mysql_err), "escape buffer too small");
        return -1;
    }
    unsigned long n = mysql_real_escape_string((MYSQL *)db, dst, src, (unsigned long)srclen);
    return (int)n;
}
