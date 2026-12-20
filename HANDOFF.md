# TinyPHP 改进工作交接（HANDOFF）

> 写于 2026-12-20：会话额度将尽，暂停于此。供下次本人或其他 AI 接续。
> **已提交到分支 `fix/phpstan-sweep-regression`**（6 个提交，`7a59cae..a10108e`，自 `31a4c5d` 分出）；
> `main` 未动、**未推送**。本文件未纳入版本控制，验收完成后可删除。

## 0. 先读这里

1. **最终状态的全量回归已在 Windows / tcc 本机跑通**（`sh tests/native.sh`，日志 `build/scratch-stan/native-final.log`）：
   `tests/run.php` 197 通过 / 0 失败、`tests/dot.php` 7/0、`tests/cross.php` 5/0、`tests/pkg.php` 85/0，`native.sh exit=0`。
   之后只要再动编译器（`src/`、`runtime/`、`lib/`）就需要重跑：

   ```bash
   PHP_BIN=/c/env/php-8.5.1-nts-Win32-vs17-x64/php.exe sh tests/native.sh
   ```

2. **`phpstan.neon.dist` 写的是 `level: 5`，但 level 5 目前还有 82 条、并不通过。** CI 的 phpstan job
   **还没加**（现在加会立刻变红）。接手后二选一：清到 5，或先把 level 降到实际通过的级别再加 job。
3. 工作区里有一批**改变编译器行为**的修复（§3），绝大多数是修真实缺陷；上面的全量回归确认它们在 Windows / tcc 下没有副作用。
4. （已改）README 用例数已更新为 **197**（190 个单文件 + 7 个目录用例）。

## 1. 六项原始建议的完成情况

| # | 建议 | 状态 | 落点 |
| - | ---- | ---- | ---- |
| ① | 修两处 `i64` 溢出检查 + 用例 | 完成，本机已验 | `runtime/prelude_freestanding.h`（`tphp_sub_i64`：`b < 0 && a > INT64_MAX + b`；`tphp_mul_i64`：`b < INT64_MAX / a`）；用例 `tests/cases/07_i64_ops.tp`、`07_panic_i64_sub.tp`、`07_panic_i64_mul.tp`、`tests/embedded/i64ops.tp`（E 轨道，期望值已登记进 `tests/embedded.php`） |
| ② | 全量回归上 Windows / macOS | 完成，CI 未实跑 | `tests/native.sh`；`.github/workflows/test.yml` 加两步：win-x86_64 / linux-x86_64 为门禁，macos-aarch64 / linux-aarch64 为 canary（`continue-on-error: true`，转绿后去掉） |
| ③ | 接入 PHPStan + 清死代码 | **进行中** | `composer.json` require-dev；`phpstan.neon.dist`；本机 phar 已跑通。CI job 未加，见 §7 |
| ④ | `pkg.php` 进 CI、`--frozen`、`--verbose`、remove 钩子 | 完成，pkg.php 85/0 | `src/Pkg/Cli.php`（`--frozen` 不再重写锁；`--verbose` 全局；`scripts.remove` 钩子在**改写清单/锁之前**执行；`approveHook`、`runRemoveHooks`；`compileHookScript` 跳过 `scripts/`）、`Manifest.php`（钩子路径必须包内相对、禁 `..`）、`Resolver.php`（删未用的 `satisfiesAll`）、`Lockfile.php`（注解）；`tests/pkg.php` 新增 T22/T23 + `stopServer()`（Windows 先 `taskkill /F /T` 再 `proc_terminate`） |
| ⑤ | 更新过时数字与注释、还原 `prelude.h` 乱码 | 完成 | README、`doc/ops/compiler.md`、`packages.md`、`doc/modules/os.md`、`embedded.md`；`src/Pref/Pref.php` 接受 `arm-none-eabi-gcc`；`runtime/prelude.h` 33 行乱码注释已还原（剥掉注释后的代码逐字节一致） |
| ⑥ | Os 库改走原生 API | 完成，本机 tcc 已验 | `lib/Os/os_impl.h`（目录遍历/建目录/链接探测）；`lib/Os/c.tp`、`os.tp`（`mkdir` 单层、`mkdirAll` 递归、`listDir` 原生并排序、`rmDirAll` 不跟随链接）；`process_impl.h`（Windows 8 槽进程表，多个未 wait 实例可并发）；`Process.tp`；用例 `tests/cases/lib_os_dir.tp`、`19_os_process.tp`（ps5 并发） |

