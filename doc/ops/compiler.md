# 编译器

```sh
  _____ _             ____  _   _ ____
 |_   _(_)_ __  _   _|  _ \| | | | |_) |
  | | | | '_ \| |_| | |_| | |/ / _ \|  __/
  |_| |_|_| |_|\__, |_| |_| /_/ \_\_| |_|
                |___/

用法: tphp [命令] [file.tp ... | 目录] [选项]

命令:
  build         编译为可执行文件（默认）
  run           编译后立即运行生成的可执行文件（仅本机目标）

选项:
  -o <path>     输出路径（默认当前目录 <入口文件名>[.exe]；C 源码默认输出到 build/，
                -o 时与产物同目录）
  --emit-c      只生成 C 源码，不调用 C 编译器
  --mem-stats   退出时打印内存分配/释放统计（leaks=N）
  --cc <name>   C 编译器：tcc（默认）/ gcc / clang
  -os <name>    目标系统：windows / linux / darwin（macOS 宿主默认 darwin）
  -arch <name>  目标架构：x86_64（默认）/ i386(windows) / arm64(linux)
  --no-main     不生成 main()（库模式，供固件/宿主程序调用）
  -shared       构建无依赖动态库（.so/.dll/.dylib，配合 #[export] 供 C 宿主链接，规范 18 章；兼容 --shared 别名）
  --cflag <arg> 透传参数给 C 编译器（可多次使用）
  --config <path> APK 打包配置（android.json：包名/应用名/版本/图标/签名/权限；仅 -os android；
                  可选——缺省自动探测入口 .tp 同目录的 android.json，无则内置默认值）

帮助:
  -h, --help    显示帮助
  -v, --version 显示版本
```

> - 文件必须是 `*.tp` 文件；可传多个文件或一个目录（目录 = 递归收集全部 `.tp`，
>   跳过 `vendor/`、`build/`、`.git/` 与任何以 `.` 开头的隐藏目录）
> - 命令可省略（默认 `build`）
> - 入口 = 含 `function main` 的文件（产物命名取入口文件，与参数顺序无关）

## 命令

```sh
tphp build index.tp             # 单文件（build 为默认，可省略）
tphp run index.tp               # 编译并立即运行

tphp build index.tp config.tp ...   # 多文件（其余 *.tp 免 import 直接可见）
tphp build . -o app             # 目录输入：当前目录递归收集项目 *.tp（跳过 ignore 目录）
tphp run .                      # 目录输入并立即运行
tphp pkg init|add|remove|install|update|list   # 项目包管理（见“项目包”节）
```

## 选项

```sh
tphp build index.tp -o out.exe      # 输出路径（C 源码与产物同目录）
tphp build . --emit-c               # 只生成 C 源码（build/ 目录）
tphp build index.tp --mem-stats     # 退出打印内存统计（leaks=N）
tphp build main.tp -os linux -arch arm64   # → Linux arm64 静态 ELF（musl）
tphp build main.tp --no-main        # 库模式：不生成 main()，只输出 C 源码
```

## 多文件与命名空间

- 多文件合并编译为同一程序，符号免 import；入口 = 含 `function main` 的文件
- 每文件最多一个 `namespace` 声明，须为文件第一条声明
- **多文件编译时 namespace 必须与相对公共根目录的路径一致**
  （全部输入的公共根目录为基准，如 `math/geometry.tp` → `namespace math;`）；
  单文件编译不校验路径映射
- 入口文件用 `use` 导入其他命名空间的类/函数/常量（支持 `as` 别名、
  `function` / `const` 前缀与 `use A\{B, C as D, function f, const K}` 分组语法），
  也可直接写全限定名
- 单文件输入（如 `tphp build main.tp`）只编译显式列出的 `.tp`（`use` 自动收集仅限
  安装库 `lib/` 与 `vendor/` 包根，见下节）；项目内多文件用显式列文件或目录输入 `.`
