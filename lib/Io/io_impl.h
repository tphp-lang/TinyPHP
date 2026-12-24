#ifndef TPHP_IO_IMPL_H
#define TPHP_IO_IMPL_H

// Io 缓冲流式 IO 桥（doc/modules/Io.md）——唯一 C 岛。
//
// 规范 18 章借出规则：指针只作为局部变量存活，不可存入 TP 对象字段——
// FILE* 句柄以 i64 整数化过桥（Threads 槽表同哲学），C 侧 cast 回使用。

#include <stdint.h>
#include <stdio.h>
#include <string.h>

static FILE *io_fp(int64_t h)
{
    return (FILE *)(intptr_t)h;
}

static int64_t io_fopen(const char *path, const char *mode)
{
    FILE *f = fopen(path, mode);
    return f == NULL ? 0 : (int64_t)(intptr_t)f;
}

static int io_fclose(int64_t h)
{
    return fclose(io_fp(h));
}

static int io_fread(void *buf, int len, int64_t h)
{
    return (int)fread(buf, 1, (size_t)len, io_fp(h));
}

static int io_fwrite(const void *buf, int len, int64_t h)
{
    return (int)fwrite(buf, 1, (size_t)len, io_fp(h));
}

static int io_ferror(int64_t h)
{
    return ferror(io_fp(h));
}

/* stdio 层冲盘（TP\flush 语义：fwrite 后其他进程/打开方能立即读到） */
static int io_fflush(int64_t h)
{
    return fflush(io_fp(h));
}

/* cAlloc 缓冲填充（TP 侧 voidptr 不可索引赋值——spec 18） */
static void io_fill(void *dst, const void *src, int n)
{
    memcpy(dst, src, (size_t)n);
}

#endif /* TPHP_IO_IMPL_H */
