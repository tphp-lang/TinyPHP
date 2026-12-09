/*
 * Sleep 库平台桥接（lib/Sleep.tp #include 进生成代码；static 免符号冲突，
 * 单头文件风格与 runtime static-inline 同一哲学）。
 * Windows 手工声明 kernel32!Sleep，免把整个 windows.h 拉进编译（TCC 代价高）；
 * 与 windows.h 同时可见时为兼容重复声明（DWORD=unsigned long）。
 * POSIX 侧 nanosleep 被 EINTR 打断时续睡剩余时间。
 */
#ifndef TPHP_SLEEP_IMPL_H
#define TPHP_SLEEP_IMPL_H

#if defined(_WIN32)
#if defined(_WIN64)
void Sleep(unsigned long ms); /* x64：唯一调用约定，无需 stdcall 标注 */
#else
void __stdcall Sleep(unsigned long ms);
#endif
static void tphp_sleep_ms(long long ms)
{
    if (ms > 0) {
        Sleep((unsigned long)ms);
    }
}
#else
#include <time.h>
#include <errno.h>
static void tphp_sleep_ms(long long ms)
{
    if (ms <= 0) {
        return;
    }
    struct timespec req;
    req.tv_sec = (time_t)(ms / 1000);
    req.tv_nsec = (long)((ms % 1000) * 1000000);
    while (nanosleep(&req, &req) == -1 && errno == EINTR) {
    }
}
#endif

#endif /* TPHP_SLEEP_IMPL_H */
