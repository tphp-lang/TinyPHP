/* Db\Pg C 桥接助手（规范 18 章）：PGconn* 活在 C 侧槽表（TPHP 侧只持 i64
 * slot，句柄不入属性）；参数构建器为过程内静态单例——连接契约单线程
 * （同 Db\Mysql）。PGresult* 只活 TPHP 局部变量（18 章 §6），用后即
 * PQclear。符号带 tphp_db_pg_ 前缀——与 sqlite/mysql 槽表同源异名不撞符号。 */
#ifndef TPHP_DB_PG_OPT_H
#define TPHP_DB_PG_OPT_H

#include <stdint.h>

/* 最近一次 open/builder/escape 失败的原因（供 TPHP 拼错误消息；仅在对应
 * 调用返回 NULL/-1 后读取） */
char *tphp_db_pg_last_error(void);

/* ---- 连接槽表（id -> PGconn*，线性查找） ---- */
int   tphp_db_pg_slot_set(int64_t id, void *handle);   /* 0 = 成功，-1 = 满槽 */
void *tphp_db_pg_slot_get(int64_t id);
void *tphp_db_pg_slot_take(int64_t id);

/* open 一步成型（conninfo 构造 + PQconnectdb + 状态检查）：空 host/user/pass/db
 * 字段跳过（libpq 走默认）；失败返回 NULL（原因见 last_error）。 */
void *tphp_db_pg_open(const char *host, int port, const char *user,
                      const char *pass, const char *db);
int   tphp_db_pg_conn_status(void *c);        /* 1 = CONNECTION_OK */
char *tphp_db_pg_conn_error(void *c);         /* PQerrorMessage（libpq 内部缓冲，即读） */
void  tphp_db_pg_close(void *c);
char *tphp_db_pg_server_version(void *c);     /* PQparameterStatus("server_version")，可 NULL */

/* ---- 执行构建器（过程内静态单例：pbegin -> padd* -> pexec -> pfree） ----
 * nparams == 0 → PQexec 简单协议（多语句/事务控制全支持）；
 * nparams > 0  → PQexecParams 文本协议绑定（防注入底线）。 */
int   tphp_db_pg_pbegin(void *conn, const char *sql, int sqlen, int nparams);
int   tphp_db_pg_padd(int idx, const char *text, int len);  /* 1-based；text NULL = SQL NULL */
void *tphp_db_pg_pexec(void);                 /* PGresult*（含错误结果，TP 判 status）；失败 NULL */
void  tphp_db_pg_pfree(void);

/* ---- 结果集（PGresult* 只活 TPHP 局部） ---- */
int    tphp_db_pg_res_status(void *r);        /* PQresultStatus 枚举值 */
char  *tphp_db_pg_res_error(void *r);         /* PQresultErrorMessage */
void   tphp_db_pg_res_clear(void *r);         /* PQclear */
int    tphp_db_pg_res_nfields(void *r);
char  *tphp_db_pg_res_fname(void *r, int i);  /* 列名（text 结果恒非 NULL） */
int    tphp_db_pg_res_ntuples(void *r);
char  *tphp_db_pg_res_value(void *r, int row, int col);   /* 文本值（NUL 结尾） */
int    tphp_db_pg_res_vallen(void *r, int row, int col);  /* 实际长度（二进制安全按 len 传） */
int    tphp_db_pg_res_isnull(void *r, int row, int col);
int64_t tphp_db_pg_res_cmdtuples(void *r);    /* PQcmdTuples（INSERT/UPDATE/DELETE 影响行数） */

/* 转义（迁移旧代码保留，优先参数绑定）：dst 由调用方分配（2*srclen+1），
 * 返回写入长度，-1 = 错误 */
int tphp_db_pg_escape(void *c, const char *src, int srclen, char *dst, int cap);

#endif
