<?php

declare(strict_types=1);

/**
 * TinyPHP 测试架。
 *
 * 单文件用例：tests/cases/<name>.tp，头部 `// expect:` 块即预期输出；
 * `// expect-error: <子串>` 表示期望编译失败且错误信息含该子串；
 * `// expect-panic: <子串>` 表示期望运行时 panic（退出码 1，stderr 含该子串，
 *   不做 leaks=0 断言——panic 立即 exit 不做栈展开清理，未释放的堆局部计入
 *   leaks 属预期；mem 统计行会打印便于定位，比对时过滤）。
 * `// expect-warning: <子串>` 表示期望编译成功且警告输出含该子串（警告不阻断）。
 *
 * 多文件用例（命名空间，规范 10 章）：tests/cases/<name>/ 目录，入口必须为
 * `<name>/main.tp`（全局命名空间，expect 块写在其头部）；目录下其余 .tp 按命名空间
 * 组织在子目录中，全部作为输入交给编译器（入口由 Builder 自动探测）。
 *
 * 用法：php tests/run.php [用例名过滤]
 */

$root = dirname(__DIR__);
chdir($root);
$php = PHP_BINARY;
$casesDir = $root . '/tests/cases';
$filter = $argv[1] ?? null;
// NO_TLS 单线程变体（TPHP_TEST_CFLAGS 注入）：Threads 设计不可用——
// bridge.h #error 拦截（多线程与单进入冲突）——跳过其用例，
// 本轨道验证 NO_TLS 变体本身（embedded.php C 轨道全量断言）
$noTls = str_contains((string) getenv('TPHP_TEST_CFLAGS'), 'TPHP_NO_TLS');

/** @var array<string, array{expected: string, inputs: list<string>}> 名字 → 用例 */
$cases = [];

foreach (glob($casesDir . '/*.tp') ?: [] as $file) {
    $name = basename($file, '.tp');
    if ($filter !== null && !str_contains($name, $filter)) {
        continue;
    }
    if ($noTls && str_starts_with($name, 'lib_threads')) {
        continue;
    }
    $cases[$name] = ['expected' => extractExpected($file), 'inputs' => [$file], 'expectError' => extractExpectError($file), 'expectPanic' => extractExpectPanic($file), 'expectWarning' => extractExpectWarning($file), 'expectNoWarning' => extractExpectNoWarning($file)];
}

/** 递归收集目录下全部 .tp 文件（多文件用例输入）。 @return list<string> */
function collectTpFiles(string $dir): array
{
    $out = [];
    foreach (glob($dir . '/*.tp') ?: [] as $f) {
        $out[] = $f;
    }
    foreach (glob($dir . '/*', GLOB_ONLYDIR) ?: [] as $sub) {
        foreach (collectTpFiles($sub) as $f) {
            $out[] = $f;
        }
    }
    return $out;
}

