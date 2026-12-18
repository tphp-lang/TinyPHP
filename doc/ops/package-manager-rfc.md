# RFC：TinyPHP 包管理工具（`tphp pkg`）设计稿

> 状态：**已实现且评审完成（v1 + v1.1，2026-12-18）：编译器集成 + 全部核心命令 + HTTP(S) registry + pack/validate + 声明式 build 构建（§11.5）+ scripts/.tp 钩子（§13.2，前置 Os\Process API 落地）（tests/pkg.php 72 用例全绿）。决策全部收口（§19），后续演进见 §18 开放问题**  
> 日期：2026-12-17（2026-12-18 修订：补全缺口；同日二次修订——`scripts` 钩子定为“.tp 脚本载体 + 默认关闭 opt-in”方案，见 §13.2）  
> 范围：项目级依赖管理、清单与锁文件、静态注册表协议、安装/缓存、编译器对项目包的加载集成。  
> 关联：[compiler.md](compiler.md)（安装库自动加载/多文件/`#flag` 对象缓存）、
> [release.md](release.md)（发布包布局）、[grammar 10 章](../grammar/10.命名空间namespace.md)
> （命名空间与目录映射）、[grammar 18 章](../grammar/18.与C互操作c-interop.md)（C payload、
> `#flag`/`#include`）。本 RFC 不修改语言语法（`use` 语义不变），只扩展编译器的库搜索根。

---

## 1. 背景与问题

当前 TinyPHP 的“库”只有编译器安装根下的标准库：

- `use Ns\...` 触发从 `<安装根>/lib/` 自动加载对应目录的全部顶层 `.tp`；
- 库目录中可携带 C payload：`.tp` 里写 `#flag "x.c"` / `#include "..."`，由编译器
  收集并在编译时链接，**产物是单个原生可执行文件，运行期零依赖**；
- 用户项目目前没有“项目级第三方依赖”的概念。`Pref::tpFilesRecursive` 已经把
  `vendor/` 列为目录扫描跳过项，但没有任何工具往那里装东西，编译器也不会从项目
  的 `vendor/` 解析 `use`。

因此想复用别人写的 TPHP 库，只能：

1. 手动复制源码到项目里并修改输入文件列表（多文件编译要显式列文件，重复劳动），或
2. 把库塞进编译器安装根的 `lib/`（需要写安装目录，项目间无法隔离，无法版本锁定），
   或
3. 连 C payload 一起抄进项目并手工维护 `#flag`/`#include`。

需要一套与 TinyPHP 的 **AOT、静态类型、零运行期依赖** 一致的项目级包管理方案：清单
声明依赖、锁文件保证可复现、安装到项目本地、编译期自动激活包提供的命名空间，
并且**不引入安装期执行用户脚本**这种攻击面。

## 2. 目标与非目标

### 2.1 目标（v1）

| 编号 | 目标 |
| ---- | ---- |
| G1 | 项目本地依赖：依赖安装到项目根 `vendor/`，不写编译器安装目录；删掉 `vendor/` 可重建 |
| G2 | 清单 `tphp.json` + 锁文件 `tphp.lock`：精确版本、来源、SHA-256、传递依赖、可复现 |
| G3 | SemVer 约束解析与确定性依赖求解：同一包名只允许一个版本（命名空间唯一） |
| G4 | 静态 HTTPS 注册表 + 内容寻址缓存；也支持本地 `file://` 注册表（测试/离线/内部镜像） |
| G5 | 编译器集成：无需新语法，`use Acme\Http\Client;` 自动从项目 `vendor/` 加载包命名空间；冲突早失败 |
| G6 | 零安装期脚本/钩子；包只提供源码（`.tp` + 可选 C 源/头/资源），编译由编译器完成 |
| G7 | Windows / Linux / macOS 同一行为，不依赖符号链接、外部 `git`、解压命令 |
| G8 | 兼容：没有 `tphp.json` 的项目行为完全不变；现有测试套件不回归 |

### 2.2 非目标（v1 明确不做）

- 运行期动态加载/热插拔（与 AOT 模型冲突）；
- 多版本共存或同一包名的命名空间别名（TPHP 命名空间是全局的；单版本是硬约束）；
- 预编译二进制分发包（第三方 payload 一律按源码随包、本地编译：C 源走 `#flag`
  收集（§11.4），C++ 走声明式构建（§11.5）；平台/编译器适配交给
  `#if windows/linux/tcc/...` 与 `#flag` 条件，沿用规范 18 章）；
- 包管理系统级依赖（`libmysqlclient`、`pkg-config` 等仍由包内 `#pkgconfig` / 用户
  环境负责；manifest 不解析系统包）；
- 命令式生命周期钩子（`scripts.install` 等）**默认不执行**——安装期零代码执行
  仍是默认行为；仅当用户显式 opt-in（`--scripts` / 配置）后才按 §13.2 受限执行
  （v1.1 交付；载体为 `.tp` 脚本，非 shell 命令）；构建类需求优先走声明式构建
  （§11.5，编译期按需）；
- 私有仓库认证、包签名与发布审核（留接口，见 §8、§16）；
- `build`/`run` 自动联网安装缺失依赖——依赖缺失只报错并提示显式
  `tphp pkg install`（§11.1），编译路径保持离线、零副作用；
- dist-tag（`alpha`/`beta`/`next` 等发布标签，npm 式）——预发布版本 v1 只能显式
  约束选中，标签机制留 v2（§18）；
- `path` 依赖、workspace、`require-dev`（列入后续扩展，见 §16）。

## 3. 总体方案

新增 `tphp pkg` 子命令（与 `build` / `run` 并列，独立于 `build` 流程前置解析）：

```
tphp pkg init|add|remove|install|update|list ...
```

编译流程扩展为：

```
找到入口 .tp
  └─ 向上找项目根（含 tphp.json）          ← 新增，项目根与 CWD 无关
       ├─ 读 tphp.lock → vendor/<pkg>/ 根列表（sha 校验在 install 阶段做）
       └─ 无 manifest：保持现状（仅安装根 lib）
Parser → Checker → Gen
  └─ 库搜索根 = 项目包根（vendor/<name>，可多个） + 安装根 <root>/lib
       ├─ use 前缀解析跨根唯一命中；重复/前缀重叠即编译错误
       ├─ 包文件与标准库同规则做 namespace 目录映射校验
       └─ 加载过的包根自动加入 C 头搜索路径（-I <package root>）
→ Cc → 可执行文件
```

项目的 `vendor/` 目录布局：

```
myapp/
  tphp.json                  # 项目清单（手写/工具维护）
  tphp.lock                  # 锁文件（工具生成，提交仓库）
  src/main.tp                # 项目自己的源码（组织方式不变）
  vendor/                    # 工具独占管理，建议加入 .gitignore
    acme/
      http/                  # 包名 acme/http → vendor/acme/http
        tphp.json            # 包清单副本（名称/版本必须与锁一致）
        Acme/
          Http/
            Client.tp        # namespace Acme\Http;
            c.tp             # namespace Acme\Http; #flag "impl.c"; ...
            impl.c / impl.h
          Http.tp            # 若需要根级声明面……（v1 禁止，见 §4.3）
```

要点：

- **包根本身就是一个库搜索根**（与安装根 `lib/` 的加载规则同族）：包内按命名空间
  路径放置 `.tp`，例如 `Acme/Http/Client.tp` 声明 `namespace Acme\Http;`。因此
  `use Acme\Http\Client;` 能在包根的 `Acme/Http/` 下自动载入全部顶层 `.tp`。
- 不把包文件散进项目源码目录，不修改用户文件的 namespace 公共根校验；包各自有
  独立根，目录映射校验相对包根进行。
- 锁文件是唯一事实来源：编译器只信任/读取 `tphp.lock` 列出的已安装包根；`vendor/`
  是可删除重建的派生目录。

## 4. 项目与包布局

### 4.1 项目根定位

- 项目根 = **入口文件所在目录向上最近的含 `tphp.json` 的目录**（与当前工作目录
  无关，保证在任意 CWD 调用 `tphp build /path/to/app/src/main.tp` 结果一致）。
- 入口文件的判定沿用现状（含顶层 `function main` 的输入文件；多文件时只有一个）。
- 找不到 `tphp.json`：不做任何项目包加载，编译器行为与今天完全一致。
- 找到 `tphp.json` 但 JSON 非法/缺字段：编译直接报错（带清单路径与字段名），
  不做猜测性回退。
- 存在 `tphp.lock` 但没有 `tphp.json`：编译报错 `tphp.lock without tphp.json`。

### 4.2 包名与安装路径

- 包名格式：`vendor/name`，恰好一个 `/`；每段 `[a-z0-9][a-z0-9._-]{0,63}`，
  全小写，不允许 `..`、盘符、反斜杠或空段。
- **包名段 → 目录/命名空间段的变换**：`vendor/<pkg>/` 目录名原样用包名段；
  包导出的命名空间段按 `-`/`.` 分词转驼峰（各词首字母大写、其余小写，`_` 保留）——
  `http` → `Http`、`json-extra` → `JsonExtra`、`a2.cache` → `A2Cache`。
  包内 `.tp` 目录结构必须与变换结果一致（`vendor/acme/json-extra/JsonExtra/*.tp`
  导出 `Acme\JsonExtra\*`），不一致 → 打包/编译报错（复用 §4.3 命名空间校验）。
- **不得遮蔽标准库**：包导出的命名空间与安装根 `lib/` 标准库相同或前缀重叠
  → 打包与安装预检均报错（规则全集见 §11.3；这里是包名侧的入口约定——第三方
  应改用子段，如 `acme/os` → `Acme\Os`，而不是抢占 `Os` 根）。
- 安装路径固定为 `<project>/vendor/<vendor>/<name>/`（即包名直接映射为两级目录）。
- 同一包名只会安装一个版本（版本记录在 `tphp.lock`；升级时替换该目录）。
  这样包内命名空间路径无需版本后缀，且天然避免同命名空间多版本冲突。

### 4.3 包内部布局与命名空间规则

- 包的库根 = 包目录；其中**按命名空间路径组织目录**，每个含 `.tp` 的目录是一个
  可导出命名空间根：
  - `Acme/Http/Client.tp` 首行声明 `namespace Acme\Http;`；
  - 同一目录可有多份 `.tp`（`Client.tp`、`c.tp`、`Util.tp`），它们同属一个 namespace；
  - 子命名空间继续用子目录（`Acme/Http/Internal/foo.tp` → `namespace Acme\Http\Internal;`）。
