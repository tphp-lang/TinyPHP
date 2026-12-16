/* 板级输出/panic 注入头——MPS2 AN385 的 CMSDK UART0（换板参数点之三：
 * 按目标板 UART 寄存器图改写，TPHP_PUTS 钩子接口不变）。
 * 与 vexpress（PL011）的寄存器差异：
 *   - CMSDK：CTRL@0x08 必开 TXEN 否则 DATA 写被硬件丢弃（实测踩坑）；
 *   - STATE@0x04 的 TXFULL 是 bit1（PL011 才是 bit5）。
 * 经 `--cflag -include` 前置于生成 C 与宿主源（与 vexpress 版同模式）。 */
#ifndef TPHP_BOARD_UART_H
#define TPHP_BOARD_UART_H

#define BOARD_UART_BASE 0x40004000u /* MPS2 AN385 CMSDK UART0（QEMU -nographic 接 stdio） */

static void board_puts(int fd, const char *p, int n)
{
    (void)fd;
    volatile unsigned *u = (volatile unsigned *)BOARD_UART_BASE;
    /* CTRL@0x08（word[2]）：TXEN|RXEN——不初始化则 DATA 写丢弃（首调一次） */
    static int inited = 0;
    if (!inited) {
        u[2] = 0x3u;
        inited = 1;
    }
    /* STATE@0x04（word[1]）bit1 = TXFULL；DATA@0x00 写即发 */
    for (int i = 0; i < n; i++) {
        while (u[1] & (1u << 1)) {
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
