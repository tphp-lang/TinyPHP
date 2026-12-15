#ifndef TPHP_SIZE_SHIM_UNISTD_H
#define TPHP_SIZE_SHIM_UNISTD_H
/* ??????? unistd shim????/???????????? */
#include <stddef.h>
#ifndef _SSIZE_T_DEFINED
typedef long ssize_t;
#define _SSIZE_T_DEFINED
#endif
ssize_t readlink(const char *path, char *buf, size_t n);
#endif