- 包内 `.tp` 必须遵守“目录路径 = namespace”（校验基准是包根，复用标准库的
  `validateNamespaceMapping` 逻辑）；不匹配→编译/打包报错。
- **包根禁止放无 namespace 的 `.tp`**（`vendor/<pkg>/Foo.tp` 这种根级文件）：避免包向
  全局命名空间注入函数/常量、避免与标准库根级全局文件（如 `lib/Sleep.tp`）冲突。
  根级文件一律只作为资源/头/源存在（`.h/.c`/README 等）。
- C payload 与标准库同款：`.tp` 里用 `#flag "impl.c"`（相对声明文件目录）、
  `#include "Acme/Http/impl.h"`（相对包根引用，见 §11 的 `-I` 自动注入），
  需要平台/编译器条件时用 `#if windows/linux/...` + `#flag` 平台限定。
- 包内其他文件（README/LICENSE/测试数据等）允许存在，但编译器只按 `use` 加载
  namespace 目录的顶层 `.tp`，不会把 `vendor` 目录递归收集为输入。

## 5. 项目清单：`tphp.json`

JSON（PHP 内置 `json`，不引入新扩展依赖），UTF-8 无 BOM，LF。示例：

```json
{
  "schema": 1,
  "name": "acme/webapp",
  "version": "0.1.0",
  "description": "An example TinyPHP project",
  "license": "MIT",
  "engines": { "tphp": "^0.4.0" },
  "require": {
    "acme/http": "^1.2.0",
    "acme/json-extra": ">=0.3.0 <0.5.0"
  }
}
```

字段定义（v1；未知字段直接报错，防拼写静默失效）：

| 字段 | 必填 | 说明 |
| ---- | ---- | ---- |
| `schema` | 是 | 清单版本，v1 固定 `1`；更高版本报“请升级 tphp” |
| `name` | 是 | 包/项目名 `vendor/name`，规则同 §4.2（应用项目也必须有，便于 `pkg pack` 与工具识别） |
| `version` | 是 | SemVer `MAJOR.MINOR.PATCH`（可带 `-pre`/`+build`），`pkg init` 默认 `0.1.0` |
| `description` / `license` / `homepage` / `keywords` | 否 | 元数据，仅用于打包/索引展示 |
| `require` | 否 | 依赖表 `包名 → 约束串`，缺省 `{}`；键按包名校验，约束见 §6 |
| `engines` | 否 | 最低编译器版本要求 `{ "tphp": "<约束串>" }`，约束语法同 §6.2。TPHP 语言与检查器行为随版本演进，包可能依赖新特性——当前 `TPHP_VERSION` 不满足时，求解/安装/编译三处均硬错误（对照 Cargo `rust-version` / Composer `php` / npm `engines`）。缺省 = 无要求 |
| `build` | 否 | 声明式构建要求（v1.1 落地，设计见 §11.5：`cxx` 源列表 / `include` / `cxxflags` / `archive`，现支持 C++）；v1 工具遇到非空 `build` → 报错提示升级 tphp（不静默忽略导致链接期困惑） |
| `files` | 否（v1.1，§13） | 打包包含清单（相对包根的 glob 数组）；缺省 = 包根全部普通文件（§13 排除表）；v1.1 加入以支持精细白名单，`tphp pack` 与校验按此过滤 |

- 清单只声明**直接依赖**；传递依赖由解析结果写入锁文件。
- 不允许清单里嵌套 registry 地址或脚本钩子（v1）：registry 来源由 CLI/env/用户配置
  决定（§10），防止项目清单悄悄改变下载源（供应链安全考虑）。
- `tphp pkg init` 生成最小清单（可带 `--name/--version`），不覆盖已存在的文件。

## 6. 版本约束与依赖求解

### 6.1 版本

严格 SemVer 2.0.0：`MAJOR.MINOR.PATCH[-PRERELEASE][+BUILD]`。比较按 SemVer 优先级
（build 忽略）；稳定性排序：数值段逐段比较，预发布低于正式版。注册表/清单接受
预发布版本，但默认求解**不优先也不选择**预发布版本，除非约束里显式包含该版本
（或同一 `MAJOR.MINOR.PATCH` 的预发布比较器）——与 npm/Cargo 的保守规则一致。

### 6.2 约束语法（v1 子集）

一个约束串是“或”表达式，求解器支持：

```
constraint := range ( "||" range )*
range      := comparator ( (空格 | ",") comparator )*     // 并列 = AND
comparator := "*"
            | ( "X" | "X" "." "Y" ) "." "*"        // 1.* / 1.2.*
            | "^" version
            | "~" version
            | (">" | ">=" | "<" | "<=") version
            | "="? version                     // 裸版本或 =版本
```

- `^X.Y.Z`：`>=X.Y.Z <下一主版本`（0.y.z 特例遵循 SemVer 社区约定：
  `^0.Y.Z → >=0.Y.Z <0.(Y+1).0`；`^0.0.Z → >=0.0.Z <0.0.(Z+1)`）；
- `~X.Y.Z`：`>=X.Y.Z <X.(Y+1).0`；
- `1.2.*` / `1.*`：等价 `>=1.2.0 <1.3.0` / `>=1.0.0 <2.0.0`
  （通配为两段或三段形式：`X.*` 与 `X.Y.*`）；
- 不支持 `1.2` 这种省略补丁号的裸版本与比较符（报错并提示写完整版本或通配），
  避免“到底等于 1.2.0 还是任意 1.2.x”的歧义（`^1.2` / `~1.2` 也不接受，要求三段）。
- 约束字符串解析失败 → 清单错误，列出所属包/依赖。

### 6.3 求解规则

- **单版本约束**：同一包名全局只会选择一个版本（命名空间排他），所有依赖者声明的
  约束必须同时被该版本满足；不满足即解析失败，不做“多版本并存”。
- 候选集合：注册表元数据中该包所有版本，满足约束、未被 yank、满足当前编译器的
  `engines` 要求（锁文件已固定的 yanked 版本在 `install --frozen` 时允许并警告；
  `engines` 校验的三处落地语义见 §7）。
- 目标：确定性回溯求解：
  1. 优先选择满足约束的**最高** SemVer 版本（预发布按 §6.1 排除）；
  2. 把该版本 `require` 的约束加入集合，继续求解；
  3. 冲突时回溯到下一个较低候选；仍失败则报错。
- 包依赖允许成环（解析器按包名记录已选版本，不会无限递归；编译器加载是谓词式
  不动点，天然支持互相 `use`）。
- 求解失败输出**冲突归因**：每条冲突把约束来源路径打印出来，例如：

```
error: cannot resolve dependencies
  acme/http 2.0.0      requires acme/core ^2.0.0   (required by acme/webapp ^2.0.0)
  acme/json-extra 0.3.1 requires acme/core ~1.5.0  (required by acme/webapp ^0.3.0)
  no acme/core version satisfies both
```

- 求解结果与遍历顺序无关：候选按版本降序、依赖按包名排序、输出包列表按包名排序，
  保证不同机器锁文件字节一致。

## 7. 锁文件：`tphp.lock`

工具生成、提交仓库；JSON 对象键按名称排序，UTF-8/LF/2 空格缩进/尾换行。示例：

```json
{
  "lockVersion": 1,
  "packages": {
    "acme/core": {
      "version": "0.4.1",
      "namespaces": ["Acme\\Core"],
      "registry": "https://pkg.example.tinyphp.invalid/v1",
      "url": "https://pkg.example.tinyphp.invalid/v1/archives/acme/core/0.4.1.zip",
      "sha256": "66d...a1",
      "require": {}
    },
    "acme/http": {
      "version": "1.2.3",
      "namespaces": ["Acme\\Http"],
      "registry": "https://pkg.example.tinyphp.invalid/v1",
      "url": "https://pkg.example.tinyphp.invalid/v1/archives/acme/http/1.2.3.zip",
      "sha256": "9b1...c7",
      "engines": { "tphp": "^0.4.0" },
      "require": {
        "acme/core": "^0.4.0"
      }
    }
  },
  "tphp": "0.3.3"
}
```

（示例域名 `.invalid` 为占位；实际默认 registry 由配置决定，见 §10。）

字段与规则：

- `lockVersion`：锁格式版本，v1 固定 `1`；不兼容变更必须升版本并报错。
- `packages`：全部直接 + 传递依赖，按包名排序；每个条目含：
  - `version`：精确 SemVer；
  - `namespaces`：包导出的命名空间根列表（排序、`\\` 转义；安装前用于冲突预检，
    安装后会用实际解压目录扫描复核）；
  - `registry` / `url`：解析来源与归档下载地址（`url` 允许相对 `registry` 解析后记录
    绝对形式，保证以后换 registry 仍能按锁复现）；
  - `sha256`：归档文件 SHA-256 小写十六进制，下载/缓存命中后必须校验；
  - `require`：该版本声明的直接依赖约束（用于离线解析与冲突说明）；
  - `engines`：该版本的最低编译器版本要求（可选，与清单/元数据一致）；
  - `build`（可选，v1.1）：该版本构建声明的副本（§11.5）——编译期按锁校验声明
    与包内清单一致，防止 vendor 被手改后构建行为漂移；
- `tphp`（顶层，可选）：生成该锁的工具版本，仅诊断用，不参与校验；
- **`engines` 校验三处落地**：求解器筛候选（§6.3）→ 安装落地前（§10.2）→ 编译期
  读锁校验（§11.1）。任一不满足当前 `TPHP_VERSION` 即 `[engines]` 错误并提示升级
  编译器或调整约束；`--frozen` 也不例外——锁可复现的前提是工具链也可复现，
  不静默放行让编译在错误版本上雪崩出成堆语法错。
- **一致性规则**：
  - `install --frozen`：锁必须存在；根清单的 `require` 每一项都被锁中对应版本满足；
    锁中每个包的 `require` 也被锁中版本满足；否则报错并提示 `tphp pkg install`。
  - `install`（非 frozen）：按清单重新校验锁；满足则直接使用锁（不无谓升级）；
    不满足则重新求解并更新锁（等同一次最小修复解析）。
  - `add`/`remove`/`update` 会修改清单与锁；`install` 只在锁缺失/与清单不一致时
    写锁（非 frozen 模式）；锁写入采用临时文件 + rename。
  - 锁中记录的版本与 `vendor/<pkg>/tphp.json` 的 `name`/`version` 不一致（vendor 被
    手动改过）→ 安装/编译报错 `vendor is out of sync; run tphp pkg install`。
