/* http_opt.c 的原型——extern fn 的 C 符号（去 C_ 前缀）由 #include 提供（规范 18 章）。 */
#ifndef TPHP_HTTP_OPT_H
#define TPHP_HTTP_OPT_H

/* 构造 mg_start 的 NULL 终止 options 数组（最多 8 对；key 为 NULL 或值为空串的对跳过）。 */
const char **tphp_http_options(const char *k1, const char *v1,
                               const char *k2, const char *v2,
                               const char *k3, const char *v3,
                               const char *k4, const char *v4,
                               const char *k5, const char *v5,
                               const char *k6, const char *v6,
                               const char *k7, const char *v7,
                               const char *k8, const char *v8);
void tphp_http_options_free(const char **o);

/* mg_set_request_handler 适配层：TPHP 侧 cfun（int32_t (*)(void*, void*)）与
 * civetweb 的 mg_request_handler（int (*)(struct mg_connection *, void*)）
 * 二进制兼容但 C 类型不兼容——在 C 侧显式转型，消除直调时的指针警告。 */
void tphp_http_set_request_handler(void *ctx, const char *uri,
                                   int (*handler)(void *, void *), void *cbdata);

/* mg_context 的 C 侧持有（18 章 §6：指针不入 TPHP 属性）。 */
void tphp_http_ctx_set(void *ctx);
void *tphp_http_ctx_get(void);

#endif /* TPHP_HTTP_OPT_H */
