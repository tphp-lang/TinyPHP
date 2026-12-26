<?php

declare(strict_types=1);

namespace Tphp\Builder;

use Tphp\Install\Paths;
use Tphp\Pref\Pref;

/**
 * 调用 C 编译器把生成的 .c 变成产物。
 *
 * 默认用随包 TCC，按 **host × target** 选择二进制（TCC 的目标平台在编译 tcc 自身时
 * 由 TCC_TARGET_* 宏决定，交叉编译器是按目标命名的独立二进制，映射见 TCC.md）：
 *
 *   | host \ target        | windows x64         | windows i386            | linux x86_64     | linux arm64      | macOS（本机）     |
 *   |----------------------|--------------------|-------------------------|------------------|------------------|------------------|
 *   | windows              | tcc/tcc.exe        | tcc/i386-win32-tcc.exe  | tcc/x86_64-tcc.exe | tcc/arm64-tcc.exe | —                |
 *   | linux                | tcc/x86_64-win32-tcc | tcc/i386-win32-tcc    | tcc/tcc（仅同构） | tcc/tcc（仅同构） | —                |
 *   | macOS                | tcc/x86_64-win32-tcc | tcc/i386-win32-tcc    | tcc/x86_64-tcc   | tcc/arm64-tcc    | tcc/tcc（本机 Mach-O） |
 *
 * Windows/linux 交叉产物静态链接（musl / PE），不依赖目标机 libc；
 * 也可以 --cc gcc/clang 并用 --cflag 透传交叉参数。找不到随包 TCC 时**显式报错**
 * （不再静默退回 PATH——发布包必须完整）。
 */
final class Cc
{
    public static function compile(Pref $pref, string $cFile, string $exeFile, string $runtimeDir, array $cflags = [], array $extraSources = [], array $sourceFlags = [], array $libRoots = [], ?string $ccOverride = null): ?string
    {
        $tcc = null;
        if ($pref->cc === 'tcc' && $pref->os !== 'android') {
            $tcc = self::tccBinary($pref);
            if ($tcc === null) {
                return null;
            }
        }
        // Windows 可执行文件必须带 .exe：原生 tcc 即使 -o 无扩展也会自动产出 .exe，
        // 且 cmd 不会为带引号的路径补扩展名、也不会执行无扩展名文件。这里把输出路径
        // 显式归一化，保证传给 tcc 的 -o 与返回的产物路径同磁盘真实文件一致（--run 才能找到）。
        // 非 Windows 目标可执行文件无扩展名，保持原样；shared 产物按 -o 指定（.so/.dll/.dylib）。
        if ($pref->os === 'windows' && !$pref->shared) {
            if (!str_ends_with(strtolower($exeFile), '.exe')) {
                $exeFile .= '.exe';
            }
        }

        // .o 缓存（主路径 = 源旁边）：#flag 附加 .c 源先编译为对象再链接——
        // 首编一次，后续构建直接复用；发布包由打包期预热把 .o 放进各库源旁边
        //（git 不带走，拿包即免首编）。只读安装目录写不了旁边时回退用户缓存，
        // 再不可用回退源码直编（行为不变）。
        // $libRoots：库源语义根（安装根 lib/ + 激活包根，RFC §11.4）——包源
        // 同样按声明文件旗标编译，与程序的库组合无关。
        if ($libRoots === []) {
            $libRoots = [Paths::root() . '/lib'];
        }
        $objects = self::buildExtraObjects($pref, $extraSources, $sourceFlags, $runtimeDir, $cflags, $libRoots, $ccOverride);
        if ($objects !== null) {
            $extraSources = $objects;
        }

        $cmd = self::buildCommand($pref, $cFile, $exeFile, $runtimeDir, $cflags, $extraSources, $tcc, $ccOverride);
        if ($cmd === null) {
            return null;
        }
        $escaped = implode(' ', array_map('escapeshellarg', $cmd));
        echo "> {$escaped}\n";

        [$code, $stdout, $stderr] = self::runCmd($escaped);
        if ($stdout !== '') {
            echo $stdout;
        }
        if ($stderr !== '') {
            fwrite(STDERR, $stderr);
        }
        if ($code !== 0) {
            fwrite(STDERR, "TinyPHP: C compilation failed (exit code {$code})\n");
            return null;
        }
        return $exeFile;
    }

