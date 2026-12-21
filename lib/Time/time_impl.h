/*
 * Time 库最小桥接（lib/Time/c.tp #include 进生成代码；static 免符号冲突，
 * 与 Sleep/sleep_impl.h 同一哲学）。
 *
 * 为什么只有这一个函数：C 标准 time() 两平台同名，但 time_t 宽度随
 * 平台/编译选项变（win32 可为 32 位），extern 直接按 i64 接是 ABI 风险；
 * 本包装在 C 侧收窄为 long long，.tp 只见 i64。
 *
 * P0 分辨率：秒（* 1000 进毫秒）——文档明示；高精度
 * （clock_gettime / QueryPerformanceCounter 不同名）列 P1。
 */
#ifndef TIME_IMPL_H
#define TIME_IMPL_H

#include <time.h>

static long long time_now_ms(void)
{
    return (long long)time(NULL) * 1000LL;
}

#endif /* TIME_IMPL_H */
