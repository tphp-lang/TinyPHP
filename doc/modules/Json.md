# Json

JSON 编解码基础库（底层 yyjson）。使用前 `use Json;` 激活安装库；加载与单态实现属编译器架构行为，见 `doc/ops/compiler.md`。

## Json 类

### decode

- 静态方法: `static decode`
- 参数: 
  - `string $json` 解码的 JSON 字符串（字面量或变量；中间表达式先赋给变量）
- 返回: `!T` —— T 为赋值位推导出的目标类型（struct/class，编译期推导、不传类型实参）
- 说明:
  - 必须出现在带后置类型的赋值位：`$x:T = Json::decode($s) or { ... }`，裸调用为编译错误
  - 失败语义按规范 15 章 `!T`：`or { ... }` 兜底（块内 `ERR` 为错误消息），不写 `or` 运行时 panic
  - class 目标直接分配并按属性默认值填充，不调用构造器
  - 字段类型白名单（递归）：bool / 整型（除 u64）/ f32 / f64 / string / struct / class / 数组 / `?T`；enum、接口、指针、fn 编译期拒绝
- 映射规则:
  - 类型不符 → 运行时错误 `field ver: expected int[], got string`
  - 缺字段且无默认值 → `missing required field ver`；有默认值则用默认值
  - JSON 多余字段忽略；嵌套 struct/class 递归解码
  - 整型按目标宽度做范围检查；f64/f32 接受 JSON 整数与小数，int 拒绝小数（`expected int, got number`）

```php
use Json;

struct User { 
  public string $name; 
  public int[] $ver; 
  public bool $ok; 
}

function main(): void {
    $str = "{\"name\":\"Tiny\",\"ver\":[1,0,3],\"ok\":true}";
    $doc:User = Json::decode($str) or { error(ERR); };  // 必须指定目标结构体类型
    println($doc->name); // Tiny
}
```

### encode

- 静态方法: `static encode`
- 参数: 
  - `struct T $value` 结构体/对象（按实参静态类型分发：struct 与 class 均支持）
  - `bool $pretty = false` 可选，多行缩进格式化输出
- 返回: `string` JSON 字符串
- 说明:
  - 实参须为 struct/class 的**变量、属性或数组元素**（取址借用；临时值先赋给变量）
  - pretty 为第二可选参数，按实参透传

```php
use Json;

struct User { public string $name; public int[] $ver; public bool $ok; }

function main(): void {
    $str = "{\"name\":\"Tiny\",\"ver\":[1,0,3],\"ok\":true}";
    $doc:User = Json::decode($str) or { error(ERR); };  // 必须指定目标结构体类型
    println($doc->name); // Tiny
    println(Json::encode($doc));         // 按实参静态类型分发（struct/class 单态）
    println(Json::encode($doc, true));   // pretty
}
```
