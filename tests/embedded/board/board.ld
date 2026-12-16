/* 板级链接脚本模板（M3c，bare-metal-rfc.md §4 链接约定）——
 * QEMU vexpress-a9 实测布局（embedded.md §3.1 记录 5：RAM 自 0x60000000，
 * 与实板 0x80000000 不同——板级参数一律进本脚本，不硬编码编译旗标）。
 *   - 单区 RAM（-kernel ELF 按 paddr 加载于 0x60000000）；
 *   - 栈顶 = RAM 区顶（_estack，startup_vexpress.s 使用）；
 *   - TPHP_HEAP：M3a 分配器静态池独立段（RFC §4 堆池段约定——池大小 =
 *     段长度，与普通 .bss 隔离便于板级内存图审视）。
 * 移植要点：改 ORIGIN/LENGTH 即换板（按目标板内存图 / QEMU info mtree）。 */

MEMORY
{
    RAM (rwx) : ORIGIN = 0x60000000, LENGTH = 16M
}

_estack = ORIGIN(RAM) + LENGTH(RAM);

ENTRY(_start)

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

    /* newlib sbrk（libnosys）堆起点约定——end 须指向全部 RAM 段之后
     * （缺则 undefined reference to `end`，实测链接失败） */
    end = .;

    /DISCARD/ :
    {
        *(.comment)
        *(.note*)
    }
}