- 可复现性：锁固定版本、下载 URL、SHA-256；同一锁 + 同一归档在相同目标平台上
  生成同一 `vendor/` 树。`vendor/` 不入版本库，CI 用 `pkg install --frozen` 重建。

## 8. 注册表协议 v1（静态 HTTPS）

设计目标：**无需自己运行服务器**——任意静态文件托管（GitHub Pages、对象存储、
CDN、内部 HTTP 文件服务）都能当 registry；客户端只做 GET。v1 不包含发布/认证 API。

### 8.1 布局

```
<registry-base>/
  v1/
    index.json                         # 搜索/展示索引（可选，供 search/info）
    packages/<vendor>/<name>.json      # 每个包的版本元数据（必需）
    archives/<vendor>/<name>/<version>.zip   # 包归档（URL 可由元数据指向 CDN）
```

### 8.2 包元数据

`GET v1/packages/acme/http.json`：

```json
{
  "schema": 1,
  "name": "acme/http",
  "description": "Small HTTP client for TinyPHP",
  "keywords": ["http", "client"],
  "versions": {
    "1.2.3": {
      "sha256": "9b1...c7",
      "size": 12345,
      "url": "v1/archives/acme/http/1.2.3.zip",
      "namespaces": ["Acme\\Http"],
      "engines": { "tphp": "^0.4.0" },
      "require": { "acme/core": "^0.4.0" },
      "yanked": false,
      "deprecated": null
    }
  }
}
```

- `url` 可以是相对 registry 根的路径，也可以绝对 `https://` URL（如 CDN）；客户端
  都要求校验 `sha256`，URL 只是传输位置。
- 版本元数据在发布后**不可变**（同一版本号不得换内容/sha）；撤包用 `yanked: true`
  （已有锁仍可安装并提示，新解析不再选它）；弃用用可选 `deprecated` 字段
  （字符串说明，缺省/null = 未弃用）：求解照常选中，`add`/`install` 输出警告并
  透传说明，生命周期语义见 §13.1。
- `namespaces` 由打包工具从包目录结构扫描生成（见 §4.3/§13），是安装前冲突预检
  与 `info` 展示的依据；安装解压后再按实际目录扫描复核，不一致视为归档/索引损坏。
- `engines` 为可选字段（缺省 = 无编译器版本要求），语义与校验时点见 §5/§7；
- `build`（可选，v1.1）：包构建要求的镜像（§11.5），供 `install` 工具链预检与
  `info` 展示；求解器不使用该字段；
- 顶层/字段类型严格校验，未知 `schema` 或缺少必需字段报错；响应体大小设上限
  （例如单 JSON ≤ 2 MiB；归档大小另受下载/解压上限约束）。

### 8.3 搜索索引（可选）

`GET v1/index.json`：`{ "schema": 1, "packages": { "<name>": { "description": "...", "latest": "1.2.3", "keywords": [...], "namespaces": [...] } } }`。
仅 `search`/`info` 用；解析器只按包名取 per-package 文档，避免大索引成为必需依赖。

### 8.4 本地 registry（`file://`）

同一布局支持本地目录或 `file://` URL（`--registry file:///path/to/registry` /
`--registry /path`）：直接读 `v1/packages/<name>.json`、解压本地归档。用于：

- 测试套件（不联网、稳定 fixture）；
- 内部/离线镜像；
- 手写/打包发布前的本地验收。

本地 registry 不需要 TLS；HTTP(S) registry 默认只接受 `https://`，回环地址
`http://127.0.0.1` / `http://localhost` 需显式允许（测试用），其余明文 HTTP 拒绝。

## 9. CLI 设计（`tphp pkg`）

### 9.1 入口接入

- `main.php` 在 `Pref::parse` 之前检测 `$argv[1] === 'pkg'`，交给新的
  `Tphp\Pkg\Cli`；其余参数完全沿用现有 `build`/`run` 流程（现有 `ACTIONS` 不动）。
- `tphp pkg --help` / `tphp pkg <cmd> --help`；`tphp --help` 的 Commands 区加
  `pkg ...` 一行说明。

### 9.2 命令表（v1 核心）

| 命令 | 作用 |
| ---- | ---- |
| `tphp pkg init [--name vendor/name] [--version x.y.z]` | 在当前目录创建 `tphp.json`（最小清单），不覆盖已有文件；打印下一步提示。无 `--name` 时非交互默认 `local/<目录名>`（`local/` vendor 段约定保留给未发布/本地项目），并提示发布前改名 |
| `tphp pkg add <name>[@constraint]...` | 添加直接依赖到清单（缺省约束规则见下）；解析、写锁、安装。解析默认联网取元数据（缓存过期即刷新）；`--offline` 只允许缓存内已锁定的版本（否则报错）。解析成功后立即做命名空间冲突预检（§10.2 步骤 3 同款），把冲突拦在改清单时而非安装时 |
| `tphp pkg remove <name>...` | 从清单移除依赖；重新解析/修剪锁与 `vendor/` |
| `tphp pkg install [--frozen] [--offline]` | 按清单/锁安装（校验并解压到 `vendor/`）；`--frozen` 锁必须与清单一致且不写锁；命中的包若 `deprecated` 输出弃用警告并透传说明（§13.1） |
| `tphp pkg update [name...]` | 按清单约束重新选择最新可用版本并更新锁/安装；指定包名只升级指定包及其所需传递依赖 |
| `tphp pkg list [--tree] [--json]` | 列出直接/全部依赖及版本（`--tree` 展示依赖树；`--json` 输出机器可读结果，供脚本/CI 消费） |
| `tphp pkg cache clean` / `tphp pkg cache dir` | 查看/清理用户级包缓存（v1 可先提供 `cache clean`） |

**`add` 的约束写法**：`tphp pkg add acme/http`（省略约束）时，解析 registry 最新稳定
版本，写入清单 `"^<该版本>"`（即保留兼容主版本范围）；`acme/http@^1.2.0` 原样写入；
`acme/http@1.2.3` 精确写入。`add` 若解析失败不改动清单/锁。

后续可选（不阻塞 v1）：`validate`（清单/锁/`vendor/` 一致性校验，不联网不安装，供 CI lint——建议提前到 v1.1 与 `pack` 同批）、`why <name>`（打印锁内引用链，解释包为何存在）、`outdated`（对照元数据列可升级项）、`search <query>`、`info <name>`（读 index/元数据）、`pack`（生成 zip+sha256，v1.1 先做以便测试/本地发布）。

### 9.3 选项与配置优先级

全局选项（各子命令可用）：

| 选项/环境变量 | 说明 |
| ---- | ---- |
| `--registry <url>` / `TPHP_PKG_REGISTRY` | registry 根 URL；优先级：CLI > 环境变量 > 用户配置 `~/.tinyphp/pkg.json` 的 `registry` > 内置默认值（可为空；为空时报错并提示配置） |
| `--offline` / `TPHP_PKG_OFFLINE=1` | 不发起网络请求；只使用锁文件 + 本地缓存归档；`update` 需元数据缓存命中否则报错（v1 可限定 offline 仅支持已锁定的 install/restore） |
| `--cache-dir <dir>` / `TPHP_PKG_CACHE` | 缓存目录覆盖（见 §10） |
| `--verbose` | 输出请求 URL/缓存命中等诊断信息（stderr） |
| `HTTPS_PROXY` / `HTTP_PROXY` / `NO_PROXY` | 网络请求尊重标准代理环境变量（fetch 层实现，micro 打包形态同样生效）；`NO_PROXY` 按 host 匹配豁免；`file://` 与缓存操作不受影响 |

用户配置 `~/.tinyphp/pkg.json`（可选）：`{ "registry": "...", "cache": "..." }`；
未知字段警告/忽略都可以，但需文档化；项目 `tphp.json` 不能覆盖 registry。

输出与退出码：

- 正常进度写 stdout，错误/警告写 stderr；错误前缀 `tphp pkg: error: ...`；
- 退出码：`0` 成功，`1` 失败（解析/网络/校验/IO），`2` 用法错误（未知命令/参数），
  与现有 CLI 用法错误码一致；失败时不留半写入的锁（vendor 可重跑修复）。

## 10. 缓存与安装流程

### 10.1 缓存目录

默认 `~/.tinyphp/pkg-cache/`（`TPHP_PKG_CACHE` 可覆盖；Windows 用 `USERPROFILE`，
POSIX 用 `HOME`，与现有 o-cache 的习惯一致）：

```
pkg-cache/
  archives/<sha256>.zip       # 内容寻址，下载后先落临时文件再 rename
  meta/<registry-key>/<vendor>/<name>.json   # 元数据缓存（TTL，如 1h）
  tmp/                        # 下载/解压临时区，启动时可清理旧 tmp
```

- 归档以 SHA-256 命名：同一内容跨 registry/项目复用；命中缓存也要**重新算哈希**
  （或校验安装时记录的 sha）后才交给解压器；
- 元数据缓存只优化体验，锁文件中的版本与 sha 才是安装真相；`--offline` 下
  `install` 只需锁 + 缓存归档；缺少归档时报错并指出期望路径；
- `cache clean` 清空 `archives/meta/tmp`；不触碰项目 `vendor/`。

### 10.2 `tphp pkg install` 步骤

1. 定位项目根（清单所在目录）；解析/校验 `tphp.json`；
2. 读取 `tphp.lock`（若存在）；`--frozen` 时做 §7 一致性校验；否则若缺失/不满足
   清单约束则解析（联网取元数据）并生成新锁候选；
3. 得到安装计划（包名 → 版本/URL/sha256，按包名排序）：预检命名空间冲突
   （包间 + 与标准库保留命名空间，见 §11.3）；`add`/`update` 解析成功后复用同一
   预检（§9.2）；同时按锁/元数据 `engines` 校验当前编译器版本（§7）；带 `build`
   声明的包做工具链探测（§11.5），缺失输出警告（不阻断安装——编译期按需才硬错）；
