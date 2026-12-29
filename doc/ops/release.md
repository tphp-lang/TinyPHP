# 打包与分发（CI）

TinyPHP 编译器的发布形态：**单文件 `tphp[.exe]`**（`micro.sfx` + `tphp.phar` 拼接）+ **随包真文件**的
`runtime/`、`lib/`、`tcc/`。CI 由 `.github/workflows/package.yml` 完成：
- push `main` / PR / `v*` tag / 手动触发：打包并上传 **Actions Artifacts**（保留 14 天）；
- 手动 `workflow_dispatch`：运行 ref 选择 `v*` tag 触发 `release` job，将四平台产物打成
  `tphp-<target>.zip` 创建/更新 **GitHub Release**（tag 含 `-` 自动标 prerelease）。
  发版不随 tag push 自动触发，也无 Test 门禁轮询，详见 §五。

> **版本号**：唯一来源是 `main.php` 顶部的 `const TPHP_VERSION`——CLI `-v/--version`、
> 生成 C 头注释、`TPHP_VERSION` 预定义常量均取此值，发版只需改这一处。

## 一、发布包布局（解压即用，运行期零解压）

```
tphp-<os>-<arch>/
  tphp[.exe]     编译器本体：micro.sfx + tphp.phar 拼接
  runtime/       C 运行时头文件（TCC -I 需要，必须是真文件）
    cacert.pem   HTTPS CA bundle（Mozilla）：micro 构建无默认 CA，pkg 网络层
                 显式指定它做 TLS 验证；`SSL_CERT_FILE` 环境变量可覆盖
                 （指向自定义/系统根导出，企业代理与 HTTPS 拦截场景）
  lib/           安装库（Os/Http/Json/Db/Sleep，真文件；自动加载按 <根>/lib 定位）
    （库源旁）    **预编译 .o**（打包期预热：yyjson/civetweb/sqlite3 等自包含
                 C payload 编到各库源旁边，如 sqlite3.<os>-<arch>.o——git 不带走，
                 用户拿包即免首编；键与安装位置无关，任意库组合命中；Mysql 的
                 mysql_opt.c 需用户侧 mysql.h 不预编译）
  tcc/           对应平台的 TCC 包**原样解出**（含交叉编译器，见 TCC.md）
  README.md / LICENSE
```

**为什么不做首跑解压**：TCC 读不了 `phar://`，也无法执行 phar 内的二进制。旧版（`C:\project\php\TinyPHP`）
把 `include/`+`tcc/` 塞进 phar，首次运行解压到安装目录 —— 既慢又要写权限。新版直接以真文件
随包分发，运行期**不写安装目录任何文件**。

**验证方式**（CI 冒烟会做）：换到非安装目录运行编译器；对比运行前后包内文件数不变。

## 二、安装根解析（`src/Install/Paths.php`）

编译器按候选顺序探测**含 `runtime/prelude.h`** 的目录（自校验，命中即用）：

1. `Phar::running(false)` 的所在目录 —— phar/micro 打包形态
2. `$_SERVER['SCRIPT_FILENAME']` 的所在目录 —— micro 下指向可执行文件
3. `$_SERVER['argv'][0]` 的所在目录 —— 源码模式 `php main.php ...`
4. 源码根 `dirname(__DIR__, 2)` —— 兜底

`runtime/`、`lib/` 一律按 `Paths::root()` 解析，**与 CWD 无关**。`tcc/` 只影响默认
TCC 后端是否可用，不参与安装根判定——无 `tcc/` 的目录用 `--cc gcc` / `--emit-c`
仍可正常定位 runtime 与安装库（发布包仍建议带完整 `tcc/`）。

## 三、随包 TCC 的 host × target 映射

TCC 的目标平台在编译 tcc 自身时由 `TCC_TARGET_*` 宏决定（`-arch` 是被忽略的选项），交叉编译器是
按目标命名的独立二进制（详见 `TCC.md`）。`Cc::tccBinary()` 的映射：

| host \ target | windows x64 | windows i386 | linux x86_64 | linux arm64 | macOS（本机） |
|---|---|---|---|---|---|
| **windows** | `tcc/tcc.exe` | `tcc/i386-win32-tcc.exe` | `tcc/x86_64-tcc.exe` | `tcc/arm64-tcc.exe` | — |
| **linux** | `tcc/x86_64-win32-tcc` | `tcc/i386-win32-tcc` | `tcc/tcc`（仅同构） | `tcc/tcc`（仅同构） | — |
| **macOS** | `tcc/x86_64-win32-tcc` | `tcc/i386-win32-tcc` | `tcc/x86_64-tcc` | `tcc/arm64-tcc` | `tcc/tcc`（本机 Mach-O） |

