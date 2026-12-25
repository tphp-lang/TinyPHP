# 包管理用户指南（tphp pkg）

> 项目级依赖管理的使用说明。编译器集成：[compiler.md](compiler.md)「项目包」节。
> 原设计稿 package-manager-rfc.md 已随实现与决策收口（2026-12-18）退役，定案口径
> 见下方「设计定案速览」。**git 源（v2）请先看 [packages-v2.md](packages-v2.md)**——
> 本文的 registry 细节仍适用于无 `url` 的依赖条目。

## 快速开始

```sh
tphp pkg init                              # 当前目录创建 tphp.json（无 --name 时默认 local/<目录名>）
tphp pkg add acme/math                     # 添加依赖（file:// registry），解析 + 写锁 + 安装
tphp run main.tp                           # use Acme\add; —— 编译器自动加载 vendor/ 下的包
```

`--registry <url>` 指定 registry（也支持 `TPHP_REGISTRY` 环境变量或
`~/.tinyphp/pkg.json` 的 `{"registry": "<url>"}`）；本地目录可直接传路径。

## 项目的三个文件

| 文件 | 角色 | 入库 |
| ---- | ---- | ---- |
| `tphp.json` | 清单：包名/版本/`require` 依赖声明 | ✅ 提交 |
| `tphp.lock` | 锁：每包精确版本/URL/SHA-256（可复现构建的依据） | ✅ 提交 |
| `vendor/` | 安装产物（`vendor/<vendor>/<name>/`） | ❌ ignore，CI 从锁重建 |

## 命令速查

| 命令 | 说明 |
| ---- | ---- |
| `pkg init [--name vendor/name]` | 创建最小清单；不覆盖已有文件 |
| `pkg add <name>[@约束]... [--scripts] [--yes]` | 添加依赖并解析安装；无约束时缺省 `^<主>.<次>`；解析后立即做命名空间冲突预检 |
| `pkg remove <name>... [--scripts] [--yes]` | 移除依赖并重解析（引用它的包一并清理孤儿）；卸载钩子见下文 |
| `pkg install [--frozen] [--offline] [--scripts] [--yes]` | 按锁安装；`--frozen` 锁必须与清单一致且**不改锁**（CI 首选）；`--offline` 只用缓存 |
| `pkg update [name...] [--scripts] [--yes]` | 升级到约束内最新版；点名者升、其余保持锁版本 |
| `pkg list [--tree] [--json]` | 列出已装依赖（树形 / 机器可读） |
| `pkg pack [--out <path>]` | 把当前包项目打为可复现 zip 到 `dist/`，输出 SHA-256 |
| `pkg validate` | 清单/锁/vendor 三方一致性校验（不联网，CI lint） |

`--scripts` / `--yes` 对所有改依赖的命令生效（见「生命周期钩子」）；`--verbose` 为
全局选项，任何子命令都可带。

约束语法（v1 子集）：`^1.2` / `~1.2` / `=1.2.3` / `>=1.2 <2` / `1.x` / `*` /
`^1.0 || ^2.0`，空格为与、`||` 为或；预发布版本仅被显式含预发布的约束选中。

## 编写一个包

```
acme-greet/
  tphp.json                # {"name":"acme/greet","version":"1.0.0"}
  Acme/Greet/Hello.tp      # namespace Acme\Greet; —— 目录即命名空间（规范 10 章）
```

```sh
cd acme-greet
tphp pkg pack                             # → dist/acme-greet-1.0.0.zip + sha256
```

- 包根顶层**只放 `tphp.json` 与目录**，不放 `.tp`（编译会拒绝）；
- C payload 用 `#flag "src/impl.c"` / `#include "src/impl.h"` 随包声明（规范 18 章），
  编译器激活包后自动收集，`.o` 缓存按库源语义；
- **禁止随包携带二进制产物**（`.exe/.dll/.so/.a/.o` 等）——`pack`/install 双向拒绝；
- 发布：把 zip 与其 SHA-256 交给 registry 维护者入库（`pkg publish` 未纳入，
  见文末 roadmap）。

