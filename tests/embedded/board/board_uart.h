/* 板级输出/panic 注入头（M3c，bare-metal-rfc.md §4 输出约定三选一之
 * UART 量产形态；QEMU vexpress PL011 实例）——经 `--cflag -include` 前置
 * 于生成 C 与宿主源（与 FreeRTOS host_hooks.h 同模式，M1 注入轨道同款）。
 *
 * 换板/换输出路径的参数点：
 *   - UART 基址（BOARD_UART_BASE）——按目标板 UART 寄存器图；
 *   - RTT 形态：board_puts 换 SEGGER_RTT_WriteString（同一 TPHP_PUTS 钩子，
 *     SEGGER RTT 库源码由宿主工程引入——本模板不含第三方库）；
 *   - semihosting 形态：E 轨道默认（rdimon _write），无需本头。
 * 分配器不注入——用 M3a 默认分级池（tphp_pool.h），本形态即其裸机验证。 */
#ifndef TPHP_BOARD_UART_H
#define TPHP_BOARD_UART_H

#define BOARD_UART_BASE 0x10009000u /* vexpress UART0（QEMU -nographic 接 stdio） */

static void board_puts(int fd, const char *p, int n)
{
    (void)fd;
    volatile unsigned *u = (volatile unsigned *)BOARD_UART_BASE;
    /* PL011：FR@0x18（word[6]）bit5 = TXFULL；DR@0x00 写即发 */
    for (int i = 0; i < n; i++) {
        while (u[6] & (1u << 5)) {
        }
        u[0] = (unsigned char)p[i];
    }
}

static void board_panic(const char *msg)
{
    /* panic 通道（M1 §2.2：宿主接管，不得返回——违约进兜底死循环） */
    const char *prefix = "panic: ";
    for (const char *s = prefix; *s; s++) {
        board_puts(2, s, 1);
    }
    for (const char *s = msg; *s; s++) {
        board_puts(2, s, 1);
    }
    board_puts(2, "\n", 1);
    for (;;) {
    }
}

#define TPHP_PUTS(fd, p, n)     board_puts((fd), (p), (n))
#define TPHP_PANIC_HANDLER(msg) board_panic((msg))
#define TPHP_NO_TLS 1           /* 单进入变体（RFC §4 / embedded.md §2.3） */

#endif /* TPHP_BOARD_UART_H */
