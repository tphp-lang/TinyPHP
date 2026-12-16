/* 板级裸机启动模板——Cortex-M 形态（MPS2 AN385；bare-metal-rfc.md §4）。
 * 与 vexpress（A9/VBAR）的差异即"换板参数点"之一：
 *   - M 系复位从向量表取 MSP（项0）+ Reset（项1），无 VBAR；
 *   - SVC/PendSV/SysTick 本板无 FreeRTOS——weak 汇 Default（vexpress 版无此三项）。
 * 源自 tests/embedded/freertos/startup_cm3.s 的板级化改写。 */
    .syntax unified
    .cpu cortex-m3
    .thumb

/* ---- 向量表（-kernel 加载于 0x0，首项 = 初始 MSP） ---- */
    .section .isr_vector, "a", %progbits
    .align 2
    .globl g_vectors
g_vectors:
    .word _estack                 /* 0: 初始栈顶（board.ld RAM 区顶） */
    .word Reset_Handler           /* 1: Reset */
    .word NMI_Handler             /* 2 */
    .word HardFault_Handler       /* 3 */
    .word MemManage_Handler       /* 4 */
    .word BusFault_Handler        /* 5 */
    .word UsageFault_Handler      /* 6 */
    .word 0                       /* 7-10: 保留 */
    .word 0
    .word 0
    .word 0
    .word SVC_Handler             /* 11 */
    .word DebugMon_Handler        /* 12 */
    .word 0                       /* 13: 保留 */
    .word PendSV_Handler          /* 14 */
    .word SysTick_Handler         /* 15 */

/* ---- Reset：栈 → data/bss → main（不返回） ----
 * 结构对齐 freertos/startup_cm3.s（跑通版）：.thumb_func 必须紧邻
 * Reset_Handler——GAS 只给其后第一个标签设 thumb 属性；本文件曾多出
 * _start 标签抢走属性 → .word Reset_Handler 存 0x40（无 Thumb 位）→
 * QEMU M 系 boot 取项1 时 T=0 按 ARM 态执行跑飞（实测对照）。 */
    .section .text.Reset_Handler, "ax", %progbits
    .thumb_func
    .globl Reset_Handler
    .type Reset_Handler, %function
Reset_Handler:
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
    .size Reset_Handler, .-Reset_Handler

/* ---- 默认处理（死循环——诊断挂起，非 panic 通道） ---- */
    .section .text.Default_Handler, "ax", %progbits
    .thumb_func
    .globl Default_Handler
    .type Default_Handler, %function
Default_Handler:
    b     Default_Handler
    .size Default_Handler, .-Default_Handler

/* ---- 弱汇聚（无 FreeRTOS：SVC/PendSV/SysTick 同样落 Default） ---- */
    .macro weak_alias name
    .weak \name
    .thumb_set \name, Default_Handler
    .endm

    weak_alias NMI_Handler
    weak_alias HardFault_Handler
    weak_alias MemManage_Handler
    weak_alias BusFault_Handler
    weak_alias UsageFault_Handler
    weak_alias DebugMon_Handler
    weak_alias SVC_Handler
    weak_alias PendSV_Handler
    weak_alias SysTick_Handler