4. 对每个归档：
   - 查缓存 `archives/<sha>.zip`；缺失且非 offline → 下载（限制大小/超时/重定向），
     校验 sha256；不匹配则删除临时文件并报完整性错误（若响应带 `Content-Length`
     还须与元数据 `size` 对账，不一致按损坏处理）；
   - 解压到 `vendor/.tphp-tmp-<pid>-<name>/`：**归档根即包根**（`tphp.json` 必须位于
     zip 顶层，缺失或套了额外顶层目录均报错，见 §13）；逐条目安全检查（§12.2）、
     拒绝可执行/库二进制扩展名（§12.1）、大小/数量上限、参数化校验包根
     `tphp.json` 的 name/version 与计划一致、扫描 namespace 目录并与元数据
     `namespaces` 复核；
   - 校验通过后替换 `vendor/<name>/`（先移除旧目录，再 rename；同文件系统内
     原子性最好-effort，失败可由重跑修复）；
5. 清理不再出现在锁中的旧包目录（`vendor/` 归工具独占；只处理形如
   `vendor/<vendor>/<name>` 且含 `tphp.json` 的目录，未知文件给警告或保留，具体在
   实现时二选一并写入文档）；
6. 若本次解析产生了新锁 → 原子写 `tphp.lock`（临时文件 + rename）；
7. **钩子执行（默认跳过）**：包声明 `scripts.install` 且用户 opt-in（§13.2）时，
   对每个该类包在落位后**编译并运行钩子脚本**（AOT 临时产物、cwd=包根；脚本
   非零退出/超时 → 回滚该包目录并整体失败）；未 opt-in，或 `--frozen` 未显式
   `--scripts`，则跳过并输出提示。

- 安装阶段**默认不执行任何包内代码**（只解压、校验、重命名）；唯一例外是包
  声明 `scripts` 且用户显式 opt-in 的钩子（§13.2）。
- 安装幂等：相同锁/缓存重跑不做网络请求、不改文件内容（mtime 可不保证不变）。
- 并发保护：实现时可用 `vendor/.tphp.lock`（独占创建/文件锁）避免两个 `pkg`
  同时写同一项目；至少锁文件/清单都走“临时文件 + rename”，避免半写。

## 11. 编译器集成（核心改动面）

### 11.1 项目解析（新增，不改变现有无清单行为）

- 入口文件确定后，向上查找 `tphp.json`（§4.1）；有则读取 `tphp.lock`。
- 若清单有非空 `require` 而锁缺失/不满足/包目录缺失 → 编译错误并给出修复命令：
  `dependencies are not installed or tphp.lock is out of date; run 'tphp pkg install'`。
- 锁中各包 `engines` 与当前 `TPHP_VERSION` 比对（§7），不满足 → 编译错误
  `[engines]` 类，提示升级编译器或调整依赖版本（编译入口拦截，不报成堆语法错）。
- 锁条目对应的 `vendor/<name>/` 不存在或其中的 `tphp.json` 的 name/version 与锁不符
  → 编译错误（不自动安装、不联网）。
- 无 `tphp.json`：完全沿用现有逻辑（安装根 `lib/`），保证存量项目与测试零变化。

### 11.2 库搜索根泛化

现状 `Builder::loadInstallLibs()` 只面向单个安装根 `lib/`。扩展为带来源标签的
“库根列表”：

```
Root { path, kind: install | package, label: "lib" | "package acme/http@1.2.3" }
```

- 安装根 `lib/` 保留全部现有规则：根级无 payload 的 `*.tp` 恒加载；根级单文件库
  `lib/<Ns>.tp` 与目录同名前缀一起命中；`lib/` 的 namespace 映射以 `lib/` 为根校验；
- 包根（`vendor/<name>/`）是**按需**加载：只有 `use` 前缀命中时才加载，不做根级
  恒加载、不支持根级 `.tp` 声明面（§4.3）；
- `use` 前缀循环（逐段尝试）同时检查所有根：
  - 某个前缀路径只在**一个**根下命中目录 → 载入该目录全部顶层 `.tp`；
  - 在多个根命中 / 或某根的祖先命名空间已导出而另一根导出子命名空间（跨根前缀
    重叠）→ **编译错误**，消息列出两个来源路径（不静默遮蔽）；
  - 单个包内自己的父子命名空间可同时存在（与当前 `lib/Db` + `lib/Db/Sqlite` 类似），
    只禁止跨根重叠。
- 包文件加载后，复用 `validateNamespaceMapping(..., root=package root)` 校验
  `namespace` 与相对目录一致；
- 显式输入的项目文件与包导出命名空间冲突（同名或前缀重叠）同样报错，延续
  “早失败好过命名遮蔽”的既有原则（与安装库冲突规则同旨）。

### 11.3 命名空间冲突与保留名

安装预检（§10.2）与编译期（加载时）都检查（**定案口径：同目录双源即错误，
父/子段跨包协作合法**，见 §19）：

1. **包之间**：同一命名空间目录被两个包同时提供 → 错误（双源会使 `use` 的
   首命中丢失另一根的文件）；父/子段协作合法（A 提供 `Acme`、B 提供
   `Acme/Extra` 可共存）；
2. **包 vs 标准库**：包不得提供与安装根 `lib/` 相同/前缀重叠的命名空间目录
   （例如不得导出 `Db\Extra` 来挂到标准库 `Db` 树下；标准库名字与布局随安装包，
   编译时动态扫描 `lib/` 计算保留集合，失败给明确错误）；
3. **包 vs 项目显式输入文件**：项目源文件声明的命名空间与包导出重叠 → 错误；
4. 同一包内若有重复导出的命名空间目录（异常布局）→ 打包校验阶段拒绝；
   `scripts/`（钩子）与 `.tphp-build/`（构建产物）为非命名空间目录，不参与
   映射与冲突检测（RFC §13.2/§11.5）。

> 这样 `use` 永远有唯一提供者，既不需要优先级规则，也避免未来标准库升级与包
> 版本产生难调的遮蔽问题。

### 11.4 C 侧集成：`#flag` / `#include` / 对象缓存

- **头文件搜索路径**：包被加载（其任一命名空间经 `use` 激活）后，把该包根加入
  C 编译器的 `-I` 搜索路径（等价于现有标准库激活时加 `-I <安装根>/lib`）。
  包内 `#include "Acme/Http/impl.h"`（相对包根）即可工作；`#flag "impl.c"`
  仍由现有指令收集器按声明文件所在目录解析为绝对路径（规范 18 章，不变）。
- **对象缓存（`.o`）**：`Cc::buildExtraObjects` 目前把 `<安装根>/lib` 下的源按
  声明文件旗标编译（组合无关缓存键），其余源（含未来的 `vendor/` 包源）走用户源
  全局旗标。集成时把“包根”纳入库源判定：
  - 包内 `.c` 源按**声明文件旗标**编译（与标准库同语义，避免其他库旗标污染缓存键）；
  - 缓存键使用“包名@版本 + 包内相对源路径 + 目标 os/arch/compiler + 旗标”归一化，
    不包含绝对安装路径（项目位置迁移仍命中缓存）；
  - 安装根 `runtime/` 与安装根 `lib/` 的 include 仍由公共旗标提供，包根 include
    由激活的包根列表提供（传给 `Cc` 的公共/源旗标）。
- **包源 `.o` 缓存的存放位置（待评审）**：`.o` 缓存现走“源旁边”，但 `vendor/` 是
  工具独占的派生目录——§10.2 步骤 4/5 的重装与清理会整树替换 `vendor/<name>/`，
  源旁边缓存随重装失效，跨项目亦不复用。两个方案：
  - **A（v1 推荐）**：沿用“源旁边”，缓存随重装失效——实现零新增机制，与安装根
    `lib` 一致；包 C payload 通常很小，重装后首编代价可接受；`pack`/install 的
    排除规则必须加 `*.o`（§13），避免缓存产物混入归档或被校验拒绝；
  - **B（v1.1 评估）**：包源 `.o` 写用户缓存 `pkg-cache/objects/<归一化键>.o`——
    `vendor/` 保持纯源码、跨项目复用，代价是缓存目录管理与键迁移；
  v1 取 A，B 留作后续优化（§18）。
- **运行时路径常量不变**：`TPHP_USE` 仍指入口文件所在目录、`TPHP_LIB`/`TPHP_ROOT`
  仍指编译器安装根；包的 C 头由编译期 `-I` 解决，不引入“运行期包目录”概念
  （产物仍是独立可执行文件）。包若要在运行期读自己的静态资源，属于未来要讨论的
  设计（非 v1 目标）；`#flag {TPHP_LIB}` 占位符也不指向包根，包内引用请用相对
  声明文件的引号路径与包根-relative `#include`。
- 编译器生成 C 的 `#line` 路径包含 `vendor/...` 相对/绝对路径不影响运行期；
  构建输出/C 源码位置规则不变。

### 11.5 包构建：多语言 payload（C++ 等，v1.1 交付）

包的 payload 不限于 C：作者可随包携带 C++ 源码，由包声明**构建要求**，编译期
按需构建为中间产物（`.o`/`.a`），TinyPHP 侧经既有 `#flag` 通道链接（规范 18 章：
`#flag "libs/foo.a"` 引号内非 `.c` 路径直接透传链接，`#flag -L... -l...` 同样
可用）——**语言侧零扩展**，新增的只是包管理器侧的“构建编排”。

**触发时机（与 §13.2 的分工）**：

- **安装期默认零执行**：`pkg install` 只探测工具链并输出警告/满足度
  （§10.2 步骤 3），不执行包内任何构建命令；包声明 `scripts` 且用户 opt-in 时
  例外，见 §13.2；
- **编译期按需构建**：与 `.c` payload 同模型——包被 `use` 激活且存在构建声明时，
  在编译流程中执行受限构建（未激活不构建、不占产物体积）；用户运行
  `tphp build/run` 即主动信任该包源码，信任级别与编译 `.c` 相同（§12.1）。

**声明格式（清单/元数据/锁三处镜像）**：

```json
{
  "build": {
    "cxx": ["src/imgproc.cpp", "src/filter.cpp"],
    "include": ["include"],
    "cxxflags": ["-O2", "-std=c++17", "-static-libstdc++", "-static-libgcc"],
    "archive": "build/libimgproc.a"
  }
}
```

- `cxx`：相对包根的 C++ 源列表（`.cpp/.cc/.cxx/.c++`）；
- `include`：附加头目录（相对包根，转 `-I`）；
- `cxxflags`：编译选项，固定数组按字面透传（不做 shell 展开、不支持反引号/
  命令替换——与规范 18 章 `#flag` 的同一安全立场）；