## 2. PHPStan 接入现状

- phar：`build/scratch-i64/tools/phpstan/phpstan.phar`（**2.4.0**，32268652 字节，
  sha256 `1c11abdb3f030d51decea6c533be6d1f7145c672a06bb1213e466857c2a57b76`，与 GitHub release notes 一致）。
- 没有 `composer.lock` / `vendor/`（阿里云镜像只有 2.1.12）。符号解析走 composer.json 的 PSR-4，不需要 vendor。
- 运行：

  ```bash
  PHP=/c/env/php-8.5.1-nts-Win32-vs17-x64/php.exe
  $PHP build/scratch-i64/tools/phpstan/phpstan.phar analyse -l 5 --no-progress --memory-limit=2G \
      --error-format=json src main.php build.php > build/scratch-i64/phpstan-l5.json
  $PHP build/scratch-i64/jsonlist.php build/scratch-i64/phpstan-l5.json '*'            # 按文件列全部
  $PHP build/scratch-i64/jsonlist.php build/scratch-i64/phpstan-l5.json 'nullsafe.neverNull'  # 按 identifier 过滤
  ```

- 起点约 **440 条**（level 2），现在 **82 条**（level 5）。清掉的四百多条根因是一个：AST 类早已搬进
  `decl/`、`expr/`、`stmt/`、`dir/` 子命名空间，但一批 `use` / PHPDoc 里的类名没跟着改。

## 3. PHPStan 挖出的真实缺陷（全部已修，并有回归用例）

每一条都做过对照：修复前用例失败、修复后通过。

| # | 现象 | 根因 | 修复 | 回归用例 |
| - | ---- | ---- | ---- | ---- |
| 1 | 引用捕获闭包写在 `match` / `if` / `for` **表达式体**里时，C 编译报 `'n_box' undeclared` | `CheckDeclTrait::scanExpr`（闭包引用捕获预扫描）没 import `MatchExpr/IfExpr/ForExpr/PostfixExpr`，`instanceof` 恒假、永不下钻 | 补 import | `05_closure_in_value_expr.tp` |
| 2 | 可空链 `$a?->field` 取到堆值时**每次泄漏一个引用**（`--mem-stats` 可见）。现有用例没暴露是因为字段值都短（SSO 不占堆） | `GenRcTrait::isFreshProducer` 没 import `PropFetch`；另有 4 处按"节点种类"判借用，不知道 `?->` 的结果已是自有值 | 补 import；新增 `Gen::isBorrowRead()`（在 `GenRcTrait`），替换 `GenStmtTrait`（推断声明 / 显式类型声明 / return / foreach）与 `GenExprTrait`（match 主体）共 5 处 | `14_nullable_chain_owned.tp` |
| 3 | `$this->field->dump()` / `->clone()`（struct 字段）链接失败：`tphp_rc_unref_<T>` 未定义 | `GenBuiltinMethodTrait` 没 import `PropFetch`，左值分支是死的 | 补 import | `08_struct_field_dump.tp` |
| 4 | **用户自定义函数的 cfun 形参完全不可用**：传闭包被误拒；传具名函数让**编译器自己崩溃**（PHP Fatal: Unknown named parameter `$cfun`） | `CheckExprTrait::checkArgs` 的 cfun 分支与规范 18 章写反，还带着一个不存在的具名参数 | 与 `checkExternCall` 同口径（只收无捕获闭包）；三处补 `fnAdapterFailed` 抑制二次报错 | `18_cfun_param.tp`、`18_err_cfun_param_named.tp`、`18_err_cfun_param_capture.tp`、`18_err_cfun_param_sig.tp` |
| 5 | **`$a[i] += v` 被静默编译成 `$a[i] = v`**（运算符丢失，`/=` `*=` `-=` `%=` 全中，程序不报错、结果算错）。自 `bce27f38`（11-27）起就坏了，测试集没有覆盖 | `GenExprTrait::genAssign` 的"普通下标写入"分支对所有 `IndexExpr` 目标无条件返回；复活的 `genCompoundIndexAssign` 里又有 3 处把 `opText($op)`（`/=`）当算术运算符用 | 两个普通写入分支加 `$e->op === Eq` 限定；`$opch` 统一；Checker 拒绝 `$a[] += v`（追加写没有当前值） | `07_compound_index.tp`、`07_panic_compound_index_div.tp`、`07_panic_compound_index_mul.tp`、`07_err_compound_append.tp` |
| 6 | `weak<T> ← null` 三种写法全被拒，提示"声明为 `?weak<T>`"——而 Checker 自己又禁止 `?weak<T>`。空观察者无法表达 | `Checker::assignable` 对 null 源提前返回 `isNullable(dst)`，后面本应放行的分支是死代码 | null 源同时放行 weak 目标（运行时 `weak hold/drop/live/upgrade` 本就 NULL 安全） | `14_weak_null.tp` |
| 7 | level 0 硬错误 | `GenClosureTrait` 调 `genThis()` 缺参（`use ($this)` 被解析器拒绝，实为死代码）；`GenExprTrait` 调不存在的 `zeroOfRef()` | 传 `new ThisExpr()`；改 `zeroValue()` | — |
| 8 | PHPDoc 里 9 个文件 15 处类名指向旧命名空间（`Tphp\Ast\ClassDecl` 等），静态分析与 IDE 全部失真 | 搬目录时漏改 | 补 `use`。顺带修正：`File::$decls` 漏了 `EnumDecl`；`ClassSymbol::$enumCases` 漏了 `v` 键；`Table` 两条注释里的 `&T` 被当成交集类型；`intDivGuards` 的返回形状；`Parser::at()` 的模板注解 | — |
| 9 | 死代码 | — | 删 `Checker::narrowVar`、`Cli::loadManifest`、`Cli::vendorRoot`、`ParserDeclTrait` 里 `typeRef === null` 的恒假检查、`$ret === 0 || $ret === Type::NONE` 的重复判断、两个多余的条件 | — |

