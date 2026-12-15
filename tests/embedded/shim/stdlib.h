#ifndef TPHP_SIZE_SHIM_STDLIB_H
#define TPHP_SIZE_SHIM_STDLIB_H
/* ??????? stdlib shim???????????? */
char *getenv(const char *name);
long strtol(const char *s, char **end, int base);
float strtof(const char *s, char **end);
double strtod(const char *s, char **end);
#endif
