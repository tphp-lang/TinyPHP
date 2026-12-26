<?php

declare(strict_types=1);

namespace Tphp\Builder;

use Tphp\Pref\Pref;

/**
 * 声明式包构建（RFC §11.5，v1.1）：按包清单 `build` 声明把 C++ payload
 * 编译为 .o / 归档 .a，产物落在包根 `.tphp-build/`——TinyPHP 侧经既有
 * `#flag "x.a"` 引号透传链接（规范 18 章），语言侧零扩展。
 *
 * 关键语义：
 *  - 编译期按需触发：包被 use 激活且声明了 build 才构建（未激活不构建）；
 *  - 缓存：`.tphp-build/build.stamp` 记录（源/头文件内容哈希 + 旗标 + 工具链/ar + 目标），
 *    stamp 未变且归档存在直接复用产物；任一项变化则清空重建；
 *  - 工具链：`CXX` 环境变量优先（交叉构建入口）→ `c++` → `g++` → `clang++`；
 *    `AR` 环境变量可覆盖归档器（交叉构建），缺省按工具链前缀探测 `ar`；
 *    交叉目标（--os/--arch 非宿主）且未设 CXX 时显式报错（产物架构必不匹配）；
 *  - 失败显式报错（g++ stderr 原样透出），不静默降级；
 *  - 推荐清单 cxxflags 携带 `-static-libstdc++ -static-libgcc`，保持产物
 *    单文件零运行期依赖；tcc 直链 C++ 归档的兼容性为已知风险点（RFC §18.14）。
 */
final class CxxBuild
{
    /** @var array<string, true> 工具链探测结果缓存（名字 → 可用） */
    private static array $toolChecked = [];

    private function __construct() {}

