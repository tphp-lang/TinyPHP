#ifndef TPHP_CRYPTO_IMPL_H
#define TPHP_CRYPTO_IMPL_H

// Crypto 密码学桥（stdlib-roadmap §3.2，doc/modules/Crypto.md）——唯一 C 岛。
//   1. HMAC-SHA256（RFC 2104）：复用 Hash 的 sha256 C 核心（拼接缓冲，无增量接口）
//   2. CSPRNG：Windows BCryptGenRandom（动态加载）→ RtlGenRandom 兜底；
//      POSIX /dev/urandom。失败 panic——无静默降级（密码学随机宁可不给出）。
//
// 规范 16 章无位运算：ipad/opad 的 XOR 只能在 C 侧——这是本库唯一 C 依赖刀口。

#include <stdint.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include "Hash/hash_impl.h"

/* HMAC-SHA256（RFC 2104）：块 64 字节；key > 64B 先 sha256（等价散列到 32B）。
 * dataLen 为 0 时 data 不被解引用（TP 侧空数组避免取 &[0]）。 */
static void crypto_hmac_sha256(const void *key, int keyLen, const void *data, int dataLen, unsigned char out[32])
{
    unsigned char k[64];
    memset(k, 0, sizeof(k));
    if (keyLen > 64) {
        hash_sha256(key, keyLen, k);   /* 长 key 先散列：前 32 字节，余 0 */
    } else if (keyLen > 0) {
        memcpy(k, key, (size_t)keyLen);
    }
    unsigned char ipad[64], opad[64];
    for (int i = 0; i < 64; i++) {
        ipad[i] = k[i] ^ 0x36;
        opad[i] = k[i] ^ 0x5c;
    }
    int innerLen = 64 + (dataLen > 0 ? dataLen : 0);
    unsigned char *inner = (unsigned char *)malloc((size_t)innerLen);
    if (inner == NULL) {
        fprintf(stderr, "panic: Crypto: out of memory\n");
        exit(1);
    }
    memcpy(inner, ipad, 64);
    if (dataLen > 0) {
        memcpy(inner + 64, data, (size_t)dataLen);
    }
    unsigned char innerHash[32];
    hash_sha256(inner, innerLen, innerHash);
    free(inner);
    unsigned char outer[96];
    memcpy(outer, opad, 64);
    memcpy(outer + 64, innerHash, 32);
    hash_sha256(outer, 96, out);
}

#if defined(_WIN32)

#include <windows.h>

static int crypto_random_fill(unsigned char *buf, int n)
{
    /* BCryptGenRandom（bcrypt.dll 动态加载——tcc 无 bcrypt 导入库） */
    typedef LONG (WINAPI *BCryptGenRandom_t)(void *, unsigned char *, unsigned long, unsigned long);
    static BCryptGenRandom_t bc = NULL;
    static int bcTried = 0;
    if (!bcTried) {
        HMODULE h = LoadLibraryA("bcrypt.dll");
        if (h != NULL) {
            bc = (BCryptGenRandom_t)(void *)GetProcAddress(h, "BCryptGenRandom");
        }
        bcTried = 1;
    }
    if (bc != NULL && bc(NULL, buf, (unsigned long)n, 2 /* BCRYPT_USE_SYSTEM_PREFERRED_RNG */) == 0) {
        return 0;
    }
    /* RtlGenRandom（advapi32 动态加载）兜底——XP 时代遗留但仍可用 */
    typedef int (WINAPI *RtlGenRandom_t)(void *, unsigned long);
    static RtlGenRandom_t rtl = NULL;
    static int rtlTried = 0;
    if (!rtlTried) {
        HMODULE h = LoadLibraryA("advapi32.dll");
        if (h != NULL) {
            rtl = (RtlGenRandom_t)(void *)GetProcAddress(h, "SystemFunction036");
        }
        rtlTried = 1;
    }
    if (rtl != NULL && rtl(buf, (unsigned long)n)) {
        return 0;
    }
    return 1;
}

#else

#include <stdio.h>

static int crypto_random_fill(unsigned char *buf, int n)
{
    FILE *f = fopen("/dev/urandom", "rb");
    if (f == NULL) {
        return 1;
    }
    size_t got = fread(buf, 1, (size_t)n, f);
    fclose(f);
    return got == (size_t)n ? 0 : 1;
}

#endif

/* CSPRNG 填充：n <= 0 无操作；超大请求或熵源失败 → panic（宁可不给，不静默降级）。 */
static void crypto_random_bytes(unsigned char *buf, int n)
{
    if (n <= 0) {
        return;
    }
    if (n > 50 * 1024 * 1024) {
        fprintf(stderr, "panic: Crypto: randomBytes request too large\n");
        exit(1);
    }
    if (crypto_random_fill(buf, n) != 0) {
        fprintf(stderr, "panic: Crypto: CSPRNG unavailable\n");
        exit(1);
    }
}

#endif /* TPHP_CRYPTO_IMPL_H */
