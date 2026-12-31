# 包管理用户指南（tphp pkg）

项目级依赖管理：一份清单（`tphp.json`）、一份锁（`tphp.lock`）、一个安装目录（`vendor/`），
支持两种依赖来源，可在同一清单中共存：

- **git 仓库源（v2，推荐）**：依赖写成 git URL（可带 `:ref`），主路径按平台归档端点走 HTTP
  下载 zip，**宿主无需安装 git**；包名 `Name` 或 `Vendor/Name`（PascalCase）即命名空间根与 vendor 目录；
- **registry 源（v1，兼容）**：依赖写成 `name[:约束]`（旧写法 `name@约束` 仍兼容），从静态 registry（`file://` / HTTP(S)）
  解析版本与元数据；包名为小写 `vendor/name`，沿用 v1 的命名空间映射规则。

两条管道共用清单/锁/安全解压/内容寻址缓存/生命周期钩子/编译器集成底座，锁里以
`source.kind` 区分（`git-archive` / `git-clone` / `registry`）。

## 快速开始

```sh
# 方式一：git 源（零 registry 配置）
tphp pkg init Acme/Demo --type app                     # 清单：PascalCase 包名 = 命名空间根（也支持单段名，如 Greet）
tphp pkg add https://github.com/acme/util              # 添加 git 依赖（默认分支）
tphp pkg add https://gitee.com/acme/util:v1.2.0        # 锁定 tag / branch / commit
tphp pkg install                                       # 按锁安装
tphp run main.tp                                       # use Acme\Util\...; 编译器自动从 vendor/ 加载

# 方式二：v1 registry 源（需先配置 registry）
tphp pkg init                                          # 无包名时默认 local/<目录名>
tphp pkg add acme/math:^0.2 --registry file:///path/to/registry   # 解析 + 写锁 + 安装
tphp run main.tp
```

## 项目的三个文件

| 文件 | 角色 | 入库 |
| ---- | ---- | ---- |
| `tphp.json` | 清单：包名/版本/`require` 依赖声明、`type`、`ignore`、`scripts`、`build` | ✅ 提交 |
| `tphp.lock` | 锁：每包精确版本/URL/SHA-256/来源标记（可复现构建的依据） | ✅ 提交 |
| `vendor/` | 安装产物（v2 `vendor/<Name>/` 或 `vendor/<Vendor>/<Name>/`；v1 `vendor/<vendor>/<name>/`） | ❌ ignore，CI 从锁重建 |

## 命令速查

| 命令 | 说明 |
| ---- | ---- |
| `pkg init [Name\|Vendor/Name] [--type lib\|app] [--version x.y.z]` | 创建最小清单（`--type` 缺省 `app`，`--version` 缺省 `0.1.0`；也兼容 `--name <pkg>`）；不覆盖已有文件 |
| `pkg add <url>[:ref]` | 从 git 平台添加依赖：下载归档 → 读包根 `tphp.json` 取包名 → 写清单/锁/安装（不填 `:ref` 走平台默认分支 `HEAD`） |
| `pkg add <name>[:约束]...` | 从 registry 添加依赖（v1 语义；主格式冒号，旧写法 `<name>@约束` 仍兼容）；无约束时缺省取最高稳定版并写回 `^<主>.<次>`；解析后立即做命名空间冲突预检 |
| `pkg remove <name>\|<url>[:ref]` ... | 移除直接依赖并重解析（引用它的包一并清理孤儿）；url 形态按 `sources` 匹配（忽略 ref） |
| `pkg install [--frozen] [--offline]` | 按锁安装；`--frozen` 要求锁与清单一致且不改锁（CI 首选）；`--offline` 只读缓存/本地归档 |
| `pkg update [name...] [--with-git]` | 重新解析；git 条目跟随 url/ref 重新取归档，上游版本变化时同步更新清单里的精确 `version`；重打 ref 导致 sha 变化时即使版本号相同也重新落位；点名者升（或重取），其余保持锁版本 |
| `pkg list [--tree] [--json]` | 列出已装依赖；普通列表的 git 条目附 `(git url[#ref])`（`HEAD` 不显示 `#ref`） |
| `pkg migrate [--dry-run]` | 把 v1 map 形态 `require` 机械转换为 v2 数组形态；`--dry-run` 只打印结果 |
| `pkg validate` | 清单/锁/vendor/布局/engines 一致性校验（不联网，CI lint） |
| `pkg pack [--out <path>]` | 打包可复现 zip（默认 `dist/<name>-<version>.zip`，输出 SHA-256） |