    /**
     * 构建指定包的 C++ payload（缓存命中即跳过）。
     *
     * @param string $pkgRoot 包根绝对路径
     * @param array $build Manifest::build 声明 { cxx, include, cxxflags, archive }
     * @param null|string $tool 输出：实际使用的 C++ 工具链（缓存命中也回填）——
     *        调用方用于把链接期工具链切到同一编译器（tcc 无法链接 g++ 的
     *        COFF/ELF 对象，实测确认 RFC §18.14 风险点）
     * @return bool true = 产物就绪；false = 失败（$err 带原因与工具输出）
     */
    public static function buildForPackage(string $pkgRoot, array $build, Pref $pref, ?string &$err, ?string &$tool = null): bool
    {
        $cxx = $build['cxx'];
        $includes = $build['include'];
        $cxxflags = $build['cxxflags'];
        $archive = $build['archive'];

        $tool = self::pickToolchain();
        if ($tool === null) {
            $err = "[build] no C++ toolchain found (tried c++, g++, clang++ on PATH;"
                . " or set the CXX environment variable) - package requires a C++ compiler (RFC 11.5)";
            return false;
        }

        // 目标一致性：交叉目标必须显式提供 CXX（产物架构由工具链决定）
        if (!str_contains($tool, $pref->os) && getenv('CXX') === false
            && !self::isNativeTarget($pref)) {
            $err = "[build] cross target {$pref->os}-{$pref->arch} requires an explicit CXX"
                . " (e.g. CXX=aarch64-linux-gnu-g++) - the default toolchain builds for the host";
            return false;
        }

        $archBin = self::pickArchiver($tool);
        if ($archive !== null && !self::toolAvailable($archBin)) {
            $err = "[build] archiver not found: {$archBin} (set the AR environment variable to a valid ar tool for cross builds)";
            return false;
        }

        $buildDir = rtrim(str_replace('\\', '/', $pkgRoot), '/') . '/.tphp-build';
        if (!is_dir($buildDir) && !@mkdir($buildDir, 0777, true) && !is_dir($buildDir)) {
            $err = "[fs] cannot create build directory: {$buildDir}";
            return false;
        }

        // stamp：源文件 + 依赖头文件的「内容哈希」（非秒级 mtime）+ flags + 工具链/ar + 目标
        // ——只改头文件或同秒内连续修改都能准确失效，stamp 本地使用故可含绝对路径。
        $stampParts = [implode('|', $cxx), implode('|', $includes), implode('|', $cxxflags),
            $tool, $archBin, $pref->os . '-' . $pref->arch, (string)$archive];
        foreach ($cxx as $src) {
            $sp = $pkgRoot . '/' . $src;
            $stampParts[] = 'src:' . $src . ':' . (is_file($sp) ? (string)hash_file('sha256', $sp) : 'missing');
        }
        $headerPaths = self::collectHeaderFiles($pkgRoot, $includes, $cxx);
        foreach ($headerPaths as $hp) {
            $stampParts[] = 'hdr:' . $hp . ':' . (string)hash_file('sha256', $hp);
        }
        $stamp = hash('sha256', implode("\n", $stampParts));
        $stampFile = $buildDir . '/build.stamp';
        $archiveReady = $archive === null || is_file($buildDir . '/' . $archive);
        if (is_file($stampFile) && (string)file_get_contents($stampFile) === $stamp && $archiveReady) {
            return true; // 缓存命中且归档产物在（工具链已随引用参数回填）
        }

        // 失效：清空产物目录重建
        foreach (glob($buildDir . '/*.o') ?: [] as $f) {
            @unlink($f);
        }
        if ($archive !== null && is_file($buildDir . '/' . $archive)) {
            @unlink($buildDir . '/' . $archive);
        }

        $flags = array_merge(['-std=c++17', '-O2', '-fPIC'], $cxxflags);
        foreach ($includes as $inc) {
            $flags[] = '-I' . rtrim(str_replace('\\', '/', $pkgRoot), '/') . '/' . $inc;
        }

        $objects = [];
        foreach ($cxx as $src) {
            // 带包内相对路径哈希，防止 src/a/x.cpp 与 src/b/x.cpp 共用 x.o 互相覆盖
            $relKey = str_replace('\\', '/', $src);
            $stem = pathinfo(basename($src), PATHINFO_FILENAME);
            $obj = $buildDir . '/' . $stem . '-' . substr(sha1($relKey), 0, 12) . '.o';
            $cmd = array_merge([$tool], $flags, ['-c', $pkgRoot . '/' . $src, '-o', $obj]);
            $escaped = implode(' ', array_map('escapeshellarg', $cmd));
            [$code, , $stderr] = self::runCmd($escaped);
            if ($code !== 0) {
                $err = "[build] {$tool} failed for {$src}:\n" . $stderr;
                return false;
            }
            $objects[] = $obj;
        }

        if ($archive !== null) {
            $archPath = $buildDir . '/' . $archive;
            $cmd = array_merge([$archBin, 'rcs', $archPath], $objects);
            $escaped = implode(' ', array_map('escapeshellarg', $cmd));
            [$code, , $stderr] = self::runCmd($escaped);
            if ($code !== 0) {
                $err = "[build] archiver failed ({$archBin}) for {$archive}:\n" . $stderr
                    . "\n(set the AR environment variable for cross builds; on Windows ensure MinGW/MSYS ar is on PATH)";
                return false;
            }
        }

        if (@file_put_contents($stampFile, $stamp) === false) {
            // stamp 写失败非致命：下次重建（产物已可用）
        }
        return true;
    }

    /**
     * 归档器选择：AR env 显式优先（交叉构建入口）→ 从 CXX 前缀推导同前缀 ar（可用时）→ PATH ar。
     */
    private static function pickArchiver(string $tool): string
    {
        $env = getenv('AR');
        if (is_string($env) && trim($env) !== '') {
            return trim($env); // 显式指定不可用时不静默回退（与 CXX 规则一致）
        }
        foreach (['clang++', 'g++', 'c++'] as $suffix) {
            if (str_ends_with(strtolower($tool), $suffix)) {
                $candidate = substr($tool, 0, strlen($tool) - strlen($suffix)) . 'ar';
                if ($candidate !== 'ar' && self::toolAvailable($candidate)) {
                    return $candidate;
                }
                break;
            }
        }
        return 'ar';
    }

