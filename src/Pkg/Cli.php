<?php

declare(strict_types=1);

namespace Tphp\Pkg;

use Tphp\Builder\CxxBuild;

/**
 * `tphp pkg` 命令实现（RFC §9）：
 *   init / add / remove / install / update / list / pack / validate
 *
 * 错误前缀统一 `tphp pkg: error: `，底层错误自带 `[类别]` 稳定词（RFC §14）。
 * registry：file:// / 裸路径 / HTTP(S)（可选 Bearer auth，见 doc/ops/packages.md）。
 * 安装期零代码执行是默认行为；生命周期钩子 scripts（install / remove，RFC §13.2）
 * 默认关闭，`--scripts` opt-in 后执行（`--yes` 跳过逐包确认）。
 */
final class Cli
{
    public function run(array $args): int
    {
        $sub = $args[0] ?? '';
        $rest = array_slice($args, 1);
        try {
            return match ($sub) {
                'init' => $this->cmdInit($rest),
                'add' => $this->cmdAdd($rest),
                'remove' => $this->cmdRemove($rest),
                'install' => $this->cmdInstall($rest),
                'update' => $this->cmdUpdate($rest),
                'list' => $this->cmdList($rest),
                'pack' => $this->cmdPack($rest),
                'validate' => $this->cmdValidate($rest),
                'migrate' => $this->cmdMigrate($rest),
                'help', '--help', '-h' => $this->usage(0),
                default => $this->failUsage($sub === '' ? 'missing sub-command' : "unknown sub-command: {$sub}"),
            };
        } catch (\Throwable $e) {
            fwrite(STDERR, 'tphp pkg: error: [fs] unexpected failure: ' . $e->getMessage() . "\n");
            return 1;
        }
    }

    private function usage(int $code): int
    {
        echo <<<TXT
Usage: tphp pkg <sub-command> [args]

Sub-commands:
    init [Name|Vendor/Name] [--type lib|app] [--version x.y.z]   create a minimal tphp.json in the current directory
    add <url>[:ref] | <name>[:constraint]... [--offline]    add dependencies, resolve, write lockfile and install
    remove <name>|<url>[:ref]...                            remove dependencies and re-resolve
    install [--frozen] [--offline]                          install from lockfile (frozen = lockfile must match manifest, never rewritten)
    update [name...]                                        re-resolve to newest satisfying versions (names: keep others pinned)
    list [--tree] [--json]                                  list installed packages from the lockfile
    pack [--out <path>]                                     pack the current package project into a reproducible zip (dist/)
    validate                                                check manifest/lockfile/vendor consistency (no network, CI lint)
    migrate [--dry-run]                                     convert a v1 map-form "require" to the v2 array form

Sources: entries with a url are fetched from git platforms as archive downloads (no git
binary needed: GitHub / Gitee / GitLab / Bitbucket); entries without a url use the registry.
--with-git: fallback for hosts without an archive adapter (clone via host git, archive
cached; installs then read the cache - the default path never needs git).
Registry: --registry <url> option > TPHP_REGISTRY env > ~/.tinyphp/pkg.json "registry".
Local file:// registries and HTTPS/HTTP static registries are supported.
Lifecycle scripts: add / remove / install / update accept --scripts (opt in to running
package scripts; --yes skips the per-package confirmation) - see doc/ops/packages.md.
Options: --verbose prints request URLs and diagnostics (stderr).

TXT;
        return $code;
    }

    private function failUsage(string $why): int
    {
        fwrite(STDERR, "tphp pkg: error: [usage] {$why}\n");
        $this->usage(2);
        return 2;
    }

    private function error(string $msg): int
    {
        fwrite(STDERR, "tphp pkg: error: {$msg}\n");
        return 1;
    }

    /** 简单选项解析：`--x` 带值 / `--flag` 布尔；位置参数收进 $rest。
     * `--registry` 与 `--verbose` 为全局选项（所有子命令均可接受，无需者忽略）。 */
    private function parseArgs(array $args, array $valueOpts, array $boolOpts, array &$rest): ?string
    {
        $opts = [];
        $valueOpts = array_unique(array_merge($valueOpts, ['--registry']));
        $boolOpts = array_unique(array_merge($boolOpts, ['--verbose']));
        $i = 0;
        $n = count($args);
        while ($i < $n) {
            $a = $args[$i];
            if (str_starts_with($a, '--')) {
                $eq = strpos($a, '=');
                $key = $eq === false ? $a : substr($a, 0, $eq);
                if (in_array($key, $valueOpts, true)) {
                    $val = $eq !== false ? substr($a, $eq + 1) : ($args[$i + 1] ?? null);
                    if ($val === null) {
                        return "{$key} requires an argument";
                    }
                    if ($eq === false) {
                        $i++;
                    }
                    $opts[$key] = $val;
                } elseif (in_array($key, $boolOpts, true)) {
                    $opts[$key] = true;
                } else {
                    return "unknown option: {$a}";
                }
            } else {
                $rest[] = $a;
            }
            $i++;
        }
        $this->opts = $opts;
        return null;
    }

    private array $opts = [];

    private function opt(string $key): ?string
    {
        return isset($this->opts[$key]) && is_string($this->opts[$key]) ? $this->opts[$key] : null;
    }

    private function flag(string $key): bool
    {
        return ($this->opts[$key] ?? false) === true;
    }

    /** registry 定位（RFC §9.3）：选项 > 环境变量 > ~/.tinyphp/pkg.json。 */
    private function openRegistry(?string &$err): ?Registry
    {
        $url = $this->opt('--registry');
        $verbose = ($this->opts['--verbose'] ?? false) === true;
        if ($url === null) {
            $url = getenv('TPHP_REGISTRY');
            if ($url === false || $url === '') {
                $cfg = (getenv('USERPROFILE') ?: getenv('HOME'));
                $cfgFile = $cfg === false ? null : rtrim($cfg, '/\\') . '/.tinyphp/pkg.json';
                if ($cfgFile !== null && is_file($cfgFile)) {
                    $data = json_decode((string)file_get_contents($cfgFile), true);
                    if (is_array($data) && is_string($data['registry'] ?? null)) {
                        $url = $data['registry'];
                    }
                }
            }
        }
        if ($url === null || $url === '') {
            $err = '[usage] no registry configured - use --registry <url>, set TPHP_REGISTRY,'
                . ' or put {"registry": "<url>"} in ~/.tinyphp/pkg.json';
            return null;
        }
        return Registry::open($url, $err, $verbose);
    }

    /** 从当前目录向上定位项目根（含 tphp.json 的目录）。 */
    private function findProjectRoot(?string &$err): ?string
    {
        $dir = str_replace('\\', '/', (string)getcwd());
        while (true) {
            if (is_file($dir . '/tphp.json')) {
                return $dir;
            }
            $parent = dirname($dir);
            if ($parent === $dir) {
                $err = "[manifest] no tphp.json found in {$dir} or any parent directory"
                    . " (run 'tphp pkg init' first)";
                return null;
            }
            $dir = $parent;
        }
    }

    private function currentVersion(): string
    {
        return defined('TPHP_VERSION') ? TPHP_VERSION : '0.0.0-dev';
    }

    /** 改锁前读出现有锁的 packages（卸载钩子的哈希基线；无锁/坏锁 = 空）。 */
    private function previousPackages(string $root): array
    {
        $prev = null;
        $e = null;
        return Lockfile::load($root, $prev, $e) === true ? $prev->packages : [];
    }

    /**
     * 重解析后保留旧锁的 scripts/build 镜像：归档内容未变（version + sha256 相同）的
     * 包沿用旧锁基线。Resolver/GitSource 只产出归档身份信息，而 kept 包不会从 vendor
     * 重新镜像；不补齐的话，add/remove/update 一次就会把已装包的钩子/构建镜像洗掉。
     */
    private static function preserveLockMeta(array $resolved, array $previous): array
    {
        foreach ($resolved as $name => &$rec) {
            $old = $previous[$name] ?? null;
            if (!is_array($old)) {
                continue;
            }
            if (($old['version'] ?? null) !== ($rec['version'] ?? null)
                || ($old['sha256'] ?? null) !== ($rec['sha256'] ?? null)) {
                continue;
            }
            foreach (['scripts', 'build'] as $k) {
                if (isset($old[$k]) && !isset($rec[$k])) {
                    $rec[$k] = $old[$k];
                }
            }
        }
        unset($rec);
        return $resolved;
    }

