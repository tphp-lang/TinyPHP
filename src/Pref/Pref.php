<?php

declare(strict_types=1);

namespace Tphp\Pref;

use Tphp\Pkg\Manifest;

/**
 * 编译选项。
 *
 * 用法（doc/ops/compiler.md）：
 *   tphp [build|run] [file.tp ... | .] [指令]
 *
 * 动作命令为位置参数（非 .tp 后缀的 build/run 词）；缺省 = build。
 * `.` 展开为当前目录的全部 *.tp 文件（跳过 vendor/build/ext/.git/隐藏目录、
 * tphp.json 的 ignore 条目以及默认 scripts/、tests/、.tphp-build/，按名称排序）。
 */
final class Pref
{
    /** 动作命令词（位置参数识别；文件必须 .tp，天然消歧）。 */
    public const ACTIONS = ['build', 'run'];

    /** 支持的目标平台（自带 TCC 交叉编译器覆盖这些组合）。 */
    public const TARGETS = [
        'windows' => ['x86_64', 'i386'],
        'linux' => ['x86_64', 'arm64'],
        'freestanding' => ['arm', 'arm64', 'x86_64'], // 裸机/RTOS（M2 §3.1）：arm = armv7 32 位（newlib 常见目标）
        'android' => ['arm64', 'arm'], // Android（doc/ops/android-target.md）：arm64 = arm64-v8a，arm = armeabi-v7a
        'darwin' => ['x86_64', 'arm64'],
    ];

    /**
     * @param list<string> $inputs 输入 .tp 文件（`.` 已展开）
     * @param list<string> $cflags 透传给 C 编译器的额外参数
     * @param list<string> $errors 参数用法错误
     */
    private function __construct(
        public readonly string $action,        // build | run
        public readonly array $inputs,
        public readonly ?string $output,
        public readonly bool $emitC,
        public readonly bool $run,             // action === 'run'
        public readonly string $cc,
        public readonly string $os,
        public readonly string $arch,
        public readonly bool $noMain,
        public readonly bool $shared,           // -shared：产出动态库给 C 调用（规范 18 章）
        public readonly array $cflags,
        public readonly bool $memStats,
        public readonly bool $help,
        public readonly bool $version,
        public readonly ?string $config,        // --config：APK 打包配置（android.json，Android 目标用）
        public readonly array $errors,
    ) {}