    /**
     * 收集包构建相关头文件（include 目录递归 + 各源文件所在目录递归，去重排序）。
     * @param list<string> $includes @param list<string> $cxx @return list<string>
     */
    private static function collectHeaderFiles(string $pkgRoot, array $includes, array $cxx): array
    {
        $dirs = [];
        foreach ($includes as $inc) {
            $dirs[] = rtrim($pkgRoot . '/' . $inc, '/');
        }
        foreach ($cxx as $src) {
            $dirs[] = rtrim($pkgRoot . '/' . dirname(str_replace('\\', '/', $src)), '/');
        }
        $headers = [];
        foreach (array_unique($dirs) as $dir) {
            if (!is_dir($dir)) {
                continue;
            }
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            );
            foreach ($it as $f) {
                if (!$f->isFile()) {
                    continue;
                }
                $p = str_replace('\\', '/', $f->getPathname());
                if (str_contains($p, '/.tphp-build/') || str_contains($p, '/.git/')) {
                    continue;
                }
                $ext = strtolower($f->getExtension());
                if ($ext !== '' && !in_array($ext, ['h', 'hpp', 'hh', 'hxx', 'inc'], true)) {
                    continue;
                }
                $headers[$p] = true;
            }
        }
        $out = array_keys($headers);
        sort($out, SORT_STRING);
        return $out;
    }

    /** 工具链选择：CXX env → c++ → g++ → clang++（首个 `--version` 成功者）。 */
    private static function pickToolchain(): ?string
    {
        $env = getenv('CXX');
        if ($env !== false && $env !== '') {
            if (self::toolAvailable($env)) {
                return $env;
            }
            return null; // 显式指定的工具链不可用：不静默回退
        }
        foreach (['c++', 'g++', 'clang++'] as $name) {
            if (self::toolAvailable($name)) {
                return $name;
            }
        }
        return null;
    }

    /**
     * 安装期工具链探测（RFC §10.2/§11.5）：包声明 build 时 install 调用，
     * 缺失只警告不阻断（硬错误在激活编译期）；返回实际工具链或 null。
     */
    public static function probeToolchain(): ?string
    {
        return self::pickToolchain();
    }

    /**
     * 工具可用性：`--version` 成功即可用；工具若不支持 `--version`（macOS 系统 ar
     * 属 cctools，报 unknown option 退出非 0）则退回存在性探测——命令确实存在即
     * 放行，真正的失败由后续实际调用显式报出。两个探测都不过才判不可用
     * （显式指定的坏工具不静默回退，与 CXX/AR 规则一致）。
     */
    private static function toolAvailable(string $tool): bool
    {
        if (isset(self::$toolChecked[$tool])) {
            return true;
        }
        [$code] = self::runCmd(escapeshellarg($tool) . ' --version');
        if ($code !== 0) {
            [$pcode] = self::runCmd(self::existenceProbe($tool));
            if ($pcode !== 0) {
                return false;
            }
        }
        self::$toolChecked[$tool] = true;
        return true;
    }

    /**
     * 存在性探测命令：带路径分隔符的用文件系统判断（Windows 的 `where` 不接受
     * 含盘符的完整路径，报 Invalid pattern），裸名字走 PATH 搜索。
     */
    private static function existenceProbe(string $tool): string
    {
        $hasPath = strpbrk($tool, '/\\') !== false;
        if (PHP_OS_FAMILY === 'Windows') {
            return $hasPath
                ? 'if exist ' . escapeshellarg($tool) . ' (exit /b 0) else (exit /b 1)'
                : 'where ' . escapeshellarg($tool);
        }
        return $hasPath
            ? 'test -x ' . escapeshellarg($tool)
            : 'command -v ' . escapeshellarg($tool);
    }

    /** 目标是否与宿主一致（交叉判断：native 目标组合免 CXX）。 */
    private static function isNativeTarget(Pref $pref): bool
    {
        $hostOs = strtolower(PHP_OS_FAMILY);
        // os 不同宿主即交叉（双 windows 时两侧相等，首子句已覆盖——第二子句恒假冗余）
        if ($pref->os !== $hostOs) {
            return false;
        }
        $m = strtolower(php_uname('m'));
        $hostArch = str_contains($m, 'arm64') || str_contains($m, 'aarch64') ? 'arm64'
            : (str_contains($m, '64') ? 'x86_64' : 'i386');
        return $pref->arch === $hostArch;
    }

    /**
     * 运行外部命令并捕获输出（构建工具调用专用；无超时——构建工具自行终止）。
     * @return array{0:int, 1:string, 2:string} [exit code, stdout, stderr]
     */
    private static function runCmd(string $cmd): array
    {
        return ProcRunner::run($cmd);
    }
}
