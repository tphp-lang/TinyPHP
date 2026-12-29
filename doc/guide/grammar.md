# 语法速查（doc 内 EBNF 概览）

> **权威规范 = [grammar/](../grammar/) 18 章**（原 TinyPHPGrammar 仓，已纳入本仓；除非规范写得有问题，实现严格按规范）。
> 本文是便于快速导航的语法速查，与规范冲突时以规范为准。

## 词法

- 文件后缀 `.tp`；**无 PHP 标签**（`<?php` 报编译错）
- 注释：`//` 行注释、`/* */` 块注释；单 `#` 除预处理指令（`#include` `#flag` `#if`
  `#elseif` `#else` `#pkgconfig` 与 `#[export]` 注解，18 章）外一律报错
  （`##` 是管道占位符 token）
- 字符串：单引号（无插值）、双引号（`$var` / `{$expr}` 插值，`\{` 转义字面量）；
  heredoc（`<<<EOF`，规范 06 章）：结束标识顶格独自占一行，不带引号/带双引号 =
  双引号语义（插值 + 转义），带单引号 = 原文（不解释变量与转义），体内单双引号免转义
- 关键字小写敏感；常量名大小写为风格建议（07 章：建议全大写，小写合法；常量与变量由 `$` 前缀区分）

## 顶层结构

```ebnf
file        = [namespace ";"] , { use | toplevel } ;
namespace   = "namespace" , qualifiedName ;              (* 每文件最多一个、须为第一条声明 *)
use         = "use" , [ "function" | "const" ] , import , ";" ;
import      = qualifiedName , [ "as" IDENT ]             (* 普通导入 *)
            | qualifiedName , "\{" , importItem , { "," , importItem } , "\}" ;  (* 分组 *)
toplevel    = funcdecl | classdecl | structdecl | interdecl | enumdecl | constdecl
            | externfn | directive | attribute ;            (* 互操作三项见 18 章 *)
externfn    = "extern" , "fn" , "C_" , IDENT , "(" , [ params ] , ")" , [ ":" , rettype ] , ";" ;
directive   = ("#include" , ("<" , IDENT , ">" | '"' , ... , '"'))
            | "#flag" , [ IDENT ] , { arg }
            | "#if" , cond , "{" , { directive } , "}" , [ "#elseif" ... | "#else" ... ]
            | "#pkgconfig" , { arg } ;                      (* 仅文件顶层 *)
attribute   = "#[export" , [ "(" , STRING , ")" ] , "]" , funcdecl ;
constdecl   = [ "const" ] , IDENT , [ ":" type ] , "=" , literal , ";" ;  (* const 关键字可省 *)
```

## 函数（04 章）

```ebnf
funcdecl    = "function" , IDENT , "(" , [ params ] , ")" , [ ":" , rettype ] , ( block | ";" ) ;
rettype     = type | "!" , [ type ] ;                     (* !T / ": !" = !void *)
param       = [ "..." | "&" ] , "$" , IDENT , ":" , type , [ "=" , literal ] ; (* name-first，默认值须字面量；& 与 ... 互斥 *)
```

- `!T` 函数体内 `error()` 为软 raise；`: !` 简写 = `!void`
- 引用参数 `int &$x`：借用语义，禁 `?T` / string / 默认值 / `...` 组合

## 类型（03/05/08/14 章）

```ebnf
type        = [ "?" ] , typeprimary , { "[" "]" } ;       (* ?作用于其后完整类型：?int[] = 可空数组 *)
typeprimary = "bool" | "string" | "i8".."i64" | "u8".."u64" | "int" | "f32" | "f64" | "float"
            | "void" | "null" | "array"                  (* elem: T[]；elem 可空: (?T)[] *)
            | "fn" , "(" , [ type , { "," , type } ] , ")" , [ ":" , type ]   (* fn 类型 *)
            | qualifiedName ;                            (* 类 / 接口 / 枚举 / struct *)
```

- `int` = `i32` 别名、`float` = `f32` 别名；数值隐转仅宽化，收窄须 `(T)` 强转
- 变量声明 `[var] $name[:Type] [= 值];`（无类型无值编译错）；类成员用前缀 `public int[] $items;`

## 语句与控制流（09 章）

```ebnf
stmt        = if | for | match | goto | localconst | exprstmt | block ;
if          = "if" , "(" expr , ")" , block , { "elseif" ... } , [ "else" ... ] ;   (* 兼表达式 *)
for         = "for" , "(" , (
                [ decl ] , ";" , expr , ";" , expr        (* 经典三段；首段可空条件 for(true) *)
              | expr , ".." , expr , "as" , ["$k" "=>"] "$v"    (* 范围 0..4 as $i，闭区间 *)
              | expr , "as" , ["$k" "=>"] "$v"                  (* 数组迭代；循环变量是副本 *)
              ) , ")" , block ;                            (* for 兼表达式：块尾表达式为值 *)
match       = "match" , "(" expr , ")" , "{" , { pattern , "=>" , ( expr | block ) , "," } , "}" ;
goto        = "goto" , IDENT , ";" ;                      (* 禁跳入更深的块 *)
```

- 控制流收敛：无 `while` / `do-while` / `switch` / `foreach`（for 六式 + match 覆盖）
- `match` 全模式穷尽；范围模式 `1..5 => ...`；对象使用模式（17 章）

## 表达式与运算符（16 章，优先级 1→14）

