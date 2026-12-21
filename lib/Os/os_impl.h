/*
 * Os 目录/文件系统桥接（lib/Os/c.tp #include 进生成代码；static 免符号冲突，
 * 单头文件风格与 Os/process_impl.h、Sleep/sleep_impl.h 同一哲学）。
 *
 * 为什么需要它：规范 18 章要求函数体只能引用两平台**同名**的 C 符号、函数体
 * 不能进 #if——而目录遍历（POSIX opendir/readdir ↔ Windows FindFirstFileA）、
 * 单级建目录（POSIX mkdir(path, mode) ↔ Windows _mkdir(path)）、链接探测
 * （POSIX lstat ↔ Windows 重解析点属性）都无同名交集。此前 mkdir / listDir /
 * rmDirAll 只能经 system()/popen() 调 shell 命令（每次 spawn 一个 shell、路径要
 * 防注入转义、输出要解析）；本头把平台差异收敛在 C 侧，.tp 侧只见到同名的
 * os_* 原语。
 *
 * 句柄语义（18 章 §6）：os_dir_open 返回的不透明句柄只活在 listDir 的局部
 * 变量，不入 TPHP 属性；遍历期间的 C 侧内存（条目名表）由 os_dir_close 整体
 * 释放，不经 TPHP_ALLOC——Os 库面向宿主环境，freestanding 目标不可用。
 */
#ifndef OS_IMPL_H
#define OS_IMPL_H

#include <stdio.h>
#include <stdlib.h>
#include <string.h>

#if defined(_WIN32)
#include <windows.h>
#include <direct.h>
#else
#include <dirent.h>
#include <sys/stat.h>
#include <sys/types.h>
#include <errno.h>
#endif

/* ---- 目录遍历：open 时一次读入全部条目并按名字排序（strcmp 字节序——两平台
 * 确定一致；原 `dir /b` 与 `ls -1` 均为名字序但规则随平台/区域设置变化）。
 * "." 与 ".." 不进表。 ---- */
typedef struct {
    char **names;
    int count;
    int pos;
} OsDirList;

static char *os_strdup_(const char *s)
{
    size_t n = strlen(s) + 1;
    char *p = (char *)malloc(n);
    if (p != NULL) {
        memcpy(p, s, n);
    }
    return p;
}

static int os_name_cmp_(const void *a, const void *b)
{
    return strcmp(*(const char *const *)a, *(const char *const *)b);
}

static void os_dir_list_free_(OsDirList *l)
{
    int i;
    for (i = 0; i < l->count; i++) {
        free(l->names[i]);
    }
    free(l->names);
    free(l);
}

/* 追加一个条目名（容量按 16 的倍数增长）；内存不足返回 0——调用方整体失败。 */
static int os_dir_push_(OsDirList *l, const char *name)
{
    char *copy;
    if ((l->count & 15) == 0) {
        char **grown = (char **)realloc(l->names, sizeof(char *) * (size_t)(l->count + 16));
        if (grown == NULL) {
            return 0;
        }
        l->names = grown;
    }
    copy = os_strdup_(name);
    if (copy == NULL) {
        return 0;
    }
    l->names[l->count++] = copy;
    return 1;
}

/* "." / ".." 判定（个别文件系统的根目录会枚举出它们） */
static int os_is_dot_(const char *name)
{
    return name[0] == '.' && (name[1] == '\0' || (name[1] == '.' && name[2] == '\0'));
}

/* 打开目录并读入全部条目名：返回不透明句柄；打不开/读失败返回 NULL。
 * 空目录不是错误（返回空表）。 */
