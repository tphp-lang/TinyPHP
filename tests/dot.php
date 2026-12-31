<?php

declare(strict_types=1);

/**
 * `.` 指令测试：递归收集当前目录全部 *.tp（含子目录），
 * 跳过 vendor / build / .git 与隐藏目录，并遵守 tphp.json 的 ignore 与默认 scripts/tests/.tphp-build 忽略；
 * 入口按全局 function main 判定（产物以入口命名）。
 *
 *   1) 建临时目录树：main.tp（入口）+ lib.tp + sub/helper.tp + ignored/vendor/x.tp
 *   2) 在该目录内 `php main.php run .`
 *   3) 断言：编译成功、输出含子目录文件内容、产物命名取入口、vendor 被跳过
 *
 * 用法：php tests/dot.php
 */

$root = dirname(__DIR__);
$php = PHP_BINARY;
$pass = 0;
$fail = 0;

function check(string $name, bool $ok, string $detail = ''): bool
{
    global $pass, $fail;
    if ($ok) {
        echo "PASS {$name}\n";
        $pass++;
    } else {
        echo "FAIL {$name}\n{$detail}\n";
        $fail++;
    }
    return $ok;
}

$dir = $root . '/build/tests/dot_src';
// 产物后缀按宿主平台（Windows 带 .exe，POSIX 无后缀——Builder 按目标 os 决定）
$exe = $dir . (PHP_OS_FAMILY === 'Windows' ? '/main.exe' : '/main');
$cFile = $dir . '/build/main.c';
@mkdir($dir . '/sub', 0777, true);
@mkdir($dir . '/ignored/vendor', 0777, true);
@mkdir($dir . '/build', 0777, true);

file_put_contents($dir . '/main.tp', <<<'TP'
use function sub\sub_helper;

function main(): void
{
    println("main-ok");
    println(greet());
    println(sub_helper());
}
TP);

file_put_contents($dir . '/lib.tp', <<<'TP'
function greet(): string
{
    return "lib-ok";
}
TP);

file_put_contents($dir . '/sub/helper.tp', <<<'TP'
namespace sub;

function sub_helper(): string
{
    return "sub-ok";
}
TP);

// vendor 目录必须被跳过（其中的 .tp 文件不参与编译）
file_put_contents($dir . '/ignored/vendor/x.tp', <<<'TP'
function this_should_not_compile(): void
{
}
TP);

@unlink($exe);
@unlink($cFile);
$cmd = 'cd ' . escapeshellarg($dir) . ' && ' . escapeshellarg($php) . ' '
    . escapeshellarg($root . '/main.php') . ' run . 2>&1';
$out = shell_exec($cmd) ?? '';

check('递归编译成功（含子目录）', is_file($exe), $out);
check('产物以入口命名（' . basename($exe) . '，与参数顺序无关）', is_file($exe), $out);
check('入口输出', str_contains($out, 'main-ok'), $out);
check('根层文件包含', str_contains($out, 'lib-ok'), $out);
check('子目录文件包含', str_contains($out, 'sub-ok'), $out);

$c = is_file($cFile) ? (string) file_get_contents($cFile) : '';
check('C 源码生成于 build/（相对 cwd）', $c !== '', (string) $cFile);
check('vendor 目录被跳过', $c !== '' && !str_contains($c, 'this_should_not_compile'), 'C 源码含 vendor 内容');

// 清理
array_map('unlink', array_merge(
    glob($dir . '/*.tp') ?: [],
    glob($dir . '/sub/*.tp') ?: [],
    glob($dir . '/ignored/vendor/*.tp') ?: [],
    [$exe, $cFile],
));
@rmdir($dir . '/sub');
@rmdir($dir . '/ignored/vendor');
@rmdir($dir . '/ignored');
@rmdir($dir . '/build');
@rmdir($dir);

// ---------------------------------------------------------------- 第二组：`.` 输入遵守 ignore 与默认忽略
function removeTree(string $p): void
{
    if (!is_dir($p)) {
        return;
    }
    foreach (scandir($p) ?: [] as $f) {
        if ($f === '.' || $f === '..') {
            continue;
        }
        $fp = $p . '/' . $f;
        if (is_dir($fp)) {
            removeTree($fp);
        } else {
            @unlink($fp);
        }
    }
    @rmdir($p);
}

$dir2 = $root . '/build/tests/dot_ignore_src';
removeTree($dir2);
@mkdir($dir2 . '/examples', 0777, true);
@mkdir($dir2 . '/Draft', 0777, true);
@mkdir($dir2 . '/tests', 0777, true);
@mkdir($dir2 . '/scripts', 0777, true);
file_put_contents($dir2 . '/tphp.json', json_encode([
    'name' => 'Local/DotIgnore',
    'version' => '0.1.0',
    'type' => 'app',
    'ignore' => ['examples/', 'Draft/'],
], JSON_UNESCAPED_SLASHES));
file_put_contents($dir2 . '/main.tp', <<<'TP'
function main(): void
{
    println("dot-ignore-ok " + strval(dot_helper()));
}
TP);
file_put_contents($dir2 . '/helper.tp', <<<'TP'
function dot_helper(): int
{
    return 42;
}
TP);
// 以下 .tp 若被误收集会导致编译失败（重复 main / 语法错误 / 命名空间与路径不符）
file_put_contents($dir2 . '/examples/demo.tp', "function main(): void\n{\n    println(\"wrong\");\n}\n");
file_put_contents($dir2 . '/Draft/Bad.tp', "function broken( { not tp\n");
file_put_contents($dir2 . '/tests/Broken.tp', "namespace this is not valid tp\n");
file_put_contents($dir2 . '/scripts/Hook.tp', "namespace this is not valid tp\n");

$cmd2 = 'cd ' . escapeshellarg($dir2) . ' && ' . escapeshellarg($php) . ' '
    . escapeshellarg($root . '/main.php') . ' run . 2>&1';
$out2 = shell_exec($cmd2) ?? '';
check('`.` 收集遵守 tphp.json ignore（examples/、Draft/ 被排除）且自动并入其余根级 .tp',
    str_contains($out2, 'dot-ignore-ok 42'), $out2);
check('`.` 默认跳过 tests/ 与 scripts/ 下的 .tp',
    str_contains($out2, 'dot-ignore-ok 42'), $out2);

// 无 tphp.json 场景：默认 scripts/ tests/ 忽略同样生效
$dir3 = $root . '/build/tests/dot_default_ignore';
removeTree($dir3);
@mkdir($dir3 . '/tests', 0777, true);
@mkdir($dir3 . '/scripts', 0777, true);
file_put_contents($dir3 . '/main.tp', "function main(): void\n{\n    println(\"default-ignore-ok\");\n}\n");
file_put_contents($dir3 . '/tests/Broken.tp', "namespace this is not valid tp\n");
file_put_contents($dir3 . '/scripts/Hook.tp', "namespace this is not valid tp\n");
$cmd3 = 'cd ' . escapeshellarg($dir3) . ' && ' . escapeshellarg($php) . ' '
    . escapeshellarg($root . '/main.php') . ' run . 2>&1';
$out3 = shell_exec($cmd3) ?? '';
check('无 tphp.json 时 `.` 仍默认跳过 tests/ 与 scripts/',
    str_contains($out3, 'default-ignore-ok'), $out3);

removeTree($dir2);
removeTree($dir3);

echo "\n{$pass} 通过, {$fail} 失败\n";
exit($fail === 0 ? 0 : 1);
