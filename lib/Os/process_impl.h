/*
 * Os\Process 平台桥接（lib/Os/Process.tp #include 进生成代码；static 免符号
 * 冲突，单头文件风格与 Sleep/sleep_impl.h、runtime static-inline 同一哲学）。
 *
 * 两处平台差异收敛于此，.tp 侧零分支：
 *  - 退出码：Windows _pclose 直接返回 exit code；POSIX pclose 返回 wait
 *    status（exit code 在高 8 位），且语言无位运算——由 C 侧 (rc>>8)&0xff
 *    提取（信号终止等 >255 情形按 shell 语义截断为低 8 位）；pclose 自身
 *    失败（-1）原样保留。
 *  - 顺序序号：clock()（time.h，两平台同名）毫秒级 CPU 时间、单线程顺序
 *    调用单调递增——临时文件名后缀免碰撞（TPHP 无模块级可变状态）。
 */
#ifndef OSPROC_IMPL_H
#define OSPROC_IMPL_H

#include <stdio.h>
#include <time.h>

static long long osproc_seq(void)
{
    return (long long)clock();
}

static int osproc_exit_code(int rc)
{
#if defined(_WIN32)
    return rc;
#else
    if (rc == -1) {
        return -1; /* popen/pclose 自身失败（fork/资源） */
    }
    return (rc >> 8) & 0xff;
#endif
}

#endif /* OSPROC_IMPL_H */