static void *os_dir_open(const char *path)
{
    OsDirList *l = (OsDirList *)calloc(1, sizeof(OsDirList));
    if (l == NULL) {
        return NULL;
    }
#if defined(_WIN32)
    {
        char pattern[1024];
        size_t n = strlen(path);
        WIN32_FIND_DATAA fd;
        HANDLE h;
        /* 去尾部分隔符后接 "\*"（"C:\" 去成 "C:" → "C:\*" 即盘根；"/" 原样） */
        while (n > 0 && (path[n - 1] == '/' || path[n - 1] == '\\') && n > 1) {
            n--;
        }
        if (n > sizeof(pattern) - 3) {
            free(l);
            return NULL;
        }
        memcpy(pattern, path, n);
        pattern[n] = '\\';
        pattern[n + 1] = '*';
        pattern[n + 2] = '\0';
        h = FindFirstFileA(pattern, &fd);
        if (h == INVALID_HANDLE_VALUE) {
            if (GetLastError() == ERROR_FILE_NOT_FOUND) {
                return l; /* 空目录：无匹配条目 */
            }
            free(l);
            return NULL;
        }
        do {
            if (os_is_dot_(fd.cFileName)) {
                continue;
            }
            if (!os_dir_push_(l, fd.cFileName)) {
                FindClose(h);
                os_dir_list_free_(l);
                return NULL;
            }
        } while (FindNextFileA(h, &fd));
        FindClose(h);
    }
#else
    {
        DIR *d = opendir(path);
        struct dirent *e;
        if (d == NULL) {
            free(l);
            return NULL;
        }
        errno = 0;
        while ((e = readdir(d)) != NULL) {
            if (os_is_dot_(e->d_name)) {
                errno = 0;
                continue;
            }
            if (!os_dir_push_(l, e->d_name)) {
                closedir(d);
                os_dir_list_free_(l);
                return NULL;
            }
            errno = 0;
        }
        if (errno != 0) { /* readdir 中途出错（正常结束 errno 保持 0） */
            closedir(d);
            os_dir_list_free_(l);
            return NULL;
        }
        closedir(d);
    }
#endif
    if (l->count > 1) {
        qsort(l->names, (size_t)l->count, sizeof(char *), os_name_cmp_);
    }
    return l;
}

/* 取下一个条目名拷入 buf（NUL 结尾）：1 = 取到；0 = 枚举结束；-1 = 名字超出
 * cap-1 字节（不静默截断——调用方报错）。 */
static int os_dir_next(void *h, char *buf, int cap)
{
    OsDirList *l = (OsDirList *)h;
    const char *name;
    size_t n;
    if (h == NULL || l->pos >= l->count) {
        return 0;
    }
    name = l->names[l->pos];
    n = strlen(name);
    if (cap <= 0 || n >= (size_t)cap) {
        return -1;
    }
    memcpy(buf, name, n + 1);
    l->pos++;
    return 1;
}

static void os_dir_close(void *h)
{
    if (h != NULL) {
        os_dir_list_free_((OsDirList *)h);
    }
}

/* ---- 单级建目录：POSIX mkdir(path, mode) / Windows _mkdir(path) 同名不同形 ----
 * 返回 0 成功；-1 失败（已存在/父目录不存在/无权限——幂等由调用侧按存在性判断）。 */
static int os_mkdir_one(const char *path)
{
#if defined(_WIN32)
    return _mkdir(path) == 0 ? 0 : -1;
#else
    return mkdir(path, 0777) == 0 ? 0 : -1;
#endif
}

/* ---- 链接探测（不跟随）：1 = 符号链接 / 目录联接（Windows 重解析点）；
 * 0 = 普通路径或不存在。rmDirAll 递归前据此只删链接本身，绝不进入目标目录
 * 删内容（与 rm -rf 同语义；顶层路径本身是链接时同样只删链接）。 ---- */
static int os_path_is_link(const char *path)
{
#if defined(_WIN32)
    DWORD attr = GetFileAttributesA(path);
    return attr != INVALID_FILE_ATTRIBUTES && (attr & FILE_ATTRIBUTE_REPARSE_POINT) != 0 ? 1 : 0;
#else
    struct stat st;
    return lstat(path, &st) == 0 && S_ISLNK(st.st_mode) ? 1 : 0;
#endif
}

#endif /* OS_IMPL_H */
