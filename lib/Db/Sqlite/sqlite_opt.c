/* Db\Sqlite C 桥接助手实现（见 sqlite_opt.h 注释） */
#include <stdio.h>
#include <string.h>
#include <ctype.h>
#include "sqlite3/sqlite3.h"
#include "sqlite_opt.h"

/* ---- 连接槽表：固定 64 槽线性查找（连接数少；溢出由 set 侧报错记录） ---- */
#define TPHP_DB_SQLITE_SLOT_MAX 64

static struct {
    int64_t id;
    void *handle;
} tphp_db_sqlite_slots[TPHP_DB_SQLITE_SLOT_MAX];

static char tphp_db_sqlite_err[256];

char *tphp_db_sqlite_last_error(void)
{
    return tphp_db_sqlite_err;
}

int tphp_db_sqlite_slot_set(int64_t id, void *handle)
{
    for (int i = 0; i < TPHP_DB_SQLITE_SLOT_MAX; i++) {
        if (tphp_db_sqlite_slots[i].handle == NULL) {
            tphp_db_sqlite_slots[i].id = id;
            tphp_db_sqlite_slots[i].handle = handle;
            return 0;
        }
    }
    /* 满槽：返回错误由 TPHP 侧关闭句柄并软 raise——静默丢弃会让槽 id 悬空 */
    snprintf(tphp_db_sqlite_err, sizeof(tphp_db_sqlite_err), "connection slot table full");
    return -1;
}

void *tphp_db_sqlite_slot_get(int64_t id)
{
    if (id == 0) {
        return NULL;
    }
    for (int i = 0; i < TPHP_DB_SQLITE_SLOT_MAX; i++) {
        if (tphp_db_sqlite_slots[i].handle != NULL && tphp_db_sqlite_slots[i].id == id) {
            return tphp_db_sqlite_slots[i].handle;
        }
    }
    return NULL;
}

void *tphp_db_sqlite_slot_take(int64_t id)
{
    for (int i = 0; i < TPHP_DB_SQLITE_SLOT_MAX; i++) {
        if (tphp_db_sqlite_slots[i].handle != NULL && tphp_db_sqlite_slots[i].id == id) {
            void *h = tphp_db_sqlite_slots[i].handle;
            tphp_db_sqlite_slots[i].handle = NULL;
            tphp_db_sqlite_slots[i].id = 0;
            return h;
        }
    }
    return NULL;
}

/* ---- open：一步成型（open + busy_timeout），失败原因进错误串 ---- */
void *tphp_db_sqlite_open(const char *path, int busy_timeout_ms)
{
    sqlite3 *db = NULL;
    int flags = SQLITE_OPEN_READWRITE | SQLITE_OPEN_CREATE | SQLITE_OPEN_FULLMUTEX;
    int rc = sqlite3_open_v2(path, &db, flags, NULL);
    if (rc != SQLITE_OK) {
        snprintf(tphp_db_sqlite_err, sizeof(tphp_db_sqlite_err), "%s",
                 db ? sqlite3_errmsg(db) : "sqlite3_open_v2 failed");
        if (db) {
            sqlite3_close_v2(db);
        }
        return NULL;
    }
    if (busy_timeout_ms > 0) {
        sqlite3_busy_timeout(db, busy_timeout_ms);
    }
    return db;
}

/* 跳过 SQL 尾部空白 / 分号 / 注释——剩余非空即视为多语句 */
static const char *tphp_db_sqlite_skip_tail(const char *p, const char *end)
{
    while (p < end) {
        if (isspace((unsigned char)*p) || *p == ';') {
            p++;
        } else if (p + 1 < end && p[0] == '-' && p[1] == '-') {
            while (p < end && *p != '\n') {
                p++;
            }
        } else if (p + 1 < end && p[0] == '/' && p[1] == '*') {
            p += 2;
            while (p + 1 < end && !(p[0] == '*' && p[1] == '/')) {
                p++;
            }
            p = (p + 1 < end) ? p + 2 : end;
        } else {
            break;
        }
    }
    return p;
}

void *tphp_db_sqlite_prepare(void *db, const char *sql, int len)
{
    sqlite3_stmt *stmt = NULL;
    const char *tail = NULL;
    if (len <= 0) {
        snprintf(tphp_db_sqlite_err, sizeof(tphp_db_sqlite_err), "empty statement");
        return NULL;
    }
    int rc = sqlite3_prepare_v2((sqlite3 *)db, sql, len, &stmt, &tail);
    if (rc != SQLITE_OK) {
        snprintf(tphp_db_sqlite_err, sizeof(tphp_db_sqlite_err), "%s",
                 sqlite3_errmsg((sqlite3 *)db));
        return NULL;
    }
    if (stmt == NULL) {
        /* 纯空白/注释输入：prepare 成功但无语句 */
        snprintf(tphp_db_sqlite_err, sizeof(tphp_db_sqlite_err), "empty statement");
        return NULL;
    }
    if (tail != NULL) {
        const char *rest = tphp_db_sqlite_skip_tail(tail, sql + len);
        if (rest < sql + len) {
            sqlite3_finalize(stmt);
            snprintf(tphp_db_sqlite_err, sizeof(tphp_db_sqlite_err),
                     "multiple statements not supported");
            return NULL;
        }
    }
    return stmt;
}

/* ---- 绑定：SQLITE_TRANSIENT（复制文本，TPHP 串生命周期不归 stmt） ---- */
int tphp_db_sqlite_bind_text(void *stmt, int idx, const char *text, int len)
{
    return sqlite3_bind_text((sqlite3_stmt *)stmt, idx, text, len, SQLITE_TRANSIENT);
}

int tphp_db_sqlite_bind_null(void *stmt, int idx)
{
    return sqlite3_bind_null((sqlite3_stmt *)stmt, idx);
}