    /**
     * 按锁安装（共享尾部：Installer → 安装钩子）。卸载钩子不在此处——它必须在
     * 调用方改写清单/锁**之前**执行（见各命令的 runRemoveHooks 调用）。
     * @param bool $frozen --frozen：锁是唯一事实来源，**不改锁**（脚本哈希基线即锁内现值）
     */
    private function installFromLock(Manifest $manifest, Lockfile $lock, Registry $reg, ?string &$err, bool $scripts = false, bool $assumeYes = false, bool $frozen = false): int
    {
        $cacheErr = null;
        $cache = Cache::open($cacheErr);
        $root = $manifest->dir();
        $installer = Installer::forProject($root, $cache);
        $status = $installer->installPackages($lock->packages, $reg, $err);
        if ($status === null) {
            return $this->error($err ?? 'install failed');
        }
        foreach ($status as $name => $st) {
            $ver = $lock->packages[$name]['version'];
            echo $st === 'kept' ? "  kept    {$name}@{$ver}\n" : "  + add   {$name}@{$ver}\n";
        }
        $pkgs = $lock->packages;
        $needsCxx = [];
        foreach ($pkgs as $name => &$rec) {
            $m = null;
            $e2 = null;
            if (!Manifest::load($root . '/vendor/' . $name . '/tphp.json', $m, $e2)) {
                continue;
            }
            // build 声明镜像入锁（RFC §11.5：清单/元数据/锁三处镜像——锁存副本
            // 防 vendor 手改后构建漂移，激活期比对见 Builder loadProjectPackages）。
            // kept 保留锁内基线（与 scripts 哈希同理由：篡改后的 vendor 不能覆盖基线）。
            if ($m->build !== null) {
                $needsCxx[] = $name;
                if (($status[$name] ?? '') !== 'kept') {
                    $rec['build'] = $m->build;
                }
            }
            if (($status[$name] ?? '') === 'kept') {
                continue;
            }
            // scripts 哈希入锁（RFC §7：锁 diff 审查即见钩子；脚本源变更 → 哈希变）。
            // 仅对新装/重装的包刷新——kept 的包保留锁内哈希作为审计基线
            //（否则篡改后的 vendor 脚本会覆盖基线，审计失效）。
            foreach ($m->scripts as $ev => $rel) {
                $src = @file_get_contents($root . '/vendor/' . $name . '/' . $rel);
                $rec['scripts'][$ev] = is_string($src) ? hash('sha256', $src) : '(missing)';
            }
        }
        unset($rec);
        // 安装期工具链预检（RFC §10.2/§11.5）：缺失只警告不阻断——硬错误推迟到
        // 激活编译期（作者“要求用户有 C++ 环境”的诉求前置告知，安装本身不受阻）
        if ($needsCxx !== [] && CxxBuild::probeToolchain() === null) {
            fwrite(STDERR, 'tphp pkg: warning: no C++ toolchain found (tried c++, g++, clang++; or set CXX)'
                . " - build payload package(s) will fail when used: " . implode(', ', $needsCxx)
                . " (RFC 11.5)\n");
        }
        if (!$frozen) {
            // 锁确有变化才落盘（重复 install 不动锁文件）
            if ($pkgs !== $lock->packages && Lockfile::write($root, $pkgs, $err) === false) {
                return $this->error($err ?? 'cannot update lockfile');
            }
        }

        // 安装钩子（RFC §13.2，v1.1）：默认关闭——opt-in（--scripts）才执行；
        // 脚本载体为 .tp（Cargo build.rs 模式），AOT 编译后运行，cwd = 包根
        $hookErr = $this->runInstallHooks($root, $pkgs, $cache, $scripts, $assumeYes);
        if ($hookErr !== null) {
            return $this->error($hookErr);
        }
        $n = count($status);
        echo "Done: {$n} package(s).\n";
        return 0;
    }

    /**
     * 钩子执行前的审计与确认：包根清单声明的脚本路径 + 脚本现值哈希须与锁内哈希
     * 一致（vendor 手改脚本 → 拒绝），非 --yes 时逐包 y/N 确认。
     * @param string $wantSha 锁内记录的脚本源哈希
     * @return bool|null true = 执行；false = 用户跳过；null = 审计失败（$err 带原因）
     */
    private function approveHook(string $name, string $event, string $pkgRoot, string $wantSha, bool $assumeYes, ?string &$scriptRel, ?string &$err): ?bool
    {
        $scriptRel = null;
        $err = null;
        $m = null;
        $e2 = null;
        if (Manifest::load($pkgRoot . '/tphp.json', $m, $e2)) {
            $scriptRel = $m->scripts[$event] ?? null;
        }
        $scriptPath = $scriptRel === null ? null : $pkgRoot . '/' . $scriptRel;
        $actual = is_file((string)$scriptPath) ? hash('sha256', (string)file_get_contents((string)$scriptPath)) : null;
        if ($scriptPath === null || $actual !== $wantSha) {
            $err = "[integrity] scripts hash mismatch for {$name} (lock says {$wantSha}) -"
                . ($event === 'install'
                    ? " re-run 'tphp pkg install' to reinstall the package"
                    : ' the installed package was modified; nothing removed');
            return null;
        }
        if (!$assumeYes) {
            echo "package {$name} wants to run its {$event} script: {$scriptRel}\n";
            echo "  content hash: {$wantSha}\n";
            echo "execute? [y/N] ";
            $line = trim((string)fgets(STDIN));
            if (strcasecmp($line, 'y') !== 0 && strcasecmp($line, 'yes') !== 0) {
                echo "  skipped.\n";
                return false;
            }
        } else {
            echo "package {$name} runs its {$event} script (--yes): {$scriptRel}\n";
        }
        return true;
    }

    /**
     * 执行锁内包的 scripts.install（RFC §13.2）：默认跳过并提示；opt-in 后
     * 编译（AOT、缓存）+ 执行（cwd=包根、60s 上限），失败回滚该包目录并整体失败。
     * @param array<string, array> $pkgs 锁记录（含脚本哈希）
     * @return null|string null = 全部成功/跳过；string = 错误消息（回滚已完成）
     */
    private function runInstallHooks(string $root, array $pkgs, ?Cache $cache, bool $optIn, bool $assumeYes): ?string
    {
        $pending = [];
        foreach ($pkgs as $name => $rec) {
            if (isset($rec['scripts']['install']) && is_string($rec['scripts']['install'])) {
                $pending[$name] = $rec;
            }
        }
        if ($pending === []) {
            return null;
        }
        if (!$optIn) {
            fwrite(STDERR, "tphp pkg: " . count($pending) . " package(s) declare install scripts;"
                . " re-run with --scripts (and confirm) to execute them (RFC 13.2)\n");
            return null;
        }
        foreach ($pending as $name => $rec) {
            $pkgRoot = $root . '/vendor/' . $name;
            $scriptRel = null;
            $auditErr = null;
            $approved = $this->approveHook($name, 'install', $pkgRoot, $rec['scripts']['install'], $assumeYes, $scriptRel, $auditErr);
            if ($approved === null) {
                return $auditErr;
            }
            if (!$approved) {
                continue;
            }
            $ver = $rec['version'];
            $exeErr = null;
            $exe = $this->compileHookScript($pkgRoot, (string)$scriptRel, $cache, $exeErr);
            if ($exe === null) {
                $this->rollbackPackage($pkgRoot);
                return "[build] hook script compile failed for {$name}: {$exeErr}";
            }
            $exit = $this->executeHook($exe, $pkgRoot, $name, (string)$ver, $exeErr);
            if ($exit !== 0) {
                $this->rollbackPackage($pkgRoot);
                return "[hook] install script for {$name} exited with code {$exit}"
                    . ($exeErr !== null ? " ({$exeErr})" : '') . ' - package rolled back';
            }
            echo "  hook ok.\n";
        }
        return null;
    }

