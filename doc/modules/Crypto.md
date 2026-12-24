# Crypto

密码学标准库（`lib/Crypto/`，安装库——`use function Crypto\hmacSha256HexStr;`）。

**Hash 的安全延伸**：HMAC 认证、常数时间比较、CSPRNG 密码学随机。
定位与分工：`Hash` = 完整性校验（crc32/sha256/sha1）；`Rand` = 非密码学伪随机；
本库 = 认证与密码学随机。

## 用法

```php
use function Crypto\hmacSha256HexStr;
use function Crypto\constantTimeEq;
use function Crypto\randomHex;

// HMAC-SHA256 签名（API 鉴权、Webhook 校验）
$sig = hmacSha256HexStr($secret, $payload);
$ok = constantTimeEq($sig, $got);             // 恒时比对，防时序侧信道

// 密码学随机（令牌、盐、nonce）
$token = randomHex(32);                       // 64 字符十六进制
```

## API

| 函数 | 签名 | 说明 |
| --- | --- | --- |
| `hmacSha256($key, $data)` | `(u8[], u8[]): u8[]` | HMAC-SHA256 认证码（32 字节，RFC 2104） |
| `hmacSha256Str($key, $data)` | `(string, string): u8[]` | 同上（按 UTF-8 字节） |
| `hmacSha256Hex($key, $data)` | `(u8[], u8[]): string` | 十六进制小写摘要（64 字符） |
| `hmacSha256HexStr($key, $data)` | `(string, string): string` | 同上（按 UTF-8 字节） |
| `constantTimeEq($a, $b)` | `(string, string): bool` | 常数时间比较（时序侧信道防御） |
| `randomBytes($n)` | `(int): u8[]` | CSPRNG 随机字节（OS 熵源） |
| `randomHex($n)` | `(int): string` | CSPRNG 随机字节的十六进制形式 |

## 实现要点

- **HMAC**：块 64 字节，key > 64B 先 sha256（RFC 4868 同款）。**C 小桥**——
  规范 16 章无位运算，ipad/opad 的 XOR 是唯一 C 依赖刀口（复用 `Hash` 的
  sha256 C 核心，零新依赖）；
- **constantTimeEq**：纯 TP 逐字节平方差累计，无分支无提前返回。长度不等立即
  false（长度非秘密——MAC/摘要定长）。**签名比对一律用本函数，不用 `==`**；
- **CSPRNG**：Windows BCryptGenRandom（bcrypt.dll 动态加载）→ RtlGenRandom 兜底；
  POSIX `/dev/urandom`。**熵源不可用 → panic**（宁可不给，不静默降级——
  静默降级到伪随机的"安全随机"比 panic 危险得多）；
- `randomBytes(n <= 0)` 返回空数组；上限 50MB。

## 限制

- 仅 HMAC-SHA256 与 SHA-2 族配套；HMAC-SHA1（遗留协议）未提供（`Hash\sha1`
  可手搓，但新设计一律 SHA-256）；
- 无非对称原语（RSA/Ed25519）与密钥协商——超标准库定位，需要时走 C 扩展；
- `randomBytes` 无种子 API（OS 熵源即种子）。

## 稳定性

用例：`tests/cases/lib_crypto.tp`（RFC 4231 Test Case 1/2 精确向量、fox 向量、
长 key 走散列路径、空 key/空 data 边界、constantTimeEq 真/假/空串、CSPRNG
长度/唯一性/零长）。