## registry 形态

- **本地**：`file:///path/to/registry` 或直接路径——布局
  `packages/<vendor>/<name>.json`（版本元数据：dist 的 shasum/size/url、
  namespaces、require、engines、yanked）+ 归档任意可达 URL；其中 `namespaces`
  仅为元信息——编译器按「包根目录即命名空间根」加载，不读取该字段；
- **HTTP/HTTPS 静态**：同布局，`https://` 为生产形态；`--verbose` 打印请求
  URL；尊重 `HTTPS_PROXY`/`HTTP_PROXY`/`NO_PROXY`；重定向 ≤ 3、元数据
  ≤ 2 MiB、归档 ≤ 64 MiB、幂等 GET 失败自动重试 2 次。

安装侧 zip 读取：`ZipArchive` 优先，缺失时回退 `PharData`（发布包 micro PHP
常无 zip 扩展、phar 恒在）——两条路径等价（嵌套目录条目、二进制条目拒绝、
符号链接拒绝均已验证），`tests/pkg.php` 在两种 PHP 构建下都须全绿。
解压前先按归档元数据预检（条目数 ≤ 10000、单条 ≤ 32 MiB、总解压 ≤ 64 MiB、
重名条目拒绝、根清单 `tphp.json` 存在），预检通过后才逐条落盘并累计实际写入字节，
压缩炸弹无法在进入体积检查前把 PHP 内存撑爆；失败清理临时目录、不留半成品。

## CI 集成

```sh
tphp pkg validate            # 一致性 lint（清单/锁/vendor 三方一致）
tphp pkg install --frozen    # 按锁重建 vendor/，不联网改锁
tphp build src/main.tp
```

缓存加速：`TPHP_PKG_CACHE` 指向受 CI 缓存管理的目录（缓存键含锁文件哈希）；
锁文件 diff 应作为 PR 审查项（版本/URL/sha 变更一目了然）。

## 故障排查

| 现象 | 类别 | 处理 |
| ---- | ---- | ---- |
| `[lock] tphp.lock is out of date with tphp.json` | lock | `tphp pkg update` 或按提示操作 |
| `[resolver]` + 约束来源链 | resolver | 两包约束冲突——调整版本约束（单版本策略不回溯） |
| `[engines]` | engines | 包要求更高编译器版本——升级 tphp 或调低依赖版本 |
| `[integrity] sha256 mismatch` | integrity | registry/网络损坏——重试；持续出现查 registry 数据 |
| `[conflict] namespace ...` | conflict | 同一命名空间目录由两个根同时提供——包设计冲突，二选一 |
| `[manifest]` / `[usage]` | manifest/usage | 清单字段或命令参数问题 |

错误前缀统一 `tphp pkg: error: [类别] ...`，CI 可按类别匹配（RFC §14）。

## 包构建与生命周期钩子（v1.1）

**声明式构建**（RFC §11.5）：包清单声明 `build`，C++ payload 编译期按需
构建为静态库，`#flag "x.a"` 链接——语言侧零扩展：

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
- 产物落包内 `.tphp-build/`（stamp 缓存 = 源/头文件内容哈希 + 旗标 + 工具链/ar + 目标；
  任一项变化即重建）；
- **安装期预检**：install 时包声明 build 而 C++ 工具链缺失 → 只警告不阻断
  （硬错误在激活编译期；探测用 `CXX` 指向不可用工具链时视为缺失，不静默回退）；
- **锁镜像 + 防漂移**：build 声明镜像进锁（安装时从 vendor 清单写入，kept 包
  保留基线）；编译期激活逐包比对锁镜像——vendor 手改或锁过期显式报错
  （`[lock]`，`tphp pkg install` 修复）；pack 侧对称排除 `.tphp-build/`；
- 包内 `.tp` 经 `#include`（包根 `-I`）声明 C 原型、`#flag` 链接产物；
  C++ 接口须 `extern "C"`（加 `__cplusplus` guard）；
- **tcc 无法链接 C++ 工具链的对象**——包声明 build 时链接期自动切换到
  同一 C++ 工具链（实测确认，RFC §18.14）；