    /**
     * 执行即将移除/替换的已装包的 scripts.remove（RFC §13.2）。
     *
     * 调用时机：各命令**写清单/写锁之前**——新锁已无被移除包的记录，哈希基线只能取
     * 改锁前的旧锁记录（$prevPackages）；且必须先于包目录删除（脚本就在那个目录里）。
     * 默认跳过并提示；opt-in 后审计 + 确认 + 编译执行（cwd=包根、60s 上限）。
     * 失败 → 整体失败：磁盘状态未变，修复后重跑同一条命令即重试。
     * @param array<string, array> $prevPackages 改锁前的锁 packages
     * @param array<string, array> $nextPackages 新解析结果（只看 version）
     * @return null|string null = 全部成功/跳过；string = 错误消息
     */
    private function runRemoveHooks(string $root, array $prevPackages, array $nextPackages, ?Cache $cache, bool $optIn, bool $assumeYes): ?string
    {
        $pending = [];
        foreach ($prevPackages as $name => $rec) {
            // 移除（不在新锁）或替换（版本变化）；包目录已不在（如 CI 新检出）则无可卸载
            $going = ($nextPackages[$name]['version'] ?? null) !== ($rec['version'] ?? null);
            if (!$going || !isset($rec['scripts']['remove']) || !is_string($rec['scripts']['remove'])) {
                continue;
            }
            if (is_file($root . '/vendor/' . $name . '/tphp.json')) {
                $pending[$name] = $rec;
            }
        }
        if ($pending === []) {
            return null;
        }
        if (!$optIn) {
            fwrite(STDERR, "tphp pkg: " . count($pending) . " package(s) declare remove scripts;"
                . " re-run with --scripts (and confirm) to execute them before removal (RFC 13.2)\n");
            return null;
        }
        foreach ($pending as $name => $rec) {
            $pkgRoot = $root . '/vendor/' . $name;
            $scriptRel = null;
            $auditErr = null;
            $approved = $this->approveHook($name, 'remove', $pkgRoot, $rec['scripts']['remove'], $assumeYes, $scriptRel, $auditErr);
            if ($approved === null) {
                return $auditErr;
            }
            if (!$approved) {
                continue;
            }
            $exeErr = null;
            $exe = $this->compileHookScript($pkgRoot, (string)$scriptRel, $cache, $exeErr);
            if ($exe === null) {
                return "[build] remove script compile failed for {$name}: {$exeErr} - nothing removed";
            }
            $exit = $this->executeHook($exe, $pkgRoot, $name, (string)($rec['version'] ?? ''), $exeErr);
            if ($exit !== 0) {
                return "[hook] remove script for {$name} exited with code {$exit}"
                    . ($exeErr !== null ? " ({$exeErr})" : '') . ' - nothing removed';
            }
            echo "  remove hook ok.\n";
        }
        return null;
    }

    /** 编译钩子脚本（多文件模式：脚本 + 本包全部 .tp → 脚本可 use 本包代码）；产物按脚本源哈希缓存。 */
    private function compileHookScript(string $pkgRoot, string $scriptRel, ?Cache $cache, ?string &$err): ?string
    {
        $scriptPath = $pkgRoot . '/' . $scriptRel;
        $sha = hash('sha256', (string)file_get_contents($scriptPath));
        $ext = PHP_OS_FAMILY === 'Windows' ? '.exe' : '';
        $cacheDir = null;
        if ($cache !== null) {
            $cacheDir = $cache->dir . '/scripts';
            if (!is_dir($cacheDir) && !@mkdir($cacheDir, 0777, true) && !is_dir($cacheDir)) {
                $cacheDir = null;
            }
        }
        if ($cacheDir === null) {
            $cacheDir = sys_get_temp_dir() . '/tphp-hook-cache';
            if (!is_dir($cacheDir) && !@mkdir($cacheDir, 0777, true) && !is_dir($cacheDir)) {
                $err = "[fs] cannot create hook script cache directory";
                return null;
            }
        }
        $exe = $cacheDir . '/' . $sha . $ext;
        if (is_file($exe)) {
            return $exe; // 编译缓存命中
        }
        // 多文件模式（免 import 直接可见）：脚本为入口 + 本包全部 .tp
        $inputs = [$scriptPath];
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($pkgRoot, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY
        );
        foreach ($it as $f) {
            if (!$f->isFile() || !str_ends_with($f->getPathname(), '.tp')) {
                continue;
            }
            $rel = str_replace('\\', '/', substr(str_replace('\\', '/', $f->getPathname()), strlen($pkgRoot) + 1));
            if (str_starts_with($rel, 'vendor/') || str_starts_with($rel, '.tphp-build/') || str_starts_with($rel, 'scripts/')) {
                continue; // 依赖/构建产物不入；scripts/ 下其它钩子脚本各是入口（都有自己的 main），不得并入
            }
            if (strcasecmp(str_replace('\\', '/', $f->getPathname()), str_replace('\\', '/', $scriptPath)) === 0) {
                continue; // 脚本本体已在 inputs 首位（入口），避免重复列出
            }
            $inputs[] = str_replace('\\', '/', $f->getPathname());
        }
        $argv = array_merge(['tphp', 'build'], $inputs, ['-o', $exe]);
        $pref = \Tphp\Pref\Pref::parse($argv);
        $code = (new \Tphp\Builder\Builder($pref))->run();
        if ($code !== 0 || !is_file($exe)) {
            $err = 'hook script build failed (see compiler output above)';
            return null;
        }
        if (PHP_OS_FAMILY !== 'Windows') {
            @chmod($exe, 0755);
        }
        return $exe;
    }

    /**
     * 执行钩子可执行文件：cwd = 包根，注入 TPHP_PKG_NAME/VERSION/ROOT/TARGET_OS，
     * stdout+stderr 汇入调用方输出，60s 上限（超时杀进程树）。
     * @return int 退出码（超时 = -1，$err 带原因）
     */
    private function executeHook(string $exe, string $pkgRoot, string $name, string $version, ?string &$err): int
    {
        $env = [];
        foreach ($_ENV ?: [] as $k => $v) {
            if (is_string($v)) {
                $env[$k] = $v;
            }
        }
        foreach ($_SERVER ?: [] as $k => $v) {
            if (is_string($v) && !isset($env[$k]) && str_contains($k, 'PATH')) {
                $env[$k] = $v;
            }
        }
        $env['TPHP_PKG_NAME'] = $name;
        $env['TPHP_PKG_VERSION'] = $version;
        $env['TPHP_PKG_ROOT'] = str_replace('\\', '/', $pkgRoot);
        $env['TPHP_TARGET_OS'] = PHP_OS_FAMILY === 'Windows' ? 'windows' : strtolower(PHP_OS_FAMILY);
        $proc = proc_open(escapeshellarg($exe), [
            1 => ['file', 'php://stdout', 'w'],
            2 => ['file', 'php://stderr', 'w'],
        ], $pipes, $pkgRoot, $env);
        if (!is_resource($proc)) {
            $err = 'cannot start hook process';
            return -1;
        }
        $start = microtime(true);
        $timeout = 60.0;
        while (true) {
            $st = proc_get_status($proc);
            if (!$st['running']) {
                proc_close($proc);
                return (int)$st['exitcode'];
            }
            if (microtime(true) - $start > $timeout) {
                $st2 = proc_get_status($proc);
                if (PHP_OS_FAMILY === 'Windows') {
                    @exec('taskkill /F /T /PID ' . $st2['pid'] . ' >nul 2>&1');
                }
                proc_terminate($proc);
                proc_close($proc);
                $err = 'hook timed out after 60s';
                return -1;
            }
            usleep(100000);
        }
    }

    /** 回滚包目录（钩子失败：RFC §13.2——该包整体移除，下次 install 重装重试）。 */
    private function rollbackPackage(string $pkgRoot): void
    {
        Installer::rmDirAll($pkgRoot);
        fwrite(STDERR, "tphp pkg: package directory rolled back: {$pkgRoot}\n");
    }