选项说明：

- `--registry <url>` 与 `--verbose` 是所有子命令都接受的全局选项（无需者忽略）；
- `--no-scripts` 对 `add` / `remove` / `install` / `update` 生效（钩子默认自动执行，见「生命周期钩子」）；
- `--with-git` 对 `add` / `remove` / `install` / `update` 生效（见「`--with-git` 兜底」）；
- `--offline` 只在 `install` 上有实际语义：`add` 会直接报错（新依赖元数据需要网络），
  `update` 也会直接报错（重新解析需要网络/registry）；
- registry 定位优先级：`--registry` 选项 > `TPHP_REGISTRY` 环境变量 > `~/.tinyphp/pkg.json` 的
  `{"registry": "<url>"}`；本地目录可直接传路径。纯 git 源清单（含缓存命中的 `--with-git` 安装）
  不需要配置 registry；若 git 包的传递依赖没有 `url`，仍会回落到 registry 管道并要求配置。

## 清单 `tphp.json`

v2 数组形态（推荐；`url` 缺省走 registry 管道）：

```json
{
    "name": "Acme/Greet",
    "version": "0.1.0",
    "type": "lib",
    "require": [
        { "name": "Acme/Util", "version": "1.0.0", "url": "https://gitee.com/acme/util:v1.0.0" }
    ],
    "scripts": { "install": "scripts/install.tp", "uninstall": "scripts/remove.tp" },
    "ignore": [ "Draft/" ]
}
```

v1 map 形态仍可读（`"require": { "acme/math": "^0.1.0" }`）；`pkg migrate` 可转为数组形态，
语义不变（无 `url` → registry 管道），迁移期两条管道并存。

| 字段 | 说明 |
| ---- | ---- |
| `name` | 必需。git 源包为 `Name` 或 `Vendor/Name`（各段 PascalCase，且即命名空间根、即 vendor 目录）；单段名不得与安装库 `lib/` 顶层命名空间同名，且单段 `X` 不得与任何 `X/...` 包共存（大小写不敏感）；v1 registry 包为小写 `vendor/name` |
| `version` | 可选；存在时须为合法 SemVer。git 源包必须声明（`pkg add` 读它写进清单/锁）；v2 中只作自述与冲突诊断，**不参与求解** |
| `type` | `lib`（缺省）或 `app`；`lib` 包根级 `.tp` 必须声明包名对应的 namespace，`app` 额外允许包根级无 namespace 的全局入口（`main.tp`） |
| `require` | v2 数组条目 `{name, version, url?}`，或 v1 map `name → 约束`；有 `url` → git 归档管道，无 `url` → registry 管道 |
| `scripts` | `.tp` 钩子：`install` / `remove`（`uninstall` 为 `remove` 别名），默认自动执行（`--no-scripts` 关闭） |
| `ignore` | 黑名单（`dir/` 结尾为目录）：不进编译输入、不进 `pkg pack`。默认同时忽略 `scripts/`、`tests/`、`.tphp-build/` 作为**编译输入**；打包时默认排除 `tests/` 与 `ignore` 条目，但 **`scripts/` 保留**（否则安装钩子无法执行） |
| `engines` | 可选 `{ "tphp": "约束" }`；不满足当前编译器版本时安装/校验/编译均报 `[engines]` |
| `build` | 可选；C++ payload 声明式构建（见「包构建与生命周期钩子」） |
| `description` / `license` / `author` | 可选元数据；未知字段忽略（向前兼容） |

### 约束语法（v1 registry 管道）

`^1.2` / `~1.2` / `=1.2.3` / `>=1.2 <2` / `1.x` / `*` / `^1.0 || ^2.0`；空格为与、`||` 为或；
预发布版本仅被显式含预发布约束的版本选中。git 源条目不做版本约束求解：`version` 是精确值，
同名包出现不同版本或不同 url 即报错，由人改清单钉一致。

## git 源（v2）

### URL 与 ref

