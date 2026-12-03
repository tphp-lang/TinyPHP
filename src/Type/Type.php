<?php

declare(strict_types=1);

namespace Tphp\Type;

/**
 * 编译期类型编码（u32 编码设计）。
 *
 * 一个类型就是一个 int：低段是类型索引，索引的具体信息（种类、
 * C 类型名、数组/函数/可空的组成）全部由 Table 统一持有——这是整个编译器
 * 关于"类型是什么"的唯一事实来源，不设第二处平行定义。
 *
 * 一等类型（规范 05 章）：i8~u64、f32/f64、bool、string、void、null；
 * int 是 i32 的别名、float 是 f32 的别名（同一类型码）。
 */
final class Type
{
    /** 未解析 / 无效 */
    public const NONE = 0;

    // 内置类型的固定索引
    public const I_VOID = 1;
    public const I_BOOL = 2;
    public const I_STRING = 3;    // String 值类型（SSO）
    public const I_NULL = 4;      // null 字面量的类型，只能赋给 ?T
    public const I_I8 = 5;
    public const I_I16 = 6;
    public const I_I32 = 7;       // 语言名 int
    public const I_I64 = 8;
    public const I_U8 = 9;
    public const I_U16 = 10;
    public const I_U32 = 11;
    public const I_U64 = 12;
    public const I_F32 = 13;      // 语言名 float
    public const I_F64 = 14;
    public const I_ARRAY = 15;    // 裸数组（空数组字面量的过渡类型；T[] 实例码由 Table 分配）
    public const I_VOIDPTR = 16;  // voidptr：C void * 不透明句柄（规范 18 章）
    public const I_CHANDLE = 17;  // C_ 前缀结构体句柄（与 voidptr 同表示；规范 18 章）

    /** int / float 别名 = 同一类型码（规范 05 章） */
    public const I_INT = self::I_I32;
    public const I_FLOAT = self::I_F32;

    /** 类/接口类型索引从这里开始分配（16-31 留给新增内置类型） */
    public const I_CLASS_BASE = 32;

    /** 派生类型实例（T[] / fn(...): R / ?T）索引从这里开始分配 */
    public const I_DERIVED_BASE = 256;

    /** 整型族（I_I32 的规范显示名是 int）。 */
    public const INT_TYPES = [
        self::I_I8 => 'i8',
        self::I_I16 => 'i16',
        self::I_I32 => 'int',
        self::I_I64 => 'i64',
        self::I_U8 => 'u8',
        self::I_U16 => 'u16',
        self::I_U32 => 'u32',
        self::I_U64 => 'u64',
    ];

    /** 浮点族（I_F32 的规范显示名是 float）。 */
    public const FLOAT_TYPES = [
        self::I_F32 => 'float',
        self::I_F64 => 'f64',
    ];

    /** 同一类型码的第二个名字：显式写 i32/f32 与别名 int/float 等价。 */
    public const ALIAS_NAMES = [
        'i32' => self::I_I32,
        'f32' => self::I_F32,
    ];

    /** 代码 → 规范显示名（displayName 的单一来源）。 */
    public const BUILTIN_NAMES = [
        self::I_VOID => 'void',
        self::I_BOOL => 'bool',
        self::I_STRING => 'string',
        self::I_NULL => 'null',
        self::I_ARRAY => 'array',
        self::I_VOIDPTR => 'voidptr',
        self::I_CHANDLE => 'C_*',   // C_ 结构体句柄族（C_FILE 等，与 voidptr 同表示）
    ] + self::INT_TYPES + self::FLOAT_TYPES;

    /** 命名空间分隔符内联进 C 符号：Lib\Calc → Lib_Calc。 */
    public static function mangleName(string $name): string
    {
        return str_replace('\\', '_', $name);
    }
}
