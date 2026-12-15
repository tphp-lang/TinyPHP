/* 裸机宿主入口（M3c，RFC §4 交付形态 A：--no-main 生成 C + 宿主 main 拉起）。
 * 与生成 C、startup_vexpress.s 一并编译；注入宏经 -include board_uart.h
 * 对全部翻译单元生效（单编译命令多源，与 FreeRTOS build.sh 同模式）。 */

#include "board_uart.h" /* 有 include guard——已注入时幂等 */

extern void tphp_main(void);

int main(void)
{
    tphp_main();
    return 0; /* 正常返回 → startup 停机循环 */
}
