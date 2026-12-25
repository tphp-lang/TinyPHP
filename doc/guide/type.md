# 类型

> 语法细则以 [grammar/](../grammar/) 03/05/08/11/14/17 章为准；本文档讲实现视角的 C 层映射。

## 类型总表

| tphp 类型 | C 类型 | 说明 |
| ---- | ---- | ---- |
| bool | bool | true/false |
| string | String | 不可变；SSO ≤23 字节内联，超限走堆 slot（slot 头引用计数） |
| i8 / i16 / i32 / i64 | int8_t / int16_t / int32_t / int64_t | 定宽有符号整数（一等类型） |
| u8 / u16 / u32 / u64 | uint8_t / uint16_t / uint32_t / uint64_t | 定宽无符号整数 |
| int | int32_t | `i32` 别名 |
| f32 | float | 32 位浮点 |
| f64 | double | 64 位浮点 |
| float | float | `f32` 别名 |
| void | void | 无返回值标记；不是值类型 |
| null | void* | 空值字面量；只能赋给可空类型 `?T` |
| T[] | Array* | 泛型数组（引用类型，见下文） |
| fn(T, U): R | Callable | 函数类型：闭包 / 具名函数适配（双字 {fn, env}，doc/guide/closure.md） |
| 类类型 | tphp_class_X* | 编译期单态化为 C struct，变量为指针，可为 null |
| 枚举类型 | tphp_class_X* | case 单例集（对象引用语义，见下文枚举一节） |
| 接口类型 | TphpIface | Go itab 风格胖指针（对象指针 + 方法表），可为 null |
| struct | tphp_class_X（值） | 值语义复合类型：纯字段 C struct，赋值即拷贝，无对象头 |
| ?T | 指针（引用型）/ tphp_opt_<T>（值型） | 可空：引用型同指针（null = NULL）；值型 tag 结构 {ok, v} |
| weak<T> | tphp_class_X*（同 T 指针） | 弱引用观察者：weak_count 钉壳不持强引用；?-> 判死短路、->upgrade() 取 ?T |
| voidptr | void * | C `void *` 不透明句柄（18 章；`C_` 句柄如 `C_FILE` 同表示、互赋免转换） |
| &T | T * | 指针（18 章）：`&$var` 取地址（借用）、`*p` 解引用；`?&T` 同引用型可空 |
| cfun(T): R | typedef tphp_cfn_N | 单字 C 函数指针（18 章；区别于 `fn` 双字 Callable{env}），`?cfun` 同引用型可空 |

## 变量声明与推导

声明格式 `[var] $name[:Type] [= 值];`（规范 03 章）：有类型无值取默认值；
无类型有值自动推导；无类型无值编译错误。类/struct 成员用前缀形式
`public int[] $items;`（规范 12 章）。

## 可空与 !T

- `?T`：任意类型可空化；判空收窄（`!= null` 分支、`== null` 守卫）、`?->` 可空链（规范 14 章）
- `!T`：仅返回位置——「成功返回 T 或 panic」；函数体内 `error()` 为软 raise，
  调用方 `or {}` 捕获（规范 15 章）；`: !` 简写 = `!void`

## 字符串

不可变值类型：赋值即结构体拷贝，内容永不修改；≤23 字节走 SSO 内联（无堆分配），
更长的堆字符串以逐串 slot 引用计数管理（归零即回收），`.rodata` 字面量永不释放。
`is_local` 区分 SSO 内联与堆分配；`is_lit` 标记 .rodata 字面量（永不释放）。

```c
typedef struct {
    union {
        char *data;
        char  local[STR_SSO_MAX+1]; // SSO inline buffer (when is_local)
    } u;
    int   length;
    bool  is_local;
    bool  is_lit;                // true for .rodata string literals — never free()
} String;
```

## 数组

纯列表：0 起始连续存储，仅整数下标，越界即运行时报错（无字符串键容器）。
所有 `T[]` 共享同一个泛型结构（voidptr + element_size 方案），
元素访问由编译器按静态元素类型生成带越界检查的辅助函数调用。

```c
typedef struct {
    int32_t length;
    int32_t capacity;
    int32_t refcount;
    int32_t element_size;
    int32_t elem_flags;     // 0=裸值 1=元素是 Array* 2=元素是对象指针 3=元素是 TphpIface 胖指针（释放嵌套引用用）
    void *data;
    void (*elem_ref)(void *item);   // 带堆字段的 struct 元素：字段级 incref（编译器创建点写入）
    void (*elem_dtor)(void *item);  // 同上：字段级 unref（unref/clear/覆盖写/insert 按元素调用）
} Array;
```

引用语义：赋值共享同一底层数组（指针拷贝）；字面量容量按元素个数起（push 倍增）。
元素为接口/类时释放逐元素 unref；元素为带堆字段的 struct 时经 `elem_ref/elem_dtor`
钩子逐元素字段级引用计数（push/insert 走借用语义补 incref，pop/removeAt 所有权
随元素移出）。foreach / map / filter / sort 等容器方法对 struct 元素同样可用。

## 枚举

`enum Name: int|string`（backed）或 `enum Name`（纯）声明 case 单例集——
case 是**唯一的实例**，`==` 即指针恒等；可带方法（`$this` 可用）与接口实现。
完整语义见规范 11 章。

```c
typedef struct {
    TPHP_OBJECT_HEAD
    String name;         /* case 名；int backing 时 value 字段为 int32_t */
    String value;        /* 仅 backed 枚举 */
} tphp_class_Suit;
```

- **单例生命周期**：case 对象经 `tphp_object_alloc_static` 分配（巨量初始引用、
  不进内存统计）——进程期常量数据，借用/赋值的引用计数插桩对它无副作用
- **只读成员**：`->name` / `->value`（backed）编译期拦截写入；纯枚举无 `value`
  （backing 省略时 `->value` 为声明序 0/1/2…）
- **合成静态方法**：`values(): Name[]`（按声明序，规范 11 章）
## struct

值语义复合类型（规范 17 章）：C 层为纯字段结构体（无对象头/refcount），
赋值即逐字段拷贝；堆字段（数组/类/接口）拷贝时编译器插桩字段级 incref
（`structRcHelper`）。可实现接口——赋给接口变量时整值装箱到堆
（`tphp_box_M{TPHP_OBJECT_HEAD; tphp_class_M value}`）。

## 内存模型

- 字符串堆内存为逐串 malloc 的 slot（头 8 字节引用计数），归零即回收；

- 数组 / 对象按引用计数自动回收（见 [memory.md](memory.md)）；
- 全局常量（含数组常量）与枚举 case 为进程期 immortal。

## 类型规则

- 条件（if / for / match 守卫 / 三元 / 逻辑运算）要求严格的 bool
- 隐式转换只允许数值宽化（i32 → i64、f32 → f64 等，含 int → f64）；
  其余一律显式强转 `(T)$v`；float 变量/表达式赋给 f32 损失精度须显式强转
- `int / int` 按 C 语义整除；无 `**` 位运算等（规范 16 章运算符集）
- `==` 即恒等（类型编译期固定，无 `===`）
