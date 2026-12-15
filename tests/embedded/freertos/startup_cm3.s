/* Cortex-M3 最小启动（mps2-an385 QEMU 参考工程，embedded.md §3.2）：
 * 向量表 + Reset（拷 .data、清 .bss、bl main）——不依赖 CMSIS/ crt0
 * （-nostartfiles 链接，入口即本 Reset_Handler）。 */
    .syntax unified
    .cpu cortex-m3
    .thumb

/* ---- 向量表（QEMU -kernel 加载到 0x0，首项 = 初始栈顶） ---- */
    .section .isr_vector, "a", %progbits
    .align 2
    .globl g_vectors
g_vectors:
    .word _estack                 /* 0: 初始 MSP（链接脚本 = RAM 顶） */
    .word Reset_Handler           /* 1: Reset */
    .word NMI_Handler             /* 2: NMI */
    .word HardFault_Handler       /* 3: HardFault */
    .word MemManage_Handler       /* 4 */
    .word BusFault_Handler        /* 5 */
    .word UsageFault_Handler      /* 6 */
    .word 0                       /* 7-10: 保留 */
    .word 0
    .word 0
    .word 0
    .word SVC_Handler             /* 11: FreeRTOS SVCall（config 宏改名） */
    .word DebugMon_Handler        /* 12 */
    .word 0                       /* 13: 保留 */
    .word PendSV_Handler          /* 14: FreeRTOS PendSV */
    .word SysTick_Handler         /* 15: FreeRTOS SysTick */

/* ---- Reset：数据段拷贝 + bss 清零 → main（不返回） ---- */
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

/* ---- 默认处理（未用向量的弱符号汇聚点） ---- */
    .section .text.Default_Handler, "ax", %progbits
    .thumb_func
Default_Handler:
    b     Default_Handler
    .size Default_Handler, .-Default_Handler

/* ---- 弱符号：未实现的异常 → Default_Handler（FreeRTOS 的三个由 port.c 定义，
 *      弱定义不覆盖它们） ---- */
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
