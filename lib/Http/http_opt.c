/* tphp_http_options —— 构造 mg_start 所需的 NULL 终止 options 数组（最多 8 对）。
 * key 为 NULL 的对跳过（可选项按需省略）；值为 cStr 借用指针：mg_start 解析配置时
 * 会复制进内部存储，本数组返回后即可释放。原始 malloc（不经 cAlloc 统计）。 */
#include <stdlib.h>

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
        if (pairs[i] != NULL) {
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
