<?php

declare(strict_types=1);

/**
 * M1 注入轨道验收（doc/ops/embedded.md §5）：
 *   A 分配器注入计数池（-include alloc_pool.h）
 *   B panic 注入钩子（-include panic_hook.h，tphp_panic 与 tphp_panic_str 双路径）
 *   C TPHP_NO_TLS 单线程变体（本机全量 + 交叉编译，经 TPHP_TEST_CFLAGS 环境注入）
 *   D 三编译器全量（tcc 为默认基线，此处补 gcc / clang，经 TPHP_TEST_CC 注入）
 *   E freestanding QEMU 冒烟（M2 §3.1/§3.3：arm-none-eabi + qemu-system-arm，
 *     工具链缺失时 SKIP——宿主未装不误伤）
 *   F FreeRTOS 参考工程冒烟（M2 §3.2：QEMU mps2-an385 + POSIX 本机直跑）
 *   G 板级裸机样板（M3c：vexpress-a9 / mps2-an385 双板，UART 注入输出）
 *
 * 用法：php tests/embedded.php
 */

$root = dirname(__DIR__);
$php = PHP_BINARY;
$pass = 0;
$fail = 0;

function sh(string $cmd): string
{
    return shell_exec($cmd) ?? '';
}

function report(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) {
        echo "PASS {$name}\n";
        $pass++;
    } else {
        echo "FAIL {$name}\n{$detail}\n";
        $fail++;
    }
}

/** 环境缺失的轨道：输出 SKIP，不计入 pass/fail。 */
function reportSkip(string $name, string $why): void
{
    echo "SKIP {$name}（{$why}）\n";
}

/** 宿主是否有某可执行文件（where / command -v）。 */
function hasBin(string $bin): bool
{
    $cmd = (PHP_OS_FAMILY === 'Windows' ? 'where ' : 'command -v ') . $bin . ' 2>&1';
    $lines = [];
    $code = 0;
    exec($cmd, $lines, $code);
    return $code === 0;
}

/** 跨平台带超时运行（QEMU 跑飞时不能挂死测试架；Windows 无 timeout 命令）。 @return array{0:string,1:int} [输出, 退出码] */
function runTimeout(string $cmd, int $sec): array
{
    $desc = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $proc = proc_open($cmd, $desc, $pipes);
    if (!is_resource($proc)) {
        return ['', -1];
    }
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $out = '';
    $deadline = microtime(true) + $sec;
    $exit = -1;
    while (true) {
        $r = [$pipes[1], $pipes[2]];
        $w = null;
        $e = null;
        if (@stream_select($r, $w, $e, 0, 200000) > 0) {
            foreach ($r as $s) {
                $out .= (string) stream_get_contents($s);
            }
        }
        $st = proc_get_status($proc);
        if (!$st['running']) {
            $exit = $st['exitcode'];
            break;
        }
        if (microtime(true) > $deadline) {
            proc_terminate($proc, 9);
            $out .= "\n[timeout {$sec}s]";
            $exit = 124;
            break;
        }
    }
    foreach ($pipes as $p) {
        $out .= (string) stream_get_contents($p);
        fclose($p);
    }
    proc_close($proc);
    return [$out, $exit];
}

@mkdir($root . '/build/embedded', 0777, true);

// ---- A：分配器注入计数池（用例须有真实堆分配；01_syntax 纯字面量零分配不触发池） ----
foreach (['05_closure', 'json_decode'] as $name) {
    $exe = $root . '/build/embedded/pool_' . $name . '.exe';
    @unlink($exe);
    $cmd = escapeshellarg($php) . ' ' . escapeshellarg($root . '/main.php')
        . ' ' . escapeshellarg($root . '/tests/cases/' . $name . '.tp')
        . ' --mem-stats --cflag -include --cflag ' . escapeshellarg('tests/embedded/alloc_pool.h')
        . ' -o ' . escapeshellarg($exe) . ' 2>&1';
    $out = sh($cmd);
    if (!is_file($exe)) {
        report("A alloc-pool {$name}（编译失败）", false, $out);
        continue;
    }
    $run = (string) shell_exec(escapeshellarg($exe) . ' 2>&1');
    // 断言：池被真实使用（alloc>0，报告行存在）+ 运行时配平（mem-stats leaks=0）
    $ok = preg_match('/alloc-pool: alloc=([1-9][0-9]*) free=([0-9]+)/', $run) === 1
        && str_contains($run, 'leaks=0');
    report("A alloc-pool {$name}", $ok, $run);
}