- 宿主无 C++ 工具链：install 警告、激活编译显式报错。

**生命周期钩子**（RFC §13.2）：包清单声明 `scripts`，载体为 `.tp` 脚本
（Cargo build.rs 模式，脚本可 `use` 标准库与本包代码）：

```json
{ "scripts": { "install": "scripts/install.tp", "remove": "scripts/remove.tp" } }
```

- **默认关闭**：安装期零代码执行是默认行为；`--scripts` opt-in 后执行
  （交互终端逐包 y/N 确认，`--yes` 跳过）；CI 的 `--frozen` 不带 `--scripts`
  则跳过并提示。`add` / `remove` / `install` / `update` 都接受这两个选项；
- 脚本路径必须是**包内相对路径**（不含 `..`、不绝对、不用反斜杠）——钩子按
  「包根 + 路径」拼接后编译执行，清单层直接拒绝越界路径；
- 脚本由宿主编译器 AOT 编译（cwd = 包根，多文件模式可 use 本包代码；`scripts/`
  下的其它钩子脚本各是入口、不互相并入），按脚本源哈希缓存于
  `TPHP_PKG_CACHE/scripts/`；执行注入 `TPHP_PKG_NAME/VERSION/ROOT/TARGET_OS`；
- 锁记录各脚本源哈希（锁 diff 审查即见钩子；vendor 手改脚本 → 哈希不符拒绝）；
- 钩子失败（非零退出/超时 60s）→ 该包目录回滚、整体失败；
- **卸载钩子 `remove`**：包将被移除或升级替换时，在包目录删除**之前**执行
  （哈希基线取改锁前的旧锁记录）；失败 = 整体失败且磁盘状态不变，修复后重跑
  同一条命令即重试。不带 `--scripts` 时照常卸载（提示并跳过钩子）；
- 前置 API：`Os\execute`（shell 便捷捕获）与 `Os\Process` 实体
  （无 shell 直执行 + start/wait/kill/timeoutMs，见 doc/modules/Os.md
  「Process」节，RFC §13.2）。

## 设计定案速览（原 RFC 评审收口，2026-12-18）

设计稿 package-manager-rfc.md 已随 v1 + v1.1 交付与决策收口退役；以下为
关键定案口径（实现以此为准，行为由 `tests/pkg.php` 103 用例覆盖）：

| 决策点 | 定案 |
| ---- | ---- |
| 命名 | `tphp.json` / `tphp.lock` / `tphp pkg` |
| 版本策略 | 单版本不回溯，冲突显式报错并带约束来源链 |
| 冲突口径 | 同目录双源即错，父/子段跨包协作合法；`scripts/` 与 `.tphp-build/` 非命名空间目录 |
| 约束语法 | `^`/`~`/范围/通配/`\|\|` + 两段式（`^0.2`）与单段（`>=2`，npm 语义） |
| registry | 静态 HTTPS/HTTP + file://，无认证/发布 API；不设默认地址（三级显式配置） |
| 信任模型 | 安装期零代码执行；锁 SHA-256 为信任锚；钩子默认关闭、`--scripts` opt-in |
| 缓存 | C payload `.o` 源旁边（方案 A）；build 产物独立 `.tphp-build/` + stamp |
| build 镜像 | build 声明镜像进锁（三处镜像）；编译期激活比对——vendor 手改或锁过期显式报错；install 期工具链缺失只警告（硬错误在激活编译期） |
| vendor 清理 | 孤儿包目录删除（带警告），包内未知文件保留 |
| 生命周期 | registry 侧 published→yanked/deprecated 单向流转；deprecated 仅警告不拦求解 |
| 工具链 | tcc 无法链接 C++ 对象（实测确认）——包声明 build 时链接期整链切同一 C++ 工具链 |

## v1 未包含（ roadmap ）

`publish`（直接发布到 registry）、`why`/`outdated`/`search`/`info`、
`pkg validate` 的深度校验（vendor 文件哈希）、钩子的 stdout 指令协议
（动态回传编译旗标）——需要时按开放问题另行立项。
