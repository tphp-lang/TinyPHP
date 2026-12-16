/* 板级链接脚本——MPS2 AN385（bare-metal-rfc.md §4 换板参数点之二）。
 * 与 vexpress 版的差异仅 MEMORY 区（QEMU info mtree 实测）：
 *   - ssram1 0x00000000 4M：-kernel ELF 按 paddr 加载，代码+数据单区；
 *   - （ssram23 0x20000000 4M 备用——本模板单区即够，栈顶 = ssram1 顶）
 * 移植要点：改 ORIGIN/LENGTH 即换板；段结构（含池独立段 end 符号）保持。 */

MEMORY
{
    RAM (rwx) : ORIGIN = 0x00000000, LENGTH = 4M
}

_estack = ORIGIN(RAM) + LENGTH(RAM);

/* 不写 ENTRY(_start)：M 系下显式 ENTRY 会让 e_entry 带 Thumb 位（0x41），
 * QEMU -kernel 据此 boot 后 XPSR.T=0（ARM 态）执行 Thumb 字节跑飞（实测）；
 * 不写时 ld 取 .text 起始（0x40，无位）——FreeRTOS 跑通版同形态。 */

SECTIONS
{
    .isr_vector :
    {
        KEEP(*(.isr_vector))
    } > RAM

    .text :
    {
        *(.text*)
        *(.rodata*)
        . = ALIGN(4);
    } > RAM

    .ARM.exidx :
    {
        *(.ARM.exidx*)
        *(.ARM.extab*)
    } > RAM

    _sidata = LOADADDR(.data);

    .data :
    {
        . = ALIGN(4);
        _sdata = .;
        *(.data*)
        . = ALIGN(4);
        _edata = .;
    } > RAM AT > RAM

    .bss :
    {
        . = ALIGN(4);
        _sbss = .;
        *(.bss*)
        *(COMMON)
        . = ALIGN(4);
        _ebss = .;
    } > RAM

    /* 分配器静态池独立段（tphp_pool_heap 的 section("TPHP_HEAP")） */
    TPHP_HEAP :
    {
        . = ALIGN(16);
        *(TPHP_HEAP)
        . = ALIGN(16);
    } > RAM

    /* newlib sbrk（libnosys）堆起点约定——end 须指向全部 RAM 段之后 */
    end = .;

    /DISCARD/ :
    {
        *(.comment)
        *(.note*)
    }
}
