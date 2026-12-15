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
    public static function compile(Pref $pref, string $cFile, string $exeFile, string $runtimeDir, array $cflags = [], array $extraSources = []): ?string
    {
        $tcc = null;
        if ($pref->cc === 'tcc') {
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

        $cmd = self::buildCommand($pref, $cFile, $exeFile, $runtimeDir, $cflags, $extraSources, $tcc);
        $escaped = implode(' ', array_map('escapeshellarg', $cmd));
        echo "> {$escaped}\n";

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $proc = proc_open($escaped, $descriptors, $pipes);
        if (!is_resource($proc)) {
            fwrite(STDERR, "TinyPHP: cannot start C compiler\n");
            return null;
        }
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);

        if ($stdout !== '' && $stdout !== false) {
            echo $stdout;
        }
        if ($stderr !== '' && $stderr !== false) {
            fwrite(STDERR, $stderr);
        }
        if ($code !== 0) {
            fwrite(STDERR, "TinyPHP: C compilation failed (exit code {$code})\n");
            return null;
        }
        return $exeFile;
    }

    /** @return list<string> */
    private static function buildCommand(Pref $pref, string $cFile, string $exeFile, string $runtimeDir, array $cflags = [], array $extraSources = [], ?string $tcc = null): array
    {
        $cmd = [$pref->cc === 'tcc' ? ($tcc ?? 'tcc') : $pref->cc];
        if ($pref->cc !== 'tcc') {
            // GCC 14 把 -Wincompatible-pointer-types 升为 error；生成 C 的两类
            // 指针形式不合法经设计保证安全（vtable 前缀布局的子类→父类指针复用、
            // cfun 签名与 libc 原型的 const 差异——18 章 cfun 无 const 修饰且 ABI
            // 一致），tcc 主线同宽松——gcc/clang 轨道对齐 tcc，不作阻断
            $cmd[] = '-Wno-incompatible-pointer-types';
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
        // -l* 库参必须移到输入文件之后：GNU ld 按命令行顺序扫描，库排在
        // 目标文件之前时无未决符号可挂靠——binutils 2.46 (MinGW64) 实测
        // 直接崩溃（exit code 为崩溃码低字节，如 5/37），且无任何诊断输出；
        // tcc/lld 对顺序不敏感，后置同样有效。
        $libFlags = [];
        foreach (array_merge($cflags, $pref->cflags) as $flag) {
            if (str_ends_with($flag, '.c')) {
                continue;
            }
            if (str_starts_with($flag, '-l')) {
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
                return $dir . '/i386-win32-tcc' . $suffix;
            }
            return $hostOs === 'windows' ? $dir . '/tcc.exe' : $dir . '/x86_64-win32-tcc' . $suffix;
        }

        if ($pref->os === 'linux') {
            if ($hostOs === 'linux') {
                // native TCC 的目标架构在编译期已定，只能产出本机架构
                if ($hostArch !== $pref->arch) {
                    return self::noTcc($target, $hostOs . '/' . ($hostArch === '' ? '?' : $hostArch), 'native TCC on a Linux host can only produce ELF for the host architecture');
                }
                return $dir . '/tcc';
            }
            return $dir . ($pref->arch === 'arm64' ? '/arm64-tcc' . $suffix : '/x86_64-tcc' . $suffix);
        }

        if ($pref->os === 'darwin') {
            // macOS 目标只能在 macOS 宿主上编译：随包原生 tcc 产出本机架构的 Mach-O
            // （交叉编译器按目标命名，但 macOS 没有对应的交叉 tcc）。
            if ($hostOs !== 'darwin') {
                return self::noTcc($target, $hostOs, 'macOS targets can only be compiled on a macOS host (native tcc is required to produce Mach-O)');
            }
            return $dir . '/tcc';
        }

        return self::noTcc($target, $hostOs, 'unsupported target system');
    }

    private static function noTcc(string $target, string $host, string $why): null
    {
        fwrite(STDERR, "TinyPHP: no bundled TCC available for target {$target} (host {$host}) - {$why}\n");
        fwrite(STDERR, "TinyPHP: make sure the release package is complete (it must contain the tcc/ directory), or use --cc to specify an external compiler\n");
        return null;
    }
}