    // ---------------------------------------------------------------- commands

    private function cmdInit(array $args): int
    {
        $rest = [];
        $e = $this->parseArgs($args, ['--name', '--version', '--type'], [], $rest);
        if ($e !== null) {
            return $this->failUsage($e);
        }
        if (count($rest) > 1) {
            return $this->failUsage('init accepts at most one positional name');
        }
        $dir = str_replace('\\', '/', (string)getcwd());
        $path = $dir . '/tphp.json';
        if (is_file($path)) {
            return $this->error("[manifest] tphp.json already exists: {$path}");
        }
        $name = $this->opt('--name') ?? ($rest[0] ?? null);
        if ($name === null) {
            // 非交互默认 local/<目录名>（local/ vendor 段保留给未发布/本地项目）
            $base = basename($dir);
            $safe = strtolower(preg_replace('/[^a-zA-Z0-9-]+/', '-', $base) ?? $base);
            $safe = trim($safe, '-');
            if ($safe === '' || !preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/', $safe)) {
                $safe = 'app';
            }
            $name = 'local/' . $safe;
        }
        if (!Manifest::validName($name)) {
            return $this->error("[manifest] package name must be 'vendor/name' (v1 lowercase form)"
                . " or v2 PascalCase 'Name' / 'Vendor/Name': {$name}");
        }
        if (Manifest::collidesWithLibNamespace($name)) {
            return $this->error("[manifest] single-segment package name '{$name}' collides with install"
                . " library namespace (lib/{$name}); use 'Vendor/{$name}' or another name");
        }
        $version = $this->opt('--version') ?? '0.1.0';
        if (SemVer::parse($version) === null) {
            return $this->error("[manifest] --version must be a valid semver: {$version}");
        }
        $type = $this->opt('--type') ?? 'app';
        if (!in_array($type, ['lib', 'app'], true)) {
            return $this->error("[manifest] --type must be 'lib' or 'app': {$type}");
        }
        $data = [
            'name' => $name,
            'version' => SemVer::normalize($version),
            'type' => $type,
            'require' => new \stdClass(), // 保留空对象形态，json 输出 {}
        ];
        $err = null;
        if (!Manifest::write($path, $data, $err)) {
            return $this->error($err ?? 'cannot write manifest');
        }
        echo "Created manifest: {$path}\n";
        echo "Next: add dependencies with 'tphp pkg add <name>[:constraint]'.\n";
        return 0;
    }

    private function cmdAdd(array $args): int
    {
        $rest = [];
        $e = $this->parseArgs($args, ['--registry'], ['--offline', '--scripts', '--yes', '--with-git'], $rest);
        if ($e !== null) {
            return $this->failUsage($e);
        }
        if ($rest === []) {
            return $this->failUsage('add requires at least one package: add <url>[:ref] or <name>[:constraint]');
        }
        $err = null;
        $root = $this->findProjectRoot($err);
        if ($root === null) {
            return $this->error($err);
        }
        if (!Manifest::load($root . '/tphp.json', $manifest, $err)) {
            return $this->error($err);
        }
        // 新依赖合并进清单 require：URL spec = v2 git 源，name spec = v1 registry 源（RFC §3）
        $require = $manifest->require;
        $sources = $manifest->sources;
        $urlSpecs = [];
        foreach ($rest as $arg) {
            if (preg_match('#^(https?://|git@)#i', $arg) === 1) {
                $urlSpecs[] = $arg;
                continue;
            }
            // v1 registry spec：name[:constraint]（兼容旧写法 name@constraint）
            if (preg_match('/^([^:@\s]+)(?::(.+)|@(.+))?$/', $arg, $m) !== 1) {
                return $this->error("[usage] invalid package spec: {$arg} (expected <name>[:constraint] or <url>[:ref]; legacy <name>@constraint still accepted)");
            }
            $name = trim($m[1]);
            if (preg_match(Manifest::NAME_RE, $name) !== 1) {
                return $this->error("[manifest] package name must be 'vendor/name': {$name}");
            }
            $con = trim(($m[2] ?? '') !== '' ? $m[2] : ($m[3] ?? ''));
            if (!Manifest::validConstraint($con)) {
                return $this->error("[manifest] constraint for {$name} is not valid: {$con}");
            }
            if (isset($sources[$name])) {
                return $this->error("[git] {$name} is already sourced from {$sources[$name]}"
                    . " (remove it before adding it from the registry)");
            }
            $require[$name] = $con;
        }
        // 联网解析（add 需要新包元数据；--offline 拒绝——新约束无法离线解析）
        if ($this->flag('--offline')) {
            return $this->error('[usage] --offline cannot add new dependencies (metadata fetch needs the network); run without --offline');
        }
        // v2：先取归档读包根清单，name 为唯一主键（RFC §3：add 必须先知道 name）
        foreach ($urlSpecs as $spec) {
            $info = GitSource::fetchRecord($spec, $err, $this->flag('--verbose'), $this->flag('--with-git'));
            if ($info === null) {
                return $this->error($err);
            }
            $name = $info['name'];
            $src = $info['record']['source']['url'];
            if (($info['record']['source']['ref'] ?? GitUrl::DEFAULT_REF) !== GitUrl::DEFAULT_REF) {
                $src .= ':' . $info['record']['source']['ref'];
            }
            if (isset($sources[$name])) {
                if (self::gitCompareKey($sources[$name]) !== self::gitCompareKey($src)) {
                    return $this->error("[git] {$name} is already sourced from {$sources[$name]};"
                        . " same name from a different url requires a package rename (fork collision)");
                }
            } elseif (isset($require[$name])) {
                return $this->error("[git] {$name} is already required from the registry;"
                    . " remove it before adding it from a git source");
            }
            $require[$name] = $info['version'];
            $sources[$name] = $src;
        }
        if ($sources !== []) {
            $mixed = $this->resolveMixed($require, $sources, $err);
            if ($mixed === null) {
                return $this->error($err);
            }
            $resolved = $mixed['resolved'];
            $reg = $mixed['registry'];
            // 无约束添加的缺省约束（RFC §9.2）：^<major>.<minor>（与解析结果同左非零段）
            foreach ($require as $dep => $con) {
                if ($con === '' && isset($mixed['registryRequire'][$dep])) {
                    $require[$dep] = $mixed['registryRequire'][$dep];
                }
            }
        } else {
            $reg = $this->openRegistry($err);
            if ($reg === null) {
                return $this->error($err);
            }
            $resolved = Resolver::resolve($require, $reg, $this->currentVersion(), $err);
            if ($resolved === null) {
                return $this->error($err);
            }
            // 无约束添加的缺省约束（RFC §9.2）：^<major>.<minor>
            foreach ($require as $dep => $con) {
                if ($con === '' && isset($resolved[$dep])
                    && preg_match('/^(\d+)\.(\d+)\./', $resolved[$dep]['version'], $vm) === 1) {
                    $require[$dep] = "^{$vm[1]}.{$vm[2]}";
                }
            }
        }
        // 卸载钩子（被新解析结果移除/替换的已装包）先于改清单/改锁：哈希基线在旧锁里
        $previous = $this->previousPackages($root);
        $resolved = self::preserveLockMeta($resolved, $previous);
        $cacheErr = null;
        $hookErr = $this->runRemoveHooks($root, $previous, $resolved, Cache::open($cacheErr), $this->flag('--scripts'), $this->flag('--yes'));
        if ($hookErr !== null) {
            return $this->error($hookErr);
        }
        // 写清单（require 更新）+ 锁：安装失败时回滚两者，避免失败 add 留下半提交状态
        $oldManifestRaw = $manifest->raw;
        $lockPath = $root . '/tphp.lock';
        $oldLockRaw = is_file($lockPath) ? file_get_contents($lockPath) : null;
        $restoreAddState = static function () use ($manifest, $lockPath, $oldManifestRaw, $oldLockRaw): void {
            Manifest::atomicPut($manifest->path, $oldManifestRaw);
            if ($oldLockRaw === null) {
                @unlink($lockPath);
            } else {
                Manifest::atomicPut($lockPath, $oldLockRaw);
            }
        };
        $data = $manifest->data;
        $data['require'] = self::encodeRequire($require, $sources);
        $err2 = null;
        if (!Manifest::write($manifest->path, $data, $err2)) {
            return $this->error($err2 ?? 'cannot write manifest');
        }
        if (Lockfile::write($root, $resolved, $err2) === false) {
            $restoreAddState();
            return $this->error($err2 ?? 'cannot write lockfile');
        }
        $m2 = null;
        if (!Manifest::load($manifest->path, $m2, $err2)) {
            $restoreAddState();
            return $this->error($err2 ?? 'cannot reload manifest');
        }
        $lock = Lockfile::fromPackages($root, $resolved);
        foreach ($resolved as $name => $rec) {
            $kind = $rec['source']['kind'] ?? 'registry';
            if ($kind === 'git-archive' || $kind === 'git-clone') {
                continue; // git 源无 registry 元数据（yanked/deprecated 不适用）
            }
            $yanked = !empty($rec['yanked']);
            $depr = $this->deprecatedNote($reg, $name, $rec['version']);
            if ($yanked) {
                fwrite(STDERR, "tphp pkg: warning: {$name}@{$rec['version']} is yanked"
                    . " (kept by constraint; prefer another version)\n");
            }
            if ($depr !== null) {
                fwrite(STDERR, "tphp pkg: warning: {$name}@{$rec['version']} is deprecated: {$depr}\n");
            }
        }
        $rc = $this->installFromLock($m2, $lock, $reg, $err, $this->flag('--scripts'), $this->flag('--yes'));
        if ($rc !== 0) {
            $restoreAddState();
        }
        return $rc;
    }