**我自己在修复过程中引入又被 PHPStan 当场拦下的一处**：新写的 `isBorrowRead()` 里 `IndexExpr`/`StaticProp`
没写全限定名（`GenRcTrait` 没 import），等于再造了一个同类缺陷——当时正在跑的全量回归因此出现 8 个泄漏失败，
已修正；最终状态的全量回归（§0 第 1 条）已确认没有残留问题。

## 4. PHPStan 剩余 82 条（level 5）与处理建议

| identifier | 数量 | 性质 | 建议 |
| ---------- | ---- | ---- | ---- |
| `nullsafe.neverNull` | 26 | `$x?->y ?? z` 左侧不可能为 null | 机械替换成 `->` |
| `nullCoalesce.offset` / `.expr` / `.variable` / `isset.offset` | 16 | 多余的 `??`。其中一部分是**合理的防御性查表**（`$table->classes[$k] ?? null`），PHPStan 把 `array<string, V>` 当作任意键都存在 | 纯多余的删 `??`；防御性查表保留代码，用带注释的 `ignoreErrors`（按 message + path）登记 |
| `offsetAccess.nonOffsetAccessible` / `offsetAccess.notFound` | 7 | `$rcScopes` / `$rcStmtReleases` 的 PHPDoc 形状不全（缺 `keep`/`taken`/第 3 元素） | 补注解：`array{string, int, bool?}` 之类 |
| `variable.undefined` | 3 | `main.php:87`、`build.php:54/56` 的 `$argv`/`$argc` | `$argv = $_SERVER['argv'] ?? [];` 一类，或配置里说明 |
| 解析器恒真/恒假/不可达簇：`if.*`、`while.alwaysTrue`、`booleanNot`、`booleanAnd`、`identical`、`notIdentical`、`deadCode.unreachable`（ParserExprTrait 618/656） | 约 20 | **误报**。PHPStan 把 `$this->is(TokenKind::X)` 的真假收窄跨 `$this->next()` 保留了 | 见下方说明；建议按 identifier + `path: src/Parser/Parser(Expr\|Stmt\|Decl)Trait\.php$` 登记为 `ignoreErrors`，并写明原因 |
| `ParserExprTrait:917/962/968` | 3 | 闭包按引用往 `$parts`/`$buf` 里写，PHPStan 看不到 | 加 `/** @var string $buf */`、`/** @var list<string\|Expr> $parts */` |
| `varTag.nativeType` | 3 | 我刚加的 `/** @var callable(): CondNode $parseOr */ $parseOr = null;` 与 `null` 字面量不符 | 待改：`null|callable(): CondNode` 会在闭包体内报"可能为 null"，更稳的是把 `parseCond` 的三个闭包改成三个私有方法 |
| 其余（非解析器） | 约 10 | 需逐条判断，行号可能略有偏移 | `Builder.php:126`（`hasErrors()` 恒假？）、`CxxBuild.php:163`（冗余子句）、`CxxBuild.php:213`、`Checker.php` u64 上限的浮点比较恒真（2^64 边界精度，未动）、`GenDeclTrait.php` 枚举查表、`Pkg/Cli.php:146/622`、`Installer.php:314/437`、`Registry.php:194`、`SemVer.php:178/189/206/237`、`Pref.php:125/232`、`Scanner.php:338`、`Pkg/Resolver.php:138`（不可达语句，未看） |

