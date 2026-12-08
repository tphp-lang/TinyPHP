/* tphp_http_options —— 构造 mg_start 所需的 NULL 终止 options 数组（最多 4 对）。
 * 值为 cStr 借用指针：mg_start 解析配置时会复制进内部存储，本数组返回后即可释放。
 * 原始 malloc（不经 cAlloc 统计）：数组生命周期横跨 mg_start 调用，独立管理。 */
#include <stdlib.h>

const char **tphp_http_options(const char *k1, const char *v1,
                               const char *k2, const char *v2,
                               const char *k3, const char *v3,
                               const char *k4, const char *v4)
{
    const char **o = (const char **)malloc(9 * sizeof(char *));
    if (o == NULL) {
        return NULL;
    }
    o[0] = k1; o[1] = v1; o[2] = k2; o[3] = v2;
    o[4] = k3; o[5] = v3; o[6] = k4; o[7] = v4;
    o[8] = NULL;
    return o;
}

void tphp_http_options_free(const char **o)
{
    free((void *)o);
}
