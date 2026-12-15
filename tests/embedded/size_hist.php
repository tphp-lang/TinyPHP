<?php

declare(strict_types=1);

/**
 * 分配尺寸直方图（bare-metal-rfc.md §3.3 池配置推导步骤 1）：
 * 静态扫描目标程序生成 C 的分配点，clang record-layout 取 arm32 目标尺寸，
 * join 输出直方图——池各级容量按此推导（步骤 2 用 --mem-stats 长跑取存活峰值）。
 *
 * 用法：php tests/embedded/size_hist.php [入口.tp]（默认 tests/embedded/hello.tp）
 * 依赖：clang（record-layout 交叉无需目标工具链）；shim 头解决 freestanding
 *       无 sysroot 的 unistd/stdlib 缺头（tests/embedded/shim，仅过编译不链接）。
 * 输出：对象/静态单例（静态 sizeof）+ 数组数据区（elem 尺寸 × 运行时 cap）
 *       + 运行时尺寸标注（堆串 slot / 闭包环境——不可静态扫描）。
 */

$root = dirname(__DIR__, 2);
$entry = $argv[1] ?? ($root . '/tests/embedded/hello.tp');
$cc = getenv('TPHP_TEST_CC') ?: 'clang';

// 1. 生成 freestanding C（--no-main 只出 C）
$tmp = $root . '/build/size_check/hist_gen.c';
@mkdir(dirname($tmp), 0777, true);
$cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/main.php')
    . ' ' . escapeshellarg($entry)
    . ' -os freestanding -arch arm --no-main -o ' . escapeshellarg($tmp) . ' 2>&1';
$out = (string) shell_exec($cmd);
if (!is_file($tmp)) {
    fwrite(STDERR, "生成 C 失败：\n$out\n");
    exit(1);
}

// 2. 扫描分配点
$sites = []; // 类型/元素 → 出现次数
$src = (string) file_get_contents($tmp);
// 对象与静态单例：tphp_object_alloc(_static)?(sizeof(tphp_class_X)
preg_match_all('/tphp_object_alloc(?:_static)?\(sizeof\((tphp_class_\w+)\)/', $src, $m);
foreach ($m[1] as $t) {
    $sites['obj:' . $t] = ($sites['obj:' . $t] ?? 0) + 1;
}
// 数组数据区：tphp_arr_new(sizeof(ELEM), cap, ...)——elem 静态、cap 运行时
preg_match_all('/tphp_arr_new\(sizeof\(([\w \*]+?)\),/', $src, $m2);
foreach ($m2[1] as $t) {
    $t = trim($t);
    $sites['arr:' . $t] = ($sites['arr:' . $t] ?? 0) + 1;
}

// 3. clang record-layout 取 arm32 尺寸
$layoutCmd = $cc . ' --target=arm-none-eabi -mcpu=cortex-a9 -ffreestanding'
    . ' -I ' . escapeshellarg($root . '/runtime')
    . ' -I ' . escapeshellarg($root . '/lib')
    . ' -isystem ' . escapeshellarg($root . '/tests/embedded/shim')
    . ' -Xclang -fdump-record-layouts-complete -fsyntax-only '
    . escapeshellarg($tmp) . ' 2>&1';
$layouts = (string) shell_exec($layoutCmd);
$sizes = [];
$current = null;
foreach (explode("\n", $layouts) as $line) {
    if (preg_match('/^\s*\d+ \| ([^ ].*?)\s*$/', $line, $mm)) {
        // 类型名行（| 后无缩进）；剥 struct/union/enum 前缀
        $current = preg_replace('/^(struct|union|enum) /', '', trim($mm[1]));
        continue;
    }
    if ($current !== null && preg_match('/\[sizeof=(\d+)/', $line, $mm)) {
        $sizes[$current] ??= (int) $mm[1]; // 首次 = 完整定义（嵌套重复 dump 跳过）
        $current = null;
    }
}

// 4. join 输出
echo '# 分配尺寸直方图（arm32 目标；入口: ' . basename($entry) . "；clang record-layout）\n";
echo "# 对象/静态单例（sizeof 含对象头，池级容量推导主输入）\n";
$hist = [];
foreach ($sites as $key => $n) {
    if (!str_starts_with($key, 'obj:')) {
        continue;
    }
    $t = substr($key, 4);
    $hist[$t] = [$sizes[$t] ?? null, $n];
}
krsort($hist);
foreach ($hist as $t => [$sz, $n]) {
    printf("  %-32s %s   ×%d 分配点\n", $t, $sz !== null ? $sz . 'B' : '?B', $n);
}

echo "# 数组数据区（elem 静态 × cap 运行时——池按长跑存活峰值给 data 区余量）\n";
$hist = [];
foreach ($sites as $key => $n) {
    if (!str_starts_with($key, 'arr:')) {
        continue;
    }
    $t = substr($key, 4);
    $hist[$t] = [$sizes[$t] ?? null, $n];
}
krsort($hist);
foreach ($hist as $t => [$sz, $n]) {
    if ($sz === null && str_contains($t, '*')) {
        $sz = 4; /* arm32 指针（指针非 record，无 layout 条目） */
    }
    printf("  %-32s %s   ×%d 分配点\n", $t, $sz !== null ? $sz . 'B' : '?B', $n);
}

echo "# 运行时尺寸（静态不可扫——长跑 alive_peak 覆盖）\n";
echo "  堆串 slot                          8B hdr + len+1（SSO≤23 内联免分配）\n";
echo "  闭包环境                           TphpEnvBlock + 捕获（按闭包签名）\n";

if ($hist === [] && !str_contains($layouts, 'Dumping AST')) {
    fwrite(STDERR, "警告：record-layout 无输出（clang 可用性？）——仅分配点清单\n");
    exit(0);
}