- `archive`（可选）：产物归档路径（相对包根，必须落在 `.tphp-build/` 下）——
  给定则 `ar rcs` 归档为静态库；缺省逐源出 `.o`；
- 未知字段报错；源/目录路径禁止 `..`、绝对路径、逃逸包根。

包内 `.tp` 侧的引用就是规范 18 章既有写法，例如：

```php
// vendor/acme/imgproc/Acme/Imgproc/c.tp
namespace Acme\Imgproc;
#flag "build/libimgproc.a"   // 声明式构建产物：引号非 .c 路径 → 透传链接
#flag windows -static-libgcc // 平台限定示例（规范 18 章条件旗标）
```

**工具链选择与探测**（v1 限定 gcc/clang 系，含 MinGW g++；MSVC 留 §18）：

- 优先级：`CXX` 环境变量 → PATH 上 `c++` → `g++` → `clang++`；探测执行
  `<cxx> --version`；
- 交叉编译要求宿主具备目标三元组工具链（如 `CXX=aarch64-linux-gnu-g++`），
  未配置则编译期显式报错——环境能力边界，与 cross 测试对无后端 TCC 的 SKIP
  哲学一致；
- `install` 只探测+警告（§10.2 步骤 3）；编译激活时缺失 → 硬错误，提示安装
  工具链或改用纯 C 替代包。

**构建执行与缓存**：

- 逐源编译 `<cxx> <cxxflags> -I<include...> -c <src> -o <obj>`；缓存键沿用
  §11.4 规则并加入 cxx 旗标（包名@版本 + 相对源路径 + 目标 os/arch/compiler +
  旗标，不含绝对路径）；缓存位置与包源 `.o` 同决策（§11.4 方案 A/B）；
- 产物全部落在包内派生目录 `vendor/<pkg>/.tphp-build/`——git/`pack`/install
  校验均排除（§13.3）；重装包 = 整树替换 = 构建缓存随之失效（与方案 A 同理由，
  可接受）；
- 新鲜度判定沿用 `Cc` 既有 `.o` 缓存机制（mtime/内容 + 旗标签名）；C++ 头依赖
  实现时取简（include 扫描或保守全量失效，实现期定案）。

**C++ 运行时链接注意**：g++/clang++ 产物默认动态依赖 `libstdc++/libgcc`，与
“产物单文件、运行期零依赖”定位冲突——约定 `cxxflags` 携带
`-static-libstdc++ -static-libgcc`（包作者侧保证，如上方示例），或包内
`#flag -lstdc++` 显式声明动态依赖并在包文档标注。主链接器兼容性（tcc 直链
C++ 归档的符号/初始化支持）是已知风险点，实现期在 tcc/gcc/clang 三链接器
实测后回填本节结论。

**与脚本的本质区别**：只执行固定模板命令（编译/归档），参数全部来自声明数组，
不做 shell 拼接、不执行任意命令、产物只写 `.tphp-build/`——这是 §13.2 继续
拒绝命令式钩子的同时，能够接纳构建需求的原因。

### 11.6 兼容性检查

- `Pref::tpFilesRecursive` 已经跳过 `vendor/`、`build/`、隐藏目录：`tphp build .`
  不会把 `vendor/` 下 `.tp` 当显式输入，包只经 `use` 激活，避免重复编译。
- `tests/run.php` 的用例多为单文件/无 `tphp.json` → 走原路径，预期 180 用例不变。
- 现有安装库的根级全局库规则、`lib/` 冲突检测、错误文案尽量不动；
  新逻辑只在“存在项目清单/锁/包根”时生效。

## 12. 安全模型

### 12.1 信任边界

- **安装期默认零代码执行**：`pkg` 默认不运行包内任何脚本、不执行钩子；只做
  HTTP 读取、SHA-256 校验、zip 解压、文件重命名。压缩包内容只会在之后用户运行
  `tphp build` 编译时被读取（`.tp` 源码进入编译器，`.c` 通过 `#flag` 由 C 编译器
  编译，C++ 由声明式构建以固定模板编译（§11.5）——均属用户主动编译时的信任，
  与标准库/自写代码同级；构建是声明式受限模板，不是任意命令执行）。唯一例外：
  包声明 `scripts` 且用户显式 opt-in 时，安装后按 §13.2 编译并运行 `.tp` 钩子
  脚本（默认关闭 + 明示 + 锁哈希审计 + CI 硬关；`.tp` 脚本不是沙箱，opt-in
  即视为信任本机执行）。
- **完整性**：锁文件固定 SHA-256；下载/缓存命中都校验，哈希不符立即失败且不覆盖
  `vendor/` 现有可用内容（预检/解压暂存后再替换）。索引元数据本身未签名，首次
  解析信任所配置的 registry；锁文件是后续构建的信任锚（提交锁 = 审核升级的
  diff）。签名/认证留 v2。
- **传输**：默认 HTTPS（校验证书，不关闭验证）；禁止 HTTPS→HTTP 降级重定向；
  重定向次数上限（如 5）；本地 `file://`/loopback HTTP 仅用于本地/测试；下载
  流式写入临时文件并限制最大大小（如归档 ≤ 64 MiB、解压总大小 ≤ 512 MiB、
  条目数 ≤ 10000，超限报错；数值可配置但要写入文档）；网络超时/重试内置固定
  默认值（连接 10 s、请求总超时 120 s、幂等 GET 重试 2 次指数退避），v1 不暴露
  配置项，超限按网络错误分类报错（§14）；代理尊重标准环境变量（§9.3）。
- **zip 解析安全**：
  - 拒绝绝对路径、`..`、盘符、NUL、控制字符；入口路径按 `/` 归一并在 Windows
    上检查大小写折叠后的重名冲突（避免不同平台解出不同文件集）；
  - 拒绝符号链接/硬链接/设备/特殊文件/加密条目（如有）；
  - 拒绝可执行/库二进制扩展名条目（`.exe/.dll/.so/.dylib/.a/.lib/.o/.obj/.com/.sys/.bin`
    等，大小写不敏感）——与 §2.2“不做预编译二进制分发”对齐：payload 一律随包
    源码、编译期本地构建/编译（C 见 §11.4，C++ 见 §11.5），构建产物只在本地
    生成、随 `pack` 排除（§13.3），永不回灌归档；黑名单集合与未来豁免另行 RFC；
  - 只允许常规文件与目录；包根最终 `tphp.json` name/version 必须与计划一致；
  - 解压目标在 `vendor/.tphp-tmp-*` 下，校验全部通过后才替换目标目录。
- **安装后的校验**：编译时按锁检查必填包目录存在与 `tphp.json` 一致；可选做
  轻量文件清单哈希校验（v1 可只做 `tphp.json` 校验，完整文件哈希见 §18 开放问题）。

### 12.2 供应链注意事项

- 包名只允许小写安全字符，禁止路径穿越；
- 清单不控制 registry 源（§5），避免恶意项目把依赖引向其他源；
- `tphp.lock` 的变更应作为代码审查重点（版本、URL、sha256、新增包）；
- yanked 仅阻止新解析，不追溯删除已锁定版本（保证可复现构建）。

## 13. 包生命周期与发布（发布侧架构预留给 v1.1）

### 13.1 包生命周期

包状态分 registry 侧与项目侧两条线：`tphp pkg` 只推动项目侧；registry 侧状态由
发布流程（v1.1 `pack` + 维护者入库，v2 `publish`）与元数据字段表达。

**registry 侧（单个包版本的状态，流转单向不可逆）**：

| 状态 | 载体 | 语义 |
| ---- | ---- | ---- |
| published | `packages/<name>.json` 版本条目 | 可被求解选中；元数据发布后不可变（§8.2） |
| yanked | `"yanked": true` | 撤回（“别再用”）：新求解不再选中；锁内已固定版本仍可 `install --frozen`（警告），不追溯删除（§12.2） |
| deprecated | `"deprecated": "<说明>"` | 弃用（“有更好替代，仍可用”）：求解照常选中，`add`/`install` 输出警告并透传说明文案 |

- 流转仅 `published → yanked` 与 `published → deprecated`，均不可逆（撤回解除 =
  发新版本），避免同一版本号状态反复；v1 无 draft/草稿态——发布动作即“维护者
  把归档放入 §8 布局并更新元数据”，落入即可见，草稿属 v2 `publish` 流程。

**项目侧（依赖在项目里的生命周期阶段）**：

```
declared   清单 require 声明             （init/add/remove 维护）
  → resolved    求解完成、写锁           （add/update 触发；冲突/engines 在此拦）
    → installed   解压校验入 vendor/     （install 触发；冲突预检/sha/engines 在此拦）
      → activated   编译期 use 命中包根   （C payload 随项目编译，§11.2/§11.4）
        → removed     remove 修剪锁与 vendor/
```

- 阶段不是元数据，是流水线：前两段由 `pkg` 工具驱动，`activated` 由编译器驱动
  （按需加载——未 `use` 的包只占磁盘不进产物）；
- 任意点失败保持前序状态不变（清单/锁/vendor 各自原子落盘，§10.2/§14），
  生命周期可随时重入：`vendor/` 删除 = installed 缺失态（锁在时 `install` 原样
  重建）；锁过时 = 重解析；`removed` 后要恢复就重新 `add`，或回滚清单+锁后
  `install --frozen`；
- 升级即 `resolved → installed` 重走（同包名单版本，目录整树替换，§4.2/§10.2）；
  无“卸载残留”态——`vendor/` 归 `pkg` 工具独占，清理由 §10.2 步骤 5 兜底。

### 13.2 生命周期钩子（scripts）：.tp 脚本、默认关闭、显式 opt-in（v1.1 交付）

npm 式钩子（`scripts.install` 等）是**命令式**能力：安装后执行包作者声明的脚本。
TinyPHP 接纳它，但载体不是 shell 命令字符串，而是 **`.tp` 脚本**（Cargo `build.rs`
同款模式：构建脚本用宿主语言写，编译后执行）——用 TPHP 管理 TPHP 的构建，
跨平台一致、可缓存、审计对象是源文件而非可能混淆拼接的命令行。定位仍是
**逃生舱**：声明式构建（§11.5）是构建类需求的标准路径，`scripts` 覆盖声明式
表达不了的场景（cmake/meson 配置型构建、特殊工具链调用、多步混合流程、需要
逻辑分支的生成流程）。与 npm 的关键差异：**默认关闭**——安装期零代码执行是
默认行为（§12.1），执行权由用户显式 opt-in 授予，“装了就跑”的供应链攻击面
被默认挡住。