```
<url>[:ref]  →  (平台, owner/path, repo, ref)

https://github.com/acme/util            → 默认分支（锁里记 HEAD）
https://gitee.com/acme/util.git         → .git 后缀自动剥除
https://gitlab.com/group/sub/util       → GitLab 多段 group
git@github.com:acme/util.git            → 规范化为 https（ssh 形态）
https://github.com/acme/util:v1.2.0     → 分支 / tag / commit sha 皆可（ref 不含 `/`、空白、`?`、`#`）
```

- 协议白名单：`https://`（主）、`http://`（仅回环 `127.0.0.1` / `localhost` / `[::1]`，本地联调）、
  `git@`（转 https）；明文 http 公网地址一律拒绝；
- 自建平台：默认按 host 含 `gitlab` 猜 GitLab 归档形态，否则视为未知平台。可用
  `~/.tinyphp/pkg.json` 的 `platforms`（host → 模板）注册，或环境变量 `TPHP_PKG_PLATFORMS`
  （同结构 JSON，优先于配置文件，适合测试/临时覆盖）：

  ```json
        { "platforms": { "git.example.com": "https://git.example.com/{owner}/{repo}/archive/{ref}.zip" } }
  ```

  模板占位符：`{owner}`（可含 GitLab 多段 group）、`{repo}`、`{ref}`（已 URL 编码）；模板也可用
  `file://` 指向离线 fixture。host 匹配不区分大小写，含非默认端口时按 `host:port` 匹配。

| 平台 | 归档端点 | 归档顶层目录 |
| ---- | ---- | ---- |
| GitHub | `https://github.com/{o}/{r}/archive/{ref}.zip` | `{r}-{shortsha}` |
| Gitee | `https://gitee.com/{o}/{r}/repository/archive/{ref}.zip` | `{r}-{ref}` |
| GitLab（含自建） | `https://{host}/{o}/{r}/-/archive/{ref}/{r}-{ref}.zip` | `{r}-{ref}` |
| Bitbucket | `https://bitbucket.org/{o}/{r}/get/{ref}.zip` | `{o}-{shortsha}` |

归档可以没有顶层目录（根即包根，`pkg pack` 产物即此形态），或有单一顶层目录（安装时自动剥层）；
包根必须有合法 `tphp.json`，且 `name` 必须是 PascalCase（`Name` 或 `Vendor/Name`）、必须声明 `version`。

### 包布局与命名空间

**包根即命名空间根**：包内相对路径直接映射到包名命名空间下的子命名空间，仓库里不需要
再套一层与包名同名的目录；安装后包根即 `vendor/<name>/`：

```
# 单段名 Hello（安装根 vendor/Hello/）
tphp.json
Hello.tp             → namespace Hello;             vendor/Hello/Hello.tp
Other/demo.tp        → namespace Hello\Other;       vendor/Hello/Other/demo.tp

# 两段名 Demo/Hello（安装根 vendor/Demo/Hello/）
tphp.json
Api.tp               → namespace Demo\Hello;        vendor/Demo/Hello/Api.tp
Other/demo.tp        → namespace Demo\Hello\Other;  vendor/Demo/Hello/Other/demo.tp
```

- 包名段与包内目录段均为 PascalCase（`^[A-Z][a-zA-Z0-9]*$`）：`acme/greet`、`Acme/greet`
  这类形态装不进来——落盘目录只有一种大小写，Windows/macOS 不敏感文件系统无从碰撞；
- 单段名与两段名等价可用（如 `Hello` + `namespace Hello;`），但单段名不得与安装库 `lib/`
  顶层命名空间同名（如 `Json`/`Ui`/`Math` 等均被保留），且单段 `X` 不得与任何 `X/...`
  子包共存（两者落盘目录会嵌套，安装、解析、校验与编译均报 `[conflict] ... cannot coexist`）；
