/* Db\Pg C 桥接助手实现（见 pg_opt.h 注释）。 */
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <stdint.h>
#include <libpq-fe.h>
#include "pg_opt.h"

static char tphp_db_pg_err[512];

char *tphp_db_pg_last_error(void)
{
    return tphp_db_pg_err;
}

/* ---- 连接槽表：固定 64 槽线性查找 ---- */
#define TPHP_DB_PG_SLOT_MAX 64

static struct {
    int64_t id;
    void *handle;
} tphp_db_pg_slots[TPHP_DB_PG_SLOT_MAX];

int tphp_db_pg_slot_set(int64_t id, void *handle)
{
    for (int i = 0; i < TPHP_DB_PG_SLOT_MAX; i++) {
        if (tphp_db_pg_slots[i].handle == NULL) {
            tphp_db_pg_slots[i].id = id;
            tphp_db_pg_slots[i].handle = handle;
            return 0;
        }
    }
    snprintf(tphp_db_pg_err, sizeof(tphp_db_pg_err), "connection slot table full");
    return -1;
}

void *tphp_db_pg_slot_get(int64_t id)
{
    if (id == 0) {
        return NULL;
    }
    for (int i = 0; i < TPHP_DB_PG_SLOT_MAX; i++) {
        if (tphp_db_pg_slots[i].handle != NULL && tphp_db_pg_slots[i].id == id) {
            return tphp_db_pg_slots[i].handle;
        }
    }
    return NULL;
}

void *tphp_db_pg_slot_take(int64_t id)
{
    for (int i = 0; i < TPHP_DB_PG_SLOT_MAX; i++) {
        if (tphp_db_pg_slots[i].handle != NULL && tphp_db_pg_slots[i].id == id) {
            void *h = tphp_db_pg_slots[i].handle;
            tphp_db_pg_slots[i].handle = NULL;
            tphp_db_pg_slots[i].id = 0;
            return h;
        }
    }
    return NULL;
}

/* ---- 连接 ---- */

/* conninfo 值转义：' -> \' ，\ -> \\（libpq 关键字值语法），包 '...' 写入 */
static int pg_kv(char *buf, size_t cap, size_t *pos, const char *k, const char *v)
{
    size_t p = *pos;
    int n = snprintf(buf + p, cap - p, " %s='", k);
    if (n < 0 || (size_t)n >= cap - p) {
        return -1;
    }
    p += (size_t)n;
    for (const unsigned char *s = (const unsigned char *)v; *s; s++) {
        if (*s == '\'' || *s == '\\') {
            if (p + 2 >= cap) {
                return -1;
            }
            buf[p++] = '\\';
        }
        if (p + 1 >= cap) {
            return -1;
        }
        buf[p++] = (char)*s;
    }
    if (p + 2 >= cap) {
        return -1;
    }
    buf[p++] = '\'';
    buf[p] = '\0';
    *pos = p;
    return 0;
}

void *tphp_db_pg_open(const char *host, int port, const char *user,
                      const char *pass, const char *db)
{
    char info[2048];
    size_t pos = 0;
    info[0] = '\0';
    if (host != NULL && host[0] != '\0' && pg_kv(info, sizeof info, &pos, "host", host) != 0) {
        goto too_long;
    }
    if (port > 0) {
        char pbuf[16];
        snprintf(pbuf, sizeof pbuf, "%d", port);
        if (pg_kv(info, sizeof info, &pos, "port", pbuf) != 0) {
            goto too_long;
        }
    }
    if (user != NULL && user[0] != '\0' && pg_kv(info, sizeof info, &pos, "user", user) != 0) {
        goto too_long;
    }
    if (pass != NULL && pass[0] != '\0' && pg_kv(info, sizeof info, &pos, "password", pass) != 0) {
        goto too_long;
    }
    if (db != NULL && db[0] != '\0' && pg_kv(info, sizeof info, &pos, "dbname", db) != 0) {
        goto too_long;
    }

    PGconn *c = PQconnectdb(info);
    if (c == NULL) {
        snprintf(tphp_db_pg_err, sizeof(tphp_db_pg_err), "PQconnectdb failed");
        return NULL;
    }
    if (PQstatus(c) != CONNECTION_OK) {
        snprintf(tphp_db_pg_err, sizeof(tphp_db_pg_err), "%s", PQerrorMessage(c));
        PQfinish(c);
        return NULL;
    }
    return c;

too_long:
    snprintf(tphp_db_pg_err, sizeof(tphp_db_pg_err), "conninfo too long");
    return NULL;
}

