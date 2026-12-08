/* tphp_http_options —— 构造 mg_start 所需的 NULL 终止 options 数组（最多 8 对）。
 * key 为 NULL 或值为空串的对跳过（可选项按需省略——TPHP 侧未设置的字符串选项
 * 传空串哨兵）；值为 cStr 借用指针：mg_start 解析配置时会复制进内部存储，
 * 本数组返回后即可释放。原始 malloc（不经 cAlloc 统计）。 */
#include <stdlib.h>
#include "civetweb.h"

const char **tphp_http_options(const char *k1, const char *v1,
                               const char *k2, const char *v2,
                               const char *k3, const char *v3,
                               const char *k4, const char *v4,
                               const char *k5, const char *v5,
                               const char *k6, const char *v6,
                               const char *k7, const char *v7,
                               const char *k8, const char *v8)
{
    const char *pairs[16] = {k1, v1, k2, v2, k3, v3, k4, v4,
                             k5, v5, k6, v6, k7, v7, k8, v8};
    const char **o = (const char **)malloc(17 * sizeof(char *));
    int i, n = 0;
    if (o == NULL) {
        return NULL;
    }
    for (i = 0; i < 16; i += 2) {
        if (pairs[i] != NULL && pairs[i + 1] != NULL && pairs[i + 1][0] != '\0') {
            o[n++] = pairs[i];
            o[n++] = pairs[i + 1];
        }
    }
    o[n] = NULL;
    return o;
}

void tphp_http_options_free(const char **o)
{
    free((void *)o);
}

/* mg_set_request_handler 适配层：cfun 与 mg_request_handler 二进制兼容
 * （int 返回 + 两个指针参数），但 C 函数指针类型不同——此处显式转型。 */
void tphp_http_set_request_handler(void *ctx, const char *uri,
                                   int (*handler)(void *, void *), void *cbdata)
{
    mg_set_request_handler((struct mg_context *)ctx, uri,
                           (mg_request_handler)handler, cbdata);
}

/* mg_context 由 C 侧全局持有：规范 18 章 §6——TPHP 侧指针只能活在局部变量，
 * 不入对象属性；Web 经 ctx_set 移交、析构时 ctx_get 取回停止。 */
static void *tphp_http_srv_ctx = NULL;

void tphp_http_ctx_set(void *ctx)
{
    tphp_http_srv_ctx = ctx;
}

void *tphp_http_ctx_get(void)
{
    return tphp_http_srv_ctx;
}

/* ---- 请求侧读取助手：统一经 mg_get_request_info 取 request_info
 * （conn 是 mg_connection*，request_info 在其内部有偏移，不可直接转型） ---- */

long long tphp_http_content_length(void *conn)
{
    return mg_get_request_info((const struct mg_connection *)conn)->content_length;
}

long long tphp_http_read_body(void *conn, void *buf, long long len)
{
    long long got = 0;
    while (got < len) {
        int n = mg_read((struct mg_connection *)conn, (char *)buf + got, (int)(len - got));
        if (n <= 0) {
            break; /* 对端关闭或无更多数据 */
        }
        got += n;
    }
    return got;
}

int tphp_http_num_headers(void *conn)
{
    return mg_get_request_info((const struct mg_connection *)conn)->num_headers;
}

int tphp_http_copy_headers(void *conn, void *pairs, int max)
{
    const struct mg_request_info *ri = mg_get_request_info((const struct mg_connection *)conn);
    struct mg_header *h = (struct mg_header *)pairs;
    int n = ri->num_headers < max ? ri->num_headers : max;
    for (int i = 0; i < n; i++) {
        h[i].name = ri->http_headers[i].name;
        h[i].value = ri->http_headers[i].value;
    }
    return n;
}
