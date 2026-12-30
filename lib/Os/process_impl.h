/*
 * Os\Process 平台桥接（lib/Os/Process.tp #include 进生成代码；static 免符号
 * 冲突，单头文件风格与 Sleep/sleep_impl.h、runtime static-inline 同一哲学）。
 *
 * 两层 API 的 C 底座：
 *  - shell 便捷层（Os\execute）：popen + 临时文件捕获，退出码经
 *    osproc_exit_code 归一（Windows _pclose 直出；POSIX wait status >> 8，
 *    语言无位运算由 C 侧提取）；
 *  - 实体层（Os\Process，无 shell 直执行）：两段式启动——
 *    osproc_args_reset/push 逐个累积参数（extern 白名单禁 string[]，TPHP 侧
 *    逐元素 cStr 借用、start 调用栈内消费），osproc_start 拼装平台命令行/
 *    argv 并 fork/execvp 或 CreateProcess；句柄不回存 TPHP（18 章 §6 指针
 *    不入属性）——一切以 pid（i64）为键，wait/kill/running 按 pid 重开/探测。
 *
 * 输出捕获（实测定案 2026-12-18）：
 *  - POSIX：子进程 dup2 重定向到调用方给的临时文件，wait 后 TPHP 侧
 *    readFile 读取（文件在 fork 侧创建，正常工作）；
 *  - Windows：**父创建文件句柄供子继承的写入在本环境实测失败**（独立
 *    C 复现：CreateProcess 成功、子写继承句柄 exit=1 无输出——疑似安全
 *    策略拦截继承写），改走**管道**（与 popen 同机制，实测正常）：stdout/
 *    stderr 各一对管道，start 存读端、父关写端；wait 等待期间 PeekNamedPipe
 *    周期排空（防 >64KB 输出子阻塞死锁），结束后阻塞读至 EOF 并由 C 侧写入
 *    outF/errF 文件——TPHP 侧 readFile 路径两平台统一。
 *    读端存于**槽表**（pid 索引，OSPROC_MAX_SLOTS 槽）：多个未收割的 Process
 *    实例可共存（start A、start B、wait A、wait B——管道并行），wait/超时收割
 *    即释放槽；表满 → start 返回 -2 → 软 raise。
 *
 * 平台差异全部收敛于此，.tp 侧零分支：
 *  - 退出码：见 osproc_exit_code；kill 终止的子进程按 shell 惯例回
 *    128+signal（POSIX WTERMSIG）；Windows GetExitCodeProcess 原样。
 *  - 超时：osproc_wait(pid, timeoutMs) 到期自动终止子进程并返回 -2；
 *    POSIX 为 waitpid(WNOHANG) 轮询（10ms 粒度），Windows 为
 *    WaitForSingleObject(50ms) 循环 + 管道排空。
 *  - 临时文件名后缀：进程号 + 进程内单调计数（osproc_seq）——同一进程内多
 *    实例、同目录下多进程均不碰撞（TPHP 无模块级可变状态，计数落在本头）。
 *  - 并发边界：多个未收割实例可共存；**start() 本身不是线程安全**（槽分配与
 *    计数无锁）——多线程并发 start 需调用方串行化（语言侧共享状态本就需
 *    自律，见 doc/guide/memory.md 并发说明）。
 */
#ifndef OSPROC_IMPL_H
#define OSPROC_IMPL_H

#include <stdio.h>
#include <stdlib.h>
#include <string.h>

#if defined(_WIN32)
#include <windows.h>
#else
#include <unistd.h>
#include <fcntl.h>
#include <sys/wait.h>
#include <signal.h>
#include <errno.h>
#endif

