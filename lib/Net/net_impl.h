#ifndef TPHP_NET_IMPL_H
#define TPHP_NET_IMPL_H

// Net TCP/UDP 桥（doc/modules/Net.md）——唯一 C 岛。
//
// 规范 18 章：socket 句柄 i64 过桥（指针不入属性）；winsock / BSD socket
// 平台差异全部收敛于此。IPv4 only（v1 定案）：地址一律 "a.b.c.d:port"，
// 由 net_fmt_addr 手工拼装——免 inet_ntop 在各工具链头文件里的可用性差异。
//
// 错误约定：失败点立刻把平台错误格式化进 net_errbuf，TP 侧失败后随即
// strFromC(C_net_errmsg()) 读取（单线程调用栈内消费）。
//
// 头文件顺序：prelude.h 已以 WIN32_LEAN_AND_MEAN 引入 windows.h
// （runtime/tphp_string.h），本处后接 winsock2.h 不会与旧 winsock.h 冲突。

#include <stdint.h>
#include <string.h>
#include <stdio.h>

#ifdef _WIN32
#include <winsock2.h>
#include <ws2tcpip.h>
typedef SOCKET net_sock;
typedef int net_slen;
#define NET_SOCK_BAD INVALID_SOCKET
#define NET_CLOSE closesocket
#define NET_EINTR WSAEINTR
#define NET_ETIMEOUT WSAETIMEDOUT
#else
#include <sys/types.h>
#include <sys/socket.h>
#include <netinet/in.h>
#include <arpa/inet.h>
#include <netdb.h>
#include <unistd.h>
#include <errno.h>
#include <fcntl.h>
#include <sys/select.h>
typedef int net_sock;
typedef socklen_t net_slen;
#define NET_SOCK_BAD (-1)
#define NET_CLOSE close
#define NET_EINTR EINTR
#define NET_ETIMEOUT EAGAIN
#endif

#ifdef MSG_NOSIGNAL
#define NET_NOSIGNAL MSG_NOSIGNAL
#else
#define NET_NOSIGNAL 0
#endif

static char net_errbuf[256];

/* 平台错误码 → 消息（Windows FormatMessage / POSIX strerror） */
static const char *net_fmt_err(int code)
{
#ifdef _WIN32
    DWORD n = FormatMessageA(FORMAT_MESSAGE_FROM_SYSTEM | FORMAT_MESSAGE_IGNORE_INSERTS,
        NULL, (DWORD)code, 0, net_errbuf, (DWORD)sizeof net_errbuf, NULL);
    if (n == 0) {
        snprintf(net_errbuf, sizeof net_errbuf, "winsock error %d", code);
    } else {
        while (n > 0 && (net_errbuf[n - 1] == '\r' || net_errbuf[n - 1] == '\n')) {
            net_errbuf[--n] = '\0';
        }
    }
#else
    snprintf(net_errbuf, sizeof net_errbuf, "%s", strerror(code));
#endif
    return net_errbuf;
}

/* 捕获最近平台错误并格式化（必须在失败点立刻调用） */
static const char *net_fail(void)
{
#ifdef _WIN32
    return net_fmt_err(WSAGetLastError());
#else
    return net_fmt_err(errno);
#endif
}

/* 一次性 winsock 初始化（POSIX 恒 0；TP 每个工厂入口调用） */
static int net_startup(void)
{
#ifdef _WIN32
    static int done = 0;
    if (!done) {
        WSADATA w;
        if (WSAStartup(MAKEWORD(2, 2), &w) != 0) {
            snprintf(net_errbuf, sizeof net_errbuf, "WSAStartup failed");
            return -1;
        }
        done = 1;
    }
#endif
    return 0;
}

/* 套接字预备：可选 SO_REUSEADDR（监听/UDP 绑定，快速重绑不粘端口）+
 * SO_NOSIGPIPE（macOS 缺省 SIGPIPE 行为） */
static void net_prep(net_sock s, int reuse)
{
    if (reuse) {
        int one = 1;
        setsockopt(s, SOL_SOCKET, SO_REUSEADDR, (const char *)&one, sizeof one);
    }
#ifdef SO_NOSIGPIPE
    {
        int one = 1;
        setsockopt(s, SOL_SOCKET, SO_NOSIGPIPE, (const char *)&one, sizeof one);
    }
#endif
}

/* IPv4 "a.b.c.d:port" 手工格式化（免 inet_ntop 头差异） */
static void net_fmt_addr(const struct sockaddr_in *sa, char *buf, int len)
{
    const unsigned char *b = (const unsigned char *)&sa->sin_addr.s_addr;
    snprintf(buf, len, "%u.%u.%u.%u:%u",
        (unsigned)b[0], (unsigned)b[1], (unsigned)b[2], (unsigned)b[3],
        (unsigned)ntohs(sa->sin_port));
}