// ---- A2：分级分配器单测（M3a DoD——宿主 gcc 直跑，bare-metal-rfc.md §6） ----
$pt = $root . '/build/embedded/pool_test.exe';
@unlink($pt);
$out = sh('gcc -Wall -Wextra -o ' . escapeshellarg($pt) . ' '
    . escapeshellarg('tests/embedded/pool_test.c') . ' 2>&1');
if (!is_file($pt)) {
    report('A2 pool-unit（编译失败）', false, $out);
} else {
    $run = (string) shell_exec(escapeshellarg($pt) . ' 2>&1');
    report('A2 pool-unit', str_contains($run, 'pool_test OK'), $run);
}

// ---- A3：分级分配器长跑准入（M3b——10⁵ 轮双轨，bare-metal-rfc.md §3.3） ----
// A 轨道真实类型分布：容量放大 ≤300% + 水位线中点冻结 + 完全归零（判据）；
// B 轨道均匀随机最坏：仅记录（64KB 临界负载，容量公式/拆分重构依据）。
$pl = $root . '/build/embedded/pool_longrun.exe';
@unlink($pl);
$out = sh('gcc -Wall -Wextra -O2 -o ' . escapeshellarg($pl) . ' '
    . escapeshellarg('tests/embedded/pool_longrun.c') . ' 2>&1');
if (!is_file($pl)) {
    report('A3 pool-longrun（编译失败）', false, $out);
} else {
    $run = (string) shell_exec(escapeshellarg($pl) . ' 2>&1');
    report('A3 pool-longrun',
        str_contains($run, 'A(真实类型分布) OK') && str_contains($run, 'used_end=0'),
        $run);
}

// ---- A4：自定义分配器跨 TU 同源（Threads task env 在生成 C 分配、bridge 尾释放） ----
// 注入带魔数头的宿主分配器（tests/threads_alloc_hook.h）：若 bridge.c 用自身 libc free
// 释放生成 C 的分配块，魔数校验立即 abort。覆盖并发 weak upgrade/drop 与循环 RAII 析构。
if (hasBin('gcc')) {
    foreach (['lib_threads_weak_stress', 'lib_threads_lifecycle'] as $name) {
        $exe = $root . '/build/embedded/hookalloc_' . $name . '.exe';
        @unlink($exe);
        $cmd = escapeshellarg($php) . ' ' . escapeshellarg($root . '/main.php')
            . ' build ' . escapeshellarg('tests/cases/' . $name . '.tp')
            . ' --cc gcc --cflag -include --cflag tests/threads_alloc_hook.h --mem-stats'
            . ' -o ' . escapeshellarg($exe);
        [$out, $bcode] = runTimeout($cmd, 120);
        $code = 1;
        $run = '';
        if ($bcode === 0 && is_file($exe)) {
            [$run, $code] = runTimeout(escapeshellarg($exe) . ' 2>&1', 60);
        }
        report("A4 threads-alloc-homology {$name}",
            $bcode === 0 && is_file($exe) && $code === 0 && str_contains($run, 'leaks=0')
            && !str_contains($run, 'threads_alloc_hook:'),
            "bcode={$bcode} exit={$code}\n{$out}\n{$run}");
    }
} else {
    reportSkip('A4 threads-alloc-homology', '缺少宿主 gcc');
}

// ---- B：panic 注入钩子（两条 panic 路径） ----
// 06_panic_error → error() → tphp_err_uncaught → tphp_panic_str（String 版）
// 05_panic_range_max → 数组越界 → tphp_panic（C 串版）
foreach (['06_panic_error' => 'panic_str', '05_panic_range_max' => 'panic_cstr'] as $name => $path) {
    $exe = $root . '/build/embedded/hook_' . $name . '.exe';
    @unlink($exe);
    $cmd = escapeshellarg($php) . ' ' . escapeshellarg($root . '/main.php')
        . ' ' . escapeshellarg($root . '/tests/cases/' . $name . '.tp')
        . ' --cflag -include --cflag ' . escapeshellarg('tests/embedded/panic_hook.h')
        . ' -o ' . escapeshellarg($exe) . ' 2>&1';
    $out = sh($cmd);
    if (!is_file($exe)) {
        report("B panic-hook {$name}（编译失败）", false, $out);
        continue;
    }
    $run = '';
    $code = 0;
    exec(escapeshellarg($exe) . ' 2>&1', $runLines, $code);
    $run = implode("\n", $runLines);
    $ok = $code === 42 && str_contains($run, 'panic-hooked: ');
    report("B panic-hook {$name}（{$path}）", $ok, "exit={$code}\n{$run}");
}

