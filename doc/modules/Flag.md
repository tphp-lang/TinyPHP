# Flag

命令行解析标准库（`lib/Flag/`，安装库——`use function Flag\parse;`）。

**纯 TP、零 C**。Go `flag` 的克制形态：声明式注册 + `parse()` 一次性解析。
不做子命令/嵌套/自定义类型。依赖 `Os\args()`（§3.7）。

## 用法

```php
use function Flag\intFlag;
use function Flag\stringFlag;
use function Flag\boolFlag;
use function Flag\parse;
use function Flag\getInt;
use function Flag\getString;
use function Flag\getBool;
use function Flag\positionals;

function main(): void {
    intFlag("port", 8080, "listen port");
    stringFlag("name", "tphp", "app name");
    boolFlag("verbose", false, "verbose output");

    if (!parse()) {
        println("bad flags");
        return;
    }

    $port = getInt("port") or { error(ERR); };
    $verbose = getBool("verbose") or { error(ERR); };
    $rest = positionals();       // 非 flag 参数
}
```

命令行语法（Go 风格）：

```
--port 8080      --port=8080      -port 8080
--verbose        --verbose=false
arg1 arg2        → positionals()
```

## API

| 函数 | 签名 | 说明 |
| --- | --- | --- |
| `intFlag(name, default, help)` | `: ?bool` | 注册 int flag；失败（重复/parse 后）→ `null` |
| `stringFlag(name, default, help)` | `: ?bool` | 注册 string flag |
| `boolFlag(name, default, help)` | `: ?bool` | 注册 bool flag（`--verbose` 省值 = true） |
| `parse()` | `: bool` | 解析 `Os\args()`（跳过 argv[0]）；`false` = 未知 flag/缺值/重复 parse |
| `positionals()` | `: string[]` | 非 flag 参数 |
| `getInt(name)` | `: ?int` | 取值；未注册 → `null` |
| `getString(name)` | `: ?string` | 同上 |
| `getBool(name)` | `: ?bool` | 同上 |
| `usage()` | `: string` | 帮助文本 |

边界用 `?T` 返回 `null`（预期内：未注册/重复注册），不走 error 通道。

## 限制

- **单层 flag**：无子命令、无 flag 组（`-abc`）、无短别名；
- **全局单实例**：一次 `parse()`，与 Go `flag` 同款；
- **int 解析**：手写 ASCII 转换（`intval` 只收 float）；非法字符截断到合法前缀；
- **无自动 help/version**：`usage()` 返回文本，打印由调用方决定。

## 稳定性

用例：`tests/cases/lib_flag.tp`（注册/默认值/usage/二次 parse 拒绝）。
