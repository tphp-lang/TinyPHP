# Sleep

时间睡眠安装库（`lib/Sleep/`，`use function Sleep\sleep;` 激活——规范 10 章安装库
自动加载，库依赖库迭代至不动点）。

平台睡眠 API 无交集（Windows `Sleep` / POSIX `nanosleep`），跨平台分发在**库内最小
C 桥接**（`lib/Sleep/sleep_opt.c` 按目标平台条件编译，`EINTR` 打断时续睡剩余时间）
——TPHP 层零条件代码，runtime 不携带平台工具（运行时只做语法/内存基础设施）。

## sleep

- 函数: `Sleep\sleep`
- 参数:
  - `i64 $ms` 挂起时长（毫秒）
- 返回: `void`
- 说明:
  - 挂起**当前线程**，不涉及 TPHP 运行时
  - `$ms <= 0` 立即返回（无操作，非错误）
  - 主线程挂起期间程序无响应，长睡眠放后台任务

```php
use function Sleep\sleep;

function main(): void {
    println("begin");
    sleep(500);   // 挂起 500ms
    println("end");
}
```
