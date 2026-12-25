<?php

declare(strict_types=1);

/**
 * 构建器边界回归测试：
 *   1) 入口识别基于 AST：块注释里的假 main 不误判、缩进的合法 main 能识别、
 *      多入口显式报错、产物以真实入口命名；
 *   2) 安装根只依赖 runtime/prelude.h：无 tcc/ 的发布目录仍能定位 runtime/ 与 lib/；
 *   3) Android 缺 NDK 时显式报错并返回非零（不打印字面 \n 与畸形路径）。
 *
 * 用法：php tests/toolchain.php
 */

$root = dirname(__DIR__);
$pass = 0;
$fail = 0;
$base = $root . '/build/tests/toolchain';

/** 递归删除目录（测试自清理）。 */
function rmTree(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $f) {
        $f->isDir() ? @rmdir((string)$f) : @unlink((string)$f);
    }
    @rmdir($dir);
}

/**
 * 运行子进程（数组参数不经 shell 拼接）。
 * @param list<string> $cmd
 * @return array{code:int, out:string}
 */
function runProc(array $cmd, string $cwd): array
{
    $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd);
    if (!is_resource($proc)) {
        return ['code' => -1, 'out' => 'proc_open failed'];
    }
    $out = stream_get_contents($pipes[1]) ?: '';
    $err = stream_get_contents($pipes[2]) ?: '';
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    return ['code' => $code, 'out' => $out . $err];
}

function check(string $name, bool $ok, string $detail = ''): void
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

rmTree($base);
mkdir($base, 0777, true);
$php = PHP_BINARY;

// ---- 1) 入口识别（AST） ----
$entryDir = $base . '/entry';
mkdir($entryDir, 0777, true);
// 块注释里的假 main（列首）不能被当成入口
file_put_contents($entryDir . '/a_comment.tp', <<<'TP'
/*
function main(
*/
function helper(): void
{
    println("helper");
}
TP);
// 缩进的合法全局 main 必须被识别为入口
file_put_contents($entryDir . '/z_real.tp', <<<'TP'
    function main(): void
    {
        println("real-main");
    }
TP);
$r = runProc([$php, $root . '/main.php', 'build', 'a_comment.tp', 'z_real.tp'], $entryDir);
$exe = $entryDir . '/z_real' . (PHP_OS_FAMILY === 'Windows' ? '.exe' : '');
check('入口识别：注释假 main 不误判、缩进真 main 被识别', is_file($exe), $r['out']);
if (is_file($exe)) {
    $rr = runProc([$exe], $entryDir);
    check('入口识别：产物按真实入口运行', $rr['code'] === 0 && str_contains($rr['out'], 'real-main'), $rr['out']);
}
// 多入口：两个文件都声明全局 main → 明确报错
file_put_contents($entryDir . '/b_dup.tp', <<<'TP'
function main(): void
{
    println("dup");
}
TP);
$r = runProc([$php, $root . '/main.php', 'build', 'a_comment.tp', 'z_real.tp', 'b_dup.tp'], $entryDir);
check('入口识别：多入口报错并返回非零',
    $r['code'] !== 0 && str_contains($r['out'], 'multiple entry files containing function main'), $r['out']);

// ---- 2) 安装根：无 tcc/ 的发布目录 ----
if (!extension_loaded('phar')) {
    echo "SKIP 安装根测试（当前 PHP 无 phar 扩展）\n";
} else {
    $install = $base . '/install';
    mkdir($install, 0777, true);
    $r = runProc([$php, '-d', 'phar.readonly=0', $root . '/build.php', '-o', $install . '/tphp.phar'], $root);
    check('安装根：phar 构建成功', $r['code'] === 0 && is_file($install . '/tphp.phar'), $r['out']);
    if (is_file($install . '/tphp.phar')) {
        // 最小发布目录：runtime/prelude.h + lib/Math（故意不建 tcc/）
        mkdir($install . '/runtime', 0777, true);
        copy($root . '/runtime/prelude.h', $install . '/runtime/prelude.h');
        mkdir($install . '/lib/Math', 0777, true);
        copy($root . '/lib/Math/c.tp', $install . '/lib/Math/c.tp');
        copy($root . '/lib/Math/math.tp', $install . '/lib/Math/math.tp');

        $work = $base . '/work';
        mkdir($work, 0777, true);
        file_put_contents($work . '/use_math.tp', <<<'TP'
use function Math\sqrt;

function main(): void
{
    println(sqrt(9.0));
}
TP);
        $r = runProc([$php, $install . '/tphp.phar', 'build', 'use_math.tp', '--emit-c', '--cc', 'gcc'], $work);
        check('安装根：无 tcc/ 的发布目录仍能定位 runtime/ 与 lib/',
            $r['code'] === 0 && is_file($work . '/build/use_math.c'), $r['out']);
    }
}

// ---- 3) ProcRunner：双管道大输出不死锁 + 超时终止 ----
require_once $root . '/src/Builder/ProcRunner.php';
$child = 'for ($i = 0; $i < 20000; $i++) { echo str_repeat(chr(111), 32), PHP_EOL; fwrite(STDERR, str_repeat(chr(101), 32) . PHP_EOL); }';
[$code, $so, $se] = \Tphp\Builder\ProcRunner::run(
    implode(' ', array_map('escapeshellarg', [$php, '-r', $child]))
);
check('ProcRunner：stdout/stderr 同时大输出不死锁',
    $code === 0 && strlen($so) > 600000 && strlen($se) > 600000,
    "code={$code} stdout=" . strlen($so) . ' stderr=' . strlen($se));
$t0 = microtime(true);
[$code, , $se] = \Tphp\Builder\ProcRunner::run(
    implode(' ', array_map('escapeshellarg', [$php, '-r', 'sleep(10);'])),
    0.5
);
$elapsed = microtime(true) - $t0;
check('ProcRunner：超时返回 124 并终止子进程',
    $code === 124 && $elapsed < 5.0 && str_contains($se, 'timed out'),
    "code={$code} elapsed={$elapsed} stderr={$se}");

// ---- 4) Android 缺 NDK：显式报错、非零返回 ----
$savedNdk = getenv('ANDROID_NDK');
$savedSdk = getenv('ANDROID_SDK');
putenv('ANDROID_NDK');
putenv('ANDROID_SDK');
$androidDir = $base . '/android';
mkdir($androidDir, 0777, true);
file_put_contents($androidDir . '/hello.tp', <<<'TP'
function main(): void
{
    println("hi");
}
TP);
$r = runProc([$php, $root . '/main.php', 'build', 'hello.tp', '-os', 'android', '-arch', 'arm64'], $androidDir);
putenv($savedNdk === false ? 'ANDROID_NDK' : 'ANDROID_NDK=' . $savedNdk);
putenv($savedSdk === false ? 'ANDROID_SDK' : 'ANDROID_SDK=' . $savedSdk);
check('Android 缺 NDK：非零退出且指引文案正常',
    $r['code'] !== 0
    && str_contains($r['out'], '-os android requires ANDROID_NDK environment variable')
    && !str_contains($r['out'], 'C:////')
    && !str_contains($r['out'], '\\n'),
    $r['out']);

rmTree($base);

echo "\n{$pass} 通过, {$fail} 失败\n";
exit($fail === 0 ? 0 : 1);