```
赋值 = += -= *=        （右结合）
or {}                  （错误兜底块，15 章）
||  &&                 （短路；&& 右侧参与收窄）
==  !=                 （== 即恒等；无 ===）
<  >  <=  >=
in  !in                （成员判断：数组按元素 / 字符串按子串）
..                     （范围，配合 for / match）
+  -                   （string + string 拼接；string+标量须 strval）
*  /  %                （int / int 整除）
instanceof
!  -(一元)  (T)强转
|>                     （管道：左值默认插入首参；## 占位符标记插入位，至多一次）
++  --  后缀
->  ?->  ::  下标  调用
```

- 无位运算、`**`、`?:` 短三元、`.` 拼接（解析期拒绝 + 替代写法提示）
- 条件（if/for/三元/逻辑）要求严格 bool

## 错误处理（15 章）

```ebnf
orblock     = expr , "or" , "{" , { stmt } , [ expr ] , "}" ;
```

- `?T or {}`：空值兜底（块内 `$x` 收窄为 T；`ERR` 不可用）
- `!T or {}`：错误兜底（块内 `ERR` = 错误消息 string，只读）
- `error()` 在 `!T` 函数体内 = 软 raise，其余上下文 = 硬 panic；无 `throw`

## 类与对象（12 章）

```ebnf
classdecl   = "class" , IDENT , [ "extends" , IDENT ] , [ "implements" , ident , { "," , ident } ] , "{" , { member } , "}" ;
member      = { vis | "static" } , ( method | prop | classconst ) ;
method      = "function" , IDENT , "(" , [ params ] , ")" , [ ":" , rettype ] , block ;
prop        = [ "var" ] , "$" , IDENT , [ ":" type ] , [ "=" , literal ] , ";" ;   (* $ 开头为属性，var 可省 *)
classconst  = [ "const" ] , IDENT , [ ":" type ] , [ "=" , literal ] , ";" ;   (* 非 $ 开头为常量，const 可省 *)
ctor        = vis , "function" , "__construct" , "(" , [ promoted | params ] , ")" , block ;   (* 提升参数 private $x: int *)
```

- 单继承 + 多接口实现；`parent::` / `self::` / `static::`（延迟静态绑定，规范 12 章）
- `: self` 返回类型 = 声明类；常量可被子类覆盖（类型必须相同、可见性不可收窄）
- 无 `abstract` / `final` / `trait`；`__destruct` 用户析构先于字段释放

## 接口（13 章）

```ebnf
interdecl   = "interface" , IDENT , [ "extends" , ident , { "," , ident } ] , "{" , { imember } , "}" ;
imember     = [ "public" ] , [ "static" ] , "function" , IDENT , "(" , [ params ] , ")" , [ ":" , type ] , ";"   (* 无方法体 *)
            | [ "public" ] , [ "var" ] , "$" , IDENT , [ ":" type ] , [ "=" , literal ] , ";"   (* 属性契约：不占存储 *)
            | [ "const" ] , IDENT , [ ":" type ] , [ "=" , literal ] , ";" ;       (* 常量默认值 *)
```

- 成员必须 public；`new I()` 编译错；无默认值（接口类型必须初始化，`?I` 合法）
- **接口静态方法**：`public static function create(): self;`——实现类必须提供同签名方法
- **`: self` 延迟绑定**：接口方法返回 self = 实现类（经接口调用时静态类型为接口本身）
- 属性契约：实现类可覆盖（类型相同）；省略时编译器按契约合成（沿用接口默认值）
- 接口常量：实现类可覆盖（类型相同）；经接口名访问恒为接口值
- struct 也可实现接口（赋值时装箱）

## 枚举（11 章）

```ebnf
enumdecl    = "enum" , IDENT , [ ":" , ("int" | "string") ] , [ "implements" ... ] ,
              "{" , { "case" , UIDENT , [ "=" , literal ] , ";" | member } , "}" ;
```

- case = 单例对象（`==` 即恒等）；backed 值必须显式且唯一；纯枚举 `->value` = 声明序 0/1/2
- `->name` / `->value` 只读；`values()` 遍历（规范 11 章）
- 打印形式 `Color::Red`；不提供 dump/clone；case 先于方法声明

## struct（17 章）

```ebnf
structdecl  = "struct" , IDENT , [ "implements" ... ] , "{" , { member } , "}" ;
```

- 值语义：赋值即拷贝；无继承、无 `?->` 接收者装箱外边界按装箱语义
- 字面量 `Point{x: 1.0, y: 2.0}`；裸调用 `Point(...) ≡ new`（有 `__construct` 时）
- 无 `__construct` 时用字面量初始化；赋给接口变量时装箱

## 命名空间（10 章）

- 每文件最多一个 `namespace`，须为第一条声明
- 多文件编译时 namespace 必须与相对公共根目录的路径一致；单文件不校验
- 裸名解析：类不回退全局（PHP 语义）；函数/常量回退全局；
  `use` 导入的类别名参与裸构造 `Point(...)` 与字面量 `Point{...}` 解析

## CLI

```
tphp [build|run] <file.tp ... | 目录> [-o path] [--emit-c] [--mem-stats]
                           [--cc tcc|gcc|clang] [-os windows|linux|darwin] [-arch x86_64|i386|arm64]
                           [--no-main] [-shared] [--cflag <arg>]
```

入口 = 含 `function main` 的文件；目录 = 递归收集 `.tp`（跳过 vendor/build/隐藏目录）。
