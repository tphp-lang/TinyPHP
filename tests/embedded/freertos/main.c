/* FreeRTOS + TinyPHP 参考宿主（doc/ops/embedded.md §3.2）——
 * mps2-an385（QEMU）：UART0 输出、heap_4 注入四宏、tp 任务拉起 tphp_main()。
 *
 * 形态：交付形态 A（--no-main 只出 C，宿主拉起）。一次性任务跑完不清理
 * （--no-main 无退出链注册——长驻宿主如需统计/回收，见 embedded.md §3.2）。 */
#include "FreeRTOS.h"
#include "task.h"
#include <string.h>
#include "host_hooks.h"

/* 生成 C（tphp --no-main --emit-c）的用户入口 */
extern void tphp_main(void);

/* ---- UART0（MPS2 AN385 的 CMSDK APB UART @ 0x40004000；QEMU -nographic → stdio）
 *      CMSDK 语义：CTRL.TXEN 未开时 DATA 写被丢弃（实测 0 输出的根因）；
 *      STATE.TXFULL = bit1（PL011 才是 bit5）。 ---- */
#define TP_UART_DATA  (*(volatile unsigned int *)0x40004000u)
#define TP_UART_STATE (*(volatile unsigned int *)0x40004004u)
#define TP_UART_CTRL  (*(volatile unsigned int *)0x40004008u) /* CMSDK：CTRL @0x08（0x10 是错误布局，实测写不进） */
#define TP_UART_TXEN  (1u << 0)
#define TP_UART_RXEN  (1u << 1)
#define TP_UART_TXFULL (1u << 1) /* STATE.bit1：发送缓冲满 */

static void tp_uart_init(void)
{
    TP_UART_CTRL = TP_UART_TXEN | TP_UART_RXEN;
}

void tp_host_puts(int fd, const char *p, int n)
{
    (void)fd;
    for (int i = 0; i < n; i++) {
        while (TP_UART_STATE & TP_UART_TXFULL) {
        }
        TP_UART_DATA = (unsigned int)(unsigned char)p[i];
    }
}

void tp_host_panic(const char *msg)
{
    tp_host_puts(2, "panic: ", 7);
    tp_host_puts(2, msg, (int)strlen(msg));
    tp_host_puts(2, "\n", 1);
    /* 任务上下文 panic：停调度挂起自己（§2.2 handler 不得返回的宿主语义） */
    vTaskSuspend(NULL);
    for (;;) {
    }
}

void tp_host_sleep_ms(long long ms)
{
    if (ms > 0) {
        vTaskDelay((TickType_t)((ms * (long long)configTICK_RATE_HZ) / 1000));
    }
}

/* ---- 分配器（M1 合同：零初始化 + 同源释放；块头供 realloc 拷旧数据） ---- */
#define TP_HDR 16u

void *tp_host_alloc(unsigned long n)
{
    n = (n + 15u) & ~15u;
    if (n == 0) {
        n = 16;
    }
    unsigned char *b = (unsigned char *)pvPortMalloc(TP_HDR + n);
    if (b == NULL) {
        tp_host_panic("out of memory: FreeRTOS heap exhausted");
        return NULL;
    }
    *(unsigned long *)b = (unsigned long)n; /* 块头：用户大小（realloc 用） */
    memset(b + TP_HDR, 0, (size_t)n);       /* 零初始化契约 */
    return b + TP_HDR;
}

void tp_host_free(void *p)
{
    if (p != NULL) {
        vPortFree((unsigned char *)p - TP_HDR);
    }
}

void *tp_host_realloc(void *p, unsigned long n)
{
    if (p == NULL) {
        return tp_host_alloc(n);
    }
    unsigned long old = *(unsigned long *)((unsigned char *)p - TP_HDR);
    void *q = tp_host_alloc(n);
    memcpy(q, p, old < n ? (size_t)old : (size_t)n);
    tp_host_free(p);
    return q;
}

/* ---- tp 任务：拉起用户入口 ---- */
static void tphp_task(void *arg)
{
    (void)arg;
    tphp_main();
    /* 一次性任务：跑完保留（输出稳定可见），不重复执行 */
    for (;;) {
        vTaskDelay(portMAX_DELAY);
    }
}

int main(void)
{
    tp_uart_init(); /* CMSDK UART：不开 TXEN 则 DATA 写被硬件丢弃 */
    /* 栈 1024 words（4KB）：覆盖 fib 级递归 + runtime 帧；heap_4 64KB 共用 */
    xTaskCreate(tphp_task, "tphp", 1024, NULL, 2, NULL);
    vTaskStartScheduler();
    /* 不应到达（调度器不返回） */
    for (;;) {
    }
}
