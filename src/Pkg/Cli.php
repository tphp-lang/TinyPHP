<?php

declare(strict_types=1);

namespace Tphp\Pkg;

/**
 * `tphp pkg` 命令实现（RFC §9）：
 *   init / add / remove / install / update / list
 *
 * 错误前缀统一 `tphp pkg: error: `，底层错误自带 `[类别]` 稳定词（RFC §14）。
 * v1 registry 仅 file://（HTTPS 为阶段 3）；安装期零代码执行（scripts 为 v1.1
 * 能力，v1 只校验清单格式不执行）。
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
    init [--name vendor/name] [--version x.y.z]   create a minimal tphp.json in the current directory
    add <name>[@constraint]... [--offline]        add dependencies, resolve, write lockfile and install
    remove <name>...                              remove dependencies and re-resolve
    install [--frozen] [--offline]                install from lockfile (frozen = lockfile must match manifest, never rewritten)
    update [name...]                              re-resolve to newest satisfying versions (names: keep others pinned)
    list [--tree] [--json]                        list installed packages from the lockfile
    pack [--out <path>]                           pack the current package project into a reproducible zip (dist/)
    validate                                      check manifest/lockfile/vendor consistency (no network, CI lint)

Registry: --registry <url> option > TPHP_REGISTRY env > ~/.tinyphp/pkg.json "registry".
Local file:// registries and HTTPS/HTTP static registries are supported.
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
     * `--registry` 为全局选项（所有子命令均可接受，无需者忽略）。 */
    private function parseArgs(array $args, array $valueOpts, array $boolOpts, array &$rest): ?string
    {
        $opts = [];
        $valueOpts = array_unique(array_merge($valueOpts, ['--registry']));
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

    private function loadManifest(string $root, ?Manifest &$out, ?string &$err): bool
    {
        return Manifest::load($root . '/tphp.json', $out, $err);
    }

    private function currentVersion(): string
    {
        return defined('TPHP_VERSION') ? TPHP_VERSION : '0.0.0-dev';
    }

    /** 解析 + 写锁（非 frozen 路径）。返回锁记录；失败返回 null。 */
    private function resolveAndWriteLock(Manifest $manifest, Registry $reg, ?string &$err): ?array
    {
        return Resolver::resolve($manifest->require, $reg, $this->currentVersion(), $err);
    }

    private function vendorRoot(Manifest $manifest): string
    {
        return $manifest->dir() . '/vendor';
    }

    /** 按锁安装（共享尾部：Installer + 结果输出）。 */
    private function installFromLock(Manifest $manifest, Lockfile $lock, Registry $reg, ?string &$err): int
    {
        $cacheErr = null;
        $cache = Cache::open($cacheErr);
        $installer = Installer::forProject($manifest->dir(), $cache);
        $status = $installer->installPackages($lock->packages, $reg, $err);
        if ($status === null) {
            return $this->error($err ?? 'install failed');
        }
        foreach ($status as $name => $st) {
            $ver = $lock->packages[$name]['version'];
            echo $st === 'kept' ? "  kept    {$name}@{$ver}\n" : "  + add   {$name}@{$ver}\n";
        }
        $n = count($status);
        echo "Done: {$n} package(s).\n";
        return 0;
    }

    // ---------------------------------------------------------------- commands

    private function cmdInit(array $args): int
    {
        $rest = [];
        $e = $this->parseArgs($args, ['--name', '--version'], [], $rest);
        if ($e !== null) {
            return $this->failUsage($e);
        }
        $dir = str_replace('\\', '/', (string)getcwd());
        $path = $dir . '/tphp.json';
        if (is_file($path)) {
            return $this->error("[manifest] tphp.json already exists: {$path}");
        }
        $name = $this->opt('--name');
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
        if (preg_match(Manifest::NAME_RE, $name) !== 1) {
            return $this->error("[manifest] --name must be 'vendor/name' (lowercase letters/digits/hyphen): {$name}");
        }
        $version = $this->opt('--version') ?? '0.1.0';
        if (SemVer::parse($version) === null) {
            return $this->error("[manifest] --version must be a valid semver: {$version}");
        }
        $data = [
            'name' => $name,
            'version' => SemVer::normalize($version),
            'require' => new \stdClass(), // 保留空对象形态，json 输出 {}
        ];
        $err = null;
        if (!Manifest::write($path, $data, $err)) {
            return $this->error($err ?? 'cannot write manifest');
        }
        echo "Created manifest: {$path}\n";
        echo "Next: add dependencies with 'tphp pkg add <name>[@constraint]'.\n";
        return 0;
    }

    private function cmdAdd(array $args): int
    {
        $rest = [];
        $e = $this->parseArgs($args, ['--registry'], ['--offline'], $rest);
        if ($e !== null) {
            return $this->failUsage($e);
        }
        if ($rest === []) {
            return $this->failUsage('add requires at least one package name: add <name>[@constraint]...');
        }
        $err = null;
        $root = $this->findProjectRoot($err);
        if ($root === null) {
            return $this->error($err);
        }
        if (!Manifest::load($root . '/tphp.json', $manifest, $err)) {
            return $this->error($err);
        }
        // 新依赖合并进清单 require
        $require = $manifest->require;
        foreach ($rest as $arg) {
            if (preg_match('/^([^@]+)(?:@(.+))?$/', $arg, $m) !== 1) {
                return $this->error("[usage] invalid package spec: {$arg} (expected <name>[@constraint])");
            }
            $name = trim($m[1]);
            if (preg_match(Manifest::NAME_RE, $name) !== 1) {
                return $this->error("[manifest] package name must be 'vendor/name': {$name}");
            }
            $con = isset($m[2]) ? trim($m[2]) : '';
            if (!Manifest::validConstraint($con)) {
                return $this->error("[manifest] constraint for {$name} is not valid: {$con}");
            }
            $require[$name] = $con;
        }
        // 联网解析（add 需要新包元数据；--offline 拒绝——新约束无法离线解析）
        if ($this->flag('--offline')) {
            return $this->error('[usage] --offline cannot add new dependencies (metadata fetch needs the registry); run without --offline');
        }
        $reg = $this->openRegistry($err);
        if ($reg === null) {
            return $this->error($err);
        }
        // 用合并后的 require 重新构造清单数据（内存对象），解析
        $newRequire = $require;
        $resolved = Resolver::resolve($newRequire, $reg, $this->currentVersion(), $err);
        if ($resolved === null) {
            return $this->error($err);
        }
        // 无约束添加的缺省约束（RFC §9.2）：^<major>.<minor>（与解析结果同左非零段）
        foreach ($newRequire as $dep => $con) {
            if ($con === '' && isset($resolved[$dep])
                && preg_match('/^(\d+)\.(\d+)\./', $resolved[$dep]['version'], $vm) === 1) {
                $newRequire[$dep] = "^{$vm[1]}.{$vm[2]}";
            }
        }
        // 写清单（require 更新）+ 锁
        $data = $manifest->data;
        $data['require'] = $newRequire === [] ? new \stdClass() : $newRequire;
        $err2 = null;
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
        foreach ($resolved as $name => $rec) {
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
        return $this->installFromLock($m2, $lock, $reg, $err);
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
        $e = $this->parseArgs($args, ['--registry'], [], $rest);
        if ($e !== null) {
            return $this->failUsage($e);
        }
        if ($rest === []) {
            return $this->failUsage('remove requires at least one package name');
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
        foreach ($rest as $name) {
            if (!isset($require[$name])) {
                return $this->error("[manifest] {$name} is not a direct dependency in tphp.json");
            }
            unset($require[$name]);
        }
        $reg = $this->openRegistry($err);
        if ($reg === null) {
            return $this->error($err);
        }
        $resolved = $require === [] ? [] : Resolver::resolve($require, $reg, $this->currentVersion(), $err);
        if ($require !== [] && $resolved === null) {
            return $this->error($err);
        }
        $data = $manifest->data;
        $data['require'] = $require === [] ? new \stdClass() : $require;
        $err2 = null;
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
        return $this->installFromLock($m2, $lock, $reg, $err);
    }

    private function cmdInstall(array $args): int
    {
        $rest = [];
        $e = $this->parseArgs($args, ['--registry'], ['--frozen', '--offline'], $rest);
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
        $reg = $this->openRegistry($err);
        if ($reg === null) {
            return $this->error($err);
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
            $resolved = Resolver::resolve($manifest->require, $reg, $this->currentVersion(), $err);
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
                $resolved = Resolver::resolve($manifest->require, $reg, $this->currentVersion(), $err);
                if ($resolved === null) {
                    return $this->error($err);
                }
                if (Lockfile::write($root, $resolved, $err) === false) {
                    return $this->error($err ?? 'cannot write lockfile');
                }
                $lock = Lockfile::fromPackages($root, $resolved);
            }
        }
        $enginesErr = $lock->checkEngines($this->currentVersion());
        if ($enginesErr !== null) {
            return $this->error($enginesErr);
        }
        foreach ($lock->packages as $name => $rec) {
            if (!empty($rec['yanked'])) {
                fwrite(STDERR, "tphp pkg: warning: {$name}@{$rec['version']} is yanked"
                    . " (pinned in lockfile; prefer another version)\n");
            }
            $depr = $this->deprecatedNote($reg, $name, $rec['version']);
            if ($depr !== null) {
                fwrite(STDERR, "tphp pkg: warning: {$name}@{$rec['version']} is deprecated: {$depr}\n");
            }
        }
        return $this->installFromLock($manifest, $lock, $reg, $err);
    }

    private function cmdUpdate(array $args): int
    {
        $rest = [];
        $e = $this->parseArgs($args, ['--registry'], ['--offline'], $rest);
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
        $reg = $this->openRegistry($err);
        if ($reg === null) {
            return $this->error($err);
        }
        // 指定 name：其余包以锁内版本精确 pin（保持不动），指定包重选最新满足约束版
        $pins = [];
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
        $resolved = Resolver::resolve($manifest->require, $reg, $this->currentVersion(), $err, $pins);
        if ($resolved === null) {
            return $this->error($err);
        }
        if (Lockfile::write($root, $resolved, $err) === false) {
            return $this->error($err ?? 'cannot write lockfile');
        }
        $lock = Lockfile::fromPackages($root, $resolved);
        return $this->installFromLock($manifest, $lock, $reg, $err);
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
            echo "{$name} {$rec['version']}\n";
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
            // 包根顶层不放 .tp（RFC §11.2：顶层无命名空间语义）
            if (count($segs) === 1 && str_ends_with($rel, '.tp')) {
                return $this->error("[manifest] package root must not contain top-level .tp files (RFC 11.2): {$rel}");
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
        }
        foreach (glob($vendor . '/*/*', GLOB_ONLYDIR) ?: [] as $dir) {
            $rel = str_replace('\\', '/', substr($dir, strlen($vendor) + 1));
            if (!isset($lock->packages[$rel]) && is_file($dir . '/tphp.json')) {
                return $this->error("[fs] stale package directory vendor/{$rel} (not in lockfile; run 'tphp pkg install')");
            }
        }
        echo 'OK: ' . count($lock->packages) . " package(s) validated (manifest/lock/vendor consistent).\n";
        return 0;
    }
}
