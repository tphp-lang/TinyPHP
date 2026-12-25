# TinyPHP 包管理 v2 设计稿（git 源 + 零 git 拉取）

> 状态：**已定稿并实施完成（2026-12-25）**——阶段 1/2/3 全部落地：
> URL 解析/平台适配器/归档下载与锁、布局与大小写校验、`type`/`ignore`、`pkg migrate`、
> `--with-git` 兜底、`auth` 位；用户指南见 [packages-v2.md](packages-v2.md)。
> 基于 v1（[packages.md](packages.md)）实测反馈与维护者 2026-12-25
> 的新设计输入。v1 的清单/锁/安全解压/编译器集成全部沿用，本稿只改**依赖来源、
> 包布局与命名空间、CLI 语义**三块，并给出"不依赖外部 git 拉取任意 git 平台"的架构。

## 1. 背景与动机

v1（静态 HTTPS registry）的痛点：

1. **registry 治理成本**——官方仓库托管、命名空间归属、发布审核是运营问题
   （v1 §18 遗留开放问题 1），至今未解决；
2. **发布链路长**——作者要先 `pack` 再交给 registry 维护者，而绝大多数应用与
   扩展本来就住在 GitHub / Gitee / GitLab / 自建 git 平台上；
3. **命名空间映射复杂**——v1 包名全小写（`acme/http`）而命名空间是 PascalCase
   （`Acme\Http`），中间需要一层大小写变换规则（`json-extra` → `JsonExtra`），
   是复杂度的气味。

v2 三主张（维护者原话口径）：

- **依赖源 = git 仓库 URL**（`:tag` 可选），去中心化、免 registry 运维；
- **能不依赖 git 就不依赖 git**——拉取实现走各平台的**归档 HTTP 下载**，
  宿主不需要安装 git；
- **包名 = 命名空间 = 目录**，零变换。

## 2. 目标与非目标

### 2.1 目标（v2）

| 编号 | 目标 |
| ---- | ---- |
| G1 | `pkg add <url>[:ref]` 从任意主流 git 平台拉包，**宿主无 git 也能用**（主路径纯 HTTP） |
| G2 | 锁文件保证可复现：ref + 归档 SHA-256 双锚，ref 被重打（force push）即检出 |
| G3 | 包名（PascalCase）= 命名空间 = vendor 目录，目录规则零变换 |
| G4 | `type: lib\|app` 显式建模；`ignore` 控制编译输入与打包内容 |
| G5 | 沿用 v1 全部安全底座：零安装期脚本攻击面收敛（scripts 为 `.tp` 受控钩子）、安全解压、内容寻址缓存、离线 |
| G6 | 与 v1 清单/锁格式**向前兼容**（见 §10 迁移） |

### 2.2 非目标（v2 明确不做）

- 不实现 git wire protocol（pkt-line / pack / delta——成本极高，收益为零）；
- 不做版本约束求解（`^`/`~`）——**冲突即报错**，人工决策（见 §8）；
- 不做私有仓库凭据体系（token / ssh-agent）——v2 公开仓库优先，私有走 §6.5
  的扩展位；registry 中心源不删除，作为无 url 条目的回退源（见 §10）。

## 3. CLI

```sh
pkg init <vendor/name> [--type <lib|app>]   # 初始化项目，--type 默认 app
pkg add <url>[:ref]                         # 添加依赖；ref 缺省 = 平台默认分支
pkg install [vendor/name]                   # 安装依赖；缺省装全部
pkg remove <vendor/name>|<url>[:ref]        # 移除依赖
pkg update [vendor/name]                    # 更新依赖；缺省更新全部
pkg list                                    # 列出所有依赖
```

语义细则：

- **`add` 的 name 解析**：`add` 必须先取到远端 `tphp.json` 才知道包名——
  流程 = 解析 url → 下载归档（或只读元数据）→ 读 `tphp.json` 的 `name` →
  以 `name` 为唯一主键写入 `require`。同 `name` 不同 `url` → 报错
  （fork 撞名需先改包名）；
- **`remove` 接受 name 或 url**：按 url 移除时先匹配 require 条目再删；
- `install [name]` / `update [name]` 的单包模式只动该包及其传递依赖；
- 退出码、错误前缀、`--offline`/`--frozen`/`--registry` 等全局选项沿用 v1 §9.3。

## 4. 清单 `tphp.json`

```json
{
    "name": "Acme/Greet",
    "version": "0.0.1",
    "description": "description",
    "type": "lib",
    "author": [ { "email": "email", "name": "name" } ],
    "license": "MIT",
    "require": [
        { "name": "Acme/Util", "version": "0.0.1", "url": "https://gitee.com/acme/util" }
    ],
    "scripts": {
        "install": "scripts/install.tp",
        "uninstall": "scripts/uninstall.tp"
    },
    "ignore": [ "file1.tp", "document/" ]
}
```