/* host:port → sockaddr_in（host 空 = 被动通配；AF_INET，数字 IP 与主机名均可） */
static int net_resolve(const char *host, int port, int type, int passive, struct sockaddr_in *out)
{
    char ports[8];
    struct addrinfo hints;
    struct addrinfo *res = NULL;
    int rc;

    snprintf(ports, sizeof ports, "%d", port);
    memset(&hints, 0, sizeof hints);
    hints.ai_family = AF_INET;
    hints.ai_socktype = type;
    hints.ai_flags = passive ? AI_PASSIVE : 0;
    rc = getaddrinfo((host != NULL && host[0] != '\0') ? host : NULL, ports, &hints, &res);
    if (rc != 0) {
#ifdef _WIN32
        net_fmt_err(rc); /* WSA 错误码，FormatMessage 覆盖 */
#else
        snprintf(net_errbuf, sizeof net_errbuf, "resolve failed: %s", gai_strerror(rc));
#endif
        return -1;
    }
    memcpy(out, res->ai_addr, sizeof(struct sockaddr_in));
    freeaddrinfo(res);
    return 0;
}

/* TCP 监听：host 空 = 通配；port 0 = 系统分配；backlog<=0 → 511 */
static int64_t net_listen(const char *host, int port, int backlog)
{
    struct sockaddr_in sa;
    net_sock s;

    if (net_startup() != 0) {
        return -1;
    }
    if (net_resolve(host, port, SOCK_STREAM, 1, &sa) != 0) {
        return -1;
    }
    s = socket(AF_INET, SOCK_STREAM, 0);
    if (s == NET_SOCK_BAD) {
        net_fail();
        return -1;
    }
    net_prep(s, 1);
    if (bind(s, (struct sockaddr *)&sa, sizeof sa) != 0) {
        net_fail();
        NET_CLOSE(s);
        return -1;
    }
    if (listen(s, backlog > 0 ? backlog : 511) != 0) {
        net_fail();
        NET_CLOSE(s);
        return -1;
    }
    return (int64_t)s;
}

/* 接受连接（阻塞）；新流句柄预备 SO_NOSIGPIPE */
static int64_t net_accept(int64_t lh)
{
    net_sock c = accept((net_sock)lh, NULL, NULL);
    if (c == NET_SOCK_BAD) {
        net_fail();
        return -1;
    }
    net_prep(c, 0);
    return (int64_t)c;
}

/* TCP 连接（阻塞直到连上或失败） */
static int64_t net_connect(const char *host, int port)
{
    struct sockaddr_in sa;
    net_sock s;

    if (net_startup() != 0) {
        return -1;
    }
    if (net_resolve(host, port, SOCK_STREAM, 0, &sa) != 0) {
        return -1;
    }
    s = socket(AF_INET, SOCK_STREAM, 0);
    if (s == NET_SOCK_BAD) {
        net_fail();
        return -1;
    }
    net_prep(s, 0);
    if (connect(s, (struct sockaddr *)&sa, sizeof sa) != 0) {
        net_fail();
        NET_CLOSE(s);
        return -1;
    }
    return (int64_t)s;
}

/* TCP 连接（带超时）：非阻塞 connect + select 等可写 + SO_ERROR 取真实结果。
 * timeoutMs <= 0 = 无限阻塞（与 net_connect 同路径）。可写不代表成功——
 * 连接失败（refused/不可达）也会置可写，必须查 SO_ERROR。 */
