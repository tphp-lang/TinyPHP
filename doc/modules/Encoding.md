# Encoding

编解码标准库（`lib/Encoding/`，安装库——`use function Encoding\base64Encode;`）。

**纯 TP、零 C**：24 位打包用乘除/取模（规范 16 章未引入 `<< >> &`），
不依赖任何 C 编解码器。`decode` 同时接受标准与 URL-safe 字母表。

## Base64

| 函数 | 签名 | 说明 |
| --- | --- | --- |
| `base64Encode(data, urlSafe = false)` | `(u8[], bool = false): string` | 标准字母表 + `=` 填充；`urlSafe` 用 `-_` 且**无**填充 |
| `base64Decode(s)` | `(string): ?u8[]` | 标准/URL 字母表均可，`=` 填充可选；非法 → `null` |

```php
use function Encoding\base64Encode;
use function Encoding\base64Decode;

$data: u8[] = [77, 97, 110];
$s = base64Encode($data);          // "TWFu"（RFC 4648）
$back = base64Decode($s) or { println("bad"); return; };
```

向量与语义：

- `"Man"` → `"TWFu"`、`"Ma"` → `"TWE="`、`"M"` → `"TQ=="`（RFC 4648）；
- 解码接受有/无 `=` 填充、URL-safe `-`/`_`；
- 长度模 4 余 1、非法字符 → `null`（坏输入属预期内，不走 error）。

## Hex

| 函数 | 签名 | 说明 |
| --- | --- | --- |
| `hexEncode(data)` | `(u8[]): string` | **小写**十六进制 |
| `hexDecode(s)` | `(string): ?u8[]` | 大小写均可；奇数长度/非法字符 → `null` |

```php
use function Encoding\hexEncode;
use function Encoding\hexDecode;

$h = hexEncode($data);             // "000f10ff"
$back = hexDecode($h);
```

## 限制

- Base64 **不**处理换行/空白（输入须是干净的编码串）；
- 字符串 ↔ 字节：需要先 `byteAt`/`substrBytes` 或显式建 `u8[]`；
  `string` 便捷重载 P1；
- 无 Base32/URL 编码/CSV/XML（P2，见 stdlib-roadmap）。

## 稳定性

用例：`tests/cases/lib_encoding.tp`（RFC 向量、URL 字母表、往返、非法输入）。