    /**
     * 执行一条编译命令。@return array{int, string, string} [code, stdout, stderr]
     */
    private static function runCmd(string $escaped): array
    {
        return ProcRunner::run($escaped);
    }

    /**
     * 把 #flag 附加 .c 源逐个解析为对象文件。
     * 每源用**其声明文件的旗标**编译（与程序的库组合无关——随包预编译对象才能
     * 对任意组合命中）；查找顺序：源旁边 → 用户缓存 → 编到源旁边（写不了回退
     * 用户缓存）。返回对象路径列表；两处都不可用返回 null → 调用方回退源码直编。
     * @param list<string> $sources @param array<string, list<string>> $sourceFlags
     * @param list<string> $cflags @param list<string> $libRoots 库源语义根
     * @return list<string>|null
     */
    private static function buildExtraObjects(Pref $pref, array $sources, array $sourceFlags, string $runtimeDir, array $cflags, array $libRoots, ?string $ccOverride = null): ?array
    {
        if ($sources === []) {
            return $sources;
        }
        // 每源编译旗标 = 公共（runtime/lib 根 include + 调用方 -I（激活包根）+ 用户/默认 C 旗标）
        // + 声明文件旗标（runtime 根沿用单命令编译时的 -I runtime；缺它时附加源
        // #include runtime 头会失败）
        $common = array_merge([
            '-I' . self::normPath($runtimeDir),
            '-I' . self::normPath(Paths::root() . '/lib'),
        ], self::includeDirsOf($cflags), $pref->cflags);
        $globalFlags = self::compileOnlyFlags(array_merge($cflags, $pref->cflags));
        $libRoots = array_map(fn ($r) => self::normPath($r) . '/', $libRoots);
        $out = [];
        foreach ($sources as $src) {
            if (!str_ends_with($src, '.c')) {
                $out[] = $src;
                continue;
            }
            $srcAbs = self::normPath(realpath($src) ?: $src);
            // 安装库/包源（可能随包预编译）按声明文件旗标编译——与程序库组合无关，
            // 签名才可跨组合命中；用户附加源沿用旧单命令语义：#flag 汇总全局生效
            //（跨文件 -I/-D 可见；否则 main.tp 的 -I 对另一文件声明的 .c 不可见）
            $isLibSource = false;
            foreach ($libRoots as $prefix) {
                if (str_starts_with($srcAbs, $prefix)) {
                    $isLibSource = true;
                    break;
                }
            }
            $extra = $isLibSource
                ? ($sourceFlags[$src] ?? [])
                : array_merge($globalFlags, $sourceFlags[$src] ?? []);
            $compileFlags = self::compileOnlyFlags(array_merge($common, $extra));
            $o = self::resolveObject($pref, $src, $compileFlags, $ccOverride);
            if ($o === null) {
                return null;
            }
            $out[] = $o;
        }
        return $out;
    }

    /** 提取旗标列表中的 -I 项（激活包根等，随调用方传入进入每源编译旗标）。 @return list<string> */
    private static function includeDirsOf(array $flags): array
    {
        $out = [];
        foreach ($flags as $f) {
            if (str_starts_with($f, '-I')) {
                $out[] = $f;
            }
        }
        return $out;
    }