// ---- C：TPHP_NO_TLS 单线程变体（本机全量 + 交叉） ----
putenv('TPHP_TEST_CFLAGS=-DTPHP_NO_TLS');
$out = sh(escapeshellarg($php) . ' ' . escapeshellarg($root . '/tests/run.php') . ' 2>&1');
report('C NO_TLS 本机全量', str_contains($out, '0 失败') && !str_contains($out, 'FAIL'), $out);
$out = sh(escapeshellarg($php) . ' ' . escapeshellarg($root . '/tests/cross.php') . ' 2>&1');
report('C NO_TLS 交叉编译', str_contains($out, '0 失败') && !str_contains($out, 'FAIL'), $out);
putenv('TPHP_TEST_CFLAGS'); // 清除

// ---- D：三编译器全量（tcc 为 run.php 默认基线；此处补 gcc / clang） ----
// gcc 已清零（2026-12-15：Cc 对 gcc/clang 加 -Wno-incompatible-pointer-types——
//   GCC14 将其升为 error，而生成 C 的子类→父类指针与 cfun const 差异经设计保证
//   安全；sleep_impl.h 加 _WINDOWS_ guard 消 dllimport 警告；if_cc 用例 expect
//   改 {CC} 占位符随轨道动态化）。
// clang 仅剩 Msys2 clang64 环境固有：lld 链接 civetweb 缺 clock_gettime64
//   （ucrt64 时钟 API 与 import lib 不匹配，升级 MSYS2 包可解，非项目代码）。
$knownFail = [
    'gcc' => [],
    'clang' => ['http_edge', 'http_ext', 'http_init', 'http_panic_route_late', 'http_route',
        'http_server', 'http_stress', 'http_web'],
];
foreach (['gcc', 'clang'] as $cc) {
    putenv('TPHP_TEST_CC=' . $cc);
    $out = sh(escapeshellarg($php) . ' ' . escapeshellarg($root . '/tests/run.php') . ' 2>&1');
    putenv('TPHP_TEST_CC');
    preg_match_all('/^FAIL ([^\s（(]+)/m', $out, $mm);
    $actual = $mm[1] ?? [];
    $unexpected = array_values(array_diff($actual, $knownFail[$cc]));
    $missed = array_values(array_diff($knownFail[$cc], $actual)); // 白名单未复现不算失败（环境变化）
    report("D {$cc} 全量（失败⊆已知环境清单）",
        $unexpected === [],
        '意外失败: ' . implode(', ', $unexpected) . "\n" . ($missed !== [] ? '白名单未复现: ' . implode(', ', $missed) . "\n" : '') . $out);
}