    /**
     * v2 混合解析（doc/ops/packages.md）：带 url 的条目走 git 归档管道，
     * 不带 url 的走 v1 registry 管道（含 git 包清单里无 url 的传递依赖）。
     *
     * @param array<string,string> $require name → 版本/约束
     * @param array<string,string> $sources name → git spec（url[:ref]）
     * @return array{resolved:array<string,array<string,mixed>>, registry:Registry,
     *               registryRequire:array<string,string>}|null
     */
    private function resolveMixed(array $require, array $sources, ?string &$err, ?Registry $reg = null): ?array
    {
        $verbose = $this->flag('--verbose');
        $registryRequire = [];
        foreach ($require as $dep => $con) {
            if (!isset($sources[$dep])) {
                $registryRequire[$dep] = $con;
            }
        }
        $git = [];
        if ($sources !== []) {
            $gitWant = [];
            foreach ($sources as $dep => $_) {
                $gitWant[$dep] = $require[$dep] ?? '';
            }
            $gitRes = GitResolver::resolve($sources, $gitWant, $err, $verbose, $this->flag('--with-git'));
            if ($gitRes === null) {
                return null;
            }
            $git = $gitRes['git'];
            foreach ($gitRes['registry'] as $dep => $con) {
                if (!isset($registryRequire[$dep])) {
                    $registryRequire[$dep] = $con;
                }
            }
        }
        $registryResolved = [];
        if ($registryRequire !== []) {
            $reg ??= $this->openRegistry($err);
            if ($reg === null) {
                return null;
            }
            $registryResolved = Resolver::resolve($registryRequire, $reg, $this->currentVersion(), $err);
            if ($registryResolved === null) {
                return null;
            }
            foreach ($registryRequire as $dep => $con) {
                if ($con === '' && isset($registryResolved[$dep])
                    && preg_match('/^(\d+)\.(\d+)\./', $registryResolved[$dep]['version'], $vm) === 1) {
                    $registryRequire[$dep] = "^{$vm[1]}.{$vm[2]}";
                }
            }
        }
        foreach ($git as $name => $_) {
            if (isset($registryResolved[$name])) {
                $err = "[git] package {$name} is required both from a git source and the registry"
                    . " (remove one of the sources)";
                return null;
            }
        }
        $badPair = Manifest::prefixConflict(array_merge(array_keys($git), array_keys($registryResolved)));
        if ($badPair !== null) {
            $err = "[conflict] packages {$badPair[0]} and {$badPair[1]} cannot coexist"
                . " (a single-segment package name conflicts with its X/... subpackages)";
            return null;
        }
        return [
            'resolved' => $git + $registryResolved,
            'registry' => $reg ?? Registry::fetcher($verbose),
            'registryRequire' => $registryRequire,
        ];
    }

    /**
     * 清单 require 回写形态（doc/ops/packages.md）：无 git 源 = v1 map；
     * 有 git 源 = v2 数组 `[{name, version, url?}]`（两者并存一个迁移期）。
     */
    private static function encodeRequire(array $require, array $sources): array|\stdClass
    {
        if ($sources === []) {
            return $require === [] ? new \stdClass() : $require;
        }
        $out = [];
        foreach ($require as $dep => $con) {
            $entry = ['name' => $dep, 'version' => $con];
            if (isset($sources[$dep])) {
                $entry['url'] = $sources[$dep];
            }
            $out[] = $entry;
        }
        return $out;
    }

    /** git spec 的规范化比较键（url 段，不含 ref）；解析失败原样返回。 */
    private static function gitCompareKey(string $spec): string
    {
        $g = GitUrl::parse($spec);
        return $g === null ? $spec : GitUrl::canonicalUrl($g);
    }

    /** 从 registry 读弃用说明（缺失/失败 → null）。 */
    private function deprecatedNote(Registry $reg, string $name, string $version): ?string
    {
        $e = null;
        $versions = $reg->fetchPackage($name, $e);
        if ($versions === null) {
            return null;
        }
        $rec = $versions[$version] ?? null;
        return is_array($rec) && isset($rec['deprecated']) && is_string($rec['deprecated']) && $rec['deprecated'] !== ''
            ? $rec['deprecated'] : null;
    }

    private function cmdRemove(array $args): int
    {
        $rest = [];
        $e = $this->parseArgs($args, ['--registry'], ['--scripts', '--yes', '--with-git'], $rest);
        if ($e !== null) {
            return $this->failUsage($e);
        }
        if ($rest === []) {
            return $this->failUsage('remove requires at least one package name or url');
        }
        $err = null;
        $root = $this->findProjectRoot($err);
        if ($root === null) {
            return $this->error($err);
        }
        if (!Manifest::load($root . '/tphp.json', $manifest, $err)) {
            return $this->error($err);
        }
        $require = $manifest->require;
        $sources = $manifest->sources;
        // 按 name 或 url 移除（RFC §3）：url 形态先匹配 sources 条目再删对应 name
        foreach ($rest as $arg) {
            if (preg_match('#^(https?://|git@)#i', $arg) === 1) {
                $want = self::gitCompareKey($arg);
                $hit = null;
                foreach ($sources as $dep => $spec) {
                    if (self::gitCompareKey($spec) === $want) {
                        $hit = $dep;
                        break;
                    }
                }
                if ($hit === null) {
                    return $this->error("[manifest] no dependency is sourced from {$arg}");
                }
                unset($require[$hit], $sources[$hit]);
                continue;
            }
            if (!isset($require[$arg])) {
                return $this->error("[manifest] {$arg} is not a direct dependency in tphp.json");
            }
            unset($require[$arg], $sources[$arg]);
        }
        if ($sources !== []) {
            $mixed = $this->resolveMixed($require, $sources, $err);
            if ($mixed === null) {
                return $this->error($err);
            }
            $resolved = $mixed['resolved'];
            $reg = $mixed['registry'];
        } else {
            // 无剩余依赖：无需 registry 元数据（fetcher 仅供安装器下载绝对 URL）
            $reg = $require === [] ? Registry::fetcher($this->flag('--verbose')) : $this->openRegistry($err);
            if ($reg === null) {
                return $this->error($err);
            }
            $resolved = $require === [] ? [] : Resolver::resolve($require, $reg, $this->currentVersion(), $err);
            if ($require !== [] && $resolved === null) {
                return $this->error($err);
            }
        }
        $data = $manifest->data;
        $data['require'] = self::encodeRequire($require, $sources);
        $err2 = null;
        // 卸载钩子先于改清单/改锁：哈希基线在旧锁里；失败 = 磁盘状态不变
        $previous = $this->previousPackages($root);
        $resolved = self::preserveLockMeta($resolved, $previous);
        $cacheErr = null;
        $hookErr = $this->runRemoveHooks($root, $previous, $resolved, Cache::open($cacheErr), $this->flag('--scripts'), $this->flag('--yes'));
        if ($hookErr !== null) {
            return $this->error($hookErr);
        }
        if (!Manifest::write($manifest->path, $data, $err2)) {
            return $this->error($err2 ?? 'cannot write manifest');
        }
        if (Lockfile::write($root, $resolved, $err2) === false) {
            return $this->error($err2 ?? 'cannot write lockfile');
        }
        $m2 = null;
        if (!Manifest::load($manifest->path, $m2, $err2)) {
            return $this->error($err2 ?? 'cannot reload manifest');
        }
        $lock = Lockfile::fromPackages($root, $resolved);
        return $this->installFromLock($m2, $lock, $reg, $err, $this->flag('--scripts'), $this->flag('--yes'));
    }