- **目录输入 `.` 的跳过规则**：跳过 `vendor/`、`build/`、`ext/`、`.git/` 与隐藏目录，
  并跳过 `tphp.json` 的 `ignore` 黑名单（以最近 `tphp.json` 所在目录为相对基准，
  如 `"ignore": ["examples/"]`）与默认编译忽略 `scripts/`、`tests/`、`.tphp-build/`；
  无 `tphp.json` 时仍应用默认编译忽略。被忽略目录里的示例或测试源码即使含
  `function main` 或刻意不符合布局也不会进入编译输入

## 安装库自动加载

`use` 指向的命名空间若在**安装根 `lib/` 目录**下存在对应目录，编译器自动并入
该目录的全部顶层 `.tp` 文件——用户只列自己的文件，无需手动携带库：

```sh
$ tphp main.tp                       # main.tp 里 use function Mylib\hello;
$ tree lib/
lib/
  Mylib/
    say.tp      # namespace Mylib;  function hello()...
    c.tp        # namespace Mylib;  extern fn C_printf...（同 ns 跨文件免 import）
```

- **触发**：`use` / `use function` / `use const` 的全限定名按 ns 前缀逐段匹配
  `lib/`（`use Mylib\hello` → `lib/Mylib/`；`use Mylib\Sub\f` → 再试 `lib/Mylib/Sub/`）；
  库文件自身的 `use` 继续触发，**迭代至不动点**（支持库依赖库）
- **根级单文件库**：前缀命中 `lib/<ns>.tp`（与目录同名的根级文件、不声明
  namespace 的声明面）时一并载入，可与目录并存（如 `lib/Json/` + `lib/Json.tp`）
- **根级全局标准库（查找顺序 #4）**：`lib/*.tp` 中**无 C payload**（不含
  `#flag`/`#pkgconfig`）的根级文件**恒加载**——其全局函数/常量/类型免 `use`
  直接可用（如 `lib/Sleep.tp` 的 `sleep`，规范 10 章查找顺序第 4 条）；
  携带 payload 的根级文件（如 `lib/Json.tp`）仍由 `use` 触发——payload 只随
  激活参与编译链接，不因恒加载而强行进产物。恒加载库的 C 桥接用**头文件
  形式**：`#include` 不构成 payload，随库进生成代码（与 runtime static-inline
  同一哲学，如 `lib/Sleep/sleep_impl.h`）
- **C 源/头显式声明**：安装库携带的 `.c`/`.h` 不做目录隐式收集，由库 `.tp` 用
  `#flag "path.c"` / `#include "path.h"` 声明（路径解析见规范 18 章；激活时
  `lib/` 根自动进入 include 搜索路径）
- **库文件校验**：namespace 映射以 **`lib/` 为根**独立校验（与用户文件的公共根
  分开计算——安装根不在用户文件的路径上）
- **分发**：`lib/` 以真文件随发布包分发（同 `runtime/`、`tcc/`，不进 phar），
  定位走 `Paths::root()`（源码运行 = 仓库根，打包运行 = 可执行文件目录）
- 非 `lib/` 下的 `use`（项目内多文件）仍由**显式列文件**覆盖；`use` 未命中且
  未列文件时按既有规则报 undefined。**例外（包内本地自测）**：显式输入的测试
  脚本归属某个非 `app` 包根（如 `type: lib` 包根下的 `tests/01demo.tp`）时，把该
  包自身根追加到 `use` 查找列表末尾（优先级低于安装库 `lib/` 与 `vendor/` 依赖，
  且按包清单 `ignore` 过滤 `tests/` 等目录），使包内可直接 `tphp run ./tests/xx.tp`
  测本包源码；此外布局映射校验对所有输入统一豁免 `scripts/`、`tests/`、
  `.tphp-build/` 与就近 `tphp.json` `ignore` 命中的文件（见 packages.md）
- **冲突规则：安装库优先**——用户公共根下出现与 `lib/` 同名的含 `.tp` 目录
  即**编译错误**（`namespace conflict: ... the install library takes priority`），
  不做静默合并或遮蔽：同 ns 双源下 `use` 永远解析到安装库，用户目录将不可达，
  早失败好过命名遮蔽（类比 Rust crate 名冲突、Python 包遮蔽）
- 机制属**编译器/工具链行为**（类比 C 的 `-I` 搜索路径），不改变 `use` 语法本身

## 项目包（tphp pkg）

