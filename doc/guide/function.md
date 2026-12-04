# 内置函数

内置函数刻意保持极小：输出、类型转换与少量工具。其余能力一律是
**方法**——字符串 25 个、数组 32 个方法（规范 06/08 章），
见 [doc/guide/grammar.md](grammar.md) 对应章节；调试检视用 `dump(depth)`（编译器生成成员）。

| 函数 | 签名 | 说明 |
| ---- | ---- | ---- |
| `println` | `(T $v): void`（T 任意可打印类型） | 输出 + 换行；数组递归打印 `[1, 2, 3]`、枚举 `Color::Red`、对象/接口打印运行时类名 |
| `print` | `(T $v): void` | 输出，不换行 |
| `printf` | `(string $fmt, ...$args): void` | 格式化输出；**格式串必须是字面量**，转换符编译期校验（`d s f e x X o c` + `%%`） |
| `strval` | `(T $v): string` | 转字符串（整值浮点补 `.0`，如 `7.0`） |
| `intval` | `(T $v): int` | 转 int（截断） |
| `floatval` | `(T $v): float` | 转 float（f32） |
| `boolval` | `(T $v): bool` | 转 bool |
| `sqrt` | `(float $v): float` | 平方根 |
| `error` | `(string $msg)` | `!T` 函数体内 = 软 raise（调用方 `or {}` 捕获）；其余上下文 = 硬 panic（规范 15 章） |
| `clone` | `(T $v): T` | 数组深拷贝 / 对象共享（incref）；枚举不提供 clone |
| `TPHP_VERSION` | 常量 | `"0.3.0"` |

`println` / `print` / `printf` 为内置保留名，不可重定义、不可作值传递。
内置函数不可被用户同名函数遮蔽。

例子：

```php
println("n = " + strval(42));   // n = 42
printf("%d %s %.2f\n", 7, "hi", 1.5);
println([1, 2, 3]);             // [1, 2, 3]
println(strval(1.0 / 3.0));     // 浮点打印带足够精度
```