    public static function parse(array $argv): self
    {
        $inputs = [];
        $output = null;
        $emitC = false;
        $action = '';
        $runFlag = false;
        $memStats = false;
        $cc = 'tcc';
        $noMain = false;
        $shared = false;
        $configPath = null;
        // 默认 -O2（发布级优化）：实测计算基准 tcc 默认无 -O 212ms → -O2 150ms
        //（-29%）；生成代码在 gcc -O2 下与手写 C 逐毫秒持平（38ms vs 38ms）。
        // 放数组头——--cflag 后传的 -O* 由 C 编译器按最后者生效，用户可覆盖（如 --cflag -O0）
        $cflags = ['-O2'];
        $help = false;
        $version = false;
        $errors = [];
        $explicitOs = null;
        $explicitArch = null;

        $args = array_slice($argv, 1);
        $count = count($args);
        for ($i = 0; $i < $count; $i++) {
            $arg = $args[$i];
            if ($arg === '-h' || $arg === '--help') {
                $help = true;
            } elseif ($arg === '-v' || $arg === '--version') {
                $version = true;
            } elseif ($arg === '--emit-c') {
                $emitC = true;
            } elseif ($arg === '--mem-stats') {
                $memStats = true;
            } elseif ($arg === '--no-main') {
                $noMain = true;
            } elseif ($arg === '-shared' || $arg === '--shared') {
                // -shared 为规范 18 章 §7 的规范形式；--shared 为兼容别名
                $shared = true;
            } elseif ($arg === 'build' || $arg === 'run') {
                // 动作命令（位置参数；文件必须是 *.tp，非 *.tp 的动作词无歧义）
                if ($action === '') {
                    $action = $arg;
                } else {
                    $errors[] = "duplicate action command: {$action} and {$arg}";
                }
            } elseif ($arg === '-o') {
                if ($i + 1 >= $count) {
                    $errors[] = '-o requires an argument: -o <output path>';
                    break;
                }
                $output = $args[++$i];
            } elseif ($arg === '--cc') {
                if ($i + 1 >= $count) {
                    $errors[] = '--cc requires an argument: --cc <name>';
                    break;
                }
                $cc = $args[++$i];
            } elseif ($arg === '--config') {
                if ($i + 1 >= $count) {
                    $errors[] = '--config requires an argument: --config <android.json path>';
                    break;
                }
                $configPath = $args[++$i];
            } elseif ($arg === '--cflag') {
                if ($i + 1 >= $count) {
                    $errors[] = '--cflag requires an argument: --cflag <arg>';
                    break;
                }
                $cflags[] = $args[++$i];
            } elseif ($arg === '-os' || $arg === '-arch') {
                if ($i + 1 >= $count) {
                    $errors[] = "{$arg} requires an argument";
                    break;
                }
                if ($arg === '-os') {
                    $explicitOs = $args[++$i];
                } else {
                    $explicitArch = $args[++$i];
                }
            } elseif (str_starts_with($arg, '-o')) {
                $output = substr($arg, 2);
            } elseif (str_starts_with($arg, '-')) {
                $errors[] = "unknown option: {$arg}";
            } elseif ($arg === '.' || $arg === './') {
                // 当前目录**递归**收集全部 *.tp（跳过 vendor/build/.git 与隐藏目录），按路径排序
                $files = self::tpFilesRecursive('.');
                if ($files === []) {
                    $errors[] = 'no .tp files in the current directory';
                }
                foreach ($files as $file) {
                    $inputs[] = $file;
                }
            } elseif (strtolower(substr($arg, -3)) !== '.tp') {
                $errors[] = "file must be a *.tp file: {$arg}";
            } else {
                $inputs[] = $arg;
            }
        }

        // 动作归一：位置命令，缺省 build
        if ($action === '') {
            $action = 'build';
        }
        $runFlag = $action === 'run';

        if (!$help && !$version && $inputs === []) {
            $errors[] = 'missing input files (one or more .tp files, or . for the current directory)';
        }

        // tcc / gcc / clang 三种 C 后端；freestanding 工具链 arm-none-eabi-gcc 可显式指定
        //（freestanding 默认值同款；Cc 的 noTcc 提示与帮助文本均引导 --cc 显式给）
        if (!in_array($cc, ['tcc', 'gcc', 'clang', 'arm-none-eabi-gcc'], true)) {
            $errors[] = "unsupported C compiler: {$cc} (choose tcc / gcc / clang / arm-none-eabi-gcc)";
        }

        if ($shared && $runFlag) {
            $errors[] = '-shared builds a dynamic library and cannot be combined with run';
        }

        // 目标解析：默认本机系统 + 本机架构；只指定 -os 时架构默认 x86_64
        [$os, $arch] = self::resolveTarget($explicitOs, $explicitArch);

        if (!isset(self::TARGETS[$os])) {
            $errors[] = 'unsupported target system: ' . $os . ' (choose ' . implode(' / ', array_keys(self::TARGETS)) . ')';
        } elseif (!in_array($arch, self::TARGETS[$os], true)) {
            $errors[] = "target {$os} does not support architecture {$arch} (choose " . implode(' / ', self::TARGETS[$os]) . ')';
        }

        // --config 只对 Android 目标有意义（APK 打包配置）；其他目标给了显式报错
        if ($configPath !== null && $os !== 'android') {
            $errors[] = "--config applies to -os android only (got -os {$os})";
        }

        // freestanding 目标（M2，doc/ops/embedded.md §3.1）：默认对接
        // arm-none-eabi-gcc（newlib + semihosting，QEMU 冒烟直通控制台）；
        // x86_64 验证路径用宿主 gcc。tcc 编不了 bare-metal 目标——默认值
        // 'tcc'（未显式 --cc）在此自动替换；显式 --cc 优先。
        if ($os === 'freestanding' && $cc === 'tcc') {
            $cc = $arch === 'x86_64' ? 'gcc' : 'arm-none-eabi-gcc';
        }

        return new self($action, $inputs, $output, $emitC, $runFlag, $cc, $os, $arch, $noMain, $shared, $cflags, $memStats, $help, $version, $configPath, $errors);
    }