int tphp_db_pg_conn_status(void *c)
{
    return (c != NULL && PQstatus((PGconn *)c) == CONNECTION_OK) ? 1 : 0;
}

char *tphp_db_pg_conn_error(void *c)
{
    return c ? PQerrorMessage((PGconn *)c) : (char *)"null connection";
}

void tphp_db_pg_close(void *c)
{
    if (c) {
        PQfinish((PGconn *)c);
    }
}

char *tphp_db_pg_server_version(void *c)
{
    if (!c) {
        return NULL;
    }
    return (char *)PQparameterStatus((PGconn *)c, "server_version");
}

/* ---- 执行构建器（过程内静态单例；连接契约单线程） ---- */

struct tphp_db_pg_builder {
    PGconn *conn;
    char *sql;
    int n;
    char **vals;   /* 每参副本（NULL = SQL NULL） */
    int *lens;
};
static struct tphp_db_pg_builder tphp_db_pg_b;

void tphp_db_pg_pfree(void)
{
    free(tphp_db_pg_b.sql);
    if (tphp_db_pg_b.vals) {
        for (int i = 0; i < tphp_db_pg_b.n; i++) {
            free(tphp_db_pg_b.vals[i]);
        }
    }
    free(tphp_db_pg_b.vals);
    free(tphp_db_pg_b.lens);
    memset(&tphp_db_pg_b, 0, sizeof tphp_db_pg_b);
}

int tphp_db_pg_pbegin(void *conn, const char *sql, int sqlen, int nparams)
{
    tphp_db_pg_pfree(); /* 上一轮残留兜底 */
    if (conn == NULL || sql == NULL || sqlen < 0 || nparams < 0) {
        snprintf(tphp_db_pg_err, sizeof(tphp_db_pg_err), "invalid builder arguments");
        return -1;
    }
    tphp_db_pg_b.conn = (PGconn *)conn;
    tphp_db_pg_b.sql = (char *)malloc((size_t)sqlen + 1);
    if (!tphp_db_pg_b.sql) {
        snprintf(tphp_db_pg_err, sizeof(tphp_db_pg_err), "out of memory");
        tphp_db_pg_pfree();
        return -1;
    }
    memcpy(tphp_db_pg_b.sql, sql, (size_t)sqlen);
    tphp_db_pg_b.sql[sqlen] = '\0';
    tphp_db_pg_b.n = nparams;
    if (nparams > 0) {
        tphp_db_pg_b.vals = (char **)calloc((size_t)nparams, sizeof(char *));
        tphp_db_pg_b.lens = (int *)calloc((size_t)nparams, sizeof(int));
        if (!tphp_db_pg_b.vals || !tphp_db_pg_b.lens) {
            snprintf(tphp_db_pg_err, sizeof(tphp_db_pg_err), "out of memory");
            tphp_db_pg_pfree();
            return -1;
        }
    }
    return 0;
}

int tphp_db_pg_padd(int idx, const char *text, int len)
{
    if (!tphp_db_pg_b.conn || idx < 1 || idx > tphp_db_pg_b.n || len < 0) {
        snprintf(tphp_db_pg_err, sizeof(tphp_db_pg_err), "param index out of range");
        return -1;
    }
    if (text == NULL) {
        tphp_db_pg_b.vals[idx - 1] = NULL; /* PQexecParams：NULL = SQL NULL */
        tphp_db_pg_b.lens[idx - 1] = 0;
        return 0;
    }
    char *copy = (char *)malloc((size_t)len + 1);
    if (!copy) {
        snprintf(tphp_db_pg_err, sizeof(tphp_db_pg_err), "out of memory");
        return -1;
    }
    memcpy(copy, text, (size_t)len);
    copy[len] = '\0';
    free(tphp_db_pg_b.vals[idx - 1]);
    tphp_db_pg_b.vals[idx - 1] = copy;
    tphp_db_pg_b.lens[idx - 1] = len;
    return 0;
}