**字段格式**（清单/元数据/锁三处镜像，同 `build`）：JSON **对象**，事件名 →
**`.tp` 脚本路径**（包根相对路径，必须 `.tp` 结尾）：

```json
{
  "scripts": {
    "install": "scripts/install.tp"
  }
}
```

> 语法注记：`scripts` 是对象不是数组——`["install": "..."]` 形式非法；值不是
> `.tp` 结尾同样报 `[manifest]` 错（v1.1 不收 shell 命令字符串形态，理由见本节
> 末尾与 §17）。

**事件集（v1.1 只有两个，不做自定义事件名）**：

| 事件 | 触发点 | 失败处理 |
| ---- | ---- | ---- |
| `install` | 该包解压校验通过、落位 `vendor/<name>/` 之后（§10.2 步骤 7） | 脚本非零退出/超时 → 整次 install 失败，该包目录回滚移除 |
| `remove` | 该包目录删除之前 | 失败仅警告不阻断（目录本就要删） |

不提供 `pre-install`：目录尚未就位，没有安全且有价值的执行点。

**执行模型**：

1. **编译脚本**：用宿主 `tphp` 把 `vendor/<name>/scripts/install.tp` AOT 编译为
   临时可执行文件再运行（TinyPHP 无解释器，TCC 编译毫秒级）；编译产物按
   “脚本源 sha256 + 编译器版本 + 目标”缓存，重装命中不重编；
2. **脚本是独立编译单元**：可 `use` 标准库与**本包** namespace 目录（包根加入
   库根——脚本可直接调用包内 `.tp` 代码做代码生成/文件变换）；**不可 use 其他
   包**（安装无拓扑序，避免鸡生蛋）；脚本文件放包根 `scripts/` 目录——工具
   约定目录（与 `build/` 同类），不参与命名空间映射与包库扫描，随 `pack`
   保留分发；
3. **运行脚本**：cwd = 包根，环境变量注入 `TPHP_PKG_NAME` / `TPHP_PKG_VERSION` /
   `TPHP_PKG_ROOT` / `TPHP_TARGET_OS`（脚本内做平台分支）；退出码非 0 即失败；
   超时 120 s；stdout/stderr 实时透传（带包名前缀）；
4. **接口约定（v1.1）**：输入 = 环境变量 + cwd；输出 = 文件系统副作用
   （产物约定落包内 `build/`）+ 退出码。脚本构建的库由包内 `.tp` 以静态
   `#flag "build/libx.a"` 引用（§11.4 既有通道）。stdout 指令协议
   （`tphp:flag=...` 动态回传编译旗标）留 v2（§18）。

**前置依赖（实施前必须落地）**：脚本要能调用 `g++`/`cmake` 等外部工具，标准库
需提供**进程执行 API**——当前 `lib/Os` 只有内部 C 桥接（`C_system`/`C_popen`，
`os.tp` 自用），无公开函数；v1.1 前需封装 `Os\Process`（run/退出码/stdout\nstderr 捕获/超时，`!ProcessResult` 失败编码风格，与 `!T` + `or{}` 一致）。
桥接已验证可行（os.tp 内部在用），工作量可控；计入 §16 阶段 3.1。

**示例**（对应一行式 C++ 构建；API 名以标准库实际交付为准）：

```php
// scripts/install.tp —— 独立编译单元，安装后由 tphp pkg 编译并执行（cwd = 包根）
function main(): void
{
    $cxx = Env\get("CXX") or { "g++" }; // 宿主可覆盖工具链
    Process\run($cxx + " -c -O2 -fPIC src/codec.cpp -o build/codec.o")
        or { panic("g++ 失败: " + ERR) };
    Process\run("ar rcs build/libcodec.a build/codec.o")
        or { panic("ar 失败: " + ERR) };
    println("libcodec.a 构建完成");
}
```

脚本内可写条件分支（按 `TPHP_TARGET_OS` 换参数）、调本包代码生成源文件后再
编译——这些正是 shell 字符串表达不了/表达得很丑的部分。

**安全模型（默认关闭 + 四层防护）**：

1. **默认关闭**：未 opt-in 时不编译、不执行任何钩子脚本，输出
   `pkg: <name> declares scripts; re-run with --scripts to execute`；
2. **执行前明示**：opt-in 后逐包打印脚本路径与源内容摘要，交互终端 y/N 确认
   （`--yes` 跳过；按“包名@版本 + 脚本源哈希”记忆，脚本变更重新询问）；
3. **锁哈希审计**：锁内记录该包 `scripts` 脚本源 sha256（§7），锁 diff 审查即见
   钩子及其变更；
4. **CI 硬关**：`--frozen` 且未显式 `--scripts` 时跳过钩子并警告——CI 的确定性
   由锁 + 纯解压结果保证（§15.4）。

诚实边界：**`.tp` 脚本不是沙箱**——图灵完备 + 进程执行能力 = 可产生任意副作用，
opt-in 语义与执行 shell 命令同级信任；改进点在于审计对象统一为源文件、跨平台
歧义消失、生态自洽。网络/文件系统隔离留 v2 评估（§19）。

**产物形态与“单文件零依赖”的边界（重要）**：

- **静态库（推荐）**：编译 + `ar rcs build/libx.a ...`，TPHP 侧
  `#flag "build/libx.a"` 链接——产物仍是单文件零运行期依赖，与 §11.5 声明式
  产物同性质；
- **动态库（慎用）**：`-shared` 产出的是**动态库**（`.so`/`.dll`）——
  **`.a` 是静态库约定，`-shared -o XXX.a` 得到的是名为 .a 的动态库**，链接能过
  但运行期加载失败且极易误判。链接动态库的产物**运行期必须携带该
  `.so`/`.dll`**（TinyPHP 无运行期 dlopen 加载机制，动态分发路线不采用，§17），
  破坏“单文件零依赖”定位——选择此形态的包必须在文档显著声明，工具不额外拦截。

上例（脚本内 `Process\run("g++ -shared -fPIC -O2 src/xxx.cpp -o build/libxxx.so")`）
产出动态库：TPHP 侧 `#flag -Lbuild -lxxx` 链接后，**分发产物必须随行
`libxxx.so` 并保证运行期可找到**（rpath/同目录，平台相关）。若目标是静态库，
脚本内改用编译 + `ar` 两步或声明式 `build`（§11.5，推荐）。

**以下场景仍不需要 scripts，优先声明式/编译期机制**：

| 钩子的典型用途 | TinyPHP 替代 |
| ---- | ---- |
| 编译 C/C++ payload（node-gyp 式 build） | C 源走 `#flag "impl.c"`（§11.4）；C++ 走声明式 `build`（§11.5） |
| 平台/编译器适配 | 包内 `#if windows/linux/tcc/...` 条件旗标（规范 18 章） |
| 生成代码 / 生成绑定 | 包作者**本地预生成并随包分发**——源码即事实，安装期不生成 |
| 环境探测 / 写配置文件 | 差异用 `#flag` 编译期条件表达；不做安装期副作用 |

**未采用：shell 命令字符串形态**（`"install": "g++ ..."`，npm 式）——三的理由：
①跨平台分裂（POSIX `sh` 与 Windows `cmd` 语法/路径/环境变量差异，包作者要维护
两套）；②审计面差（可混淆、可拼接的命令行，不如源文件可读）；③非生态自洽
（`.tp` 脚本内一行 `Process\run(...)` 即可执行任意命令，是 shell 形态的严格
超集，还多出条件逻辑与本包代码复用）。若 v2 评估后仍要加，需与 `.tp` 形态并存
且值类型可区分（如 `"sh": "..."` 子对象），不再引入裸字符串歧义。

**v1.1 不做**：任意自定义事件、钩子链（钩子触发钩子）、脚本间依赖（脚本只能
use 标准库 + 本包）、网络/文件系统隔离（opt-in 即视为信任本机执行；隔离执行
留 v2 评估）。

### 13.3 打包与发布（`pack` v1.1；发布流程 v1 不做）

- `tphp pkg pack [-o dist/<name>-<version>.zip]`：
  - **归档根即包根**：`tphp.json` 位于 zip 顶层，命名空间目录（`Acme/...`）紧随其下；
    install 侧按此校验（§10.2），套壳目录视为无效归档；
  - 校验包清单与命名空间目录规则（§4.3）；
  - 打包内容：`tphp.json` + 包根下的全部普通文件（排除 `vendor/`、`build/`、
    `.git/` 及隐藏文件、`tphp.lock`、`dist/`、`.tphp-build/` 与 `*.o/.a` 等构建
    产物、`.tphp-tmp-*`；若要精细白名单后续加 `files` 字段）；
  - 拒绝可执行/库二进制扩展名（§12.1 同款黑名单）；超限预检（归档 ≤ 64 MiB、
    条目数 ≤ 10000）在打包时就报，不等 install 才失败；
  - 固定 zip 条目排序、固定时间戳（1980-01-01）与权限位，保证同源码产生同归档
    字节（便于内容寻址）；
  - 输出 SHA-256 与大小，可复制到本地 file registry 或交给 registry 维护者发布；
- 发布（v1 不做）：registry 维护者可用 PR/CI 把归档放入 §8 布局并更新
  `packages/<name>.json`；`publish` 命令、账号与权限模型留 v2；
- 包的 `namespaces` 由 `pack`/registry 元数据生成，不靠手填，避免声明与实际不符。

## 14. 错误与诊断约定

- 错误信息前缀统一 `tphp pkg: error: `；警告 `tphp pkg: warning: `；
- 错误消息带稳定类别词，格式 `tphp pkg: error: [类别] ...`——v1 类别固定为
  `manifest` / `resolver` / `lock` / `integrity` / `network` / `extract` / `conflict` /
  `engines` / `fs` / `usage`，供 CI 与脚本按类别匹配（类别清单随实现扩充需同步
  本文档）；
- 解析/清单错误指出文件与 JSON 字段（如 `tphp.json: require.acme/http: invalid version constraint "..."`）；
- 冲突错误必须带来源：命名空间冲突列出两个根与包名；锁不一致列出哪个约束不满足；
  完整性错误给出期望/实际 SHA-256 与缓存路径；
