/*
 * Sleep 库平台桥接（lib/Sleep/sleep.tp 经 extern C_tphp_sleep_ms 调用）。
 * 平台睡眠 API 无交集（Windows Sleep / POSIX nanosleep），按目标平台条件编译——
 * TPHP 层零条件代码；这是本库的唯一 C payload（睡眠必须进 OS，无法纯 TPHP）。
 * Windows 手工声明 kernel32!Sleep，免把整个 windows.h 拉进编译（TCC 代价高）；
 * 与 windows.h 同时可见时为兼容重复声明（DWORD=unsigned long）。
 * POSIX 侧 nanosleep 被 EINTR 打断时续睡剩余时间。
 */
#include "sleep_opt.h"

#if defined(_WIN32)
#if defined(_WIN64)
void Sleep(unsigned long ms); /* x64：唯一调用约定，无需 stdcall 标注 */
#else
void __stdcall Sleep(unsigned long ms);
#endif
void tphp_sleep_ms(long long ms)
{
    if (ms > 0) {
        Sleep((unsigned long)ms);
    }
}
#else
#include <time.h>
#include <errno.h>
void tphp_sleep_ms(long long ms)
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