    private function cmdInstall(array $args): int
    {
        $rest = [];
        $e = $this->parseArgs($args, ['--registry'], ['--frozen', '--offline', '--scripts', '--yes', '--with-git'], $rest);
        if ($e !== null) {
            return $this->failUsage($e);
        }
        $err = null;
        $root = $this->findProjectRoot($err);
        if ($root === null) {
            return $this->error($err);
        }
        if (!Manifest::load($root . '/tphp.json', $manifest, $err)) {
            return $this->error($err);
        }
        $frozen = $this->flag('--frozen');
        $lockRes = Lockfile::load($root, $lock, $err);
        if ($lockRes === false) {
            return $this->error($err);
        }
        // 改锁前的锁记录（重解析时被替换包的卸载钩子基线）
        $prev = $lockRes === true ? $lock->packages : [];
        // registry 只在存在 v1 管道条目时需要（v2 git 源零 registry 配置即可安装，RFC §6）
        $registryNeeded = $lockRes === true
            ? $this->lockNeedsRegistry($lock->packages)
            : ($manifest->require !== [] && !$this->onlyGitRequirements($manifest));
        $reg = null;
        if ($registryNeeded) {
            $reg = $this->openRegistry($err);
            if ($reg === null) {
                return $this->error($err);
            }
        }
        if ($lockRes === null) {
            if ($frozen) {
                return $this->error("[lock] --frozen requires an existing tphp.lock (run 'tphp pkg install' first)");
            }
            if ($manifest->require === []) {
                echo "Nothing to install (manifest has no require entries).\n";
                return 0;
            }
            if ($this->flag('--offline')) {
                return $this->error('[lock] no lockfile and --offline forbids resolving (run once without --offline)');
            }
            $resolved = $this->resolveForInstall($manifest, $reg, $err);
            if ($resolved === null) {
                return $this->error($err);
            }
            if (Lockfile::write($root, $resolved, $err) === false) {
                return $this->error($err ?? 'cannot write lockfile');
            }
            $lock = Lockfile::fromPackages($root, $resolved);
        } else {
            // Lockfile::load 成功时锁对象已在引用参数 $lock 中，无需再赋值
            $inconsistent = $lock->checkConsistent($manifest);
            if ($inconsistent !== null) {
                if ($frozen) {
                    return $this->error($inconsistent);
                }
                if ($this->flag('--offline')) {
                    return $this->error($inconsistent . " (--offline forbids re-resolving)");
                }
                // 非 frozen：不一致 = 重新解析并重写锁
                $resolved = $this->resolveForInstall($manifest, $reg, $err);
                if ($resolved === null) {
                    return $this->error($err);
                }
                $resolved = self::preserveLockMeta($resolved, $prev);
                // 卸载钩子（重解析后被移除/替换的包）先于改锁：哈希基线 = 旧锁
                $cacheErr = null;
                $hookErr = $this->runRemoveHooks($root, $prev, $resolved, Cache::open($cacheErr), $this->flag('--scripts'), $this->flag('--yes'));
                if ($hookErr !== null) {
                    return $this->error($hookErr);
                }
                if (Lockfile::write($root, $resolved, $err) === false) {
                    return $this->error($err ?? 'cannot write lockfile');
                }
                $lock = Lockfile::fromPackages($root, $resolved);
            }
        }
        // 纯 git 路径不需要 registry 元数据；安装器只用它下载绝对 URL（含 file:// fixture）
        $reg ??= Registry::fetcher($this->flag('--verbose'));
        $enginesErr = $lock->checkEngines($this->currentVersion());
        if ($enginesErr !== null) {
            return $this->error($enginesErr);
        }
        foreach ($lock->packages as $name => $rec) {
            $kind = $rec['source']['kind'] ?? 'registry';
            if ($kind === 'git-archive' || $kind === 'git-clone') {
                continue; // git 源无 registry 元数据（yanked/deprecated 不适用）
            }
            if (!empty($rec['yanked'])) {
                fwrite(STDERR, "tphp pkg: warning: {$name}@{$rec['version']} is yanked"
                    . " (pinned in lockfile; prefer another version)\n");
            }
            $depr = $this->deprecatedNote($reg, $name, $rec['version']);
            if ($depr !== null) {
                fwrite(STDERR, "tphp pkg: warning: {$name}@{$rec['version']} is deprecated: {$depr}\n");
            }
        }
        return $this->installFromLock($manifest, $lock, $reg, $err, $this->flag('--scripts'), $this->flag('--yes'), $frozen);
    }

    /** 锁内是否含 v1 管道条目（非 git 源标记）——决定是否需要 registry 配置。 */
    private function lockNeedsRegistry(array $packages): bool
    {
        foreach ($packages as $rec) {
            $kind = $rec['source']['kind'] ?? 'registry';
            if ($kind !== 'git-archive' && $kind !== 'git-clone') {
                return true;
            }
        }
        return false;
    }

    /** 清单 require 是否全为 git 源（此时 install 无需 registry；空清单保持 v1 行为）。 */
    private function onlyGitRequirements(Manifest $manifest): bool
    {
        if ($manifest->require === [] || $manifest->sources === []) {
            return false;
        }
        foreach ($manifest->require as $dep => $_) {
            if (!isset($manifest->sources[$dep])) {
                return false;
            }
        }
        return true;
    }

    /** install/update 的解析入口：有 git 源走混合管道，否则 v1 registry 求解。
     *  $reg 可为 null（纯 git 清单无需 registry）；解析若用到 registry 会回填。
     *  $refreshGit=true（update）：未 pin 的 git 源切空约束跟随 url/ref 取最新归档；
     *  false（install/add/remove）：沿用清单里的精确 version，上游版本漂移报冲突。 */
    private function resolveForInstall(Manifest $manifest, ?Registry &$reg, ?string &$err, array $pins = [], bool $refreshGit = false): ?array
    {
        if ($manifest->sources !== []) {
            $want = $manifest->require;
            foreach ($pins as $dep => $con) {
                if (isset($want[$dep])) {
                    $want[$dep] = $con;
                }
            }
            if ($refreshGit) {
                foreach ($manifest->sources as $dep => $_) {
                    // git 条目的 version 是精确值（不参与求解）：update 未指定时跟随 url/ref
                    if (!isset($pins[$dep])) {
                        $want[$dep] = '';
                    }
                }
            }
            $mixed = $this->resolveMixed($want, $manifest->sources, $err, $reg);
            if ($mixed === null) {
                return null;
            }
            $reg = $mixed['registry'];
            return $mixed['resolved'];
        }
        $reg ??= $this->openRegistry($err);
        if ($reg === null) {
            return null;
        }
        return Resolver::resolve($manifest->require, $reg, $this->currentVersion(), $err, $pins);
    }