// ---- E：freestanding QEMU 冒烟（M2 §3.1/§3.3）：编译 + QEMU 运行断言输出 ----
// 工具链（arm-none-eabi-gcc / qemu-system-arm）缺失时 SKIP；QEMU 命令与
// 板级参数（vexpress-a9 / semihosting）见 embedded.md §3.1 实现记录 5。
$expectations = [
    'hello' => ['hello freestanding', '6 * 7 = 42', 'float = 3.5'],
    'calc' => ['sum = 45', 'fib(20) = 6765', 'squares: 0 1 4 9'],
    // M3b 长跑（集成）：复用有效（跑完不耗尽）+ 退出链零泄漏
    'longrun' => ['longrun done', 'leaks=0'],
    // i64 复合赋值溢出检查助手：prelude_freestanding.h 与 prelude.h 的同构段曾因
    // 手抄偏差把 -= 负数、负数 *= 负数误判溢出——此前嵌入式用例无 i64 运算，抓不到
    'i64ops' => ['sub = 6', 'mul = 12', 'add = 4', 'max-1 = 9223372034707292160'],
];
if (!hasBin('arm-none-eabi-gcc') || !hasBin('qemu-system-arm')) {
    reportSkip('E freestanding QEMU 冒烟', 'arm-none-eabi-gcc / qemu-system-arm 未安装');
} else {
    foreach ($expectations as $name => $expects) {
        $elf = $root . '/build/embedded/fs_' . $name . '.elf';
        @unlink($elf);
        // longrun 断言含 leaks=0（退出链零泄漏）——须开 --mem-stats 才有报告
        $memFlag = $name === 'longrun' ? ' --mem-stats' : '';
        $cmd = escapeshellarg($php) . ' ' . escapeshellarg($root . '/main.php')
            . ' ' . escapeshellarg($root . '/tests/embedded/' . $name . '.tp')
            . ' -os freestanding -arch arm' . $memFlag . ' -o ' . escapeshellarg($elf) . ' 2>&1';
        $out = sh($cmd);
        if (!is_file($elf)) {
            report("E qemu {$name}（编译失败）", false, $out);
            continue;
        }
        $qemu = 'qemu-system-arm -M vexpress-a9 -kernel ' . escapeshellarg($elf)
            . ' -semihosting -nographic -audio none';
        [$run, $code] = runTimeout($qemu, 30);
        $missing = [];
        foreach ($expects as $exp) {
            if (!str_contains($run, $exp)) {
                $missing[] = $exp;
            }
        }
        $ok = $missing === [] && $code === 0;
        report("E qemu {$name}", $ok, "exit={$code} 缺失: " . implode(' | ', $missing) . "\n{$run}");
    }
}

// ---- F：FreeRTOS 参考工程冒烟（M2 §3.2）：build.sh 构建 + QEMU mps2-an385 断言 ----
// 依赖 build/freertos/Kernel（FreeRTOS-Kernel 浅克隆）+ arm 工具链，缺则 SKIP。
$freertosExpect = [
    'hello' => ['hello freestanding', '6 * 7 = 42', 'float = 3.5'],
    'calc' => ['sum = 45', 'fib(20) = 6765', 'squares: 0 1 4 9'],
];
if (PHP_OS_FAMILY === 'Windows' || !hasBin('arm-none-eabi-gcc') || !hasBin('qemu-system-arm')
    || !is_dir($root . '/build/freertos/Kernel/include')) {
    reportSkip('F FreeRTOS 参考工程', 'POSIX + arm 工具链 + build/freertos/Kernel 缺失');
} else {
    foreach ($freertosExpect as $name => $expects) {
        $out = sh('sh ' . escapeshellarg($root . '/tests/embedded/freertos/build.sh') . ' ' . $name . ' 2>&1');
        $missing = [];
        foreach ($expects as $exp) {
            if (!str_contains($out, $exp)) {
                $missing[] = $exp;
            }
        }
        report("F freertos {$name}", $missing === [], '缺失: ' . implode(' | ', $missing) . "\n{$out}");
    }
    // 本机进程级（§3.3 最快反馈层）：POSIX port 直跑宿主，无 QEMU/交叉依赖
    $posixExpect = [
        'hello' => ['hello freestanding', '6 * 7 = 42', 'float = 3.5'],
        'calc' => ['sum = 45', 'fib(20) = 6765', 'squares: 0 1 4 9'],
    ];
    foreach ($posixExpect as $name => $expects) {
        $out = sh('sh ' . escapeshellarg($root . '/tests/embedded/freertos/build_posix.sh') . ' ' . $name . ' 2>&1');
        $missing = [];
        foreach ($expects as $exp) {
            if (!str_contains($out, $exp)) {
                $missing[] = $exp;
            }
        }
        report("F posix {$name}", $missing === [], '缺失: ' . implode(' | ', $missing) . "\n{$out}");
    }
}