- 网络错误区分 DNS/TLS/HTTP 状态/超时/重定向/大小超限，不吞异常；
- 退出码：0 / 1（错误）/ 2（用法），与现有 CLI 一致；
- 破坏性操作（覆盖锁、移除 vendor 包）先完成全部校验再落盘；失败不留半锁文件。

## 15. 测试计划与验收标准

### 15.1 单元/逻辑测试（纯 PHP，不调用 C 编译器）

- SemVer 比较与约束解析表：`^`/`~`/范围/通配/或/并列/预发布规则/非法写法；
- 求解器：最高版本选择、回溯、冲突、循环依赖、yanked、预发布、确定性输出；
- `tphp.json` / `tphp.lock` 读写、规范 JSON 字节稳定、未知字段/schema 版本错误；
- 归档安全：`..`/绝对路径/反斜杠/符号链接/重名大小写/超大条目被拒；合法包解压；
- 本地 `file://` registry 客户端、缓存命中与哈希不符处理、离线模式。

### 15.2 端到端（`tests/pkg.php`，临时目录 + 本地 file registry fixture）

准备两个测试包（如 `acme/core`、`acme/http`，其中一个带 C payload `#flag "impl.c"`
和 `#include`）与一个本地 registry 目录：

1. `pkg init` → `tphp.json`；`pkg add acme/http@^1.2.0` → 清单/锁/`vendor/` 正确，
   依赖 `acme/core` 自动带入；
2. 编译 `use Acme\Http\Client;` 成功运行；含 C payload 的包编译链接成功（验证
   `-I <package root>` 与 `.o` 缓存路径）；
3. `pkg install --frozen` 在锁与清单一致时通过；改清单约束后 `--frozen` 失败并
   提示 `pkg install`；`pkg update` 后恢复；
4. `pkg remove` 后锁/清单/目录清理正确；`pkg install` 重建 `vendor/` 一致；
5. 冲突用例：两个包导出相同命名空间 / 包导出 `Db\Extra` 撞标准库 / 包导出与项目
   输入文件同名 — 均在安装预检或编译期显式失败；
6. 归档安全/哈希篡改用例失败且不修改现有 `vendor/`；
7. `--offline` 仅用缓存；无缓存报错；
8. `engines` 用例：包要求 `tphp ^0.4.0` 而当前编译器较低 → `add`/`install` 与
   编译期均报 `[engines]` 错误并提示升级；元数据缺 `engines` 时无影响；
9. `deprecated` 用例：元数据带弃用说明 → `add`/`install` 输出警告并透传文案、
   求解照常选中（§13.1）；缺省时无影响；
10. 二进制禁令用例：归档含 `.exe`/`.a` 条目 → 安装失败且不落 `vendor/`；
   `pack` 同样拒绝（§12.1/§13）；
11. 归档套壳用例：`tphp.json` 不在 zip 顶层（多了一层目录）→ 安装报无效归档；
12. `pkg validate`（若 v1.1 交付）：清单/锁一致通过；锁缺包/约束不满足/
   `vendor` 不一致分别报对应类别错误；
13. 兼容用例：无 `tphp.json` 的既有项目行为不变；现有 `tests/run.php`
   （180）、`tests/cross.php`（5）、`tests/dot.php`（7）保持全绿；
14. 包构建用例（v1.1；宿主无 C++ 工具链则整组 SKIP，参照 embedded 轨道哲学）：
   带 `build.cxx` 的包 → 编译期构建出 `.a` 并经 `#flag` 链接运行成功、二次编译
   缓存命中；无工具链时 install 警告、激活后编译显式报错；`CXX` 指定交叉 g++
   走交叉构建；`cxxflags` 注入反引号/命令替换被拒；产物落在 `.tphp-build/` 且
   `pack` 不包含；
15. scripts 钩子用例（v1.1）：默认关闭——带 `scripts` 的包安装不编译不执行且
   输出提示；`--scripts` 脚本编译执行成功（二次安装编译缓存命中）；脚本非零
   退出 → 包目录回滚、整体退出码非 0；超时杀进程；脚本 `use` 本包代码可运行；
   `--frozen` 不带 `--scripts` 时跳过并警告；锁记录脚本源哈希、脚本变更后重新
   确认；`scripts` 写成数组形式 / 值非 `.tp` 结尾 → `[manifest]` 校验错。

### 15.3 CI

- 上述测试全部用本地 `file://` registry，不访问外网；可进常规 CI；
- 可选手工冒烟：真实 HTTPS 静态 registry + 公开包，验证 TLS/重定向/缓存；
- Windows/Linux 至少各跑一遍解压路径与文件名规则（反斜杠/大小写/长路径）。

### 15.4 用户项目 CI 集成（指引；面向使用 `tphp pkg` 的下游项目）

用户项目的典型流水线（伪码，各 CI 同构）：

```yaml
- run: tphp pkg validate            # v1.1；或用 install --frozen 自带一致性校验
- run: tphp pkg install --frozen    # 按锁重建 vendor/，不联网改锁
- run: tphp build src/main.tp
```

- 缓存加速：把 `TPHP_PKG_CACHE` 指向受 CI 缓存管理的目录（缓存键含锁文件哈希）；
  离线/受控环境用 `--offline` 强制只走锁 + 缓存；
- **锁文件 diff 应作为 PR 审查项**（版本、URL、sha256、新增包），CI 可对
  `tphp.lock` 变更输出提醒；
- `vendor/` 不入库（`.gitignore`），每次 CI 从锁重建——锁文件的可复现性被真实
  演练，而不是只停留在纸面；
- 清单有 `require` 但未安装时，`tphp build` 直接报错并提示 `tphp pkg install`
  （§11.1），CI 不会在半安装状态下产出产物。

## 16. 分阶段实施计划

| 阶段 | 内容 | 验收/DoD |
| ---- | ---- | ---- |
| 0 ✅ | RFC 评审定稿（本文件）补齐未决问题（§18） | 决策点全部拍板（§19，2026-12-18） |
| 1 ✅ | 编译器项目根/lock 读取 + 泛化库搜索根 + 冲突检测 + `-I`/对象缓存集成 | 无 `tphp.json` 零回归；手工 fixture `use` 能编译 |
| 2 ✅ | `src/Pkg`: Manifest/Lockfile/SemVer/Resolver/Registry(file)/Cache/Installer + `init/add/remove/install/update/list` | §15 单元/端到端测试通过；180+ 回归全绿；`compiler.md` 与 README 补 `pkg` 章节 |
| 3 ✅ | HTTPS/HTTP registry 客户端 + 缓存/离线 + 默认配置文档；`pkg pack`；`pkg validate` | 本地 file + HTTP fixture 通过；`pack` 可产可复现 zip；新增 `doc/ops/packages.md` 用户指南（清单/锁/CI 集成/FAQ），本 RFC 状态转“已实现（v1）” |
| 3.1（v1.1）✅ | **前置：`Os\Process` 进程执行 API 落地**；声明式包构建（§11.5）+ `.tp` 钩子（§13.2）：`build`/`scripts` 三处镜像（清单/元数据/锁）+ 工具链探测/预检 + 编译期受限构建与缓存 + 脚本 AOT 编译执行与缓存（默认关/明示/锁哈希/CI 硬关） | §15.2 包构建与 scripts 用例通过（无 C++ 工具链自动 SKIP）；带 C++ payload 的示例包经 `#flag "x.a"` 链接运行成功；默认安装零执行回归 |
| 4（后续） | `search/info/outdated`、registry 发布流程、签名、私有认证、`path` 依赖、`require-dev` | 另行 RFC |

（v1 交付范围 = 阶段 1–3；`pack` 可按需要提前到阶段 2 以便构造 fixture。）

## 17. 备选方案与取舍

| 方案 | 不采用原因 |
| ---- | ---- |
| 把依赖装进编译器安装根 `lib/`（全局包） | 需写安装目录（发布包可能只读）、项目间版本冲突、无锁文件/可复现性；全局污染标准库命名空间 |
| 把依赖复制进项目源码目录（与用户文件同根） | 破坏 namespace 路径映射（公共根校验）、与用户命名空间易冲突、`tphp .` 输入收集被搅乱 |
| 直接复用 PHP/Composer 包 | 语言与运行时完全不同；TPHP 包是 `.tp` + C 源，不是 PHP 代码；引入 composer 运行时依赖违背零依赖 |
| 运行期动态库加载/DLL | 与 AOT/单文件产物、零运行期依赖定位冲突；跨平台 ABI 复杂 |
| 允许同一包多版本共存（命名空间别名） | TPHP 命名空间是全局的；需改语言类型/符号解析与生成，超出包管理器范围 |
| 每包独立库根 + `use` 多根查找（本方案） | 改动集中在编译器库根泛化；包内目录规则与标准库一致，迁移/学习成本最低 |
| 只提供下载脚本、交给用户手动放置 | 无版本/锁/校验/冲突管理，等于没有包管理 |
| `scripts` 钩子用 shell 命令字符串（npm 式） | 跨平台 shell 分裂（POSIX/`cmd`）、审计面差（可混淆命令行）；`.tp` 脚本内 `Process\run(...)` 是其严格超集且生态自洽（§13.2） |

## 18. 开放问题与风险

1. **默认 registry 地址/治理**：官方仓库如何托管、命名空间/包名归属与纠纷、发布
   审核流程（v1 不内置默认地址，配置后可用；是否需要内置官方 URL 待运营决定）。
2. **HTTPS 能力依赖**：打包发布的 micro PHP 是否带 `openssl` 扩展未知；v1 需启动时
   探测 HTTPS 能力并给明确错误，本地 `file://` 与缓存路径始终可用。若 micro 无
   openssl，需要评估把 fetch 做成可替换外部工具或另带证书实现（后续）。
3. **zip 能力**：沿用 build.php 的 `ZipArchive` → `PharData` 回退（当前发布 PHP
   保证 phar 可用）；需在 micro 实测。无 zip/phar 时明确报错，不静默降级。
4. **vendor 完整性校验粒度**：v1 编译时只校验包目录存在 + `tphp.json` name/version；
   是否需要在 lock 中记录文件清单哈希、编译前校验（防 vendor 被工程外修改）？
   候选方案：(a) 逐文件 SHA-256 清单（最强，锁体积大）；(b) 包根整树哈希（中等，
   任一文件变更即失效、定位差）；(c) 每包文件数 + 总字节数启发式（轻量，能挡
   误删/截断，挡不住等大小篡改）——可作 v1.1，锁体积与编译耗时权衡。
