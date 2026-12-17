/* Db\Mysql C 桥接助手（规范 18 章）：槽表持有 MYSQL* 句柄（18 章 §6 句柄不入
 * TPHP 属性）+ prepared statement 封装（MYSQL_BIND 结构不出 C 侧——TPHP 无结构体
 * 构造/指针出参的表达力，绑定与取行全部收拢在本层）。
 * 符号带 tphp_db_mysql_ 前缀——与 sqlite_opt.c 的槽表同源异名，两后端同用不撞符号。 */
#ifndef TPHP_DB_MYSQL_OPT_H
#define TPHP_DB_MYSQL_OPT_H

#include <stdint.h>

/* ---- 连接槽表（id -> MYSQL*，线性查找） ---- */
int   tphp_db_mysql_slot_set(int64_t id, void *handle);   /* 0 = 成功，-1 = 满槽 */
void *tphp_db_mysql_slot_get(int64_t id);
void *tphp_db_mysql_slot_take(int64_t id);

/* 最近一次 open/stmt 失败的原因（供 TPHP 拼错误消息；仅在对应调用返回 NULL/-1 后读取） */
char *tphp_db_mysql_last_error(void);

/* open 一步成型（mysql_init + SET_CHARSET_NAME + real_connect）：
 * charset 为空串跳过；失败返回 NULL（原因见上）。 */
void *tphp_db_mysql_open(const char *host, int port, const char *user,
                        const char *pass, const char *db, const char *charset);
void tphp_db_mysql_close(void *db);

/* prepared statement（句柄 = 本层包装体，含输入绑定与取行缓冲） ----
 * 语句句柄只活 TPHP 局部变量（18 章 §6）；close 释放包装体与 stmt。 */
typedef struct tphp_db_mysql_stmt tphp_db_mysql_stmt;

/* 文本协议通道（无参语句专用）：事务控制（START TRANSACTION）等命令在 MySQL 的
 * prepared statement 协议不支持（MariaDB 支持，平台差异）——无参 = 无注入面，
 * 文本协议与 prepared 同等安全且支持全部命令。返回包装体与 stmt 通道同接口。 */
tphp_db_mysql_stmt *tphp_db_mysql_query_text(void *db, const char *sql, int len);

tphp_db_mysql_stmt *tphp_db_mysql_stmt_prepare(void *db, const char *sql, int len);
int  tphp_db_mysql_stmt_bind_text(tphp_db_mysql_stmt *s, int idx, const char *text, int len);
int  tphp_db_mysql_stmt_bind_null(tphp_db_mysql_stmt *s, int idx);
int  tphp_db_mysql_stmt_execute(tphp_db_mysql_stmt *s);
int  tphp_db_mysql_stmt_num_cols(tphp_db_mysql_stmt *s);
char *tphp_db_mysql_stmt_col_name(tphp_db_mysql_stmt *s, int i);
/* 取行：1 = 有行（各列缓冲就绪），0 = 结束，-1 = 错误（原因见 last_error） */
int  tphp_db_mysql_stmt_fetch_row(tphp_db_mysql_stmt *s);
/* 当前行列值：NULL = SQL NULL；长度见 col_len（string 二进制安全，按 len 传递） */
char *tphp_db_mysql_stmt_col_text(tphp_db_mysql_stmt *s, int i);
int  tphp_db_mysql_stmt_col_len(tphp_db_mysql_stmt *s, int i);
int64_t tphp_db_mysql_stmt_affected_rows(tphp_db_mysql_stmt *s);
void tphp_db_mysql_stmt_close(tphp_db_mysql_stmt *s);

int64_t tphp_db_mysql_insert_id(void *db);

/* 转义（迁移旧代码保留，优先 prepared）：dst 由调用方分配（2*srclen+1），
 * 返回写入长度，-1 = 错误 */
int tphp_db_mysql_escape(void *db, const char *src, int srclen, char *dst, int dstcap);

#endif
