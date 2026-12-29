# TPHP 语法

- TPHP 是一个**编译型**、**静态类型**的语言，语法形态借鉴 PHP。
- 类型在编译期必须唯一确定；「可能没有值」用可空类型 `?T` 表达，而不是 `null` 兜底。
- TPHP 不需要像 php 脚本那样在 `<?php ?>`包裹代码。
- TPHP 文件后缀为 `.tp`。
- 而且 TPHP 没有其他游离代码。
- TPHP 是一个`绝对内存安全(目标)`的语言。

以下是 打印出 `Hello World` 的 TPHP 代码：

```php
// 入口函数，入口规则和 c 语言一样
function main(): void {
    /* 我的第一个 tphp 程序 */
    println("Hello World");
}
```

当上面代码被编译和执行后，输出如下：

> Hello World

## 注释

1. 单行注释

```php
// 单行注释
println("Hello World"); // 也可以放在语句后面
```

2. 多行注释

使用 `/* ... */` 包裹多行注释。

```php
/*
这是多行注释
可以写多行文字
不会被执行
*/
```

3. 文档注释 (DocBlock 注释)

这是多行注释的特殊形式，用于生成 API 文档，适合描述类、函数等。

```php
/**
 * 打印问候语
 * 
 * @param string $name 用户名
 * @return string 返回问候语
 */
function sayHello($name: string): string {

    return "Hello, $name";
}
```