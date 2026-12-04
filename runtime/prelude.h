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

/* ?int 包装助手：v < 0 视为「无值」（indexOf/findIndex 等 -1 约定 → null） */
static tphp_opt_int32_t tphp_opt_i32(int32_t v)
{
    tphp_opt_int32_t r;
    if (v < 0) {
        r.ok = false;
        r.v = 0;
    } else {
        r.ok = true;
        r.v = v;
    }
    return r;
}

/* ?String tag 的堆串计数（值型可空：计数挂 v 的 slot 头；ok=false 无串免计） */
static void tphp_opt_str_ref(tphp_opt_String v)
{
    if (v.ok) {
        tphp_str_ref(v.v);
    }
}

static void tphp_opt_str_unref(tphp_opt_String v)
{
    if (v.ok) {
        tphp_str_unref(v.v);
    }
}

/* (T) 整型转换的溢出检查（规范 16 章：超范围 panic，不静默截断）。 */
static int8_t tphp_cast_i8(int64_t v)
{
    if (v < INT8_MIN || v > INT8_MAX) {
        tphp_panic("cast overflow: value out of i8 range");
    }
    return (int8_t)v;
}
static int16_t tphp_cast_i16(int64_t v)
{
    if (v < INT16_MIN || v > INT16_MAX) {
        tphp_panic("cast overflow: value out of i16 range");
    }
    return (int16_t)v;
}
static int32_t tphp_cast_i32(int64_t v)
{
    if (v < INT32_MIN || v > INT32_MAX) {
        tphp_panic("cast overflow: value out of i32 range");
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
        tphp_panic("cast overflow: value out of u8 range");
    }
    return (uint8_t)v;
}
static uint16_t tphp_cast_u16(int64_t v)
{
    if (v < 0 || v > UINT16_MAX) {
        tphp_panic("cast overflow: value out of u16 range");
    }
    return (uint16_t)v;
}
static uint32_t tphp_cast_u32(int64_t v)
{
    if (v < 0 || v > UINT32_MAX) {
        tphp_panic("cast overflow: value out of u32 range");
    }
    return (uint32_t)v;
}
static uint64_t tphp_cast_u64(int64_t v)
{
    if (v < 0) {
        tphp_panic("cast overflow: negative value cannot convert to u64");
    }
    return (uint64_t)v;
}
/* 浮点 → 整型：向零截断后做范围检查。 */
static int64_t tphp_cast_ifromf(double v, int64_t lo, int64_t hi)
{
    if (v != v || v <= (double)lo - 1.0 || v >= (double)hi + 1.0) {
        tphp_panic("cast overflow: float value out of range");
    }
    if (v >= 0) {
        int64_t t = (int64_t)v;
        if (t > hi) tphp_panic("cast overflow: float value out of range");
        return t;
    }
    int64_t t = (int64_t)v;
    if (t < lo) tphp_panic("cast overflow: float value out of range");
    return t;
}

/*
 * ++/-- 与复合赋值的整型溢出检查（规范 16 章：溢出 panic，不静默回绕）。
 * 仅 i64/u64 需要——更窄的类型先拓宽到 64 位计算再做目标类型范围检查，无溢出可能。
 */
static int64_t tphp_add_i64(int64_t a, int64_t b)
{
    if ((b > 0 && a > INT64_MAX - b) || (b < 0 && a < INT64_MIN - b)) {
        tphp_panic("integer overflow: value out of i64 range");
    }
    return a + b;
}
static int64_t tphp_sub_i64(int64_t a, int64_t b)
{
    if ((b > 0 && a < INT64_MIN + b) || (b < 0 && a > INT64_MAX + b)) {
        tphp_panic("integer overflow: value out of i64 range");
    }
    return a - b;
}
static int64_t tphp_mul_i64(int64_t a, int64_t b)
{
    if (a == 0 || b == 0) {
        return 0;
    }
    if (b == -1) {
        if (a == INT64_MIN) tphp_panic("integer overflow: value out of i64 range");
        return -a;
    }
    if (a > 0) {
        if (b > 0 ? a > INT64_MAX / b : b < INT64_MIN / a) {
            tphp_panic("integer overflow: value out of i64 range");
        }
    } else {
        if (b > 0 ? a < INT64_MIN / b : b < INT64_MAX / a) {
            tphp_panic("integer overflow: value out of i64 range");
        }
    }
    return a * b;
}
static uint64_t tphp_add_u64(uint64_t a, uint64_t b)
{
    if (a > UINT64_MAX - b) {
        tphp_panic("integer overflow: value out of u64 range");
    }
    return a + b;
}
static uint64_t tphp_sub_u64(uint64_t a, uint64_t b)
{
    if (a < b) {
        tphp_panic("integer overflow: value out of u64 range");
    }
    return a - b;
}
static uint64_t tphp_mul_u64(uint64_t a, uint64_t b)
{
    if (b != 0 && a > UINT64_MAX / b) {
        tphp_panic("integer overflow: value out of u64 range");
    }
    return a * b;
}

#endif /* TPHP_PRELUDE_H */
