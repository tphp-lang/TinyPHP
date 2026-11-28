/*
 * TinyPHP 运行时总入口。
 *
 * 生成的 C 代码只 #include "prelude.h"，其余运行时头文件由此按序引入。
 * 全部实现为 static inline / static 函数，零链接依赖（C99 + 语句表达式扩展）。
 */
#ifndef TPHP_PRELUDE_H
#define TPHP_PRELUDE_H

#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <stdbool.h>
#include <stdint.h>
#include <math.h>

#include "tphp_string.h"
#include "tphp_object.h"
#include "tphp_callable.h"
#include "tphp_array.h"
#include "tphp_builtin.h"

/*
 * 可空基本类型的 tag 结构（规范 14/17 章：值类型的 ?T = { ok, v } 内联标签）。
 * 引用类型的 ?T 是同一指针（null = NULL），无需结构。
 * ok=false 表示 null；读取 .v 前必须经编译期判空收窄（阶段 6）。
 */
typedef struct { bool ok; int8_t v; } tphp_opt_int8_t;
typedef struct { bool ok; int16_t v; } tphp_opt_int16_t;
typedef struct { bool ok; int32_t v; } tphp_opt_int32_t;
typedef struct { bool ok; int64_t v; } tphp_opt_int64_t;
typedef struct { bool ok; uint8_t v; } tphp_opt_uint8_t;
typedef struct { bool ok; uint16_t v; } tphp_opt_uint16_t;
typedef struct { bool ok; uint32_t v; } tphp_opt_uint32_t;
typedef struct { bool ok; uint64_t v; } tphp_opt_uint64_t;
typedef struct { bool ok; float v; } tphp_opt_float;
typedef struct { bool ok; double v; } tphp_opt_double;
typedef struct { bool ok; bool v; } tphp_opt_bool;
typedef struct { bool ok; String v; } tphp_opt_String;

/* (T) 整型转换的溢出检查（规范 16 章：超范围 panic，不静默截断）。 */
static int8_t tphp_cast_i8(int64_t v)
{
    if (v < INT8_MIN || v > INT8_MAX) {
        tphp_panic("cast overflow: 值超出 i8 范围");
    }
    return (int8_t)v;
}
static int16_t tphp_cast_i16(int64_t v)
{
    if (v < INT16_MIN || v > INT16_MAX) {
        tphp_panic("cast overflow: 值超出 i16 范围");
    }
    return (int16_t)v;
}
static int32_t tphp_cast_i32(int64_t v)
{
    if (v < INT32_MIN || v > INT32_MAX) {
        tphp_panic("cast overflow: 值超出 i32 范围");
    }
    return (int32_t)v;
}
static int64_t tphp_cast_i64(int64_t v)
{
    return v;
}
static uint8_t tphp_cast_u8(int64_t v)
{
    if (v < 0 || v > UINT8_MAX) {
        tphp_panic("cast overflow: 值超出 u8 范围");
    }
    return (uint8_t)v;
}
static uint16_t tphp_cast_u16(int64_t v)
{
    if (v < 0 || v > UINT16_MAX) {
        tphp_panic("cast overflow: 值超出 u16 范围");
    }
    return (uint16_t)v;
}
static uint32_t tphp_cast_u32(int64_t v)
{
    if (v < 0 || v > UINT32_MAX) {
        tphp_panic("cast overflow: 值超出 u32 范围");
    }
    return (uint32_t)v;
}
static uint64_t tphp_cast_u64(int64_t v)
{
    if (v < 0) {
        tphp_panic("cast overflow: 负值不能转换为 u64");
    }
    return (uint64_t)v;
}
/* 浮点 → 整型：向零截断后做范围检查。 */
static int64_t tphp_cast_ifromf(double v, int64_t lo, int64_t hi)
{
    if (v != v || v <= (double)lo - 1.0 || v >= (double)hi + 1.0) {
        tphp_panic("cast overflow: 浮点值超出范围");
    }
    if (v >= 0) {
        int64_t t = (int64_t)v;
        if (t > hi) tphp_panic("cast overflow: 浮点值超出范围");
        return t;
    }
    int64_t t = (int64_t)v;
    if (t < lo) tphp_panic("cast overflow: 浮点值超出范围");
    return t;
}

#endif /* TPHP_PRELUDE_H */
