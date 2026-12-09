# Sleep

时间睡眠全局标准库（`lib/Sleep.tp`，lib 根级免 `use` 直接使用——规范 10 章查找顺序 #4）。

平台睡眠 API 无交集，跨平台分发在 **C 运行时层**（`tphp_builtin.h` 的 `tphp_sleep_ms`
按目标平台条件编译）：Windows `Sleep` / POSIX `nanosleep`（`EINTR` 打断时续睡剩余时间）。
TPHP 层零条件代码、零 C payload——保持 lib 根级无 payload 文件恒加载的免 `use` 语义
（`doc/ops/compiler.md` 根级全局标准库规则）。

## sleep

- 函数: `sleep`（全局函数）
- 参数:
  - `i64 $ms` 挂起时长（毫秒）
- 返回: `void`
- 说明:
  - 挂起**当前线程**，不涉及 TPHP 运行时
  - `$ms <= 0` 立即返回（无操作，非错误）
  - 主线程挂起期间程序无响应，长睡眠放后台任务

```php
function main(): void {
    println("begin");
    sleep(500);   // 挂起 500ms
    println("end");
}
```
