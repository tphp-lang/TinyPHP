/*
 * Sleep 库平台桥接（lib/Sleep.tp #include 进生成代码；static 免符号冲突，
 * 单头文件风格与 runtime static-inline 同一哲学）。
 * Windows 手工声明 kernel32!Sleep，免把整个 windows.h 拉进编译（TCC 代价高）；
 * 与 windows.h 同时可见时为兼容重复声明（DWORD=unsigned long）。
 * POSIX 侧 nanosleep 被 EINTR 打断时续睡剩余时间。
 */
#ifndef SLEEP_IMPL_H
#define SLEEP_IMPL_H

#if defined(_WIN32)
#if defined(_WIN64)
void Sleep(unsigned long ms); /* x64：唯一调用约定，无需 stdcall 标注 */
#else
void __stdcall Sleep(unsigned long ms);
#endif
static void sleep_ms(long long ms)
{
    if (ms > 0) {
        Sleep((unsigned long)ms);
    }
}
#elif defined(TPHP_FREESTANDING)
/* freestanding（M2 §3.1）：无 POSIX 时基——newlib 的 nanosleep 声明受
 * 可见性宏约束（GCC 14 隐式声明即错误）。默认空实现，宿主 -D TPHP_SLEEP_MS
 * 注入（RTOS vTaskDelay / 忙等时基）。 */
#ifndef TPHP_SLEEP_MS
#define TPHP_SLEEP_MS(ms) ((void)(ms))
#endif
static void sleep_ms(long long ms)
{
    TPHP_SLEEP_MS(ms);
}
#else
#include <time.h>
#include <errno.h>
static void sleep_ms(long long ms)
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

#endif /* SLEEP_IMPL_H */