foreach (glob($casesDir . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
    $name = basename($dir);
    if ($filter !== null && !str_contains($name, $filter)) {
        continue;
    }
    if ($noTls && str_starts_with($name, 'lib_threads')) {
        continue;
    }
    $main = $dir . '/main.tp';
    if (!is_file($main)) {
        echo "SKIP {$name}（多文件用例目录缺少入口 main.tp）\n";
        continue;
    }
    $cases[$name] = [
        'expected' => extractExpected($main),
        'inputs' => collectTpFiles($dir),
        'expectError' => extractExpectError($main),
        'expectPanic' => extractExpectPanic($main),
        'expectWarning' => extractExpectWarning($main),
        'expectNoWarning' => extractExpectNoWarning($main),
    ];
}

/** 文件头含 `// expect-no-warning:` 时返回 true（编译输出不得出现警告）。 */
function extractExpectNoWarning(string $file): bool
{
    foreach (file($file) ?: [] as $line) {
        $trim = trim($line);
        if (str_starts_with($trim, '// expect-no-warning:')) {
            return true;
        }
        if ($trim === '// expect:') {
            break; // 正常运行用例
        }
    }
    return false;
}

/** 提取文件头 `// expect-panic: <子串>`（期望运行时 panic：退出码 1）。 */
function extractExpectPanic(string $file): ?string
{
    foreach (file($file) ?: [] as $line) {
        $trim = trim($line);
        if (str_starts_with($trim, '// expect-panic:')) {
            $msg = trim(substr($trim, strlen('// expect-panic:')));
            return $msg === '' ? null : $msg;
        }
        if ($trim === '// expect:') {
            break;
        }
    }
    return null;
}

/** 提取文件头 `// expect-warning: <子串>`（期望编译成功且警告输出含该子串）。 */
function extractExpectWarning(string $file): ?string
{
    foreach (file($file) ?: [] as $line) {
        $trim = trim($line);
        if (str_starts_with($trim, '// expect-warning:')) {
            $msg = trim(substr($trim, strlen('// expect-warning:')));
            return $msg === '' ? null : $msg;
        }
        if ($trim === '// expect:') {
            break;
        }
    }
    return null;
}

/** 提取文件头 `// expect:` 块。 */
function extractExpected(string $file): string
{
    $expected = [];
    $inBlock = false;
    foreach (file($file) ?: [] as $line) {
        $trim = trim($line);
        if ($trim === '// expect:') {
            $inBlock = true;
            continue;
        }
        if ($inBlock) {
            if (str_starts_with($trim, '// ')) {
                $expected[] = substr($trim, 3);
                continue;
            }
            break; // expect 块结束
        }
    }
    return implode("\n", $expected) . "\n";
}

/** 提取文件头 `// expect-error: <子串>`（期望编译失败）。 */
function extractExpectError(string $file): ?string
{
    foreach (file($file) ?: [] as $line) {
        $trim = trim($line);
        if (str_starts_with($trim, '// expect-error:')) {
            $msg = trim(substr($trim, strlen('// expect-error:')));
            return $msg === '' ? null : $msg;
        }
        if ($trim === '// expect:') {
            break; // 正常运行用例
        }
    }
    return null;
}

if ($cases === []) {
    fwrite(STDERR, "没有找到测试用例\n");
    exit(1);
}

$pass = 0;
$fail = 0;
$builtDir = $root . '/build/tests';
if (!is_dir($builtDir)) {
    mkdir($builtDir, 0777, true);
}

foreach ($cases as $name => $case) {
    $exe = $builtDir . '/' . $name . '.exe';
    @unlink($exe);

    // 编译（直接调用 CLI，测试真实路径）
    $cmd = escapeshellarg($php) . ' ' . escapeshellarg($root . '/main.php');
    foreach ($case['inputs'] as $input) {
        $cmd .= ' ' . escapeshellarg($input);
    }
    // 环境注入的编译轨道（M1，doc/ops/embedded.md §5）：TPHP_TEST_CC 换编译器、
    // TPHP_TEST_CFLAGS 空格拆分逐个透传 --cflag（如 -DTPHP_NO_TLS / -include ...）
    $ccEnv = getenv('TPHP_TEST_CC');
    if ($ccEnv !== false && $ccEnv !== '') {
        $cmd .= ' --cc ' . escapeshellarg($ccEnv);
    }
    $cflagsEnv = getenv('TPHP_TEST_CFLAGS');
    if ($cflagsEnv !== false && trim($cflagsEnv) !== '') {
        foreach (preg_split('/\s+/', trim($cflagsEnv)) as $flag) {
            if ($flag !== '') {
                $cmd .= ' --cflag ' . escapeshellarg($flag);
            }
        }
    }
    $cmd .= ' --mem-stats -o ' . escapeshellarg($exe) . ' 2>&1';
    $out = shell_exec($cmd);

    if ($case['expectError'] !== null) {
        if (is_file($exe)) {
            echo "FAIL {$name}（期望编译失败，但产物已生成）\n{$out}\n";
            $fail++;
        } elseif ($out !== null && str_contains($out, $case['expectError'])) {
            echo "PASS {$name}\n";
            $pass++;
        } else {
            echo "FAIL {$name}（错误信息未包含 \"{$case['expectError']}\"）\n{$out}\n";
            $fail++;
        }
        continue;
    }

    if (!is_file($exe)) {
        echo "FAIL {$name}（编译失败）\n{$out}\n";
        $fail++;
        continue;
    }

    // 警告用例：编译必须成功且输出含指定警告子串（警告不阻断编译）
    if ($case['expectWarning'] !== null && !str_contains((string) $out, $case['expectWarning'])) {
        echo "FAIL {$name}（警告输出未包含 \"{$case['expectWarning']}\"）\n{$out}\n";
        $fail++;
        continue;
    }

    // 无警告用例：编译输出不得出现任何警告
    if (!empty($case['expectNoWarning']) && str_contains((string) $out, ': warning:')) {
        echo "FAIL {$name}（期望无警告，但输出含警告）\n{$out}\n";
        $fail++;
        continue;
    }

    // 运行时 panic 用例：退出码必须为 1，输出含指定子串（panic 打印 mem 统计后 exit）
    if ($case['expectPanic'] !== null) {
        $po = [];
        $code = 0;
        exec(escapeshellarg($exe) . ' 2>&1', $po, $code);
        $text = implode("\n", $po);
        if ($code === 1 && str_contains($text, $case['expectPanic'])) {
            echo "PASS {$name}\n";
            $pass++;
        } else {
            echo "FAIL {$name}（期望退出码 1 且输出含 \"{$case['expectPanic']}\"，实际退出码 {$code}）\n{$text}\n";
            $fail++;
        }
        continue;
    }

    $actual = shell_exec(escapeshellarg($exe) . ' 2>&1') ?? '';
    if (!preg_match('/leaks=0$/m', $actual)) {
        echo "FAIL {$name}（内存泄漏：" . (preg_match('/leaks=\d+/m', $actual, $m) ? $m[0] : '无统计') . "）\n";
        $fail++;
        continue;
    }
    // 过滤掉 mem 统计行后再比对程序输出
    $actual = implode("\n", array_filter(
        explode("\n", $actual),
        static fn ($l) => !str_starts_with(ltrim($l), 'mem: '),
    ));
    $normalize = static function (string $s): string {
        $lines = explode("\n", str_replace("\r\n", "\n", $s));
        return implode("\n", array_map(static fn ($l) => rtrim($l), $lines));
    };
    // {CC} 占位符：当前编译器轨道名（TPHP_TEST_CC env，缺省 tcc）——
    // 编译器探测用例（18_cinterop_if_cc）的 expect 随轨道动态化
    $expected = str_replace('{CC}', strtoupper((string) (getenv('TPHP_TEST_CC') ?: 'tcc')), $case['expected']);
    if ($normalize($actual) === $normalize($expected)) {
        echo "PASS {$name}\n";
        $pass++;
    } else {
        echo "FAIL {$name}\n--- 期望 ---\n{$expected}--- 实际 ---\n{$actual}\n";
        $fail++;
    }
}

echo "\n{$pass} 通过, {$fail} 失败\n";
exit($fail === 0 ? 0 : 1);
