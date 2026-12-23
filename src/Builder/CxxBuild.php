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
 *  - 缓存：`.tphp-build/build.stamp` 记录（源列表+mtime+flags+工具链+目标），
 *    stamp 未变直接复用产物；变了则清空重建；
 *  - 工具链：`CXX` 环境变量优先（交叉构建入口）→ `c++` → `g++` → `clang++`；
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

        $buildDir = rtrim(str_replace('\\', '/', $pkgRoot), '/') . '/.tphp-build';
        if (!is_dir($buildDir) && !@mkdir($buildDir, 0777, true) && !is_dir($buildDir)) {
            $err = "[fs] cannot create build directory: {$buildDir}";
            return false;
        }

        // stamp：源列表 + mtime + flags + 工具链 + 目标 —— 任何变化全量重建
        $stampParts = [implode('|', $cxx), implode('|', $includes), implode('|', $cxxflags),
            $tool, $pref->os . '-' . $pref->arch, (string)$archive];
        foreach ($cxx as $src) {
            $stampParts[] = (string)@filemtime($pkgRoot . '/' . $src);
        }
        $stamp = hash('sha256', implode("\n", $stampParts));
        $stampFile = $buildDir . '/build.stamp';
        if (is_file($stampFile) && (string)file_get_contents($stampFile) === $stamp) {
            return true; // 缓存命中（工具链已随引用参数回填；stamp 内含工具链名）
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
            $base = basename($src);
            $dot = strrpos($base, '.');
            $obj = $buildDir . '/' . substr($base, 0, $dot) . '.o';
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
            $archBin = PHP_OS_FAMILY === 'Windows' ? 'ar' : 'ar';
            $cmd = array_merge([$archBin, 'rcs', $archPath], $objects);
            $escaped = implode(' ', array_map('escapeshellarg', $cmd));
            [$code, , $stderr] = self::runCmd($escaped);
            if ($code !== 0) {
                $err = "[build] ar failed for {$archive}:\n" . $stderr
                    . "\n(build.archive requires the ar tool, e.g. from MinGW/MSYS on Windows)";
                return false;
            }
        }

        if (@file_put_contents($stampFile, $stamp) === false) {
            // stamp 写失败非致命：下次重建（产物已可用）
        }
        return true;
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

    private static function toolAvailable(string $tool): bool
    {
        if (isset(self::$toolChecked[$tool])) {
            return true;
        }
        [$code] = self::runCmd(escapeshellarg($tool) . ' --version');
        if ($code !== 0) {
            return false;
        }
        self::$toolChecked[$tool] = true;
        return true;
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
        $proc = proc_open($cmd, [
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes);
        if (!is_resource($proc)) {
            return [1, '', 'cannot start process'];
        }
        // Windows 管道非阻塞不可靠：stream_select 轮询防死锁（与 tests/pkg.php 同法）
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $stdout = '';
        $stderr = '';
        while (true) {
            $r = [$pipes[1], $pipes[2]];
            $w = null;
            $e = null;
            $sel = @stream_select($r, $w, $e, 0, 100000);
            if ($sel !== false && $sel > 0) {
                foreach ($r as $idx => $stream) {
                    $chunk = (string)fread($stream, 65536);
                    if ($idx === 0) {
                        $stdout .= $chunk;
                    } else {
                        $stderr .= $chunk;
                    }
                }
            }
            $st = proc_get_status($proc);
            if (!$st['running']) {
                while (($chunk = (string)fread($pipes[1], 65536)) !== '') {
                    $stdout .= $chunk;
                }
                while (($chunk = (string)fread($pipes[2], 65536)) !== '') {
                    $stderr .= $chunk;
                }
                $code = $st['exitcode'];
                break;
            }
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
        return [$code, $stdout, $stderr];
    }
}