static int64_t net_connect_timeout(const char *host, int port, int timeoutMs)
{
    struct sockaddr_in sa;
    net_sock s;
    int r;

    if (net_startup() != 0) {
        return -1;
    }
    if (net_resolve(host, port, SOCK_STREAM, 0, &sa) != 0) {
        return -1;
    }
    s = socket(AF_INET, SOCK_STREAM, 0);
    if (s == NET_SOCK_BAD) {
        net_fail();
        return -1;
    }
    net_prep(s, 0);

    if (timeoutMs <= 0) {
        if (connect(s, (struct sockaddr *)&sa, sizeof sa) != 0) {
            net_fail();
            NET_CLOSE(s);
            return -1;
        }
        return (int64_t)s;
    }

#ifdef _WIN32
    {
        u_long mode = 1;
        if (ioctlsocket(s, FIONBIO, &mode) != 0) {
            net_fail();
            NET_CLOSE(s);
            return -1;
        }
    }
#else
    {
        int fl = fcntl(s, F_GETFL, 0);
        if (fl < 0 || fcntl(s, F_SETFL, fl | O_NONBLOCK) != 0) {
            net_fail();
            NET_CLOSE(s);
            return -1;
        }
    }
#endif

    r = connect(s, (struct sockaddr *)&sa, sizeof sa);
    if (r != 0) {
        int e;
#ifdef _WIN32
        e = WSAGetLastError();
        if (e != WSAEWOULDBLOCK && e != WSAEINPROGRESS) {
            net_fmt_err(e);
            NET_CLOSE(s);
            return -1;
        }
#else
        e = errno;
        if (e != EINPROGRESS && e != EWOULDBLOCK) {
            net_fmt_err(e);
            NET_CLOSE(s);
            return -1;
        }
#endif
        for (;;) {
            fd_set wset;
            struct timeval tv;
            FD_ZERO(&wset);
            FD_SET(s, &wset);
            tv.tv_sec = timeoutMs / 1000;
            tv.tv_usec = (timeoutMs % 1000) * 1000;
#ifdef _WIN32
            r = select(0, NULL, &wset, NULL, &tv);
#else
            r = select(s + 1, NULL, &wset, NULL, &tv);
#endif
            if (r < 0) {
                int se;
#ifdef _WIN32
                se = WSAGetLastError();
#else
                se = errno;
#endif
                if (se == NET_EINTR) {
                    continue;
                }
                net_fmt_err(se);
                NET_CLOSE(s);
                return -1;
            }
            if (r == 0) {
                snprintf(net_errbuf, sizeof net_errbuf, "connect timeout (%d ms)", timeoutMs);
                NET_CLOSE(s);
                return -1;
            }
            break;
        }
        {
            int soerr = 0;
            net_slen sl = (net_slen)sizeof soerr;
            if (getsockopt(s, SOL_SOCKET, SO_ERROR, (char *)&soerr, &sl) != 0) {
                net_fail();
                NET_CLOSE(s);
                return -1;
            }
            if (soerr != 0) {
                net_fmt_err(soerr);
                NET_CLOSE(s);
                return -1;
            }
        }
    }

#ifdef _WIN32
    {
        u_long mode = 0;
        if (ioctlsocket(s, FIONBIO, &mode) != 0) {
            net_fail();
            NET_CLOSE(s);
            return -1;
        }
    }
#else
    {
        int fl = fcntl(s, F_GETFL, 0);
        if (fl < 0 || fcntl(s, F_SETFL, fl & ~O_NONBLOCK) != 0) {
            net_fail();
            NET_CLOSE(s);
            return -1;
        }
    }
#endif
    return (int64_t)s;
}

/* 读写超时（SO_RCVTIMEO / SO_SNDTIMEO）：rcv!=0 设收向、否则发向；
 * ms <= 0 = 清除（值 0 = 永久阻塞，POSIX/Windows 同语义）。 */
static int net_set_timeout(int64_t h, int rcv, int ms)
{
    int opt = rcv != 0 ? SO_RCVTIMEO : SO_SNDTIMEO;
#ifdef _WIN32
    DWORD v = (DWORD)(ms > 0 ? ms : 0);
    if (setsockopt((net_sock)h, SOL_SOCKET, opt, (const char *)&v, sizeof v) != 0) {
        net_fail();
        return -1;
    }
#else
    struct timeval tv;
    tv.tv_sec = ms > 0 ? ms / 1000 : 0;
    tv.tv_usec = ms > 0 ? (ms % 1000) * 1000 : 0;
    if (setsockopt((net_sock)h, SOL_SOCKET, opt, &tv, sizeof tv) != 0) {
        net_fail();
        return -1;
    }
#endif
    return 0;
}

/* 读至多 len 字节（阻塞）；>0 实际字节，0 = 对端关闭，-1 = 错误 */
static int64_t net_read(int64_t h, void *buf, int len)
{
    for (;;) {
        int n = (int)recv((net_sock)h, (char *)buf, len, 0);
        if (n >= 0) {
            return n;
        }
        {
            int e;
#ifdef _WIN32
            e = WSAGetLastError();
#else
            e = errno;
#endif
            if (e == NET_EINTR) {
                continue;
            }
            if (e == NET_ETIMEOUT) {
                snprintf(net_errbuf, sizeof net_errbuf, "read timeout");
                return -1;
            }
            net_fmt_err(e);
            return -1;
        }
    }
}

