/* 裸机宿主入口——MPS2 AN385 板（与生成 C、startup_cm3.s 一并编译）。
 * 板目录自含四件（启动/链接/UART/入口）：换板 = 拷目录改参数（RFC §4）。 */

#include "board_uart.h" /* 有 include guard——已注入时幂等 */

extern void tphp_main(void);

int main(void)
{
    tphp_main();
    return 0; /* 正常返回 → startup 停机循环 */
}
