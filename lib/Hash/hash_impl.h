/*
 * Hash 库核心算法（lib/Hash/c.tp #include 进生成代码；static 免符号冲突，
 * 与 Sleep/sleep_impl.h 同一哲学）。
 *
 * 为什么必须 C：CRC32/SHA-256 依赖位运算（XOR/ROTR/SHR/AND/OR），
 * 规范 16 章未引入位运算符——纯 TP 实现需要逐位算术展开，32 轮 SHA-256
 * 会慢到不可用。C 实现是「性能较优」例外（stdlib-roadmap §4）。
 *
 * 内存安全：所有函数只读入参缓冲区，不分配、不释放、不越界。
 */
#ifndef HASH_IMPL_H
#define HASH_IMPL_H

#include <stdint.h>
#include <string.h>

/* ---- CRC32（IEEE 802.3 多项式，查表法） ---- */

static uint32_t hash_crc32_table[256];
static int hash_crc32_ready = 0;

static void hash_crc32_init(void)
{
    for (uint32_t i = 0; i < 256; i++) {
        uint32_t c = i;
        for (int k = 0; k < 8; k++) {
            c = (c & 1) ? (0xEDB88320u ^ (c >> 1)) : (c >> 1);
        }
        hash_crc32_table[i] = c;
    }
    hash_crc32_ready = 1;
}

static uint32_t hash_crc32(const void *data, int len)
{
    if (!hash_crc32_ready) hash_crc32_init();
    const unsigned char *p = (const unsigned char *)data;
    uint32_t crc = 0xFFFFFFFFu;
    for (int i = 0; i < len; i++) {
        crc = hash_crc32_table[(crc ^ p[i]) & 0xFF] ^ (crc >> 8);
    }
    return crc ^ 0xFFFFFFFFu;
}

/* ---- SHA-256（FIPS 180-4） ---- */

static const uint32_t sha256_k[64] = {
    0x428a2f98, 0x71374491, 0xb5c0fbcf, 0xe9b5dba5, 0x3956c25b, 0x59f111f1,
    0x923f82a4, 0xab1c5ed5, 0xd807aa98, 0x12835b01, 0x243185be, 0x550c7dc3,
    0x72be5d74, 0x80deb1fe, 0x9bdc06a7, 0xc19bf174, 0xe49b69c1, 0xefbe4786,
    0x0fc19dc6, 0x240ca1cc, 0x2de92c6f, 0x4a7484aa, 0x5cb0a9dc, 0x76f988da,
    0x983e5152, 0xa831c66d, 0xb00327c8, 0xbf597fc7, 0xc6e00bf3, 0xd5a79147,
    0x06ca6351, 0x14292967, 0x27b70a85, 0x2e1b2138, 0x4d2c6dfc, 0x53380d13,
    0x650a7354, 0x766a0abb, 0x81c2c92e, 0x92722c85, 0xa2bfe8a1, 0xa81a664b,
    0xc24b8b70, 0xc76c51a3, 0xd192e819, 0xd6990624, 0xf40e3585, 0x106aa070,
    0x19a4c116, 0x1e376c08, 0x2748774c, 0x34b0bcb5, 0x391c0cb3, 0x4ed8aa4a,
    0x5b9cca4f, 0x682e6ff3, 0x748f82ee, 0x78a5636f, 0x84c87814, 0x8cc70208,
    0x90befffa, 0xa4506ceb, 0xbef9a3f7, 0xc67178f2,
};

static uint32_t sha256_rotr(uint32_t x, int n) { return (x >> n) | (x << (32 - n)); }

static void sha256_block(uint32_t h[8], const unsigned char *block)
{
    uint32_t w[64];
    for (int i = 0; i < 16; i++) {
        w[i] = ((uint32_t)block[i * 4] << 24) | ((uint32_t)block[i * 4 + 1] << 16)
             | ((uint32_t)block[i * 4 + 2] << 8) | (uint32_t)block[i * 4 + 3];
    }
    for (int i = 16; i < 64; i++) {
        uint32_t s0 = sha256_rotr(w[i - 15], 7) ^ sha256_rotr(w[i - 15], 18) ^ (w[i - 15] >> 3);
        uint32_t s1 = sha256_rotr(w[i - 2], 17) ^ sha256_rotr(w[i - 2], 19) ^ (w[i - 2] >> 10);
        w[i] = w[i - 16] + s0 + w[i - 7] + s1;
    }
    uint32_t a = h[0], b = h[1], c = h[2], d = h[3], e = h[4], f = h[5], g = h[6], hh = h[7];
    for (int i = 0; i < 64; i++) {
        uint32_t S1 = sha256_rotr(e, 6) ^ sha256_rotr(e, 11) ^ sha256_rotr(e, 25);
        uint32_t ch = (e & f) ^ ((~e) & g);
        uint32_t t1 = hh + S1 + ch + sha256_k[i] + w[i];
        uint32_t S0 = sha256_rotr(a, 2) ^ sha256_rotr(a, 13) ^ sha256_rotr(a, 22);
        uint32_t maj = (a & b) ^ (a & c) ^ (b & c);
        uint32_t t2 = S0 + maj;
        hh = g; g = f; f = e; e = d + t1; d = c; c = b; b = a; a = t1 + t2;
    }
    h[0] += a; h[1] += b; h[2] += c; h[3] += d; h[4] += e; h[5] += f; h[6] += g; h[7] += hh;
}

/* 输出 32 字节摘要（SHA-256） */
static void hash_sha256(const void *data, int len, unsigned char out[32])
{
    uint32_t h[8] = { 0x6a09e667, 0xbb67ae85, 0x3c6ef372, 0xa54ff53a,
                      0x510e527f, 0x9b05688c, 0x1f83d9ab, 0x5be0cd19 };
    const unsigned char *p = (const unsigned char *)data;
    int i = 0;
    for (; i + 64 <= len; i += 64) {
        sha256_block(h, p + i);
    }
    /* 填充：1 后跟 0，末 8 字节为大端 bit 长度 */
    unsigned char buf[128];
    int rem = len - i;
    memcpy(buf, p + i, (size_t)rem);
    buf[rem] = 0x80;
    int padLen = (rem < 56) ? 64 : 128;
    memset(buf + rem + 1, 0, (size_t)(padLen - rem - 9));
    uint64_t bits = (uint64_t)len * 8;
    for (int j = 0; j < 8; j++) {
        buf[padLen - 1 - j] = (unsigned char)(bits >> (j * 8));
    }
    sha256_block(h, buf);
    if (padLen == 128) {
        sha256_block(h, buf + 64);
    }
    for (int j = 0; j < 8; j++) {
        out[j * 4] = (unsigned char)(h[j] >> 24);
        out[j * 4 + 1] = (unsigned char)(h[j] >> 16);
        out[j * 4 + 2] = (unsigned char)(h[j] >> 8);
        out[j * 4 + 3] = (unsigned char)(h[j]);
    }
}

#endif /* HASH_IMPL_H */
