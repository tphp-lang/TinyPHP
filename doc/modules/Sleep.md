# Sleep

时间睡眠全局标准库（`lib/Sleep.tp`，lib 根级免 `use` 直接使用——规范 10 章查找顺序 #4）。

平台睡眠 API 无交集，平台分发经 18 章 §4：`#if` 条件版 extern 声明 +
`$if` 编译期条件代码——Windows `Sleep` / POSIX `nanosleep` 循环（`EINTR` 续睡剩余时间），零 C payload。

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