    /**
     * 递归收集目录下全部 *.tp（`.` 指令）。
     * 跳过 vendor / build / ext / .git 与任何以 `.` 开头的目录（隐藏），按路径排序保证稳定顺序。
     *
     * @return list<string>
     */
    private static function tpFilesRecursive(string $dir): array
    {
        $out = [];
        $skipDirs = ['vendor', 'build', 'ext', '.git'];
        $baseDir = str_replace('\\', '/', realpath($dir) ?: (string)getcwd());
        [$manifestRoot, $ignoreList] = self::resolveBuildIgnoreConfig($baseDir);
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY
        );
        foreach ($it as $f) {
            if ($f->getExtension() !== 'tp') {
                continue;
            }
            $path = str_replace('\\', '/', $f->getPathname());
            $skip = false;
            foreach (explode('/', $path) as $seg) {
                if (in_array($seg, $skipDirs, true) || (str_starts_with($seg, '.') && $seg !== '.')) {
                    $skip = true;
                    break;
                }
            }
            if ($skip) {
                continue;
            }
            // 目录输入与包清单同一黑名单口径（doc/ops/packages.md §4）：
            // 默认 scripts/ tests/ .tphp-build/ + 清单 tphp.json 的 ignore
            $scanRel = (string)preg_replace('#^\./#', '', $path);
            $absPath = $baseDir . '/' . $scanRel;
            $rel = ($manifestRoot !== '' && str_starts_with($absPath, $manifestRoot . '/'))
                ? substr($absPath, strlen($manifestRoot) + 1)
                : $scanRel;
            if (!Manifest::matchBuildIgnore($rel, $ignoreList)) {
                $out[] = $path;
            }
        }
        sort($out);
        return $out;
    }

    /**
     * 从扫描目录向上找最近的 tphp.json，返回 [清单所在目录, ignore 列表]。
     * 无清单返回 ['', []]；清单格式非法时不在此报错（由 Builder 统一报清晰诊断），按默认忽略处理。
     *
     * @return array{0:string, 1:array}
     */
    private static function resolveBuildIgnoreConfig(string $startDir): array
    {
        $dir = rtrim($startDir, '/');
        while (true) {
            if (is_file($dir . '/tphp.json')) {
                $m = null;
                $err = null;
                if (Manifest::load($dir . '/tphp.json', $m, $err) && $m !== null) {
                    return [$dir, $m->ignore];
                }
                return [$dir, []];
            }
            $parent = str_replace('\\', '/', dirname($dir));
            if ($parent === $dir || $dir === '') {
                return ['', []];
            }
            $dir = rtrim($parent, '/');
            if ($dir === '' && str_starts_with($parent, '/')) {
                $dir = '/';
            }
        }
    }

    /** @return array{string, string} */
    private static function resolveTarget(?string $explicitOs, ?string $explicitArch): array
    {
        $hostOs = strtolower(PHP_OS_FAMILY);
        $hostArch = self::normalizeArch(php_uname('m'));

        if ($explicitOs !== null) {
            $os = $explicitOs;
            // 交叉编译默认 x86_64；显式给了 -arch 则用之
            $arch = $explicitArch ?? 'x86_64';
        } else {
            $os = isset(self::TARGETS[$hostOs]) ? $hostOs : 'windows';
            $arch = $explicitArch
                ?? ($hostArch !== '' && in_array($hostArch, self::TARGETS[$os], true) ? $hostArch : 'x86_64');
        }
        return [$os, $arch];
    }

    /** 机器名 → 规范架构名。 */
    public static function normalizeArch(string $machine): string
    {
        $m = strtolower($machine);
        return match (true) {
            in_array($m, ['x86_64', 'amd64', 'x64'], true) => 'x86_64',
            in_array($m, ['arm64', 'aarch64'], true) => 'arm64',
            in_array($m, ['i386', 'i486', 'i586', 'i686', 'x86'], true) => 'i386',
            default => '',
        };
    }

    public static function usage(): string
    {
        $logo = <<<TXT

  _______             ____  __  ______ 
 /_  __(_)___  __  __/ __ \/ / / / __ \
  / / / / __ \/ / / / /_/ / /_/ / /_/ /
 / / / / / / / /_/ / ____/ __  / ____/ 
/_/ /_/_/ /_/\__, /_/   /_/ /_/_/      
            /____/          

TXT;
        // logo 用中国红（国旗红 #DE2910）；echoRgb 在非终端/管道输出时自动退化为纯文本
        return echoRgb($logo, 222, 41, 16) . <<<TXT

Usage: tphp [command] [file.tp ... | .] [options]

Input:        . (directory mode) collects all project .tp files except vendor/build/ext, dot dirs,
              tphp.json ignore entries, and default scripts/, tests/, .tphp-build/

Commands:
    build         compile to an executable (default)
    run           compile and immediately run the executable (native target only)
    pkg           package management: pkg init|add|remove|install|update|list (see: tphp pkg help)

Options:
    -o <path>     output path (default: current directory <entry filename>[.exe]; C source goes to build/ by default, or next to the output with -o)
    --emit-c      generate C source only, do not invoke the C compiler
    --mem-stats   print memory allocation/free statistics on exit (leaks=N)
    --cc <name>   C compiler: tcc (default) / gcc / clang / arm-none-eabi-gcc (freestanding default)
    -os <name>    target OS: windows / linux / darwin / android / freestanding (default: host OS)
    -arch <name>  target architecture: x86_64 (default) / i386(windows) / arm64(linux/android) / arm(android/freestanding)
    --no-main     do not generate main() (library mode, for firmware/host programs)
    -shared       build a shared library (.so/.dll/.dylib) for C hosts to link (spec 18; --shared alias accepted)
    --cflag <arg> pass arguments through to the C compiler (may be repeated; default -O2, later -O* overrides)
    --config <path> APK packaging config (android.json: package/label/version/icon/signing; -os android only;
                    default: android.json beside the entry .tp if present, else built-in defaults)

Help:
    -h, --help    show help
    -v, --version show version

    
TXT;
    }
}