- `namespace` = 包名（`\`）+ 包内相对目录，**逐段大小写敏感**一致：包根级 `.tp` 的
  namespace 就是完整包名（`Hello.tp → namespace Hello;` / 两段名 `Api.tp → namespace Demo\Hello;`），
  子目录文件再加相对目录段（`Other/demo.tp → namespace Hello\Other;`）；目录非 PascalCase
  或 namespace 不符会在安装/校验/打包时被拒绝；
- `type: app` 额外允许包根级**无 namespace** 的 `.tp` 作为全局入口（如 `main.tp`）；
  `type: lib` 的包根级 `.tp` 仍必须声明包名命名空间；
- `scripts/`、`tests/`、`ignore` 命中的文件不参与布局校验与编译输入；
- **包内本地自测**：在 `type: lib` 包源码根目录可直接运行测试脚本，例如
  `tphp run ./tests/01demo.tp`。测试脚本不写 `namespace`（声明全局
  `function main(): void` 作为入口），可用 `use` 引入本包源码（包根目录及其
  子命名空间目录的 `.tp` 按需收集）与 `vendor/`、安装库代码；同一 `tests/` 下的
  其它测试文件、`ignore` 目录不会被一并编译。包安装到 `vendor/` 后，也可在消费方
  `app` 项目的 `tests/` 下写测试脚本经 `use` 测试该依赖包；
- v1 registry 包（小写名）**豁免**以上 v2 布局/命名规则，沿用 v1 映射与编译期校验。

### 锁与可复现

```json
"Acme/Util": {
    "version": "1.0.0",
    "url": "https://gitee.com/acme/util/repository/archive/v1.0.0.zip",
    "sha256": "<归档文件 sha256>",
    "size": 12345,
    "source": { "kind": "git-archive", "url": "https://gitee.com/acme/util", "ref": "v1.0.0" },
    "namespaces": [],
    "require": []
}
```

- **sha256 是唯一真相**：ref 被 force push / 重打 tag → 内容 sha 不符 → 安装直接失败并报告
  `[integrity] sha256 mismatch`，不会悄悄装上不同的代码；确认后用 `pkg update <name>` 刷新锁
  （锁 sha 变化会触发重新解包落位，即使包的 `version` 没变）；
- `source.ref` 缺省分支记 `HEAD`（不锁分支名）；锁里不记录 `commit`；上游 ref 版本变化时
  `pkg update` 会把新版本写回清单对应 git 条目的精确 `version`，保证锁与清单一致；
- 锁按包名排序、原子写；`tphp.lock` 入库，CI 用 `pkg install --frozen` 重建 vendor。

### 缓存、离线与私有仓库

- 缓存：`$TPHP_PKG_CACHE`（缺省 `~/.tinyphp/pkg-cache`），归档按 `archives/<sha256>.zip`
  内容寻址，跨项目/跨 ref 复用；
- `pkg install --offline`：只读缓存/本地归档，缺失即报错（v1 语义不变）；
- 私有仓库：`~/.tinyphp/pkg.json` 写 `auth`（host → token）：

  ```json
        { "auth": { "gitlab.example.com": "<token>" } }
  ```

  或环境变量 `TPHP_PKG_AUTH`（同结构 JSON，优先于配置文件）。HTTP(S) 请求（registry 与 git
  归档下载均适用）对目标 host 带 `Authorization: Bearer <token>`；token 不写入锁、不进入
  `--verbose` 输出。host 可带端口；未匹配带端口键时回退匹配裸 host。ssh-only 仓库不在直接支持面
  （走 `--with-git` 兜底）。

### `--with-git` 兜底

仅当**同时满足**：该 host 没有内置平台适配器（也不在 `platforms` 覆盖表里）**且**命令显式带
`--with-git`，才调用宿主 `git`：

```sh
tphp pkg add https://git.internal.example/team/pkg --with-git
```

- 实现：`git init` + `git fetch --depth 1 origin <ref>` + checkout → 克隆树打 zip →
  **按 sha256 存入缓存** → 锁记录 `source.kind = "git-clone"`、`url = file://<缓存归档>`；
- 之后 `pkg install` 从缓存直读（**无需 git**）；缓存被清理后需 `pkg update --with-git` 重新取回；
- 对已含 `git-clone` 依赖的项目，新增/移除/更新其他依赖触发重解析时也要带 `--with-git`；
- 主路径永远是平台归档 HTTP——兜底是逃生门，不是依赖；宿主无 git 时给出可读错误。

## 编写、打包与 registry

### 编写/打包一个包

```
hello/                        # 工作目录名随意
  tphp.json                   # {"name":"Hello","version":"1.0.0"}（两段名如 "Demo/Hello"）
  Hello.tp                    # namespace Hello;（两段名如 namespace Demo\Hello;）
  Other/demo.tp               # namespace Hello\Other;（两段名则为 Demo\Hello\Other）
```

```sh
cd hello
tphp pkg pack              # → dist/hello-1.0.0.zip + sha256
```

