<?php

declare(strict_types=1);

/**
 * M1 注入轨道验收（doc/ops/embedded.md §5）：
 *   A 分配器注入计数池（-include alloc_pool.h）
 *   B panic 注入钩子（-include panic_hook.h，tphp_panic 与 tphp_panic_str 双路径）
 *   C TPHP_NO_TLS 单线程变体（本机全量 + 交叉编译，经 THP_TEST_CFLAGS 环境注入）
 *   D 三编译器全量（tcc 为默认基线，此处补 gcc / clang，经 TPHP_TEST_CC 注入）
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
// 已知环境/用例固有失败白名单——均经 stash 对照验证与 M1 runtime 改动无关：
//   14_cycle_*        生成 C 在 gcc/clang 下的编译警告（tcc 基线全绿；遗留项）
//   18_cinterop_qsort gcc 编译失败（环境固有）
//   18_cinterop_if_cc 用例硬编码期望 TCC——换编译器轨道下必然失败
//   http_*            Msys2 clang64 的 lld 链接 civetweb 缺 clock_gettime64（环境固有）
$knownFail = [
    'gcc' => ['14_cycle_inherit_warn', '14_cycle_ok', '18_cinterop_qsort', '18_cinterop_if_cc'],
    'clang' => ['14_cycle_inherit_warn', '14_cycle_ok', '18_cinterop_qsort', '18_cinterop_if_cc',
        'http_edge', 'http_ext', 'http_init', 'http_panic_route_late', 'http_route',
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

echo "\n{$pass} 通过, {$fail} 失败\n";
exit($fail === 0 ? 0 : 1);