项目级第三方依赖（完整指南见 [packages.md](packages.md)）：支持 **git 仓库源**（v2 主路径，
平台归档 HTTP 下载，宿主无需 git）与 **v1 registry 源**，两者可在同一清单共存。

```sh
tphp pkg init Acme/Demo --type app       # 创建 tphp.json（也支持单段名 Greet）
tphp pkg add https://github.com/acme/util:v1.0.0   # 添加 git 源依赖（url[:ref]）
tphp pkg add acme/math:^0.2.0 --registry file:///path/to/registry   # 添加 registry 源依赖（旧写法 name@约束 兼容）
tphp pkg install --frozen                # 按锁重建 vendor/（CI 首选，不改锁）
tphp pkg list --tree                     # 查看已安装依赖
tphp pkg pack                            # 打包当前包项目（可复现 zip + sha256）
tphp pkg validate                        # 清单/锁/vendor 一致性校验（CI lint）
```

- **清单/锁**：`tphp.json` 声明依赖（`require`：v1 map 或 v2 数组 `[{name, version, url?}]`），
  有 `url` → git 归档管道、无 `url` → registry 管道；`tphp.lock` 锁定版本/URL/SHA-256/来源
  （`source.kind` = `git-archive` / `git-clone` / `registry`）；包安装到 `vendor/<name>/`，
  归档根（或剥除单一顶层目录后）即包根；`pkg migrate` 可把 v1 map 转为 v2 数组；
- **v2 布局**：git 源包名为 `Name` 或 `Vendor/Name`（各段 PascalCase）= 命名空间根 = vendor 目录；**包根即命名空间根**，包内文件按相对包根的路径映射命名空间（包名 `Hello`：`Hello.tp` → `namespace Hello;`、`Other/demo.tp` → `namespace Hello\Other;`；包名 `Demo/Hello`：`Other/demo.tp` → `namespace Demo\Hello\Other;`），目录段与 `namespace` 逐段大小写一致；`lib` 根级 `.tp` 必须声明包名命名空间，`type: app` 额外允许根级无 namespace 的全局入口（`main.tp`）；单段名不得与 `lib/` 顶层命名空间同名，且 `X` 与 `X/...` 子包不得共存；
  `ignore` 控制编译输入与打包排除（`scripts/`、`tests/`、`.tphp-build/` 默认不进编译）；
  v1 registry 小写包名沿用旧规则并豁免 v2 布局；
- **加载集成**：`use` 查找顺序 = 安装根 `lib/` 优先 → 各包根（v2 包按包名命名空间根映射：
  `use Hello\Other\...` 查包根 `Other/`，v1 包与 `lib/` 同目录规则）；激活包根自动进入 `-I` 头文件搜索路径，包内 `.c` payload 走 `.o` 缓存
  （库源语义）
- **编译期校验**：清单有依赖但锁缺失/不一致/vendor 缺目录 → 报错并提示 `tphp pkg install`；
  锁内 `engines` 不满足当前编译器 → `[engines]` 错误
- **冲突检测**：同命名空间目录跨根双源（包间/包 vs `lib/`/包 vs 项目文件）即编译错误
  （跨根提供者必须唯一）；跨包的父/子段协作（A 提供 `Acme`、B 提供 `Acme/Extra`）合法
- **无清单项目零变化**：无 `tphp.json` 时编译行为与旧版完全一致
- **依赖来源**：registry 支持 `file://` / 裸路径 / HTTP(S) 静态布局（可选 Bearer auth）；
  git 源支持 GitHub / Gitee / GitLab / Bitbucket 归档直下，自建平台配 `platforms`
  （`~/.tinyphp/pkg.json` 的 `platforms` 或 `TPHP_PKG_PLATFORMS`），未知 host 可显式
  `--with-git` 兜底；声明式包构建（`build`，C++ payload）与 `.tp` 生命周期钩子（`scripts`，
  install / remove，默认自动执行、`--no-scripts` 可关）均已落地——详见 [packages.md](packages.md)

## Json 基础库

`use Json;` 激活两部分（同上节自动加载机制）：

