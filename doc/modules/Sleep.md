# Sleep

时间睡眠全局标准库（`lib/Sleep.tp`，lib 根级免 `use` 直接使用——规范 10 章查找顺序 #4）。

平台睡眠 API 无交集（Windows `Sleep` / POSIX `nanosleep`），跨平台分发为**库内头文件
形式的最小 C 桥接**（`lib/Sleep/sleep_impl.h`，经 `#include` 进生成代码，与 runtime
static-inline 同一哲学）：库零 payload（无 `#flag`，保持根级恒加载），runtime 不携带
平台工具；Windows 侧手工声明 `kernel32!Sleep` 免拉 `windows.h`，POSIX 侧 `EINTR`
打断时续睡剩余时间。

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