| 字段 | 必填 | 说明 |
| ---- | ---- | ---- |
| `name` | 是 | 包名 `Vendor/Name`，格式见 §5（**即命名空间根**） |
| `version` | 是 | SemVer；仅作包自述与冲突提示，**不参与求解**（§8） |
| `type` | 否 | `lib`（默认）\| `app`；决定根级文件规则（§5.3） |
| `require` | 否 | **数组**，条目 = `{name, version, url}`；`url` 缺省 = 走 registry 源（v1 兼容，§10） |
| `scripts` | 否 | `.tp` 生命周期钩子，语义沿用 v1.1（安装后 / 卸载前，受控执行） |
| `ignore` | 否 | **黑名单**：文件或目录（`dir/` 结尾），默认忽略 `scripts/`、`tests/`、`.tphp-build/`；被忽略内容**不带入编译**，`pkg pack` 同样排除（实现例外：`scripts/` 保留随包分发——钩子需在包内执行） |
| `author` / `license` / `description` | 否 | 元数据 |

- 注释仅存在于文档（JSON 本体无注释——上例注释为说明性）；
- 未知字段策略沿用 v1（报错防拼写静默失效）。

## 5. 包布局、命名空间与大小写

### 5.1 统一公式（Q1 结论：全等于目录）

```
命名空间 = tphp.json 的 name（根段） + 包内相对路径段

vendor/Acme/Greet/Hello.tp          → namespace Acme\Greet;
vendor/Acme/Greet/Util/Str.tp       → namespace Acme\Greet\Util;
```

- **零变换**：包名段原样就是命名空间段与目录名，不存在 v1 的小写→驼峰映射；
- 开发仓库的**工作目录名随意**（`acme-greet/`），vendor 落盘路径只认 `name`；
- 校验沿用 v1 `validateNamespaceMapping`（以包根为基准），目录与 `namespace`
  声明不一致 → 打包/编译报错；
- 规范 10 章 L187「命名空间与目录严格对应」是本规则的既有基石。

### 5.2 大小写（Q2 结论：语言层区分 + 规范形态唯一）

- **语言层区分大小写**（规范 10 章 L190，不改）：`use Acme\Greet` 与
  `use acme\Greet` 是两个标识符；
- **包名段格式校验**：`^[A-Z][a-zA-Z0-9]*$`（PascalCase，每段首字母大写）——
  `acme/greet`、`ACME/GREET`、`acme-Greet` 一律拒绝；
- 效果：**落盘目录只可能有一种大小写形态** → Windows/macOS 文件系统的
  不敏感性无从碰撞（不同形态的包根本装不进来）；语言层精确匹配比对，
  三平台行为一致；
- 包内子目录段同规则（PascalCase），`ignore`/`author` 等非命名空间字段不受限。

### 5.3 `type` 决定的根级规则

| 类型 | 根级 `.tp` | 命名空间目录 |
| ---- | ---- | ---- |
| `lib` | **禁止**（防向全局命名空间注入；根级只允许 `.h/.c`/README 等资源，沿用 v1 §4.3） | 必须 = `name` 路径 |
| `app` | 允许（入口 `main.tp` 等，**全局命名空间**——规范 10 章 L188） | 允许（如 `Demo/demo.tp` → `namespace Demo;`） |

## 6. 拉取架构：零 git 的 git 仓库访问（核心新章）

### 6.1 原则

**宿主无需安装 git**：所有 git 平台都提供「按 ref 下载源码归档」的 HTTP 端点，
v2 主路径 = 归档下载 → 复用 v1 的安全解压 + 内容寻址缓存。git 协议、
git 可执行文件均不在主路径上。

### 6.2 URL 解析

```
<url>[:ref]  →  解析为 (platform, owner/path, repo, ref)

https://github.com/acme/util          → (github, acme, util, HEAD)
https://gitee.com/acme/util.git       → (gitee, acme, util, HEAD)   // .git 后缀剥除
https://git.example.com/acme/util.git → (gitlab-self, acme, util, HEAD)
git@github.com:acme/util.git          → 规范化为 https://github.com/acme/util（ssh 形态转 https）
```

- `ref` 支持：分支 / tag / commit sha（三者都是归档端点的合法 ref）；
- `[:ref]` 缺省 → 平台**默认分支**（记为 `HEAD`，下载端点用平台默认分支归档；
  默认分支名不进锁，避免 `master→main` 改名导致无谓失效）；
- 协议白名单：`https://`（主）、`http://`（仅回环，沿用 v1）、`git@`（转 https）。

### 6.3 平台适配器