/* 写全部字节（循环至写完；阻塞）；>=0 写入总数，-1 = 错误 */
static int64_t net_write(int64_t h, const void *buf, int len)
{
    const char *p = (const char *)buf;
    int total = 0;

    while (total < len) {
        int n = (int)send((net_sock)h, p + total, len - total, NET_NOSIGNAL);
        if (n > 0) {
            total += n;
            continue;
        }
        if (n < 0) {
            int e;
#ifdef _WIN32
            e = WSAGetLastError();
#else
            e = errno;
#endif
            if (e == NET_EINTR) {
                continue;
            }
            if (e == NET_ETIMEOUT) {
                snprintf(net_errbuf, sizeof net_errbuf, "write timeout");
                return -1;
            }
            net_fmt_err(e);
            return -1;
        }
        snprintf(net_errbuf, sizeof net_errbuf, "send returned 0");
        return -1;
    }
    return total;
}

/* 本地地址 "ip:port"（getsockname） */
static int64_t net_localaddr(int64_t h, char *buf, int len)
{
    struct sockaddr_in sa;
    net_slen sl = (net_slen)sizeof sa;

    if (getsockname((net_sock)h, (struct sockaddr *)&sa, &sl) != 0) {
        net_fail();
        return -1;
    }
    net_fmt_addr(&sa, buf, len);
    return 0;
}

/* 对端地址 "ip:port"（getpeername） */
static int64_t net_peeraddr(int64_t h, char *buf, int len)
{
    struct sockaddr_in sa;
    net_slen sl = (net_slen)sizeof sa;

    if (getpeername((net_sock)h, (struct sockaddr *)&sa, &sl) != 0) {
        net_fail();
        return -1;
    }
    net_fmt_addr(&sa, buf, len);
    return 0;
}

/* UDP 绑定：host 空 = 通配；port 0 = 系统分配 */
static int64_t net_udp(const char *host, int port)
{
    struct sockaddr_in sa;
    net_sock s;

    if (net_startup() != 0) {
        return -1;
    }
    if (net_resolve(host, port, SOCK_DGRAM, 1, &sa) != 0) {
        return -1;
    }
    s = socket(AF_INET, SOCK_DGRAM, 0);
    if (s == NET_SOCK_BAD) {
        net_fail();
        return -1;
    }
    net_prep(s, 1);
    if (bind(s, (struct sockaddr *)&sa, sizeof sa) != 0) {
        net_fail();
        NET_CLOSE(s);
        return -1;
    }
    return (int64_t)s;
}

/* 发一个数据报（ip 支持数字与主机名，每次经 getaddrinfo 解析） */
static int64_t net_sendto(int64_t h, const void *buf, int len, const char *ip, int port)
{
    struct sockaddr_in sa;

    if (net_resolve(ip, port, SOCK_DGRAM, 0, &sa) != 0) {
        return -1;
    }
    for (;;) {
        int n = (int)sendto((net_sock)h, (const char *)buf, len, NET_NOSIGNAL,
            (struct sockaddr *)&sa, sizeof sa);
        if (n >= 0) {
            return n;
        }
        {
            int e;
#ifdef _WIN32
            e = WSAGetLastError();
#else
            e = errno;
#endif
            if (e == NET_EINTR) {
                continue;
            }
            net_fmt_err(e);
            return -1;
        }
    }
}

/* 收一个数据报（阻塞）；>=0 字节数，addr 填发送方 "ip:port"，-1 = 错误 */
static int64_t net_recvfrom(int64_t h, void *buf, int len, char *addr, int alen)
{
    for (;;) {
        struct sockaddr_in sa;
        net_slen sl = (net_slen)sizeof sa;
        int n = (int)recvfrom((net_sock)h, (char *)buf, len, 0,
            (struct sockaddr *)&sa, &sl);
        if (n >= 0) {
            net_fmt_addr(&sa, addr, alen);
            return n;
        }
        {
            int e;
#ifdef _WIN32
            e = WSAGetLastError();
#else
            e = errno;
#endif
            if (e == NET_EINTR) {
                continue;
            }
            if (e == NET_ETIMEOUT) {
                snprintf(net_errbuf, sizeof net_errbuf, "read timeout");
                return -1;
            }
            net_fmt_err(e);
            return -1;
        }
    }
}

/* 关闭（TP 侧已做幂等守卫；h<0 兜底返回 0） */
static int net_close(int64_t h)
{
    if (h < 0) {
        return 0;
    }
    return NET_CLOSE((net_sock)h) == 0 ? 0 : -1;
}

/* 最近一次失败消息（NUL 结尾，net_errbuf 静态缓冲） */
static const char *net_errmsg(void)
{
    return net_errbuf;
}

#endif /* TPHP_NET_IMPL_H */
