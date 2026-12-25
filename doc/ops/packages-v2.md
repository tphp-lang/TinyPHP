# 包管理 v2 用户指南（git 源 + 零 git 拉取）

> 适用：`tphp pkg` 的 v2 依赖来源（git 仓库 URL）。设计稿见
> [packages-v2-rfc.md](packages-v2-rfc.md)；v1 registry 的完整细节（私有 registry 布局、
> 元数据格式等）仍见 [packages.md](packages.md)。两者共用清单/锁/安全解压/编译器集成底座，
> 差别只在**依赖从哪里来**。

## 快速开始

```sh
tphp pkg init Acme/Demo --type app          # 清单：PascalCase 包名 = 命名空间根
tphp pkg add https://github.com/acme/util    # 添加 git 依赖（默认分支）
tphp pkg add https://gitee.com/acme/util:v1.2.0   # 锁定 tag/branch/commit
tphp pkg install                             # 按锁安装（无需 registry 配置）
tphp run main.tp                             # use Acme\Util\...; 编译器自动从 vendor/ 加载
```

- **宿主不需要安装 git**：主路径按平台「源码归档 HTTP 端点」下载 zip（GitHub / Gitee /
  GitLab / Bitbucket）。
- 依赖也可以继续用 v1 registry（`pkg add acme/math`）；两条管道可在同一清单共存。

## 命令速查

| 命令 | 说明 |
| ---- | ---- |
| `pkg init [Vendor/Name] [--type lib\|app] [--version x.y.z]` | 创建最小清单（`--type` 缺省 app） |
| `pkg add <url>[:ref]` | 从 git 平台添加依赖：下载归档 → 读包根 `tphp.json` 取**包名** → 写清单/锁/安装 |
| `pkg add <name>[@约束]` | 从 registry 添加依赖（v1 语义） |
| `pkg remove <name>\|<url>[:ref]` | 移除直接依赖（url 形态按 sources 匹配） |
| `pkg install [--frozen] [--offline]` | 按锁安装；`--frozen` 不改锁（CI 首选） |
| `pkg update [name...] [--with-git]` | 重新解析：git 条目跟随 url/ref 重新取归档 |
| `pkg list [--tree] [--json]` | 已装依赖；git 条目附 `(git url#ref)` |
| `pkg migrate [--dry-run]` | v1 map 形态 `require` 机械转换为 v2 数组形态 |
| `pkg validate` | 清单/锁/vendor/布局一致（不联网，CI lint） |
| `pkg pack [--out <path>]` | 打包可复现 zip（`ignore`/`tests/` 排除，`scripts/` 保留给钩子） |

全局选项：`--registry`（registry 管道用）、`--verbose`、`--scripts`/`--yes`（生命周期钩子）、
`--with-git`（兜底，见下文）。

## 清单 `tphp.json`（v2 形态）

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

| 字段 | 语义 |
| ---- | ---- |
| `name` | `Vendor/Name`，PascalCase；**即命名空间根、即 vendor 目录**（零变换） |
| `version` | SemVer；只用于自述与冲突诊断，**不参与求解** |
| `type` | `lib`（默认）禁止包根级 `.tp`；`app` 允许（全局入口 `main.tp`） |
| `require` | 数组，条目 `{name, version, url?}`；`url` 缺省 = 走 registry 管道（v1 兼容） |
| `scripts` | `.tp` 钩子：`install` / `remove`（`uninstall` 为 `remove` 别名） |
| `ignore` | 黑名单（`dir/` 结尾为目录）：不进编译输入、不进 `pkg pack` |

- v1 的 map 形态 `"require": {"acme/math": "^0.1.0"}` 仍可读；`pkg migrate` 转为数组形态
  （语义不变：无 url → registry 管道），迁移期两条管道并存。
- `ignore` 默认同时忽略 `scripts/`、`tests/`、`.tphp-build/` 作为**编译输入**；
  打包时默认排除 `tests/` 与 `ignore` 条目，但 **`scripts/` 保留**（否则安装钩子无法执行）。

## URL 与 ref

```
<url>[:ref]  →  (平台, owner/path, repo, ref)

https://github.com/acme/util            → HEAD（平台默认分支）
https://gitee.com/acme/util.git         → .git 后缀自动剥除
https://gitlab.com/group/sub/util       → GitLab 多段 group
git@github.com:acme/util.git            → 规范化为 https（ssh 形态）
https://github.com/acme/util:v1.2.0     → 分支 / tag / commit sha 皆可
```

- 协议白名单：`https://`（主）、`http://`（仅回环，本地联调）、`git@`（转 https）；
- 明文 http 的公网地址一律拒绝（防中间人替换归档）。

| 平台 | 归档端点 | 归档顶层目录 |
| ---- | ---- | ---- |
| GitHub | `https://github.com/{o}/{r}/archive/{ref}.zip` | `{r}-{shortsha}` |
| Gitee | `https://gitee.com/{o}/{r}/repository/archive/{ref}.zip` | `{r}-{ref}` |
| GitLab（含自建） | `https://{host}/{o}/{r}/-/archive/{ref}/{r}-{ref}.zip` | `{r}-{ref}` |
| Bitbucket | `https://bitbucket.org/{o}/{r}/get/{ref}.zip` | `{o}-{shortsha}` |

- 自建平台：在 `~/.tinyphp/pkg.json` 写 `platforms`（host → 模板，占位
  `{owner}`/`{repo}`/`{ref}`），或设置环境变量 `TPHP_PKG_PLATFORMS`（JSON，测试/临时覆盖）；
