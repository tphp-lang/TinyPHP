/* 板级裸机最小启动模板（M3c，bare-metal-rfc.md §4 启动约定）——
 * 自 tests/embedded/freertos/startup_cm3.s 提炼为板级无关形态：
 * 设栈 → VBAR 挂向量表 → 拷 .data → 清 .bss → main → 停机。
 * 目标验证：QEMU vexpress-a9（与 E 轨道同板，仅换启动/输出路径——
 * 本板无 rdimon crt0，-nostartfiles/-nostdlib 自含入口 _start）。
 * 板级参数点：栈顶来自 board.ld 的 _estack；异常向量全指 Default 死循环
 * （panic 走 TPHP_PANIC_HANDLER 不经异常路径）。 */
    .syntax unified
    .arm

/* ---- 异常向量表（A9：VBAR 指向；8 项） ---- */
    .section .isr_vector, "a", %progbits
    .align 4
    .globl g_vectors
g_vectors:
    b     Reset_Handler             /* 0: 复位 */
    b     Default_Handler           /* 1: 未定义指令 */
    b     Default_Handler           /* 2: SVC */
    b     Default_Handler           /* 3: 取指中止 */
    b     Default_Handler           /* 4: 数据中止 */
    b     Default_Handler           /* 5: 保留 */
    b     Default_Handler           /* 6: IRQ */
    b     Default_Handler           /* 7: FIQ */

/* ---- Reset：栈 → VBAR → data/bss → main（不返回） ---- */
    .section .text.Reset_Handler, "ax", %progbits
    .globl _start
    .globl Reset_Handler
    .type _start, %function
_start:
Reset_Handler:
    ldr   sp, =_estack              /* 栈顶 = board.ld RAM 区顶（板级参数） */
    ldr   r0, =g_vectors
    mcr   p15, 0, r0, c12, c0, 0    /* VBAR = 向量表（A9 CP15） */
    /* 拷 .data（单区 RAM 下 LMA==VMA，循环即止——保留通用性） */
    ldr   r0, =_sdata
    ldr   r1, =_edata
    ldr   r2, =_sidata
    b     2f
1:
    ldrb  r3, [r2], #1
    strb  r3, [r0], #1
2:
    cmp   r0, r1
    bcc   1b
    /* 清 .bss */
    ldr   r0, =_sbss
    ldr   r1, =_ebss
    b     4f
3:
    movs  r3, #0
    strb  r3, [r0], #1
4:
    cmp   r0, r1
    bcc   3b
    bl    main
5:
    b     5b                      /* main 不应返回；返回则停在此 */
    .size _start, .-_start

/* ---- 默认异常处理（死循环——诊断挂起，非 panic 通道） ---- */
    .section .text.Default_Handler, "ax", %progbits
    .thumb_func                    /* 兼容 thumb 混链；ARM 态入口同样可达 */
    .globl Default_Handler
    .type Default_Handler, %function
Default_Handler:
    b     Default_Handler
    .size Default_Handler, .-Default_Handler