5. **路径/大小写/长路径**：Windows 大小写不敏感、长路径前缀；需在实现阶段统一
   `normPath`、解压重名检测并测试。
6. **`path` 依赖 / workspace**：本地开发时如何指向未发布包；v1 可用本地 `file://`
   registry + `pkg pack` 模拟，后续再加 `{"path": ...}` 依赖（需处理路径依赖的
   版本约束、锁记录与可复现性）。
7. **`require-dev`**：与生产安装裁剪、锁的 dev 标记及编译器是否加载 dev 包相关；
   暂缓。
8. **C payload 与系统库**：包内 `#pkgconfig` 依赖系统库时安装期不检查，直到编译
   才报缺库；未来可在 manifest 声明 system requirements，但涉及跨平台包管理。
9. **缓存失效/版本升级**：对象缓存键包含编译器/目标/旗标与包名@版本；升级包版本
   自然换键；旧缓存清理策略与 `cache clean` 需文档化。
10. **锁文件合并冲突**：锁是可读 JSON 但手工解决冲突易错；提供 `pkg install`
    重生成锁的指引即可（v1 不提供专用 merge driver）。
11. **dist-tag**：`alpha`/`beta`/`next` 等发布标签（npm dist-tag 式）——v1 预发布
    版本只能显式约束选中；标签需要 registry 协议扩展（tag → 版本映射文档），
    留 v2。
12. **包元数据的平台/系统库声明**：可选 `platforms` 展示字段（仅 info 展示，
    不参与求解）；C payload 平台适配仍由包内 `#if windows/linux/tcc/...` 条件承担
    （规范 18 章），但交叉编译到 musl 静态 ELF 等无系统库目标时，依赖系统库的包
    根本不可用——是否在元数据层声明“需要系统库”（§8 的延伸）待 v2 一并考虑。
13. **命令式构建与其他语言 payload**：`build` v1.1 只覆盖声明式 C++；cmake/meson
    配置型项目、Rust/Go 等语言 payload 走 `scripts` 逃生舱（§13.2，opt-in）——
    专用驱动（如 cargo 元数据集成）是否值得逐语言做，看 scripts 实战反馈再定；
14. **MSVC 与交叉工具链矩阵**：Windows MSVC（cl.exe 参数体系不同）与各目标
    三元组交叉 g++ 的探测/矩阵是 C++ 构建的主要长尾成本；v1.1 只做 gcc/clang 系，
    tcc 直链 C++ 归档的兼容性实测结论回填 §11.5。
15. **scripts stdout 指令协议**：v1.1 脚本产物只走文件系统（包内 `build/` +
    静态 `#flag`）；脚本动态回传编译旗标/头文件搜索路径的 stdout 指令协议
    （`tphp:flag=...` / `tphp:include=...`，Cargo 指令同款思路）留 v2；
16. **钩子脚本能否 use 其他包**：v1.1 禁止（安装无拓扑序、避免鸡生蛋）；若未来
    引入，需拓扑序安装 + 循环检测，且脚本依赖失败语义复杂化，是否值得待观察。

## 19. 决策清单（评审完成，2026-12-18 全部收口）

> 逐条结论与依据如下；实现以本清单为准（行为已落地并由 tests/pkg.php 72 用例覆盖）。

- [x] **定案**：清单名 `tphp.json`、锁名 `tphp.lock`、命令名 `tphp pkg` —— 按此实现交付。
- [x] **定案**：包根 = 命名空间根（`Acme/Http/*.tp`）、包名 `vendor/name`、单版本策略
  （不回溯，冲突显式报错并带约束来源链）—— 按此实现交付。
- [x] **定案（按实现口径）**：冲突严格度为**同目录双源即错误**——同一命名空间目录
  被两个根同时提供才报错；父/子段跨包协作（A 提供 `Acme`、B 提供 `Acme/Extra`）
  合法。比草案“前缀重叠即错”宽松（草案口径会误伤合法协作，实测确认）；
  `scripts/` 与 `.tphp-build/` 为非命名空间目录，不参与映射与冲突检测。
- [x] **定案（含扩展）**：约束子集 `^`/`~`/范围/通配/`||`，另支持两段式（`^0.2` ≡
  `^0.2.0`，caret 只看首个非零段）与单段（`>=2` ≡ `>=2.0.0`，裸 `1.2` ≡ `1.2.x`，
  npm 语义）；预发布仅被显式含预发布的约束选中。
- [x] **定案**：registry 仅静态 HTTPS/HTTP + 本地 `file://`，v1 无认证/发布 API。
- [x] **定案**：安装期零脚本（默认）、包源码信任模型、锁 SHA-256 为信任锚。
- [x] **定案（按实现口径）**：默认 registry **不设默认地址**——三级显式配置
  （`--registry` > `TPHP_REGISTRY` env > `~/.tinyphp/pkg.json`），无配置时报错提示；
  公共 registry 上线时再定默认地址。
- [x] **定案（已交付）**：`tphp pkg pack` 已交付（可复现 zip + SHA-256，§13.3）。
- [x] **定案（按实现口径）**：vendor 清理 = **孤儿包目录删除（带警告）**——锁不再
  引用的整包目录清理；包目录内部的未知文件保留不动（不逐文件对账）。
- [x] **定案**：`engines` 最低编译器版本字段 + 求解/安装/编译三处硬校验 ——
  按此实现交付（§5/§7）。
- [x] **定案（按实现口径）**：包源缓存为混合方案——C payload 走方案 A（`.o`
  缓存源旁边，重装失效可接受）；build 声明的 C++ 构建产物落 `.tphp-build/`
  独立目录 + stamp 缓存（声明/工具链/目标未变直接复用，§11.5）。方案 B（用户
  缓存键归一）留待需要时另立项。
- [x] **定案**：归档二进制扩展名黑名单（`.exe/.dll/.so/.dylib/.a/.lib/.o/.obj/
  .com/.sys/.bin`，大小写不敏感）——按此实现交付，pack/install 双向拒绝。
- [x] **定案**：错误类别前缀 `[manifest]`/`[resolver]`/`[lock]`/`[integrity]`/
  `[network]`/`[extract]`/`[conflict]`/`[engines]`/`[fs]`/`[usage]` 等稳定词 ——
  按此实现交付（CI 按类别匹配）。
- [x] **定案（已交付）**：`pkg validate` 与 `pack` 同批交付（清单/锁/vendor 三方
  一致性校验，CI lint）。
- [x] **定案**：归档根即包根（`tphp.json` 必须在 zip 顶层，套壳归档无效）——
  按此实现交付（§10.2/§13）。
- [x] **定案**：包生命周期划分（§13.1：registry 侧 published→yanked/deprecated
  单向流转 + 项目侧 declared→resolved→installed→activated→removed）—— 按此
  实现交付；`deprecated` 为可选字符串字段（求解不排除、安装警告透传）。
- [x] **定案（2026-12-18）**：命令式钩子 `scripts` 引入 v1.1——载体为 **`.tp`
  脚本**（Cargo build.rs 同款，shell 字符串形态不采用，§13.2/§17），默认关闭、
  显式 opt-in、锁哈希审计、CI 硬关；前置依赖 `Os\Process` API（已落地）。
  声明式构建（§11.5）仍是构建类需求的标准路径。
- [x] **定案（已交付）**：声明式包构建（§11.5：`build.cxx` 声明、编译期按需、
  固定模板执行、产物落 `.tphp-build/`）—— 按此实现交付；时机定案为“安装期
  零执行、编译期构建”；实测确认 tcc 无法链接 C++ 工具链对象（§18.14），包
  声明 build 时链接期自动切换同一 C++ 工具链。
- [x] **定案（按实现口径）**：`deprecated` 字段（§8.2）—— 求解不排除、安装/
  add 警告并透传说明；yank 拦截求解、deprecated 仅警告，语义分离（§13.1）。

---

## 附：与现有约束的对照清单（实现时逐项核对）

| 现有事实/约束 | 本设计如何保持 |
| ---- | ---- |
| 安装库 `lib/` 自动加载、根级全局无 payload `.tp` 恒加载、`lib/<Ns>.tp` 声明面 | 原规则只作用于安装根，不动；包根按需加载、无根级 `.tp` 声明面 |
| `use` 语法与 namespace 目录映射校验 | 不改语法；包根作为独立校验根复用同一映射规则 |
| `Pref` 目录扫描跳过 `vendor/`、`build/`、隐藏目录 | 直接利用：`tphp build .` 不会把 vendor 当输入 |
| 安装库优先/命名冲突早失败 | 扩展为跨根唯一提供者；冲突显式报错并带来源 |
| 库 C payload：`#flag` 相对声明文件、`#include` 经 `-I` 根 | 包根加入 `-I`；`.o` 缓存将包源归入库源语义、键归一化 |
| `#flag "x.a"` 引号非 .c 路径直接透传链接（规范 18 章既有） | C++ 声明式构建产物（§11.5）直接复用该通道链接，语言侧零扩展 |
| 运行期零依赖、单文件产物 | 包只参与编译期；产物不依赖 vendor 目录；钩子产物以静态库链接为推荐形态，动态库形态的运行期代价由 §13.2 显式声明 |
| 发布包运行期不写安装目录 | 包只写项目 `vendor/` 与用户缓存目录，不写 `<安装根>` |
| PHP 零新扩展假设（json/phar 已有） | 清单/锁用内置 JSON；zip 复用 ZipArchive/PharData 回退，缺能力显式报错 |
| 测试 `leaks=0`、180 用例、cross/dot | 无 manifest 项目零变化；包加载不引入运行期分配语义变化 |
| `TPHP_VERSION` 单一事实来源（`main.php`） | `engines` 校验直接比对当前编译器版本，不引入第二个版本事实 |

内容由AI生成

---
AIGC:
  Label: "1"
  ContentProducer: 001191340100MA8QP9WJ5400000
  ProduceID: b3cb9184-0481-42c4-a715-76c915b1ca32:714e07c2-0b1e-418d-89ee-cc2f5f40bb3d
  ReservedCode1: ""
  ContentPropagator: 001191340100MA8QP9WJ5400000
  PropagateID: b3cb9184-0481-42c4-a715-76c915b1ca32:714e07c2-0b1e-418d-89ee-cc2f5f40bb3d
  ReservedCode2: ""
---