- 包根即命名空间根，直接放命名空间文件，不再套一层包名目录；`lib` 包根级 `.tp` 必须声明
  包名命名空间，`app` 包额外允许无 namespace 的全局入口（`main.tp`），非法布局会在打包时被拒绝；
- C payload 用 `#flag "src/impl.c"` / `#include "src/impl.h"` 随包声明，编译器激活包后自动收集，
  `.o` 缓存按库源语义；
- **禁止随包携带二进制产物**（`.exe/.dll/.so/.a/.o` 等）——`pack` 与安装解压双向拒绝；
- 发布：v1 registry 把 zip 与其 SHA-256 交给 registry 维护者入库（无 `pkg publish`）；
  v2 直接把 git 仓库 URL 给使用者即可。

### registry 形态（v1）

- **本地**：`file:///path/to/registry` 或直接路径——布局 `packages/<vendor>/<name>.json`
  （版本元数据：dist 的 shasum/size/url、namespaces、require、engines、yanked、deprecated）
  + 归档任意可达 URL；`namespaces` 仅为元信息——编译器按「包根目录即命名空间根」加载，不读取该字段；
- **HTTP/HTTPS 静态**：同布局，`https://` 为生产形态；`--verbose` 打印请求 URL；尊重
  `HTTPS_PROXY`/`HTTP_PROXY`/`NO_PROXY`；重定向 ≤ 3、元数据 ≤ 2 MiB、归档 ≤ 64 MiB、
  幂等 GET 失败自动重试 2 次；可配 Bearer auth（见上文）；
- 安装侧 zip 读取：`ZipArchive` 优先，缺失时回退 `PharData`（发布包 micro PHP 常无 zip 扩展、
  phar 恒在）——两条路径等价（嵌套目录、二进制条目拒绝、符号链接拒绝均已验证）；
- 解压前先按归档元数据预检（条目数 ≤ 10000、单条 ≤ 32 MiB、总解压 ≤ 64 MiB、重名条目拒绝、
  根清单 `tphp.json` 存在），预检通过后才逐条落盘并累计实际写入字节，压缩炸弹无法在进入
  体积检查前把 PHP 内存撑爆；失败清理临时目录、不留半成品。

## 编译器集成

- **加载集成**：`use` 查找顺序 = 安装根 `lib/` 优先 → 各包根（查找规则与 `lib/` 一致，包根即
  命名空间根）；激活包根自动进入 `-I` 头文件搜索路径，包内 `.c` payload 走 `.o` 缓存（库源语义）；
- **编译期校验**：清单有依赖但锁缺失/不一致/vendor 缺目录 → 报错并提示 `tphp pkg install`；
  锁内 `engines` 不满足当前编译器 → `[engines]` 错误；
- **冲突检测**：同命名空间目录跨根双源（包间/包 vs `lib/`/包 vs 项目文件）即编译错误
  （跨根提供者必须唯一）；跨包父/子段协作（A 提供 `Acme`、B 提供 `Acme/Extra`）合法；
- **无清单项目零变化**：无 `tphp.json` 时编译行为与旧版完全一致。

## CI 集成

```sh
tphp pkg validate            # 一致性 lint（清单/锁/vendor/布局/engines）
tphp pkg install --frozen    # 按锁重建 vendor/，不联网改锁
tphp build src/main.tp
```

缓存加速：`TPHP_PKG_CACHE` 指向受 CI 缓存管理的目录（缓存键含锁文件哈希）；锁文件 diff
应作为 PR 审查项（版本/URL/sha/source 变更一目了然）。

## 包构建与生命周期钩子

**声明式构建**：包清单声明 `build`，C++ payload 编译期按需构建为静态库，`#flag "x.a"` 链接：

```json
{
  "build": {
    "cxx": ["src/native.cpp"],
    "include": ["include"],
    "cxxflags": ["-O2", "-static-libstdc++", "-static-libgcc"],
    "archive": "libnative.a"
  }
}
```

- 工具链：`CXX` env → `c++` → `g++` → `clang++`；交叉目标需显式 `CXX`；
- 产物落包内 `.tphp-build/`（stamp 缓存 = 源/头文件内容哈希 + 旗标 + 工具链/ar + 目标；任一项变化即重建）；
- **安装期预检**：install 时包声明 build 而 C++ 工具链缺失 → 只警告不阻断（硬错误在激活编译期）；
- **锁镜像 + 防漂移**：build 声明镜像进锁；编译期激活逐包比对锁镜像——vendor 手改或锁过期
  显式报错（`[lock]`，`tphp pkg install` 修复）；pack 侧排除 `.tphp-build/`；