    private function cmdUpdate(array $args): int
    {
        $rest = [];
        $e = $this->parseArgs($args, ['--registry'], ['--offline', '--scripts', '--yes', '--with-git'], $rest);
        if ($e !== null) {
            return $this->failUsage($e);
        }
        if ($this->flag('--offline')) {
            return $this->error('[usage] update re-resolves versions and needs the registry (run without --offline)');
        }
        $err = null;
        $root = $this->findProjectRoot($err);
        if ($root === null) {
            return $this->error($err);
        }
        if (!Manifest::load($root . '/tphp.json', $manifest, $err)) {
            return $this->error($err);
        }
        if ($manifest->require === []) {
            echo "Nothing to update (manifest has no require entries).\n";
            return 0;
        }
        // registry 只在存在 v1 管道条目时需要（git 源跟随 url/ref 重新取归档）
        $reg = null;
        if (!$this->onlyGitRequirements($manifest)) {
            $reg = $this->openRegistry($err);
            if ($reg === null) {
                return $this->error($err);
            }
        }
        // 指定 name：其余包以锁内版本精确 pin（保持不动），指定包重选最新满足约束版
        $pins = [];
        $previous = $this->previousPackages($root);
        if ($rest !== []) {
            $lockRes = Lockfile::load($root, $lock, $err);
            if ($lockRes === false) {
                return $this->error($err);
            }
            if ($lockRes === null) {
                return $this->error("[lock] no tphp.lock to update against (run 'tphp pkg install' first)");
            }
            foreach ($rest as $name) {
                if (!isset($manifest->require[$name])) {
                    return $this->error("[manifest] {$name} is not a direct dependency in tphp.json");
                }
            }
            foreach ($lock->packages as $name => $rec) {
                if (!in_array($name, $rest, true)) {
                    $pins[$name] = '=' . $rec['version'];
                }
            }
        }
        // update：未 pin 的 git 源跟随 url/ref 重取归档；其余锁内包保持版本
        $resolved = $this->resolveForInstall($manifest, $reg, $err, $pins, true);
        if ($resolved === null) {
            return $this->error($err);
        }
        $resolved = self::preserveLockMeta($resolved, $previous);
        // 纯 git 路径不需要 registry 元数据；安装器只用它下载绝对 URL
        $reg ??= Registry::fetcher($this->flag('--verbose'));
        // 卸载钩子（升级/降级被替换的包）先于改锁：哈希基线在旧锁里
        $cacheErr = null;
        $hookErr = $this->runRemoveHooks($root, $previous, $resolved, Cache::open($cacheErr), $this->flag('--scripts'), $this->flag('--yes'));
        if ($hookErr !== null) {
            return $this->error($hookErr);
        }
        // git 源上游版本变化时同步清单中的精确 version；否则锁与清单不一致，
        // 后续 install --frozen / 编译会被 Lockfile::checkConsistent 拦下。
        $newRequire = $manifest->require;
        foreach ($manifest->sources as $dep => $_) {
            $ver = $resolved[$dep]['version'] ?? null;
            if (is_string($ver) && $ver !== '' && ($newRequire[$dep] ?? null) !== $ver) {
                $newRequire[$dep] = $ver;
            }
        }
        $manifestChanged = $newRequire !== $manifest->require;
        $oldManifestRaw = $manifest->raw;
        $lockPath = $root . '/tphp.lock';
        $oldLockRaw = is_file($lockPath) ? file_get_contents($lockPath) : null;
        $restoreUpdateState = static function () use ($manifest, $lockPath, $oldManifestRaw, $oldLockRaw): void {
            Manifest::atomicPut($manifest->path, $oldManifestRaw);
            if ($oldLockRaw === null) {
                @unlink($lockPath);
            } else {
                Manifest::atomicPut($lockPath, $oldLockRaw);
            }
        };
        $err2 = null;
        if ($manifestChanged) {
            $data = $manifest->data;
            $data['require'] = self::encodeRequire($newRequire, $manifest->sources);
            if (!Manifest::write($manifest->path, $data, $err2)) {
                return $this->error($err2 ?? 'cannot write manifest');
            }
        }
        if (Lockfile::write($root, $resolved, $err2) === false) {
            $restoreUpdateState();
            return $this->error($err2 ?? 'cannot write lockfile');
        }
        $m2 = $manifest;
        if ($manifestChanged) {
            $m2 = null;
            if (!Manifest::load($manifest->path, $m2, $err2)) {
                $restoreUpdateState();
                return $this->error($err2 ?? 'cannot reload manifest');
            }
        }
        $lock = Lockfile::fromPackages($root, $resolved);
        $rc = $this->installFromLock($m2, $lock, $reg, $err, $this->flag('--scripts'), $this->flag('--yes'));
        if ($rc !== 0) {
            $restoreUpdateState(); // 安装失败回滚清单+锁，避免半提交
        }
        return $rc;
    }

    private function cmdList(array $args): int
    {
        $rest = [];
        $e = $this->parseArgs($args, [], ['--tree', '--json'], $rest);
        if ($e !== null) {
            return $this->failUsage($e);
        }
        $err = null;
        $root = $this->findProjectRoot($err);
        if ($root === null) {
            return $this->error($err);
        }
        $lockRes = Lockfile::load($root, $lock, $err);
        if ($lockRes === false) {
            return $this->error($err);
        }
        if ($lockRes === null) {
            if ($this->flag('--json')) {
                echo "{\"packages\":[]}\n";
                return 0;
            }
            echo "No lockfile (nothing installed).\n";
            return 0;
        }
        if ($this->flag('--json')) {
            echo json_encode(['packages' => $lock->packages], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
            return 0;
        }
        if ($this->flag('--tree')) {
            // 依赖树：从清单 require 出发按锁内 require 展开
            $m = null;
            $e2 = null;
            $require = [];
            if (Manifest::load($root . '/tphp.json', $m, $e2)) {
                $require = $m->require;
            }
            $seen = [];
            $this->printTree($lock, $require, '', $seen);
            return 0;
        }
        foreach ($lock->packages as $name => $rec) {
            $note = '';
            $kind = $rec['source']['kind'] ?? 'registry';
            if ($kind === 'git-archive' || $kind === 'git-clone') {
                $ref = $rec['source']['ref'] ?? '';
                $note = ' (git ' . ($rec['source']['url'] ?? '')
                    . ($ref !== '' && $ref !== GitUrl::DEFAULT_REF ? '#' . $ref : '') . ')';
            }
            echo "{$name} {$rec['version']}{$note}\n";
        }
        $n = count($lock->packages);
        echo "{$n} package(s).\n";
        return 0;
    }

    private function printTree(Lockfile $lock, array $names, string $indent, array &$seen): void
    {
        foreach ($names as $name => $_) {
            $rec = $lock->packages[$name] ?? null;
            if ($rec === null) {
                continue;
            }
            echo $indent . ($seen[$name] ?? false ? "{$name} {$rec['version']} (recursion)\n" : "{$name} {$rec['version']}\n");
            if ($seen[$name] ?? false) {
                continue;
            }
            $seen[$name] = true;
            $this->printTree($lock, $rec['require'] ?? [], $indent . '  ', $seen);
        }
    }

    /**
     * `tphp pkg pack`（RFC §13.3）：把当前包项目打为可复现 zip（dist/）。
     * 排除构建产物/隐藏文件/临时目录；拒绝二进制扩展名；顶层散 .tp 拒绝。
     */
    private function cmdPack(array $args): int
    {
        $rest = [];
        $err = $this->parseArgs($args, ['--out'], ['--quiet'], $rest);
        if ($err !== null) {
            return $this->error($err);
        }
        $root = $this->findProjectRoot($err);
        if ($root === null) {
            return $this->error($err);
        }
        $m = null;
        if (!Manifest::load($root . '/tphp.json', $m, $err)) {
            return $this->error($err);
        }
        if ($m->version === null) {
            return $this->error("[manifest] pack requires a version in tphp.json (set \"version\": \"x.y.z\")");
        }
        $layoutErr = null;
        if (!Installer::validateV2Layout($root, $m->name, $m, $layoutErr)) {
            return $this->error($layoutErr);
        }
        $isV2Name = preg_match(Manifest::NAME_V2_RE, $m->name) === 1;

        // 收集文件（排除集见 §13.3：构建产物/依赖/隐藏/临时）
        $files = [];
        $total = 0;
        $exclDirs = ['vendor', 'build', 'dist', '.git', '.tphp-build'];
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY
        );
        foreach ($it as $f) {
            $path = str_replace('\\', '/', $f->getPathname());
            $rel = substr($path, strlen($root) + 1);
            // 清单 ignore 与默认 tests/ 不进包（RFC §4；scripts/ 保留——钩子需随包分发）
            if ($m->ignoredFromPack($rel)) {
                continue;
            }
            $segs = explode('/', $rel);
            $skip = false;
            foreach ($segs as $seg) {
                if ($seg === 'tphp.lock' || str_starts_with($seg, '.tphp-tmp-')
                    || ($seg[0] === '.' && $seg !== '.')) {
                    $skip = true;
                    break;
                }
            }
            $base = $segs[0];
            if (!$skip && (in_array($base, $exclDirs, true) || str_starts_with($base, '.tphp-tmp-'))) {
                $skip = true;
            }
            if ($skip || $f->isDir()) {
                continue;
            }
            // v1 lib 包根顶层不放 .tp（v1 §11.2；v2 由 validateV2Layout 校验命名空间映射）
            if (!$isV2Name && count($segs) === 1 && str_ends_with($rel, '.tp') && ($m->type ?? 'lib') === 'lib') {
                return $this->error("[manifest] lib package root must not contain top-level .tp files"
                    . " (RFC 11.2 / doc/ops/packages.md): {$rel}");
            }
            if (Installer::isBinaryEntry($rel)) {
                return $this->error("[integrity] binary artifact entries are not allowed in packages (RFC 12.1): {$rel}");
            }
            if ($f->getSize() > Installer::MAX_ENTRY_BYTES) {
                return $this->error("[integrity] file exceeds " . Installer::MAX_ENTRY_BYTES . " bytes limit: {$rel}");
            }
            $content = (string)file_get_contents($path);
            $files[$rel] = $content;
            $total += strlen($content);
            if ($total > Installer::MAX_ARCHIVE_BYTES) {
                return $this->error('[integrity] package exceeds ' . Installer::MAX_ARCHIVE_BYTES . ' bytes limit');
            }
        }
        $files['tphp.json'] = (string)file_get_contents($root . '/tphp.json');
        if (count($files) > Installer::MAX_ENTRIES) {
            return $this->error('[integrity] package exceeds ' . Installer::MAX_ENTRIES . ' entry limit');
        }

        $zipRel = str_replace('/', '-', $m->name) . '-' . $m->version . '.zip';
        $out = $this->opt('--out') ?? $root . '/dist/' . $zipRel;
        $outDir = dirname($out);
        if (!is_dir($outDir) && !@mkdir($outDir, 0777, true) && !is_dir($outDir)) {
            return $this->error("[fs] cannot create output directory: {$outDir}");
        }
        if (!ZipWriter::write($out, $files, $err)) {
            return $this->error($err);
        }
        echo "packed {$m->name}@{$m->version} -> {$out}\n";
        echo '  sha256: ' . hash_file('sha256', $out) . "\n";
        echo '  size: ' . filesize($out) . " bytes\n";
        echo '  entries: ' . count($files) . "\n";
        return 0;
    }