- `lib/Json/` —— C payload（`yyjson.h/.c`），参与方式由 `lib/Json.tp` 显式声明
- `lib/Json.tp` —— 根级单文件声明面（无 namespace），与 C 链接的代码全在这里：
  - `#include "Json\yyjson.h"` —— 指令透传进生成 C；头文件**相对 `lib/` 根**引用
    （激活时编译器自动加 `-I <安装根>/lib`——安装根动态、无法静态写进指令；
    `\` 与 `/` 均可，编译器归一为 `/`）
  - `#flag "Json\yyjson.c"` —— 相对**声明文件所在目录**解析为绝对路径，收集为
    附加编译源参与编译链接；这是安装库携带 C 实现的**统一方式**（任何库同款写法）
  - 附加 `.c` 源经 **`.o` 缓存**编译链接：安装库 `lib/` 内的源按**其声明文件的
    旗标**编译（与程序的库组合无关——随包预编译对象才能对任意组合命中）；用户
    项目的附加 `.c` 源沿用 `#flag` 汇总全局语义（跨文件的 `-I`/`-D` 对用户源可见）。
    **对象主路径在源旁边**（`<base>.<os>-<arch>.o` + `.o.args` 旗标签名——git 不
    带走，目标段防交叉/多目标互踢，换 `--cc`/改旗标即重编覆盖）：查找顺序 =
    源旁边 → 用户缓存（`~/.tinyphp/o-cache/`，`TPHP_OCACHE` 可覆盖；只读安装
    目录的兜底，命中且旁边可写时回填）→ 编到源旁边（写不了再编到用户缓存）；
    两处都不可用回退源码直编（行为不变，缓存编译失败静默回退，真实错误由整源
    直编报告）。签名 = 源相对安装根路径 + 目标 os/arch/编译器 + 旗标（根路径
    归一为 `<ROOT>`，与安装位置无关）；陈旧判定 = 源/依赖头（源目录树与 `-I`
    目录下的 `*.h`）mtime + 旗标签名。发布包由打包期预热把 .o 编进各库源旁边
    （见 release.md；`build.php --dist` 的 warm 构建自然落点）
  - `extern fn C_yyjson_*` —— 按规范 18 章声明 yyjson 符号（C 符号 = 去 `C_` 前缀，
    真实原型由头文件提供，`use Json;` 后用户代码亦可直接调用这些 extern）

API 只有两个，由**编译器内建特判**实现（无对应类符号，Checker/Gen 直接识别
`Json::` 静态调用）：

```php
use Json;

struct User { public $name: string; public $ver: int[]; public $ok: bool; }

function main(): void {
    $str = "{\"name\":\"Tiny\",\"ver\":[1,0,3],\"ok\":true}";
    $doc:User = Json::decode($str) or { error(ERR); };  // 目标类型从赋值位推导
    println($doc->name);
    println(Json::encode($doc));         // 按实参静态类型分发（struct/class 单态）
    println(Json::encode($doc, true));   // pretty
}
```

- **decode 必须出现在带后置类型的赋值位**（`$x:T = Json::decode(...) [or {...}]`）：
  目标类型无法推导（裸调用、无类型变量、非赋值位）即编译错误；失败语义即 15 章
  `!T`——or 上下文走兜底块（`ERR` 为错误消息），不写 or 运行时 panic
- **目标类型**：struct 或 class（单态直取零中间树；class 走 alloc+属性默认值，
  不调用构造器）。字段类型白名单：bool / 整型（除 uint64）/ f32 / f64 / string /
  struct / class / 数组 / `?T`（递归）；enum、接口、指针族、fn 等编译期拒绝
- **映射规则**（运行时错误消息英文）：类型不符 → `field ver: expected int[], got string`；
  缺字段且无默认值 → `missing required field ver`（有默认值用默认）；JSON 多余字段忽略；
  嵌套 struct/class 递归；整型做 32 位范围检查，f64/f32 接受 JSON 整数与小数，
  int 拒绝小数（`expected int, got number`）
- **encode** 实参须为 struct/class 的**变量/属性/数组元素**（取址借用，临时值先落
  变量）；第二个可选参数为 `bool` pretty；`Json\Value` 动态树不在首版范围