- 包内 `.tp` 经 `#include`（包根 `-I`）声明 C 原型、`#flag` 链接产物；C++ 接口须 `extern "C"`；
- tcc 无法链接 C++ 工具链的对象——包声明 build 时链接期自动切换到同一 C++ 工具链；
- 宿主无 C++ 工具链：install 警告、激活编译显式报错。

**生命周期钩子**：包清单声明 `scripts`，载体为 `.tp` 脚本：

```json
{ "scripts": { "install": "scripts/install.tp", "remove": "scripts/remove.tp" } }
```

- **默认自动执行**：`add`/`install` 执行 `install` 钩子、`remove`/`update` 执行 `remove` 钩子
  （含 CI 的 `--frozen`）；`--no-scripts` 跳过并提示（`--scripts`/`--yes` 保留为 no-op 兼容旧命令行）；
- 脚本路径必须是**包内相对路径**（不含 `..`、不绝对、不用反斜杠）——清单层直接拒绝越界路径；
- 脚本由宿主编译器 AOT 编译（cwd = 包根，多文件模式可 use 本包代码；`scripts/` 下其它钩子
  脚本各是入口、不互相并入），按脚本源哈希与工具链源指纹（`lib`/`runtime` 源文件内容哈希）
  联合哈希缓存于 `TPHP_PKG_CACHE/scripts/`（升级编译器/标准库后自动重编，不复用旧二进制）；执行注入
  `TPHP_PKG_NAME/VERSION/ROOT/TARGET_OS`；
- 锁记录各脚本源哈希（锁 diff 审查即见钩子；vendor 手改脚本 → 哈希不符拒绝）；
- 钩子失败（非零退出/超时 60s）→ 该包目录回滚、整体失败；
- **卸载钩子 `remove`**：包将被移除或升级替换时，在包目录删除**之前**执行（哈希基线取改锁前的
  旧锁记录）；失败 = 整体失败且磁盘状态不变，修复后重跑同一条命令即重试；`--no-scripts` 时
  照常卸载（提示并跳过钩子）；
- 前置 API：`Os\execute` 与 `Os\Process` 实体（无 shell 直执行 + start/wait/kill/timeoutMs，
  见 [Os.md](../modules/Os.md)「Process」节）。

## 故障排查

错误前缀统一 `tphp pkg: error: [类别] ...`，CI 可按类别匹配。

| 报错 | 含义 / 处理 |
| ---- | ---- |
| `[git] invalid package url` | 只接受 https（公网）/ http（回环）/ git@；检查 `:ref` 是否误带路径 |
| `[git] unsupported git host` | 该 host 无适配器：在 `~/.tinyphp/pkg.json` 配 `platforms`（或设 `TPHP_PKG_PLATFORMS`），或带 `--with-git` |
| `[network] not found (404)` | 平台归档 404：ref 不存在（分支/tag 拼写）或仓库私有（配 auth）；`file://` 模板归档缺失报 `[git] archive not found` |
| `[git] archive root must contain tphp.json` | 归档根或单一顶层目录下没有 `tphp.json`（源码放在更深子目录不受支持） |
| `[git] package manifest invalid` | 归档内 `tphp.json` 不合法（JSON/字段校验失败） |
| `[git] git-sourced package name must be PascalCase` | git 源包名不符合 `Name` 或 `Vendor/Name`（v1 registry 管道的小写包名不受此限） |
| `[git] git-sourced package must declare 'version'` | git 源包的 `tphp.json` 缺少 `version` |
| `[git] version conflict for X` | 同名包被要求两个版本/两个 url：改清单钉一致（无求解器） |
| `[git] package X is required both from a git source and the registry` | 同一包同时出现在两条管道：移除其中一种来源 |
| `[layout] …` | v2 包布局违规：目录非 PascalCase、namespace 与包名/相对目录不符；根级 `.tp` 须声明包名命名空间（`app` 无 namespace 全局入口除外） |
| `[integrity] sha256 mismatch` | 上游 ref 被重打/内容变化（git）或 registry/网络数据损坏（v1）；确认后用 `pkg update <name>` 刷新锁（同版本重打也会重新落位） |
| `[extract] binary artifact entries are not allowed` | 包内携带 `.exe/.dll/.so/.a/.o`：改为源码随包、本机构建 |
| `[lock] tphp.lock is out of date with tphp.json` | 锁与清单不一致：`tphp pkg update` 或按提示重装 |
| `[lock] no lockfile and --offline forbids resolving` | 无锁时不能离线解析：先联网跑一次 `pkg install` |
| `[resolver]` + 约束来源链 | v1 两包约束冲突——调整版本约束（单版本策略不回溯） |
| `[engines]` | 包要求更高编译器版本——升级 tphp 或调低依赖版本 |
| `[conflict] namespace ...` | 同一命名空间目录由两个根同时提供——包设计冲突，二选一 |
| `[conflict] packages X and Y cannot coexist` | 单段包 `X` 与其 `X/...` 子包不能同时安装/解析——改名或移除其一（大小写不敏感） |
| `[manifest] single-segment package name ... collides with install library` | 单段包名与安装库 `lib/` 顶层命名空间同名——换一个包名 |
| `[manifest]` / `[usage]` / `[fs]` | 清单字段、命令参数或文件系统问题 |