**解析器误报簇的实验结论**（别再从头试）：`build/scratch-stan/pexp3.php` 最小复现了报告；只改一处就不报的变体：
`pexp4`（`next()` 返回 void）、`pexp5`（`is()` 不委托 `peekKind()`）、`pexp7`（`next()` 去掉 `if`）、`pexp8`。
给 `is()` 加 `@phpstan-impure` 无效（已撤掉）。判断为 PHPStan 2.4.0 的收窄行为问题，不值得为此改解析器代码。
注意：解析器里**真**的冗余条件（`ParserDeclTrait` 的 `$branch !== null`、`!$this->is(Rparen)`、`resolveClassName()` 丢弃返回值）已经手工清掉。

## 5. 待办（按优先级）

1. （已完成）最终状态全量回归全绿。之后每改一次编译器就重跑一遍，命令见 §0 第 1 条。
2. PHPStan 收尾（§4），然后把 `phpstan.neon.dist` 的 `level` 定在实际通过的级别。
3. 加 CI job，并把 `composer.json`、`phpstan.neon.dist` 加进 `on.push.paths`：

   ```yaml
     phpstan:
       name: "phpstan · level N"
       runs-on: ubuntu-latest
       env:
         PHPSTAN_VER: "2.4.0"
         PHPSTAN_SHA256: 1c11abdb3f030d51decea6c533be6d1f7145c672a06bb1213e466857c2a57b76
       steps:
         - uses: actions/checkout@v4
         - name: 下载 PHP CLI 与 PHPStan
           shell: bash
           run: |
             set -e
             mkdir -p tools build
             curl -fsSL --retry 3 -o build/php-cli.zip "${{ env.PHP_REL }}/php-cli-8.4-linux-x86_64-glibc.zip"
             curl -fsSL --retry 3 -o build/phpstan.phar "https://github.com/phpstan/phpstan/releases/download/${PHPSTAN_VER}/phpstan.phar"
             echo "${PHPSTAN_SHA256}  build/phpstan.phar" | sha256sum -c -
         - name: 解压 PHP CLI
           shell: bash
           run: |
             set -e
             unzip -q build/php-cli.zip -d tools/php
             PHP_BIN=$(find tools/php -type f -name php | head -1)
             test -n "$PHP_BIN"
             chmod +x "$PHP_BIN"
             echo "PHP_BIN=$PHP_BIN" >> "$GITHUB_ENV"
         - name: PHPStan analyse
           shell: bash
           run: "$PHP_BIN" build/phpstan.phar analyse --no-progress --memory-limit=1G
   ```

4. 文档收尾：`doc/ops/compiler.md`「测试与静态分析」现在如实写着 level 5 未清零、CI job 未接，
   定级后把这段改成最终状态；`doc/grammar/14` 的 weak 小节可补一句 `weak<T>` 可直接赋 null。