每个平台一条**归档 URL 模板**（注册表按 host 匹配）：

| 平台 | 归档端点形态 | 归档顶层目录 |
| ---- | ---- | ---- |
| GitHub | `https://github.com/{o}/{r}/archive/refs/heads/{ref}.zip`、`.../refs/tags/{ref}.zip`、`.../{sha}.zip` | `{r}-{shortsha}` |
| Gitee | `https://gitee.com/{o}/{r}/repository/archive/{ref}.zip` | `{r}-{ref}` |
| GitLab（含自建） | `https://{host}/{o}/{r}/-/archive/{ref}/{r}-{ref}.zip` | `{r}-{ref}` |
| Bitbucket | `https://bitbucket.org/{o}/{r}/get/{ref}.zip` | `{o}-{shortsha}` |

- **用户可扩展**：`~/.tinyphp/pkg.json` 增加 `platforms` 映射（host → 模板），
  覆盖任意自建平台；内置表只认主流四家；
- 各平台 URL 形态**以实测 fixture 锁定**（§13 测试计划），文档不作为真相源；
- 归档端点不支持的 ref（如某些平台不接受任意 sha）→ 报错提示改用支持的形态
  或走 §6.6 git 兜底。

### 6.4 锁与可复现性（G2）

锁条目（`tphp.lock`，格式沿用 v1 骨架）：

```json
"Acme/Util": {
    "version": "0.0.1",
    "source": { "kind": "git-archive", "url": "https://gitee.com/acme/util", "ref": "v1.2.0" },
    "commit": "a1b2c3d",              // 归档顶层目录名解析出的短 sha（可得则记，仅展示/诊断用）
    "sha256": "<归档文件 sha256>",
    "namespaces": ["Acme\\Util"],
    "require": { }
}
```

- **可复现的真相是 `sha256`**：安装时按 `(url, ref)` 下载 → 归档 sha 与锁比对，
  不符即报错（`ref 被重打 / 内容已变`）——force push 无从破坏可复现性；
- `commit` 是锦上添花（GitHub 归档顶层目录含短 sha 可解析；解析失败不致命）；
- `source.kind` 预留 `"registry"`（v1 兼容条目，§10）。

### 6.5 缓存、离线、私有仓库

- **缓存复用 v1 内容寻址**：`<cache>/archives/<sha256>.zip` + 元数据缓存——
  同一归档跨项目/跨 ref 复用；`--offline` 只读缓存，缺失报错（语义不变）；
- 下载层沿用 v1：大小上限、超时、重定向限制、证书硬失败 + `--ca-bundle`；
- **私有仓库（v2 预留）**：归档端点需凭据时，配置位 =
  `~/.tinyphp/pkg.json` 的 `auth: { "<host>": "token" }`（实现为
  `Authorization: Bearer <token>` 请求头；环境变量 `TPHP_PKG_AUTH` 同结构覆盖）；
  token 不写锁、不进日志；ssh-only 仓库不支持（列为扩展，届时再评估 git 兜底或凭据代理）。

### 6.6 git 兜底（可选增强，非主路径）

仅当同时满足才启用：url 解析不到平台适配器 **且** 用户显式 `--with-git`
（或配置 `allowGit: true`）→ 调宿主 `git`：`init` + `fetch --depth 1 origin <ref>` +
checkout → 克隆树打 zip → **按 sha256 存入缓存**（锁记录 `source.kind="git-clone"`，
`url=file://<缓存归档>`；之后安装从缓存直读，无需 git）。宿主无 git → 可读错误并提示
改用支持的平台 url 或安装 git。**默认路径永远不需要 git**——兜底是逃生门，不是依赖。

## 7. 安装流程（对 v1 §10.2 的增量）

1. 解析 require 条目 → `source.kind` 分派（`git-archive` / `registry`）；
2. `git-archive`：按 §6 下载/缓存命中 → sha256 比对 → 复用 v1 安全解压
   （路径穿越、大小/数量上限、包根 `tphp.json` 的 name/version 校验、
   命名空间扫描复核）；
3. 命名空间冲突预检沿用 v1 §11.3（包间、包 vs 标准库、包 vs 项目输入）；
4. `ignore` 过滤：解压后**编译输入收集**与 `pkg pack` 都按黑名单排除
   （`scripts/`、`tests/` 默认命中）；
5. 锁原子写、`vendor/` 替换、清理——全部沿用 v1。

## 8. 依赖解析（简化）

- **唯一主键 = `name`**：同名包全局单版本（命名空间排他，沿用 v1）；
- **无约束求解**：`version` 是精确值，只用于展示与冲突诊断；
  A 要 `B@1.0.0`、C 要 `B@1.0.1` → **冲突即报错**，打印两条 require 的
  来源路径（沿用 v1 冲突归因格式），由人改清单；