// ---- G：板级裸机样板（M3c——无 semihosting，UART 注入输出；bare-metal-rfc.md §4） ----
// 双板参数化（真板移植预演：换板 = 板目录 + -mcpu + QEMU 机型三参数，
// 板目录自含四件 startup/ld/uart/main）。已验：vexpress-a9（A9/PL011/
// 0x60000000）、mps2-an385（M3/CMSDK/0x0）。
// 板级语义：main 返回/panic 均停机死循环（无退出通道）→ 只断言 UART 输出串。
// 工具链缺失 SKIP（同 E/F）。
if (!hasBin('arm-none-eabi-gcc') || !hasBin('qemu-system-arm')) {
    reportSkip('G board bare-metal', 'arm-none-eabi-gcc / qemu-system-arm 未安装');
} else {
    $boards = [
        'vexpress' => ['dir' => 'board', 'startup' => 'startup_vexpress.s',
            'mcpu' => 'cortex-a9', 'qemu' => '-M vexpress-a9 -nographic -audio none'],
        'mps2' => ['dir' => 'board_mps2', 'startup' => 'startup_cm3.s',
            'mcpu' => 'cortex-m3', 'qemu' => '-M mps2-an385 -nographic'],
    ];
    $boardCases = [
        'hello' => ['tests/embedded/hello.tp', ['hello freestanding', '6 * 7 = 42', 'float = 3.5']],
        'calc' => ['tests/embedded/calc.tp', ['sum = 45', 'fib(20) = 6765', 'squares: 0 1 4 9']],
        'panic' => ['tests/embedded/board_panic.tp', ['panic: array index out of bounds']],
    ];
    foreach ($boards as $bname => $b) {
        $boardDir = $root . '/tests/embedded/' . $b['dir'];
        $boardOut = $root . '/build/embedded/board_' . $bname;
        @mkdir($boardOut, 0777, true);
        foreach ($boardCases as $name => [$entry, $expects]) {
            $c = $boardOut . "/{$name}.c";
            $elf = $boardOut . "/{$name}.elf";
            @unlink($elf);
            $out = sh(escapeshellarg($php) . ' ' . escapeshellarg($root . '/main.php')
                . ' ' . escapeshellarg($root . '/' . $entry)
                . ' -os freestanding -arch arm --no-main -o ' . escapeshellarg($c) . ' 2>&1');
            if (!is_file($c)) {
                report("G board {$bname} {$name}（生成 C 失败）", false, $out);
                continue;
            }
            // 启动文件单独编译（-include 的 C 头不进汇编编译）
            $out = sh('arm-none-eabi-gcc -mcpu=' . $b['mcpu'] . ' -c '
                . escapeshellarg($boardDir . '/' . $b['startup'])
                . ' -o ' . escapeshellarg($boardOut . '/startup.o') . ' 2>&1');
            if (!is_file($boardOut . '/startup.o')) {
                report("G board {$bname} {$name}（启动文件编译失败）", false, $out);
                continue;
            }
            // 链接：自含启动 + 板级脚本 + UART 注入，-nostdlib 免 crt0/semihosting；
            // -lc/-lgcc/-lnosys 顺序：libc 引 libgcc 的 __aeabi_*（倒序则
            // __aeabi_dcmpun undefined）；nosys 末位补 newlib syscall 桩（_isatty 等）
            $out = sh('arm-none-eabi-gcc -ffreestanding -mcpu=' . $b['mcpu'] . ' -nostdlib'
                . ' -T ' . escapeshellarg($boardDir . '/board.ld')
                . ' -I ' . escapeshellarg($root . '/runtime')
                . ' -I ' . escapeshellarg($root . '/lib')
                . ' -include ' . escapeshellarg($boardDir . '/board_uart.h')
                . ' -o ' . escapeshellarg($elf)
                . ' ' . escapeshellarg($boardOut . '/startup.o')
                . ' ' . escapeshellarg($boardDir . '/board_main.c')
                . ' ' . escapeshellarg($c)
                . ' -lc -lgcc -lnosys 2>&1');
            if (!is_file($elf)) {
                report("G board {$bname} {$name}（链接失败）", false, $out);
                continue;
            }
            // QEMU 直跑（无 -semihosting——输出全走 UART 注入）
            [$run, $code] = runTimeout('qemu-system-arm ' . $b['qemu'] . ' -kernel '
                . escapeshellarg($elf), 10);
            $missing = [];
            foreach ($expects as $exp) {
                if (!str_contains($run, $exp)) {
                    $missing[] = $exp;
                }
            }
            report("G board {$bname} {$name}", $missing === [],
                "exit={$code} 缺失: " . implode(' | ', $missing) . "\n{$run}");
        }
    }
}

echo "\n{$pass} 通过, {$fail} 失败\n";
exit($fail === 0 ? 0 : 1);