5. 清理：`build/scratch-i64/`、`build/scratch-stan/`（都在 gitignore 内）；删本文件。
6. 向用户做最终汇报；合并到 `main` / 推送要等用户发话。

## 6. 最终汇报里必须讲清楚的事

- **行为变化**（都是向规范对齐，但用户需要知道）：
  `$a[i] op= v` 现在算对了；`$a[] op= v` 现在是编译错误；`weak<T>` 可赋 null；
  用户函数的 cfun 形参可用了、具名函数作实参从"编译器崩溃"变成编译错误；
  Windows 上 `mkdir` 只建单层、`listDir` 排序且 POSIX 下含点文件；Windows 未 wait 的子进程上限 8；
  remove 钩子在改写清单/锁之前执行；`composer.json` 多了 require-dev。
- **六项之外顺手做的**：freestanding printf 的 `%x %X %o`（此前 `%x` 打印十进制、`%X`/`%o` 不消费参数）；
  `Pref` 接受 `arm-none-eabi-gcc`；清单钩子路径校验；`pkg.php` 的 `stopServer`。
- **我中途纠正过的两处早期判断**：① 最初说"CI 没跑回归"说重了——`tests/embedded.php` 一直在 ubuntu 上跑全量，
  缺的是 Windows / macOS / linux-arm64；② 最初说 i64 溢出检查影响普通 `+ - *`，实际只影响 `++/--` 与复合赋值。
- **本机验证不了、要靠 CI 的**：macOS / linux-arm64 运行；QEMU（E 轨道）；新代码生成在 gcc / clang 下的表现
  （例如 `genCompoundIndexAssign` 生成的语句表达式以 `(int32_t)__r;` 结尾，本机只验了 tcc）。
- **发现但没动的**：普通二元 `+ - *` 的整型溢出静默回绕（规范没写）；freestanding printf 不支持 `%e` 与宽度/标志（已写进 embedded.md）。
- canary 转门禁的开关位置（`test.yml` 两步的 `continue-on-error`）。

## 7. 环境与踩坑（省时间）

- PHP：`/c/env/php-8.5.1-nts-Win32-vs17-x64/php.exe`（不在 Git Bash PATH）；本机 tcc：`./tcc/tcc.exe`。
- 访问 GitHub：Git Bash 的 curl 和 PHP 的 curl 都过不了 TLS（`unable to get local issuer certificate`），
  **用 `/c/Windows/System32/curl.exe --ssl-no-revoke`**。
- Bash 工具里的 **heredoc 会吃反斜杠**（`'\\'` 变 `'\'`）；`php -r` 里带反斜杠的正则也会被转义搞坏。
  含反斜杠的脚本一律用 Write 工具落盘再执行。
- 这里的 `grep` 是 ugrep，复杂正则和 `cut -c` 对多字节都不可靠；统计/过滤用 `build/scratch-i64/` 下的 PHP 小脚本。
- Write 工具覆盖已存在文件前必须先 Read；Edit 工具同样要求先 Read。
- 工作区源码是 CRLF（`runtime/prelude.h` 是 LF），Edit 工具能保持；改完用 `git ls-files --eol` 看一眼有没有 `w/mixed`。
- TinyPHP 语法备忘：局部声明是后置类型 `$x:?string = ...;`；拼接用 `+`；`dump()` 返回字符串（要 `println`）；
  struct 字面量 `Point{x: 1, y: 2}`；没有 `len()` 内置。
- 每次改动编译器后，用 `tests/run.php <用例名子串>` 单跑；全量约 190 个用例，要几分钟，放后台并重定向到文件。

## 8. scratch 目录里值得留到验收后的东西

- `build/scratch-i64/`：phpstan.phar、最近的报告 `phpstan-l5.json`、辅助脚本（`jsonlist.php`、`uniqmsg.php`、
  `summarize.php`、`ctx.php`、`docresolve.php`——扫描 PHPDoc 里解析不到的项目类名）、prelude.h 还原工具与备份。
- `build/scratch-stan/`：各缺陷的复现程序 `repro_*.tp`、解析器误报实验 `pexp*.php`、全量回归日志
  （`native-final.log` 是最终状态那次）。
