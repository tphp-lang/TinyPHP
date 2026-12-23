# Hash

校验和与摘要标准库（`lib/Hash/`，安装库——`use function Hash\sha256;`）。

**C 核心**（`hash_impl.h`，~120 行）：CRC32 查表 + SHA-256（FIPS 180-4）。
必须 C 的原因：两算法依赖位运算（XOR/ROTR/SHR），规范 16 章未引入——纯 TP
逐位算术展开在 SHA-256 的 32 轮里不可用。stdlib-roadmap §4「性能较优」例外。
内存安全：只读入参缓冲区，不分配不释放不越界。

**SHA-1 为纯 TP 算术实现**（零 C）：32 位逻辑用逐位循环辅助函数模拟，
短消息（UUID v5、摘要校验）性能足够，见下节。

## CRC32

| 函数 | 签名 | 说明 |
| --- | --- | --- |
| `crc32(u8[])` | `: u32` | IEEE 802.3 校验和 |
| `crc32Str(string)` | `: u32` | 按 UTF-8 字节 |

```php
use function Hash\crc32Str;
$c = crc32Str("123456789");   // 0xCBF43926（IEEE 标准向量）
```

## SHA-256

| 函数 | 签名 | 说明 |
| --- | --- | --- |
| `sha256(u8[])` | `: u8[]` | 32 字节摘要 |
| `sha256Str(string)` | `: u8[]` | 按 UTF-8 字节 |
| `sha256Hex(u8[])` | `: string` | 小写十六进制（64 字符） |
| `sha256HexStr(string)` | `: string` | 同上 |

```php
use function Hash\sha256HexStr;
$h = sha256HexStr("abc");
// ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad
```

空输入 SHA-256：`e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855`。

## SHA-1

| 函数 | 签名 | 说明 |
| --- | --- | --- |
| `sha1(u8[])` | `: u8[]` | 20 字节摘要 |
| `sha1Str(string)` | `: u8[]` | 按 UTF-8 字节 |
| `sha1Hex(u8[])` | `: string` | 小写十六进制（40 字符） |
| `sha1HexStr(string)` | `: string` | 同上 |

```php
use function Hash\sha1HexStr;
$h = sha1HexStr("abc");
// a9993e364706816aba3e25717850c26c9cd0d89d
```

空输入 SHA-1：`da39a3ee5e6b4b0d3255bfef95601890afd80709`。

**纯 TP 算术实现**（零 C，逐位模拟 32 位逻辑）：为 `Uuid\v5`（RFC 4122
名字型 UUID）与遗留协议而备；短消息性能足够，大吞吐校验优先用 SHA-256（C 核心）。

## 限制

- **CRC32 是校验和**，非密码学（碰撞可构造）；
- **SHA-256 密码学强度**，适合完整性/内容寻址/口令派生前加盐；
- **SHA-1 不应用于新用途**（碰撞攻击已实用化）——仅供 RFC 4122 v5 与遗留协议兼容；
- 无 MD5（P2，兼容旧协议用，标「非密码学」）；
- 无 HMAC/PBKDF2（Crypto P2）。

## 稳定性

用例：`tests/cases/lib_hash.tp`（IEEE CRC 向量 + FIPS SHA-256 向量 +
SHA-1 空输入/abc/fox/双块 FIPS 向量）。
