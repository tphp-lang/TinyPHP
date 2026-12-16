/* FreeRTOS POSIX 本机轨道宿主（bare-metal-rfc.md / embedded.md §3.3
 * 本机进程级——无 QEMU 的最快反馈层）。
 * 与 mps2 QEMU 版（main.c）的差异：宿主 hosted 编译——tphp_app 走普通
 * prelude（pthread TLS + calloc + printf 全可用，零注入）；任务完成即
 * exit(0)（本机一次性语义，QEMU 板级形态才是停机死循环）。 */
#include "FreeRTOS.h"
#include "task.h"
#include <stdio.h>
#include <stdlib.h>

extern void tphp_main(void);

static void tphp_task(void *arg)
{
    (void)arg;
    tphp_main();
    fflush(stdout);
    exit(0); /* 输出断言所需串后即退（调度器不返回——本机轨道语义） */
}

int main(void)
{
    xTaskCreate(tphp_task, "tphp", 1024, NULL, 2, NULL);
    vTaskStartScheduler();
    fprintf(stderr, "FreeRTOS scheduler returned unexpectedly\n");
    return 1;
}
