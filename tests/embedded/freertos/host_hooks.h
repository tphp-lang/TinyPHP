/* FreeRTOS 宿主注入宏（doc/ops/embedded.md §3.2 速查示例的落地）——
 * 经 `--cflag -include` 注入 TPHP 生成 C（与 M1 分配器注入轨道同模式）。
 * 实现见 main.c；TPHP 分配合同：零初始化、释放与分配同源（M1 §2.1）。 */
#ifndef TPHP_FREERTOS_HOST_HOOKS_H
#define TPHP_FREERTOS_HOST_HOOKS_H

#include "FreeRTOS.h"
#include "task.h"

/* ---- 分配：heap_4（pvPortMalloc 不清零 → 外包零初始化；16 字节块头存用户
 *      大小，供 TPHP_REALLOC 拷旧数据——数组扩容语义依赖） ---- */
void *tp_host_alloc(unsigned long n);
void tp_host_free(void *p);
void *tp_host_realloc(void *p, unsigned long n);

#define TPHP_ALLOC(n)        tp_host_alloc((unsigned long)(n))
#define TPHP_REALLOC(p, n)   tp_host_realloc((p), (unsigned long)(n))
#define TPHP_FREE(p)         tp_host_free((p))

/* ---- 单进入变体（§2.3）：tp 任务内运行，宿主保证串行 ---- */
#define TPHP_NO_TLS 1

/* ---- 输出 / panic / 睡眠（main.c：UART0 轮询 + 任务级处理） ---- */
void tp_host_puts(int fd, const char *p, int n);
void tp_host_panic(const char *msg);
void tp_host_sleep_ms(long long ms);

#define TPHP_PUTS(fd, p, n)      tp_host_puts((fd), (p), (n))
#define TPHP_PANIC_HANDLER(msg)  tp_host_panic(msg)
#define TPHP_SLEEP_MS(ms)        tp_host_sleep_ms(ms)

#endif /* TPHP_FREERTOS_HOST_HOOKS_H */
