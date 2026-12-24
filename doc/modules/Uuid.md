# Uuid

UUID 标准库（`lib/Uuid/`，安装库——`use function Uuid\v4;`）。

RFC 4122 的 **v4（随机）** 与 **v5（名字型）** 两种版本。**纯 TP、零 C**：
v4 随机源为 `Crypto\randomBytes`（CSPRNG，2026-12-24 起——旧 `Rand` PRNG 已升级），v5 摘要为 `Hash\sha1`（纯 TP 算术实现）。

## 用法

```php
use function Uuid\v4;
use function Uuid\v5;
use const Uuid\NS_DNS;

$id = v4();                              // 随机 UUID
$web = v5(NS_DNS, "www.example.com");    // 确定性：同输入 → 同 UUID
```

## API

| 函数 / 常量 | 签名 | 说明 |
| --- | --- | --- |
| `v4()` | `: string` | 随机 UUID（版本 4） |
| `v5($ns, $name)` | `(string, string): !string` | 名字型 UUID（版本 5）；`$ns` 非法 → error |
| `NS_DNS` / `NS_URL` / `NS_OID` / `NS_X500` | `string` | RFC 4122 §4.3 预定义命名空间 |

### 参数说明

- `v5` 的 `$ns`：命名空间 UUID 字符串。接受规范形式（`8-4-4-4-12`），
  允许省略短横线、大小写混排；无法解析出 16 字节 → error。
- `v5` 的 `$name`：名字，按 UTF-8 字节参与摘要。空串合法。

### 返回值说明

- 均输出**规范 8-4-4-4-12 小写形式**（36 字符，含版本位与 RFC 4122 变体位）。
- `v5` 是确定性的：同 `$ns` + 同 `$name` → 相同 UUID；换任一输入即变。

## 限制

- `v4` 随机源为 `Crypto\randomBytes`（OS 熵源 CSPRNG）——安全令牌场景可用；
- 仅提供 v4/v5；v1（含 MAC 时间戳）、v7（时间有序）等未提供；
- 输出恒为小写规范形式，不含 `urn:uuid:` 前缀与大写/无短横变体（自行替换即可）。

## 稳定性

用例：`tests/cases/lib_uuid.tp`（RFC 4122 v5 官方向量、v4 形态与唯一性、
确定性、非法命名空间 error 兜底、43 字节长名字覆盖堆串路径）。