## 设计定案速览

| 决策点 | 定案 |
| ---- | ---- |
| 命名 | `tphp.json` / `tphp.lock` / `tphp pkg` |
| 依赖来源 | git 仓库 URL（v2 主路径，归档 HTTP 零 git）与 v1 registry（无 `url` 条目）双管道共存 |
| 版本策略 | v1 registry：单版本不回溯，冲突显式报错并带约束来源链；v2 git：精确版本，同名不同版本/不同 url 即错 |
| 命名与布局 | v2 包名 `Name` 或 `Vendor/Name` = 命名空间根 = vendor 目录（PascalCase，零变换）；包根即命名空间根，包内相对路径直接映射命名空间（`Other/demo.tp` → `namespace 包名\Other;`），不重复套一层包名目录；单段名避开 `lib/` 顶层命名空间且不与 `X/...` 共存；v1 小写包名沿用旧映射并豁免 v2 布局 |
| `type` / `ignore` | `lib` 根级 `.tp` 必须声明包名 namespace；`app` 额外允许根级无 namespace 全局入口；`ignore` 黑名单同时作用于编译输入与打包（`scripts/` 打包保留） |
| 冲突口径 | 同目录双源即错，父/子段跨包协作合法（单段 `X` 与 `X/...` 子包除外，禁止共存）；`scripts/` 与 `.tphp-build/` 非命名空间目录 |
| 约束语法 | `^`/`~`/范围/通配/`\|\|` + 两段式（`^0.2`）与单段（`>=2`，npm 语义）；仅 v1 registry 管道 |
| registry | 静态 HTTPS/HTTP + file://，无发布 API；不设默认地址（三级显式配置）；可配 Bearer auth |
| git 源与兜底 | 四平台（GitHub/Gitee/GitLab/Bitbucket）归档直下；自建平台用 `platforms` 配置；未知 host 显式 `--with-git` 才调宿主 git，锁记 `git-clone` |
| 信任模型 | 锁 SHA-256 为信任锚；钩子默认自动执行（脚本源哈希与锁比对，篡改即拒）、`--no-scripts` 可关；token 不落锁不进日志 |
| 缓存 | 归档内容寻址（`TPHP_PKG_CACHE`）；C payload `.o` 源旁边；build 产物独立 `.tphp-build/` + stamp |
| build 镜像 | build 声明镜像进锁；编译期激活比对——vendor 手改或锁过期显式报错；install 期工具链缺失只警告 |
| vendor 清理 | 孤儿包目录删除（带警告），包内未知文件保留 |
| 生命周期 | registry 侧 published→yanked/deprecated 单向流转；deprecated 仅警告不拦求解 |

## 未包含（roadmap）

`publish`（直接发布到 registry）、`why`/`outdated`/`search`/`info`、`pkg validate` 的深度校验
（vendor 文件哈希）、钩子的 stdout 指令协议（动态回传编译旗标）、v2 版本约束求解（`^`/`~` 冲突
即报错）、ssh-agent/凭证代理——需要时另行立项。