    /**
     * `tphp pkg validate`（RFC §9.2）：清单/锁/vendor 一致性校验——不联网不安装，
     * 供 CI lint。错误报对应类别；全部一致输出 OK。
     */
    /**
     * `pkg migrate`（doc/ops/packages.md）：v1 map 形态 require 机械转换为
     * v2 数组 `[{name, version}]`（url 缺省 = 走 registry 管道，语义不变）。
     */
    private function cmdMigrate(array $args): int
    {
        $rest = [];
        $e = $this->parseArgs($args, [], ['--dry-run'], $rest);
        if ($e !== null) {
            return $this->failUsage($e);
        }
        $err = null;
        $root = $this->findProjectRoot($err);
        if ($root === null) {
            return $this->error($err);
        }
        if (!Manifest::load($root . '/tphp.json', $m, $err)) {
            return $this->error($err);
        }
        $raw = json_decode($m->raw, true);
        $req = is_array($raw) ? ($raw['require'] ?? null) : null;
        if (!is_array($req) || $req === []) {
            echo "Nothing to migrate (manifest has no require entries).\n";
            return 0;
        }
        if (array_is_list($req)) {
            echo "tphp.json already uses the v2 array form (nothing to migrate).\n";
            return 0;
        }
        $arr = [];
        foreach ($req as $dep => $con) {
            $arr[] = ['name' => (string)$dep, 'version' => (string)$con];
        }
        if ($this->flag('--dry-run')) {
            echo json_encode(['require' => $arr], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
            return 0;
        }
        $raw['require'] = $arr;
        if (!Manifest::write($m->path, $raw, $err)) {
            return $this->error($err ?? 'cannot write manifest');
        }
        $n = count($arr);
        echo "Migrated {$n} require entr" . ($n === 1 ? 'y' : 'ies') . " to the v2 array form: {$m->path}\n";
        echo "Entries without a url keep using the registry pipeline (RFC 10).\n";
        return 0;
    }

    private function cmdValidate(array $args): int
    {
        $rest = [];
        $err = $this->parseArgs($args, [], [], $rest);
        if ($err !== null) {
            return $this->error($err);
        }
        $root = $this->findProjectRoot($err);
        if ($root === null) {
            return $this->error($err);
        }
        $m = null;
        if (!Manifest::load($root . '/tphp.json', $m, $err)) {
            return $this->error($err);
        }
        $lock = null;
        $lockRes = Lockfile::load($root, $lock, $err);
        if ($lockRes === false) {
            return $this->error($err);
        }
        if ($lockRes === null) {
            return $this->error("[lock] tphp.lock missing (run 'tphp pkg install' or 'tphp pkg update')");
        }
        $inconsistent = $lock->checkConsistent($m);
        if ($inconsistent !== null) {
            return $this->error($inconsistent);
        }
        // engines（RFC §7）：锁内包对当前编译器的要求
        foreach ($lock->packages as $name => $rec) {
            $eng = $rec['engines']['tphp'] ?? null;
            if (is_string($eng) && !SemVer::satisfies($this->currentVersion(), $eng)) {
                return $this->error("[engines] package {$name}@{$rec['version']} requires tphp {$eng},"
                    . " but current compiler is {$this->currentVersion()}");
            }
        }
        // vendor/ 一致：包目录存在 + 包根清单 name/version 匹配 + 无孤儿
        $badPair = Manifest::prefixConflict(array_keys($lock->packages));
        if ($badPair !== null) {
            return $this->error("[conflict] packages {$badPair[0]} and {$badPair[1]} cannot coexist"
                . " (a single-segment package name conflicts with its X/... subpackages)");
        }
        $vendor = $root . '/vendor';
        foreach ($lock->packages as $name => $rec) {
            $vPath = $vendor . '/' . $name;
            $vm = null;
            $ve = null;
            if (!Manifest::load($vPath . '/tphp.json', $vm, $ve)) {
                return $this->error("[fs] package {$name} is not installed under vendor/ (run 'tphp pkg install')");
            }
            if ($vm->name !== $name || $vm->version !== $rec['version']) {
                return $this->error("[integrity] vendor/{$name} holds {$vm->name}@" . ($vm->version ?? '(none)')
                    . " but lock says {$name}@{$rec['version']} (run 'tphp pkg install')");
            }
            // v2 布局（§5）：lib 根级 .tp / 目录段 PascalCase / namespace 映射
            $layoutErr = null;
            if (!Installer::validateV2Layout($vPath, $name, $vm, $layoutErr)) {
                return $this->error($layoutErr ?? '[layout] invalid package layout');
            }
        }
        foreach (Installer::scanInstalledPackageNames($vendor) as $rel) {
            if (!isset($lock->packages[$rel])) {
                return $this->error("[fs] stale package directory vendor/{$rel} (not in lockfile; run 'tphp pkg install')");
            }
        }
        echo 'OK: ' . count($lock->packages) . " package(s) validated (manifest/lock/vendor consistent).\n";
        return 0;
    }
}