- 归档的单一顶层目录（`repo-sha/`）在安装时自动剥层；`pkg pack` 产物（根即包根）同样可装。

## 包布局与命名空间（§5）

```
vendor/Acme/Greet/Hello.tp        →  namespace Acme\Greet;
vendor/Acme/Greet/Util/Str.tp     →  namespace Acme\Greet\Util;
```

- 包名段与包内目录段均为 PascalCase（`^[A-Z][a-zA-Z0-9]*$`）：`acme/greet`、`Acme/greet`
  这类形态装不进来——落盘目录只有一种大小写，Windows/macOS 的不敏感文件系统无从碰撞；
- `namespace` 与目录**逐段大小写敏感**一致；`lib` 包根级 `.tp`、`app` 包根级声明 namespace
  都会在安装时被拒绝（`pkg validate` 同样检查）；
- `scripts/`、`tests/`、`ignore` 命中的文件不参与布局校验与编译输入；
- v1 registry 包（小写名）**豁免**以上规则，沿用 v1 的命名空间变换与编译期校验。

## 锁与可复现（§6.4）

```json
"Acme/Util": {
    "version": "1.0.0",
    "url": "https://gitee.com/acme/util/repository/archive/v1.0.0.zip",
    "sha256": "<归档文件 sha256>",
    "size": 12345,
    "source": { "kind": "git-archive", "url": "https://gitee.com/acme/util", "ref": "v1.0.0" },
    "require": {}
}
```

- **sha256 是唯一真相**：ref 被 force push / 重打 tag → 内容 sha 不符 → 安装直接失败并
  报告 `[integrity] sha256 mismatch`，不会悄悄装上不同的代码；
- `source.ref` 记录来源 ref（缺省分支记 `HEAD`，不锁分支名）；`commit` 仅作展示（可得则记）；
- 锁按包名排序、原子写；`tphp.lock` 入库，CI 用 `pkg install --frozen` 重建 vendor。

## 缓存、离线与私有仓库

- 缓存：`$TPHP_PKG_CACHE`（缺省 `~/.tinyphp/pkg-cache`），归档按 `archives/<sha256>.zip`
  内容寻址，跨项目/跨 ref 复用；
- `pkg install --offline`：只读缓存/local 归档，缺失即报错（v1 语义不变）；
- 私有仓库：`~/.tinyphp/pkg.json` 写

  ```json
  { "auth": { "gitlab.example.com": "<token>" } }
  ```

  或环境变量 `TPHP_PKG_AUTH`（同结构 JSON）。请求带 `Authorization: Bearer <token>`；
  token 不写入锁、不进入 `--verbose` 输出。ssh-only 仓库不在支持面（走 `--with-git` 兜底）。

## `--with-git` 兜底（§6.6）

仅当**同时满足**：该 host 没有平台归档适配器（也不在 `platforms` 覆盖表里）**且**命令显式带
`--with-git`，才调用宿主 `git`：

```sh
tphp pkg add https://git.internal.example/team/pkg --with-git
```

- 实现：`git init` + `git fetch --depth 1 origin <ref>` + checkout → 克隆树打 zip →
  **按 sha256 存入缓存** → 锁记录 `source.kind = "git-clone"`、`url = file://<缓存归档>`；
- 之后 `pkg install` 从缓存直读（**无需 git**）；缓存被清理后需 `pkg update --with-git` 重新取回；
- 主路径永远是平台归档 HTTP——兜底是逃生门，不是依赖；宿主无 git 时给出可读错误。

## 从 v1 迁移

1. `tphp pkg migrate --dry-run` 预览：map → `[{name, version}]`；
2. `tphp pkg migrate` 写回清单（锁无需变，语义等价）；
3. 想改用 git 源的包：`tphp pkg remove acme/math` 后 `tphp pkg add https://…`（同名不同源
   会报错，避免 fork 撞名混淆）；
4. 包名大小写：v1 小写包继续走 registry 管道；新 git 包一律 PascalCase。

## 故障排查

| 报错 | 含义 / 处理 |
| ---- | ---- |
| `[git] invalid package url` | 只接受 https（公网）/ http（回环）/ git@；检查 `:ref` 是否误带路径 |
| `[git] unsupported git host` | 该 host 无适配器：配 `platforms` 或 `--with-git` |
| `[git] archive not found` | 平台 404：ref 不存在（分支/tag 拼写）或仓库私有（配 auth） |
| `[git] package manifest invalid` | 归档包根没有合法 `tphp.json`（源码在子目录不受支持） |
| `[git] git-sourced package name must be PascalCase` | 包名不符合 `Vendor/Name` 唯一形态 |
| `[git] version conflict for X` | 同名包被要求两个版本/两个 url：改清单钉一致（无求解器） |
| `[layout] …` | 包布局违规：根级 `.tp`（lib）、目录非 PascalCase、namespace 与目录不符 |
| `[integrity] sha256 mismatch` | 上游 ref 被重打/内容变化；确认后用 `pkg update <name>` 刷新锁 |
| `[extract] binary artifact entries are not allowed` | 包内携带 `.exe/.dll/.so/.a/.o`：改为源码随包、本机构建 |

## 与 v1 的关系

- 双管道：`require` 条目**有 url → git 归档管道**；**无 url → registry 管道**（v1 原样），
  锁里以 `source.kind` 区分（`git-archive` / `git-clone` / `registry`）；
- v1 的 registry 布局、`file://` registry、钩子审计（`--scripts`）、安全解压上限、命名空间
  冲突预检、编译器 `-I` 注入全部沿用——见 [packages.md](packages.md) 与
  [compiler.md](compiler.md)「项目包」节。