    /**
     * 解析单个源的对象文件：源旁边（CI 打包预热/本机首编的主路径）→ 用户缓存
     * （只读安装目录的兜底）→ 编到源旁边（写不了再编到用户缓存）。
     * 旁边文件名带目标段 `<base>.<os>-<arch>.o`——交叉/多目标产物共存不互踢；
     * 旗标签名（.o.args）含编译器与归一化旗标，换 --cc/改旗标即重编覆盖旁边。
     * 签名 = 源身份（安装根相对路径）+ 目标 os/arch/编译器 + 旗标（根路径归一），
     * 与安装位置无关，随包 .o 才能在用户机器命中。
     */
    private static function resolveObject(Pref $pref, string $src, array $compileFlags, ?string $ccOverride = null): ?string
    {
        $root = self::normPath(Paths::root());
        $srcAbs = self::normPath(realpath($src) ?: $src);
        $srcId = str_starts_with($srcAbs, $root . '/') ? substr($srcAbs, strlen($root) + 1) : $srcAbs;
        $effCc = $ccOverride ?? $pref->cc; // 有效编译器（ccOverride 优先）
        // 签名含编译器：源旁 .o 为单文件名（无 cc 后缀），不含 cc 则 tcc 产物会被
        // gcc/clang 轨道误命中（实测：tcc COFF 链入 gcc 轨道 ld 报 37）。
        $sig = str_replace($root, '<ROOT>', implode(' ', $compileFlags)) . ' [cc=' . $effCc . ']';
        $key = sha1($srcId . '|' . $pref->os . '/' . $pref->arch . '/' . $effCc . '|' . $sig);
        $base = basename($src, '.c');
        $local = dirname($srcAbs) . '/' . $base . '.' . $pref->os . '-' . $pref->arch . '.o';
        $userCache = self::objectCacheDir();
        $cached = $userCache === null ? null : $userCache . '/' . substr($key, 0, 16) . '-' . $base . '.o';

        // 1) 源旁边（主路径：直观可查、打包预热落点）
        if (self::objectFresh($local, $sig, $srcAbs, $compileFlags)) {
            return $local;
        }
        // 2) 用户缓存（多旗标组合以 hash 名共存；命中时回填旁边，让预热/首编产物
        //    落到源旁——只读安装目录回填失败则直接用缓存路径）
        if ($cached !== null && self::objectFresh($cached, $sig, $srcAbs, $compileFlags)) {
            if (!is_file($local) && @copy($cached, $local)) {
                @copy($cached . '.args', $local . '.args');
                return $local;
            }
            return $cached;
        }
        // 3) 编到源旁边；写不了（只读安装目录）→ 用户缓存；再失败 → null 直编
        if (self::buildObject($pref, $src, $compileFlags, $local, $sig, $ccOverride) !== null) {
            return $local;
        }
        if ($cached !== null) {
            return self::buildObject($pref, $src, $compileFlags, $cached, $sig, $ccOverride);
        }
        return null;
    }

    /** 对象缓存条目有效性：文件在 + 旗标签名一致 + 不旧于源/依赖头。 */
    private static function objectFresh(string $o, string $sig, string $srcAbs, array $compileFlags): bool
    {
        return is_file($o)
            && is_file($o . '.args')
            && file_get_contents($o . '.args') === $sig
            && filemtime($o) >= self::depsMtime($srcAbs, $compileFlags);
    }

    /** 编译单源到目标 .o 并写旗标签名；失败返回 null（已打印错误）。 */
    private static function buildObject(Pref $pref, string $src, array $compileFlags, string $o, string $sig, ?string $ccOverride = null): ?string
    {
        $cc = $ccOverride ?? ($pref->cc === 'tcc' ? (self::tccBinary($pref) ?? 'tcc') : $pref->cc);
        $extra = $pref->cc !== 'tcc' ? ['-Wno-incompatible-pointer-types'] : [];
        $cmd = array_merge([$cc], $extra, $compileFlags, ['-c', $src, '-o', $o]);
        $escaped = implode(' ', array_map('escapeshellarg', $cmd));
        [$code, $stdout, $stderr] = self::runCmd($escaped);
        if ($code !== 0) {
            // 静默返回 null → 调用方回退整源直编（真实错误由最终编译命令报告；
            // 缓存失败但回退成功的组合不该向用户抛一条误导性错误）
            return null;
        }
        @file_put_contents($o . '.args', $sig);
        return $o;
    }

    /** 用户级 .o 缓存目录（TPHP_OCACHE 覆盖，默认 ~/.tinyphp/o-cache）；不可用返回 null。 */
    private static function objectCacheDir(): ?string
    {
        $dir = getenv('TPHP_OCACHE');
        if ($dir === false || $dir === '') {
            $home = getenv('XDG_CACHE_HOME');
            if ($home === false || $home === '') {
                $home = getenv('USERPROFILE') ?: getenv('HOME');
            }
            if ($home === false || $home === '') {
                return null;
            }
            $dir = rtrim($home, '/\\') . '/.tinyphp/o-cache';
        }
        if (!is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) {
            return null;
        }
        return self::normPath($dir);
    }

    private static function normPath(string $p): string
    {
        return str_replace('\\', '/', $p);
    }

