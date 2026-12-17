/* Db\Sqlite C 桥接助手（规范 18 章）：槽表持有 sqlite3* 句柄（18 章 §6 句柄不入
 * TPHP 属性）+ prepare/bind 封装（TPHP 无指针出参，收拢到 C 侧一次成型）。
 * 符号带 tphp_db_sqlite_ 前缀——与 mysql_opt.c 的槽表同源异名，两后端同用不撞符号。 */
#ifndef TPHP_DB_SQLITE_OPT_H
#define TPHP_DB_SQLITE_OPT_H

#include <stdint.h>

/* ---- 连接槽表（id -> sqlite3*，线性查找；连接数少，O(n) 无所谓） ---- */
int   tphp_db_sqlite_slot_set(int64_t id, void *handle);  /* 注册（open 后）；0 = 成功，-1 = 满槽 */
void *tphp_db_sqlite_slot_get(int64_t id);                /* 取用（无则 NULL） */
void *tphp_db_sqlite_slot_take(int64_t id);               /* 取出并清槽（close 路径） */

/* 最近一次 open/prepare 失败的原因（供 TPHP 拼错误消息；成功后内容未定义，
 * 只在对应调用返回 NULL 后读取） */
char *tphp_db_sqlite_last_error(void);

/* open + busy_timeout 一步成型：成功返回 sqlite3*，失败返回 NULL（原因见上）。
 * flags 固定 SQLITE_OPEN_READWRITE | SQLITE_OPEN_CREATE | SQLITE_OPEN_FULLMUTEX。 */
void *tphp_db_sqlite_open(const char *path, int busy_timeout_ms);

/* prepare 单条语句：成功返回 sqlite3_stmt*，失败/空语句/多语句返回 NULL
 * （原因见 tphp_db_sqlite_last_error；尾部容忍空白与分号，其余视为多语句拒绝） */
void *tphp_db_sqlite_prepare(void *db, const char *sql, int len);

/* 参数绑定（SQLITE_TRANSIENT 复制文本——TPHP 字符串生命周期不归 stmt 管） */
int tphp_db_sqlite_bind_text(void *stmt, int idx, const char *text, int len);
int tphp_db_sqlite_bind_null(void *stmt, int idx);

#endif