static long long osproc_seq(void)
{
    static long long counter = 0;
#if defined(_WIN32)
    long long pid = (long long)GetCurrentProcessId();
#else
    long long pid = (long long)getpid();
#endif
    counter = counter % 999999LL + 1;
    return pid * 1000000LL + counter;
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

/* ---- 实体层：参数累积（两段式，见文件头） ----
 * argv[0] 预留给 file（reset 后 argc=1），push 从 argv[1] 起存。 */
#define OSPROC_MAX_ARGS 64
static char *osproc_argv[OSPROC_MAX_ARGS + 2];
static int osproc_argc = 1;

/* 释放 push 时拷贝的参数副本（argv[0] 为 file 借用不释放） */
static void osproc_args_free_copies(void)
{
    int i;
    for (i = 1; i < osproc_argc; i++) {
        if (osproc_argv[i] != NULL) {
            free(osproc_argv[i]);
            osproc_argv[i] = NULL;
        }
    }
    osproc_argc = 1; /* 复位计数使重复调用幂等，杜绝二次释放 */
}

static void osproc_args_reset(void)
{
    osproc_args_free_copies(); /* 兜底释放上次 push 后未 start 的残留 */
}

static void osproc_args_push(const char *s) /* 必须拷贝：调用方的 cStr 缓冲在语句末即失效 */
{
    if (osproc_argc < OSPROC_MAX_ARGS + 1) {
        size_t n = strlen(s);
        char *p = (char *)malloc(n + 1);
        if (p != NULL) {
            memcpy(p, s, n + 1);
            osproc_argv[osproc_argc++] = p;
        }
    }
}

#if defined(_WIN32)
/* Windows：管道读端槽表（start→wait 跨调用持有；指针不入 TPHP，见文件头）。
 * pid == 0 为空闲槽；start 占槽，wait / 超时收割后释放。 */
#define OSPROC_MAX_SLOTS 8
typedef struct {
    long long pid;
    HANDLE rd_out;
    HANDLE rd_err;
    char outF[512];
    char errF[512];
} OsProcSlot;
static OsProcSlot osproc_slots[OSPROC_MAX_SLOTS];

static OsProcSlot *osproc_slot_find(long long pid)
{
    int i;
    for (i = 0; i < OSPROC_MAX_SLOTS; i++) {
        if (osproc_slots[i].pid == pid) {
            return &osproc_slots[i]; /* pid == 0：首个空闲槽（start 占用） */
        }
    }
    return NULL;
}

/* 收割完毕（或启动失败回滚）：关读端、置空闲 */
static void osproc_slot_release(OsProcSlot *slot)
{
    if (slot->rd_out != NULL) {
        CloseHandle(slot->rd_out);
    }
    if (slot->rd_err != NULL) {
        CloseHandle(slot->rd_err);
    }
    slot->rd_out = NULL;
    slot->rd_err = NULL;
    slot->pid = 0;
}

/* 追加一个命令行 token：含空白/空串加双引号，内部引号转义，尾部反斜杠
 * 成对输出（CommandLineToArgvW 反规则的关键 case——含空格目录路径收尾 \） */
static void osproc_cmdline_append(char *buf, size_t cap, size_t *pos, const char *tok)
{
    int need_q = (tok[0] == '\0' || strchr(tok, ' ') != NULL || strchr(tok, '\t') != NULL);
    int tail_bs = 0;
    const char *p;
    if (*pos > 0 && *pos < cap - 1) {
        buf[(*pos)++] = ' ';
    }
    if (need_q && *pos < cap - 1) {
        buf[(*pos)++] = '"';
    }
    for (p = tok; *p != '\0' && *pos < cap - 4; p++) {
        if (*p == '"') {
            buf[(*pos)++] = '\\';
        } else if (*p == '\\') {
            tail_bs++;
            buf[(*pos)++] = '\\';
            continue;
        } else {
            tail_bs = 0;
        }
        buf[(*pos)++] = *p;
    }
    if (need_q && *pos < cap - 3) {
        while (tail_bs > 0 && *pos < cap - 3) {
            buf[(*pos)++] = '\\';
            tail_bs--;
        }
        buf[(*pos)++] = '"';
    }
}

/* 排空管道可读数据写入文件（Peek 非阻塞，等待期防子进程写满阻塞） */
static void osproc_drain(HANDLE rd, FILE *f)
{
    char buf[4096];
    DWORD got = 0, avail = 0;
    while (PeekNamedPipe(rd, NULL, 0, NULL, &avail, NULL) && avail > 0) {
        if (!ReadFile(rd, buf, sizeof(buf), &got, NULL) || got == 0) {
            break;
        }
        if (f != NULL) {
            fwrite(buf, 1, got, f);
        }
    }
}

/* 阻塞读至 EOF（子进程退出、写端全关后 ReadFile 立即返回） */
static void osproc_drain_eof(HANDLE rd, FILE *f)
{
    char buf[4096];
    DWORD got = 0;
    while (ReadFile(rd, buf, sizeof(buf), &got, NULL) && got > 0) {
        if (f != NULL) {
            fwrite(buf, 1, got, f);
        }
    }
}
#endif

/* ---- 实体层：启动（无 shell；输出捕获见文件头） ----
 * 返回 pid（>0）；-1 = 平台启动失败；-2 = Windows 槽表满（未收割实例已达上限）。
 * workdir 空串 = 继承父进程。POSIX exec 失败子进程 _exit(127)（shell 惯例）。 */static long long osproc_start(const char *file, const char *outF, const char *errF, const char *workdir)
{
#if defined(_WIN32)
    char cmdline[4096];
    size_t pos = 0;
    int i;
    HANDLE hWrOut = NULL, hWrErr = NULL;
    SECURITY_ATTRIBUTES sa;
    STARTUPINFOA si;
    PROCESS_INFORMATION pi;
    BOOL ok;
    OsProcSlot *slot = osproc_slot_find(0); /* 首个空闲槽（pid == 0） */

    if (slot == NULL) {
        return -2; /* 槽表满：已有 OSPROC_MAX_SLOTS 个未收割的 Process 实例 */
    }
    osproc_argv[0] = (char *)file;
    osproc_cmdline_append(cmdline, sizeof(cmdline), &pos, file);
    for (i = 1; i < osproc_argc; i++) {
        osproc_cmdline_append(cmdline, sizeof(cmdline), &pos, osproc_argv[i]);
    }
    cmdline[pos] = '\0';
    osproc_args_free_copies(); /* cmdline 已拼好，后续所有 return 路径均不再需要副本 */
    strncpy(slot->outF, outF, sizeof(slot->outF) - 1);
    slot->outF[sizeof(slot->outF) - 1] = '\0';
    strncpy(slot->errF, errF, sizeof(slot->errF) - 1);
    slot->errF[sizeof(slot->errF) - 1] = '\0';

    sa.nLength = sizeof(sa);
    sa.lpSecurityDescriptor = NULL;
    sa.bInheritHandle = TRUE;
    if (!CreatePipe(&slot->rd_out, &hWrOut, &sa, 0) || !CreatePipe(&slot->rd_err, &hWrErr, &sa, 0)) {
        if (hWrOut != NULL) {
            CloseHandle(hWrOut);
        }
        if (hWrErr != NULL) {
            CloseHandle(hWrErr);
        }
        osproc_slot_release(slot); /* 关已建读端、槽回空闲 */
        return -1;
    }
    SetHandleInformation(slot->rd_out, HANDLE_FLAG_INHERIT, 0); /* 读端不可继承 */
    SetHandleInformation(slot->rd_err, HANDLE_FLAG_INHERIT, 0);

    memset(&si, 0, sizeof(si));
    si.cb = sizeof(si);
    si.dwFlags = STARTF_USESTDHANDLES | STARTF_USESHOWWINDOW;
    si.wShowWindow = SW_HIDE; /* 不弹控制台窗口 */
    si.hStdInput = GetStdHandle(STD_INPUT_HANDLE);
    si.hStdOutput = hWrOut;
    si.hStdError = hWrErr;
    memset(&pi, 0, sizeof(pi));
    ok = CreateProcessA(NULL, cmdline, NULL, NULL, TRUE /* 继承句柄 */, 0, NULL,
        (workdir != NULL && workdir[0] != '\0') ? workdir : NULL, &si, &pi);
    CloseHandle(hWrOut); /* 父弃写端——子持副本，读到 EOF */
    CloseHandle(hWrErr);
    if (!ok) {
        osproc_slot_release(slot);
        return -1;
    }
    {
        long long pid = (long long)pi.dwProcessId;
        CloseHandle(pi.hThread);
        CloseHandle(pi.hProcess); /* 不持有句柄——wait/kill 按 pid 重开 */
        slot->pid = pid; /* 占槽（最后落位：pid 为 0 期间 wait 找不到本槽） */
        return pid;
    }
#else
    pid_t pid;
    osproc_argv[0] = (char *)file; /* argv[0] = 程序名（NULL 会致 sh 等行为未定义） */
    fflush(NULL);
    pid = fork();
    if (pid != 0) {
        osproc_args_free_copies(); /* 父进程释放副本；子进程持有 COW 独立内存页 */
    }
    if (pid < 0) {
        return -1;
    }
    if (pid == 0) {
        /* 子进程：重定向到临时文件 → chdir → exec */
        int fdOut = open(outF, O_WRONLY | O_CREAT | O_TRUNC, 0644);
        int fdErr = open(errF, O_WRONLY | O_CREAT | O_TRUNC, 0644);
        if (fdOut >= 0) {
            dup2(fdOut, 1);
            close(fdOut);
        }
        if (fdErr >= 0) {
            dup2(fdErr, 2);
            close(fdErr);
        }
        if (workdir != NULL && workdir[0] != '\0') {
            if (chdir(workdir) != 0) {
                _exit(127);
            }
        }
        osproc_argv[osproc_argc] = NULL;
        execvp(file, osproc_argv);
        _exit(127); /* command not found（shell 惯例） */
    }
    return (long long)pid;
#endif
}

/* ---- 实体层：等待收割 ----
 * 0 = 已退出（*exitCode 填好，输出已落盘 outF/errF）；-1 = 平台错误；
 * -2 = 超时（子进程已终止）。timeoutMs <= 0 = 无限等待。 */
static int osproc_wait(long long pid, int timeoutMs, int *exitCode)
{
#if defined(_WIN32)
    HANDLE h = OpenProcess(SYNCHRONIZE | PROCESS_QUERY_INFORMATION | PROCESS_TERMINATE, FALSE, (DWORD)pid);
    DWORD code = 0;
    DWORD waited = 0; /* 50ms 粒度 */
    FILE *fOut = NULL, *fErr = NULL;
    OsProcSlot *slot = osproc_slot_find(pid);
    DWORD total = (timeoutMs <= 0) ? INFINITE : (DWORD)timeoutMs;
    if (h == NULL || slot == NULL) {
        if (h != NULL) {
            CloseHandle(h);
        }
        if (slot != NULL) {
            osproc_slot_release(slot); /* 进程句柄已开不了：释放读端，不让槽位泄漏 */
        }
        return -1;
    }
    fOut = fopen(slot->outF, "wb");
    fErr = fopen(slot->errF, "wb");
    for (;;) {
        DWORD slice = (total == INFINITE) ? 50 : ((total - waited < 50) ? (total - waited) : 50);
        DWORD w = WaitForSingleObject(h, slice);
        /* 等待期排空：防子进程输出超过管道缓冲（64KB）时写阻塞死锁 */
        osproc_drain(slot->rd_out, fOut);
        osproc_drain(slot->rd_err, fErr);
        if (w == WAIT_OBJECT_0) {
            break;
        }
        if (w == WAIT_TIMEOUT && total != INFINITE) {
            waited += 50;
            if (waited >= total) {
                TerminateProcess(h, 1);
                WaitForSingleObject(h, 5000);
                osproc_drain(slot->rd_out, fOut);
                osproc_drain(slot->rd_err, fErr);
                if (fOut) fclose(fOut);
                if (fErr) fclose(fErr);
                osproc_slot_release(slot);
                CloseHandle(h);
                return -2;
            }
        }
    }
    if (!GetExitCodeProcess(h, &code)) {
        code = (DWORD)-1;
    }
    CloseHandle(h);
    /* 退出后残余读尽至 EOF，落盘 */
    osproc_drain_eof(slot->rd_out, fOut);
    osproc_drain_eof(slot->rd_err, fErr);
    if (fOut) fclose(fOut);
    if (fErr) fclose(fErr);
    osproc_slot_release(slot);
    *exitCode = (int)code;
    return 0;
#else
    int status = 0;
    long long ticks = 0; /* 10ms 粒度计数 */
    for (;;) {
        pid_t r = waitpid((pid_t)pid, &status, WNOHANG);
        if (r == (pid_t)pid) {
            if (WIFEXITED(status)) {
                *exitCode = WEXITSTATUS(status);
            } else if (WIFSIGNALED(status)) {
                *exitCode = 128 + WTERMSIG(status); /* shell 惯例 */
            } else {
                *exitCode = -1;
            }
            return 0;
        }
        if (r < 0) {
            return -1;
        }
        if (timeoutMs > 0 && ticks >= (long long)timeoutMs / 10) {
            kill((pid_t)pid, SIGKILL);
            waitpid((pid_t)pid, &status, 0); /* 收割，防僵尸 */
            return -2;
        }
        usleep(10000);
        ticks++;
    }
#endif
}

/* ---- 实体层：终止 / 探测（按 pid，零句柄留存） ---- */
static int osproc_kill(long long pid)
{
#if defined(_WIN32)
    HANDLE h = OpenProcess(PROCESS_TERMINATE, FALSE, (DWORD)pid);
    if (h == NULL) {
        return -1;
    }
    if (!TerminateProcess(h, 1)) {
        CloseHandle(h);
        return -1;
    }
    CloseHandle(h);
    return 0;
#else
    return kill((pid_t)pid, SIGTERM) == 0 ? 0 : -1;
#endif
}

static int osproc_running(long long pid)
{
#if defined(_WIN32)
    HANDLE h = OpenProcess(PROCESS_QUERY_INFORMATION, FALSE, (DWORD)pid);
    DWORD code = 0;
    if (h == NULL) {
        return 0;
    }
    if (!GetExitCodeProcess(h, &code)) {
        CloseHandle(h);
        return 0;
    }
    CloseHandle(h);
    return code == STILL_ACTIVE ? 1 : 0;
#else
    return kill((pid_t)pid, 0) == 0 ? 1 : 0;
#endif
}

#endif /* OSPROC_IMPL_H */