    /** 源文件 + 依赖头的最新 mtime（源目录树与 -I 目录下的 *.h）。 */
    private static function depsMtime(string $srcAbs, array $compileFlags): int
    {
        $roots = [dirname($srcAbs)];
        foreach ($compileFlags as $f) {
            if (str_starts_with($f, '-I')) {
                $d = substr($f, 2);
                if ($d !== '' && is_dir($d)) {
                    $roots[] = $d;
                }
            }
        }
        $max = is_file($srcAbs) ? filemtime($srcAbs) : 0;
        foreach ($roots as $root) {
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            );
            foreach ($it as $f) {
                if ($f->isFile() && strtolower($f->getExtension()) === 'h') {
                    $max = max($max, $f->getMTime());
                }
            }
        }
        return $max;
    }

    /**
     * 链接期「迟绑定」输入：必须排在目标文件之后（GNU ld 单遍扫描，库在目标
     * 之前时无未决符号可挂靠——`#flag "x.a"` 排在 main.c 前 g++ 实测
     * `undefined reference`，clang/lld 碰巧能吃所以本机不易暴露）。
     * 覆盖 `-l<name>` 与引号路径词形态的静态/共享库归档（规范 18 章 #flag）。
     */
    private static function isLateLinkInput(string $flag): bool
    {
        if (str_starts_with($flag, '-l')) {
            return true;
        }
        $lower = strtolower($flag);
        foreach (['.a', '.lib', '.so', '.dylib', '.dll', '.tbd'] as $ext) {
            if (str_ends_with($lower, $ext)) {
                return true;
            }
        }
        return false;
    }

    /** 从旗标集分离出可参与 -c 编译的部分（剔除 -l/-L/-Wl 链接专用旗标、-framework 对与库归档路径）。 @return list<string> */
    private static function compileOnlyFlags(array $allFlags): array
    {
        $out = [];
        $count = count($allFlags);
        for ($i = 0; $i < $count; $i++) {
            $flag = $allFlags[$i];
            if ($flag === '-framework') {
                $i++; // 连名字一起跳过（链接专用；TCC -c 会把名字当输入文件）
                continue;
            }
            if (str_ends_with($flag, '.c')
                || str_starts_with($flag, '-l')
                || str_starts_with($flag, '-L')
                || str_starts_with($flag, '-Wl,')
                || self::isLateLinkInput($flag)) {
                continue;
            }
            $out[] = $flag;
        }
        return $out;
    }

    /** @return list<string> */
    private static function buildCommand(Pref $pref, string $cFile, string $exeFile, string $runtimeDir, array $cflags = [], array $extraSources = [], ?string $tcc = null, ?string $ccOverride = null): ?array
    {
        $cmd = [$ccOverride ?? ($pref->cc === 'tcc' ? ($tcc ?? 'tcc') : $pref->cc)];
        if ($pref->cc !== 'tcc') {
            // GCC 14 把 -Wincompatible-pointer-types 升为 error；生成 C 的两类
            // 指针形式不合法经设计保证安全（vtable 前缀布局的子类→父类指针复用、
            // cfun 签名与 libc 原型的 const 差异——18 章 cfun 无 const 修饰且 ABI
            // 一致），tcc 主线同宽松——gcc/clang 轨道对齐 tcc，不作阻断
            $cmd[] = '-Wno-incompatible-pointer-types';
        }
        if ($pref->os === 'android') {
            // Android 目标：NDK clang + bionic libc + 共享库（NativeActivity）
            $ndk = self::ndkClang($pref->arch);
            if ($ndk === null) {
                return null;   // 原因已由 ndkClang 打印
            }
            $cmd[0] = $ndk;
            $cmd[] = '-fPIC';
            $cmd[] = '-shared';  // NativeActivity 需要 .so
            $cmd[] = '-landroid';
            $cmd[] = '-llog';
            $ndkRoot = getenv('ANDROID_NDK');
            if ($ndkRoot !== false && $ndkRoot !== '' && is_dir($ndkRoot)) {
                $glueDir = $ndkRoot . '/sources/android/native_app_glue';
                $cmd[] = '-I' . $glueDir;
                $cmd[] = $glueDir . '/android_native_app_glue.c';
            }
        }
        if ($pref->os === 'freestanding') {
            // M2 §3.1：freestanding 变体——免 libc 头假设（自供内存函数/输出钩子）；
            // arm-none-eabi + rdimon（semihosting）：_write/_exit 直通 QEMU -semihosting 控制台。
            // -mcpu=cortex-a9：QEMU vexpress 冒烟默认——GCC 默认目标无独占指令，
            // __atomic 落 libatomic（newlib 无）；按目标板 --cflag -mcpu 覆盖（后者生效）
            $cmd[] = '-ffreestanding';
            if (str_contains($pref->cc, 'arm-none-eabi')) {
                $cmd[] = '--specs=rdimon.specs';
                if ($pref->arch === 'arm') {
                    $cmd[] = '-mcpu=cortex-a9';
                    // 链接地址：arm-none-eabi 默认 0；QEMU vexpress-a9 的 RAM
                    //（vexpress.highmem）在 0x60000000——QEMU 实现与真实板0x80000000
                    // 不同，monitor 'info mtree' 实测。实板按链接脚本 -Wl,-Ttext=... 覆盖
                    $cmd[] = '-Wl,-Ttext=0x60000000';
                }
            }
        }
        if ($pref->shared) {
            $cmd[] = '-shared'; // 动态库（规范 18 章 §7：tcc/gcc/clang 通吃）
        }
        $cmd[] = '-o';
        $cmd[] = $exeFile;
        $cmd[] = '-I';
        $cmd[] = $runtimeDir;
        // 附加源文件中的 .c 项不作为编译器选项传递（已提升为 extraSources，避免重复编译）
        // -l* 与库归档路径词必须移到输入文件之后：GNU ld 按命令行顺序扫描，库排在
        // 目标文件之前时无未决符号可挂靠——binutils 2.46 (MinGW64) 实测
        // 直接崩溃（exit code 为崩溃码低字节，如 5/37），且无任何诊断输出；
        // `#flag "x.a"` 引号路径同理（g++ 实测 undefined reference，clang/lld
        // 碰巧能吃所以换工具链才暴露）；tcc/lld 对顺序不敏感，后置同样有效。
        $libFlags = [];
        $flags = array_merge($cflags, $pref->cflags);
        if (($ccOverride ?? $pref->cc) === 'tcc' && $pref->os === 'darwin') {
            $flags = self::rewriteDarwinFrameworksForTcc($flags);
            if ($flags === null) {
                return null;
            }
        }
        foreach ($flags as $flag) {
            if (str_ends_with($flag, '.c')) {
                continue;
            }
            if (self::isLateLinkInput($flag)) {
                $libFlags[] = $flag;
                continue;
            }
            $cmd[] = $flag;
        }
        foreach ($extraSources as $src) {
            $cmd[] = $src;
        }
        $cmd[] = $cFile;
        foreach ($libFlags as $lib) {
            $cmd[] = $lib;
        }
        // Linux/macOS 的 libm（pow/sqrt 等数学符号）不在默认链接集，需显式 -lm；
        // 且 -lm 必须排在引用它的目标文件（即 $cFile）之后。Windows 的 msvcrt 已内联这些符号，无需 -lm。
        if ($pref->os !== 'windows') {
            $cmd[] = '-lm';
        }
        return $cmd;
    }

    /**
     * TCC 不支持 `-framework Name`：参数解析把 `-framework` 当 `-f` 选项、
     * 把 Name 当输入文件（报 "file 'Cocoa' not found"）。macOS 下将每个
     * `-framework Name` 对替换为当前 SDK 内的 `Name.framework/Name.tbd`
     * 绝对路径——TCC 的 Mach-O 后端可直接读取 `.tbd` stub。
     * 另：SDK 的 libobjc 存根名是 `libobjc.A.tbd`，TCC `-lobjc` 只找
     * `libobjc.tbd`/`libobjc.dylib`/`libobjc.a`，同样改写为绝对路径。
     *
     * @param list<string> $flags
     * @return list<string>|null 无法定位 SDK/框架时打印错误并返回 null
     */
    private static function rewriteDarwinFrameworksForTcc(array $flags): ?array
    {
        $out = [];
        $sdk = null;
        $count = count($flags);
        for ($i = 0; $i < $count; $i++) {
            if ($flags[$i] === '-lobjc') {
                $stub = self::darwinObjcStub($sdk);
                if ($stub === null) {
                    fwrite(STDERR, "TinyPHP: macOS libobjc stub (libobjc.A.tbd) not found in the active SDK;"
                        . " use --cc clang/gcc\n");
                    return null;
                }
                $out[] = $stub;
                continue;
            }
            if ($flags[$i] !== '-framework') {
                $out[] = $flags[$i];
                continue;
            }
            if ($i + 1 >= $count) {
                fwrite(STDERR, "TinyPHP: -framework requires a framework name\n");
                return null;
            }
            $name = $flags[++$i];
            $stub = self::darwinFrameworkStub($name, $sdk);
            if ($stub === null) {
                fwrite(STDERR, "TinyPHP: macOS framework '{$name}' not found in the active SDK;"
                    . " use --cc clang/gcc or pass its .tbd/.dylib path directly\n");
                return null;
            }
            $out[] = $stub;
        }
        return $out;
    }

    /** 在当前 macOS SDK 定位 framework 的 .tbd stub（供 TCC 直接加载）。 */
    private static function darwinFrameworkStub(string $name, ?string &$sdk): ?string
    {
        if (preg_match('/^[A-Za-z0-9_.+-]+$/', $name) !== 1) {
            return null;
        }
        $sdk = self::darwinSdkPath($sdk);
        if ($sdk === null) {
            return null;
        }
        $framework = $name . '.framework';
        foreach ([
            $sdk . '/System/Library/Frameworks/' . $framework,
            $sdk . '/System/Library/PrivateFrameworks/' . $framework,
        ] as $dir) {
            foreach ([
                $dir . '/' . $name . '.tbd',
                $dir . '/Versions/Current/' . $name . '.tbd',
                $dir . '/Versions/A/' . $name . '.tbd',
            ] as $candidate) {
                if (is_file($candidate)) {
                    return str_replace('\\', '/', $candidate);
                }
            }
        }
        return null;
    }

    /** 在当前 macOS SDK 定位 libobjc 的 .tbd stub（SDK 实际文件名多为 libobjc.A.tbd）。 */
    private static function darwinObjcStub(?string &$sdk): ?string
    {
        $sdk = self::darwinSdkPath($sdk);
        if ($sdk === null) {
            return null;
        }
        foreach ([
            $sdk . '/usr/lib/libobjc.tbd',
            $sdk . '/usr/lib/libobjc.A.tbd',
        ] as $candidate) {
            if (is_file($candidate)) {
                return str_replace('\\', '/', $candidate);
            }
        }
        return null;
    }

    /** 定位当前 macOS SDK 根（SDKROOT → xcrun → 常见安装位置）。 */
    private static function darwinSdkPath(?string &$cache): ?string
    {
        if ($cache !== null) {
            return $cache;
        }
        $env = getenv('SDKROOT');
        if (is_string($env) && $env !== '' && is_dir($env)) {
            return $cache = rtrim(str_replace('\\', '/', $env), '/');
        }
        [$code, $stdout] = ProcRunner::run('xcrun --sdk macosx --show-sdk-path', 10.0);
        $path = trim($stdout);
        if ($code === 0 && $path !== '' && is_dir($path)) {
            return $cache = rtrim(str_replace('\\', '/', $path), '/');
        }
        foreach ([
            '/Library/Developer/CommandLineTools/SDKs/MacOSX.sdk',
            '/Applications/Xcode.app/Contents/Developer/Platforms/MacOSX.platform/Developer/SDKs/MacOSX.sdk',
        ] as $dir) {
            if (is_dir($dir)) {
                return $cache = $dir;
            }
        }
        return null;
    }

    /** 按 host × target 选择随包 TCC 二进制；不可用返回 null（已打印错误）。 */
    private static function tccBinary(Pref $pref): ?string
    {
        $dir = Paths::root() . '/tcc';
        $hostOs = strtolower(PHP_OS_FAMILY); // windows / linux / darwin
        $hostArch = Pref::normalizeArch(php_uname('m'));
        $suffix = $hostOs === 'windows' ? '.exe' : '';
        $target = $pref->os . '/' . $pref->arch;

        if ($pref->os === 'freestanding') {
            return self::noTcc($target, $hostOs, 'freestanding targets need arm-none-eabi-gcc or gcc (use --cc)');
        }

        if ($pref->os === 'windows') {
            if ($pref->arch === 'i386') {
                return self::bundled($dir . '/i386-win32-tcc' . $suffix, $target, $hostOs, 'the bundled TCC package does not include the i386-win32 cross compiler (use --cc)');
            }
            return self::bundled(
                $hostOs === 'windows' ? $dir . '/tcc.exe' : $dir . '/x86_64-win32-tcc' . $suffix,
                $target,
                $hostOs,
                $hostOs === 'windows'
                    ? 'the bundled TCC package is incomplete (missing tcc.exe; it must contain the tcc/ directory)'
                    : 'the bundled TCC package does not include the x86_64-win32 cross compiler (use --cc)',
            );
        }

        if ($pref->os === 'linux') {
            if ($hostOs === 'linux') {
                // native TCC 的目标架构在编译期已定，只能产出本机架构
                if ($hostArch !== $pref->arch) {
                    return self::noTcc($target, $hostOs . '/' . ($hostArch === '' ? '?' : $hostArch), 'native TCC on a Linux host can only produce ELF for the host architecture');
                }
                return self::bundled($dir . '/tcc', $target, $hostOs, 'the bundled TCC package is incomplete (missing tcc; it must contain the tcc/ directory)');
            }
            return self::bundled(
                $dir . ($pref->arch === 'arm64' ? '/arm64-tcc' . $suffix : '/x86_64-tcc' . $suffix),
                $target,
                $hostOs,
                'the bundled TCC package does not include the ' . ($pref->arch === 'arm64' ? 'arm64' : 'x86_64') . '-linux cross compiler (use --cc)',
            );
        }

        if ($pref->os === 'darwin') {
            // macOS 目标只能在 macOS 宿主上编译：随包原生 tcc 产出本机架构的 Mach-O
            // （交叉编译器按目标命名，但 macOS 没有对应的交叉 tcc）。
            if ($hostOs !== 'darwin') {
                return self::noTcc($target, $hostOs, 'macOS targets can only be compiled on a macOS host (native tcc is required to produce Mach-O)');
            }
            return self::bundled($dir . '/tcc', $target, $hostOs, 'the bundled TCC package is incomplete (missing tcc; it must contain the tcc/ directory)');
        }

        return self::noTcc($target, $hostOs, 'unsupported target system');
    }

    /**
     * 检测 NDK clang 路径（Android 目标）。
     * 环境变量 ANDROID_NDK 指向 NDK 根目录。
     * 返回 clang 可执行文件路径，失败返回 null（显式报错）。
     */
    private static function ndkClang(string $arch): ?string
    {
        $ndk = getenv('ANDROID_NDK');
        if ($ndk === false || $ndk === '') {
            fwrite(STDERR, "TinyPHP: -os android requires ANDROID_NDK environment variable\n");
            fwrite(STDERR, "  -> install Android NDK: https://developer.android.com/ndk\n");
            fwrite(STDERR, "  -> set ANDROID_NDK=C:/env/android-ndk (or your NDK path)\n");
            return null;
        }
        if (!is_dir($ndk)) {
            fwrite(STDERR, "TinyPHP: ANDROID_NDK path not found: {$ndk}\n");
            return null;
        }
        // NDK 工具链路径：toolchains/llvm/prebuilt/<host>/bin/
        $hostTag = PHP_OS_FAMILY === 'Windows' ? 'windows-x86_64' : (PHP_OS_FAMILY === 'Darwin' ? 'darwin-x86_64' : 'linux-x86_64');
        $binDir = $ndk . '/toolchains/llvm/prebuilt/' . $hostTag . '/bin';
        // API 级别（最低 21）
        $api = 21;
        // 目标三元组
        $triple = $arch === 'arm64' ? 'aarch64-linux-android' : 'armv7a-linux-androideabi';
        // Windows 的 NDK wrapper 是 .cmd（无后缀同名文件是 sh 脚本，CreateProcess 执行不了）
        $suffix = PHP_OS_FAMILY === 'Windows' ? '.cmd' : '';
        $clang = $binDir . '/' . $triple . $api . '-clang' . $suffix;
        if (!file_exists($clang)) {
            fwrite(STDERR, 'TinyPHP: NDK clang not found: ' . $clang . "\n");
            return null;
        }
        return $clang;
    }

    /** 按名校验随包 TCC 二进制存在；缺失视为环境能力边界，走 noTcc 统一出口（而非 shell 127 not found）。 */
    private static function bundled(string $path, string $target, string $host, string $why): ?string
    {
        if (!is_file($path)) {
            return self::noTcc($target, $host, $why);
        }
        return $path;
    }

    private static function noTcc(string $target, string $host, string $why): null
    {
        fwrite(STDERR, "TinyPHP: no bundled TCC available for target {$target} (host {$host}) - {$why}\n");
        fwrite(STDERR, "TinyPHP: make sure the release package is complete (it must contain the tcc/ directory), or use --cc to specify an external compiler\n");
        return null;
    }
}