- **实现**：按目标类型码发射 `tphp_json_chk/fill/decode/val/enc` 单态助手
  （chk 零分配校验 + fill 不可失败填充，一次 parse 两遍树，错误路径零分配），
  直接调 yyjson（头与 extern 声明面在 `lib/Json.tp`；`yyjson.c` 经自动加载链接）

## 测试与静态分析

```sh
php tests/run.php [过滤子串]   # 语言与标准库全量用例（tests/cases/，每个正常用例断言 leaks=0；
                               # 单用例编译/运行超时默认 120s/30s，可用 TPHP_TEST_COMPILE_TIMEOUT /
                               # TPHP_TEST_RUN_TIMEOUT 覆盖，超时终止进程树）
php tests/dot.php             # `.` 目录输入
php tests/cross.php           # 自带 TCC 交叉编译（宿主无目标后端时 SKIP）
php tests/pkg.php             # 包管理端到端（缺 C++ 工具链的组自动 SKIP）
php tests/android.php         # android.json 打包配置校验
php tests/toolchain.php       # 入口 AST 识别 / 无 tcc 安装根 / 外部进程执行器边界
php tests/docs.php            # 文档 php/tp 代码块卫生 + 模块 API 表与 lib 声明一致性
php tests/embedded.php        # 嵌入式轨道 A–G（见 embedded.md §7；工具链缺失自动 SKIP）
PHP_BIN=/path/to/php sh tests/native.sh   # 原生平台全量 = run + dot + cross + pkg + android + toolchain + docs（CI 同款）
```

CI（`.github/workflows/test.yml`）：

- **原生 tcc 格**跑 `tests/native.sh` 全量——win-x86_64 / linux-x86_64 为阻塞
  门禁；macos-aarch64 / linux-aarch64 尚无全量证据，先以 canary 运行（失败不阻断，
  转绿后去掉步骤上的 `continue-on-error` 转为门禁）。gcc / clang 格与交叉格只跑
  `hello.tp` 冒烟（三编译器全量由 `embedded` job 承担）；交叉格按平台合并为单个
  作业循环全部交叉目标（矩阵 16 格 + phpstan/embedded 共 18 作业，低于 GitHub Free
  20 并发上限，避免 macOS 作业排队被取消）。
- **`embedded` job**（ubuntu-latest）跑 `tests/embedded.php`：tcc+`TPHP_NO_TLS`、
  gcc、clang 三种编译轨道的全量 + QEMU/FreeRTOS/板级轨道 + 体积门禁。
- **下载资产固定版本 + SHA-256**：TCC 固定 `tphp-lang/tccbin` `v0.0.5`，PHP CLI/micro
  固定资产名，全部哈希登记在 `.github/checksums.sha256`，下载后逐一校验；升级时同步
  更新工作流 URL 与该清单。
- **文档检查**：phpstan job 末尾运行 `php tests/docs.php`，文档代码块出现非本语言
  语法或模块 API 表成员与 `lib/` 源码不符即失败。

**静态分析（PHPStan）**：配置在 `phpstan.neon.dist`，分析 `src/` 与两个入口脚本，
**`level: 5` 全量清零**（2026-12-21），并已接入 CI 的 `phpstan` job（固定版本 2.4.0
官方 phar + sha256 校验，不依赖 runner 上的 composer）。清零手段两类，均在
`phpstan.neon.dist` 内带原因登记：

- **真修**：nullsafe 冗余、多余 `??`/`isset`、PHPDoc 数组形状（`rcScopes` /
  `rcStmtReleases`）、`$argv/$argc` 显式取值、闭包引用写入的 `@var` 强制类型、
  恒假子句删除（`Pref` 的 `-o` 分支、`CxxBuild` 交叉判断）；
- **`ignoreErrors` 登记**：解析器 `$this->is()` 收窄误报簇（PHPStan 2.4.0 行为，
  最小复验过不值得改解析器）、防御性写法（共享 Parser 引用填充的 `$errors` 检查、
  `$http_response_header`、越表查类）、u64 浮点边界比较、递归闭包的 `@var` 冲突。

本机两种方式：

```sh
composer install && vendor/bin/phpstan analyse        # composer.json require-dev 声明
php phpstan.phar analyse --no-progress                # 或直接用官方 phar（https://phpstan.org/）
```