- 传递依赖：按条目 `url` 递归拉取（每层包的 `require` 自含 url——
  **无中心索引也能解析**，这是相对 v1 registry 的结构性简化）；
- 确定性：候选遍历按 name 排序、输出排序——锁字节稳定（沿用 v1）。

## 9. 编译器集成

- 不变面：项目根定位、锁校验、`use` 从 `vendor/` 按需加载、跨根前缀重叠报错、
  `-I` 注入、无 `tphp.json` 项目零回归——**全部沿用 v1 §11**；
- 变化面仅一处：包内目录校验基准从「v1 小写包名 + 内部 PascalCase 结构」改为
  §5.1 公式（包根即 `name` 路径）——`validateNamespaceMapping` 的 root 语义
  不变，输入形态变了。

## 10. 与 v1 的关系与迁移

- **兼容策略：require 条目有 `url` → git-archive 管道；无 `url` → registry
  管道（v1 原样）**——两个来源在锁里以 `source.kind` 区分，可共存；
- v1 清单（map 形式 `require`）与 v2 清单（数组形式）**并存一个迁移期**：
  编译器/工具检测到 map 形式 → 提示 `tphp pkg migrate`（机械转换：
  `{"a/b": "^1.2"}` → `[{name, version: "^1.2"}]`，url 缺省走 registry）；
- 包名格式：v1 已装的 `acme/http` 类小写包不满足 §5.2——**v1 registry 源
  的条目豁免格式校验**（其命名空间变换规则保留给 registry 管道），git 源
  条目强制 §5.2——两条管道各自的规则自洽，互不污染；
- 现行 `tests/pkg.php`（103 用例）作为回归底座，v2 用例增量。

## 11. 决策点清单（评审用）

- [ ] §5.1 统一公式（包名 = 命名空间根 = vendor 目录，零变换）是否接受？
- [ ] 包名段格式 `^[A-Z][a-zA-Z0-9]*$`（PascalCase 唯一形态）是否接受？
- [ ] `require` 数组 + `version` 仅精确值 + **冲突即报错**（无约束求解）是否接受？
- [ ] git 拉取主路径 = 平台归档 HTTP（宿主无 git），git 仅 `--with-git` 兜底——
      是否接受？ssh-only 私有仓库留扩展？
- [ ] 锁以归档 sha256 为真相、commit 仅展示——是否接受？
- [ ] `type: lib|app` 根级规则（lib 禁根级 `.tp`、app 允许）是否接受？
- [ ] `ignore` 黑名单（默认 `scripts/`、`tests/`）同时作用于编译输入与打包——
      是否接受？（v1 是 `files` 白名单，仅打包）
- [ ] v1 map-require 与小写包名的迁移期策略（`pkg migrate` + 双管道豁免）是否接受？
- [ ] 默认分支记 `HEAD`（不锁分支名）是否接受？

## 12. 分阶段实施

| 阶段 | 内容 | DoD |
| ---- | ---- | ---- |
| 0 | 本稿评审定稿（§11 全部拍板） | 决策点无悬空 |
| 1 | URL 解析 + 平台适配器 + 归档下载/缓存/锁（`source.kind=git-archive`）+ `add/install/remove` **（已完成）** | 四平台 fixture 实测；公开仓库端到端；锁复现与 ref 重打检出用例 |
| 2 | §5 包布局/大小写校验 + `type`/`ignore` + `pkg migrate` **（已完成）** | v1 103 用例回归全绿；v2 布局用例；跨平台（win/linux/mac）目录形态一致 |
| 3 | scripts 钩子对齐、`--with-git` 兜底、`auth` 位、用户指南 **（已完成）** | 兜底与私有 token 手验；文档与 CI 配套；**embedded/test 全量门禁保持全绿** |

## 13. 测试计划

- **单元**：url 解析矩阵（四平台 × https/ssh/.git 后缀 × ref 三态）；格式校验
  拒绝表（`acme/greet`、`ACME/Greet`、`a-b`…）；锁 sha 比对与重打检出；
- **fixture**：本地 `file://` 模拟平台归档端点（zip 顶层目录含短 sha）——
  离线可跑，进常规 CI；
- **真实平台冒烟**（手工/定时）：GitHub/Gitee/GitLab 各一公开仓库，
  **锁定各平台 URL 模式**（§6.3 表的真相源）；
- **回归**：v1 `tests/pkg.php` 103 + `tests/run.php` 全量保持全绿；
- **跨平台**：Windows/macOS 大小写不敏感文件系统上的 §5.2 落盘用例
  （同一清单在三平台解出同一目录树）。

---
*本稿由维护者设计输入（2026-12-25）整理；v1 定案见 [packages.md](packages.md)。*