找不到随包 TCC 时**显式报错**（不再退回 PATH）—— 发布包必须完整；需要别的编译器用 `--cc`。

## 四、CI（`.github/workflows/package.yml`）

| target | runner | 宿主 PHP（构建） | micro | TCC 包 |
|---|---|---|---|---|
| `win-x86_64` | `windows-latest` | `php-8.5.7-cli-win.zip` | `php-8.5.7-micro-win.zip` | `tcc-win-x86_64.zip` |
| `linux-x86_64` | `ubuntu-latest` | `php-cli-8.4-linux-x86_64-glibc.zip` | `php-micro-8.4-linux-x86_64-glibc.zip` | `tcc-linux-x86_64.zip` |
| `linux-aarch64` | `ubuntu-24.04-arm` | `php-cli-8.4-linux-aarch64-glibc.zip` | `php-micro-8.4-linux-aarch64-glibc.zip` | `tcc-linux-aarch64.zip` |
| `macos-aarch64` | `macos-latest` | `php-cli-8.4-macos-aarch64.zip` | `php-micro-8.4-macos-aarch64.zip` | `tcc-macos-aarch64.zip` |

- 宿主 PHP / micro 来自 `tphp-lang/TinyPHP` release `PHP`（版本以各平台实际可用的包为准：micro Windows 8.4、其余平台 8.5.14；micro 为含 openssl 的构建，打包版 HTTPS 下载依赖它）
- TCC 包固定 `tphp-lang/tccbin` **`v0.0.5`**（2026-12-12；不再用 `latest` 可变链接）
- 全部下载资产（PHP CLI / micro / TCC 四平台）的 SHA-256 固定在 `.github/checksums.sha256`，
  下载后逐一校验；升级 TCC 或 PHP 资产时同步更新两个 workflow 的 URL 与该清单
- 触发：push `main` / PR / `v*` tag / 手动；GitHub Release 仅在手动 dispatch（从 `v*` tag 运行）时产出
- 产物名 `tphp-<target>`；Release 资产名 `tphp-<target>.zip`（zip 内顶层目录 `tphp-<target>/`）
- 组装由 `build.php --dist` 完成 —— **CI 与本地是同一条命令**（拼接/拷贝/解 TCC 包全在 PHP 内）
- 冒烟：换 CWD 跑 `hello`（纯编译）

## 五、发版流程（tag 验证 → 手动 dispatch 发布）

1. 改 `main.php` 的 `TPHP_VERSION`（及必要文档），提交并推送到 `main`；
2. 打并推送 tag（语义化版本，如 `git tag v0.3.3 && git push origin v0.3.3`）：
   `Test` 与 `Package` 同时被 tag 触发，跑全量验证与四平台打包——此步只验证、不发版；
3. 验证全绿后，到 Actions → Package → Run workflow 手动触发 `release` job，
   运行 ref 选择该 `v*` tag（防呆：非 `v*` ref 直接报错退出，不创建无效 Release）；
4. `release` job 下载四平台 artifact，打成 `tphp-<target>.zip`，用 `gh release create`
   创建 Release（`--generate-notes`；tag 含 `-` 自动 `--prerelease`）；同名 Release 已存在时
   覆盖上传资产（`--clobber`）。

发布不自动跟随 tag push，也没有 Test 门禁轮询——发版时机由人工决定；
PR / `main` / tag push 运行只产出 Actions Artifacts，不创建 Release。

## 六、本地手动复现（Windows 示例，全程纯 PHP）

```bash
# 1) 下载两个包：micro（内含 micro.sfx）与对应平台的 TCC 包（TCC.md）
# 2) 一条命令组装完整发布目录 —— 拼接单文件 / 拷贝 runtime / 解 TCC 包全由 build.php 完成
php -d phar.readonly=0 build.php \
  --dist build/dist/tphp-win-x86_64 \
  --micro build/micro-win.zip \
  --tcc-zip build/tcc-win.zip
# 3) 运行（换 CWD 亦可）
build/dist/tphp-win-x86_64/tphp.exe run examples/01_hello.tp -o /tmp/hello.exe
```

`--micro` 也可以直接给解出的 `micro.sfx` 文件；`--bin` 可显式指定单文件输出路径；
只打 phar 不组装：`php -d phar.readonly=0 build.php -o tphp.phar`。
