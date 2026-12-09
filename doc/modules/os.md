# os

平台信息标准库（`lib/os/`，安装库——`use function os\userOs;` 等按命名空间激活，
见 `doc/ops/compiler.md` 安装库自动加载）。

**纯 TPHP 实现，零 C 代码**：平台信息来自编译期预定义常量 `TPHP_OS` / `TPHP_ARCH`
（规范 07 章，编译器按 CLI `-os`/`-arch` 注入）。结果反映**编译目标**平台
（交叉编译随目标一致，非编译主机），零运行期开销。

## userOs

- 函数: `os\userOs`
- 参数: 无
- 返回: `string` —— `"windows"` / `"linux"` / `"darwin"`（规范 18 章 §4 平台名）
- 说明:
  - 编译期确定、运行期常量；交叉编译时随 `-os` 目标变化
  - 常用于平台差异逻辑分支（路径、API 选择）与诊断输出

## userArch

- 函数: `os\userArch`
- 参数: 无
- 返回: `string` —— `"x86_64"` / `"i386"` / `"arm64"`（规范 18 章 §4 架构名）
- 说明:
  - 同上；未知目标返回 `"unknown"`

```php
use function os\userOs;

function main(): void {
    println("target: " + userOs());
    if (userOs() == "windows") {
        println("win path");
    }
}
```