void *tphp_db_pg_pexec(void)
{
    if (!tphp_db_pg_b.conn || !tphp_db_pg_b.sql) {
        snprintf(tphp_db_pg_err, sizeof(tphp_db_pg_err), "builder not started");
        return NULL;
    }
    PGresult *r;
    if (tphp_db_pg_b.n == 0) {
        /* 无参 → 简单协议：事务控制（BEGIN/COMMIT）与多语句全支持 */
        r = PQexec(tphp_db_pg_b.conn, tphp_db_pg_b.sql);
    } else {
        /* 带参 → 扩展协议文本绑定（防注入底线） */
        r = PQexecParams(tphp_db_pg_b.conn, tphp_db_pg_b.sql, tphp_db_pg_b.n,
            NULL, (const char *const *)tphp_db_pg_b.vals, tphp_db_pg_b.lens, NULL, 0);
    }
    if (!r) {
        snprintf(tphp_db_pg_err, sizeof(tphp_db_pg_err), "%s",
            PQerrorMessage(tphp_db_pg_b.conn));
    }
    return r;
}

/* ---- 结果集 ---- */

int tphp_db_pg_res_status(void *r)
{
    return r ? (int)PQresultStatus((PGresult *)r) : -1;
}

char *tphp_db_pg_res_error(void *r)
{
    return r ? PQresultErrorMessage((PGresult *)r) : (char *)"null result";
}

void tphp_db_pg_res_clear(void *r)
{
    if (r) {
        PQclear((PGresult *)r);
    }
}

int tphp_db_pg_res_nfields(void *r)
{
    return r ? PQnfields((PGresult *)r) : 0;
}

char *tphp_db_pg_res_fname(void *r, int i)
{
    if (!r || i < 0 || i >= PQnfields((PGresult *)r)) {
        return NULL;
    }
    return PQfname((PGresult *)r, i);
}

int tphp_db_pg_res_ntuples(void *r)
{
    return r ? PQntuples((PGresult *)r) : 0;
}

char *tphp_db_pg_res_value(void *r, int row, int col)
{
    if (!r || row < 0 || col < 0 || row >= PQntuples((PGresult *)r)
        || col >= PQnfields((PGresult *)r)) {
        return NULL;
    }
    return PQgetvalue((PGresult *)r, row, col);
}

int tphp_db_pg_res_vallen(void *r, int row, int col)
{
    if (!r || row < 0 || col < 0 || row >= PQntuples((PGresult *)r)
        || col >= PQnfields((PGresult *)r)) {
        return 0;
    }
    return PQgetlength((PGresult *)r, row, col);
}

int tphp_db_pg_res_isnull(void *r, int row, int col)
{
    if (!r || row < 0 || col < 0 || row >= PQntuples((PGresult *)r)
        || col >= PQnfields((PGresult *)r)) {
        return 0;
    }
    return PQgetisnull((PGresult *)r, row, col) ? 1 : 0;
}

int64_t tphp_db_pg_res_cmdtuples(void *r)
{
    /* 行数取自命令标签末段（"INSERT 0 5"/"DELETE 3"/"SELECT 3" → 5/3/3；
     * "CREATE TABLE" 等无计数标签 → 0）。不用 PQcmdTuples：PG16+ 该函数返回
     * char*（行数十进制串），更早版本返回 long——跨版本签名不稳；PQcmdStatus
     * 全版本恒为 char*，末段即行数（PG 命令标签格式约定）。 */
    if (!r) {
        return 0;
    }
    const char *tag = PQcmdStatus((PGresult *)r);
    if (!tag) {
        return 0;
    }
    const char *p = strrchr(tag, ' ');
    if (!p) {
        return 0;
    }
    p++;
    if (*p < '0' || *p > '9') {
        return 0;
    }
    int64_t v = 0;
    for (; *p != '\0'; p++) {
        if (*p < '0' || *p > '9') {
            return 0; /* 末段必须纯数字，否则非计数标签 */
        }
        v = v * 10 + (*p - '0');
        if (v < 0) {
            return 0;
        }
    }
    return v;
}

/* ---- 转义 ---- */

int tphp_db_pg_escape(void *c, const char *src, int srclen, char *dst, int cap)
{
    if (!c || !src || !dst || srclen < 0 || cap < srclen * 2 + 1) {
        snprintf(tphp_db_pg_err, sizeof(tphp_db_pg_err), "escape buffer too small");
        return -1;
    }
    int perr = 0;
    size_t n = PQescapeStringConn((PGconn *)c, dst, src, (size_t)srclen, &perr);
    if (perr != 0) {
        snprintf(tphp_db_pg_err, sizeof(tphp_db_pg_err), "%s", PQerrorMessage((PGconn *)c));
        return -1;
    }
    if (n > (size_t)cap - 1) {
        snprintf(tphp_db_pg_err, sizeof(tphp_db_pg_err), "escape buffer too small");
        return -1;
    }
    return (int)n;
}
