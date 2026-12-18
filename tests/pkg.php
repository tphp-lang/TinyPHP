<?php

declare(strict_types=1);

use Tphp\Pkg\SemVer;

/*
 * `tphp pkg` 端到端测试（RFC §15.2）：临时目录 + 本地 file:// registry fixture。
 *
 * 覆盖：SemVer 单元、init/add/remove/install/update/list、传递依赖、冲突报告、
 * engines 校验（求解预筛 + 编译期）、sha 篡改、二进制条目拒绝、编译器集成
 * （use 包代码 → 编译 → 运行产物）、无清单项目零回归。
 *
 * 用法：php tests/pkg.php（fixture 全部构建在系统临时目录，运行后清理）
 */

const PKG_TEST_REGISTRY_VERSIONS = ['0.1.0', '0.2.0'];

$failures = 0;
$passes = 0;

function ok(bool $cond, string $name): void
{
    global $failures, $passes;
    if ($cond) {
        $passes++;
        echo "PASS {$name}\n";
    } else {
        $failures++;
        echo "FAIL {$name}\n";
    }
}

function runInDir(string $dir, string $cmd): array
{
    $full = PHP_OS_FAMILY === 'Windows'
        ? 'cd /d ' . escapeshellarg($dir) . ' && ' . $cmd
        : 'cd ' . escapeshellarg($dir) . ' && ' . $cmd;
    $out = [];
    $code = 0;
    @exec($full . ' 2>&1', $out, $code);
    return [implode("\n", $out), $code];
}

function rmDirAll(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($it as $f) {
        $f->isDir() && !$f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($dir);
}

function writeZip(string $zipPath, string $srcDir): void
{
    // PharData：.zip 后缀即 zip 格式；buildFromDirectory 把目录内容放进 zip 根
    //（归档根 = 包根，tphp.json 在顶层）。对象销毁后内容已落盘。
    $phar = new PharData($zipPath);
    $phar->buildFromDirectory($srcDir);
    unset($phar);
    if (!is_file($zipPath)) {
        throw new RuntimeException("zip build failed: {$zipPath}");
    }
}

$root = dirname(__DIR__);
$main = $root . '/main.php';
$workspace = sys_get_temp_dir() . '/tphp-pkg-test-' . getmypid() . '-' . bin2hex(random_bytes(3));
@mkdir($workspace, 0777, true);

// ---------------------------------------------------------------- fixtures
// registry：acme/math（0.1.0/0.2.0）、acme/extra（依赖 acme/math ^0.1.0）、
// acme/conflict（依赖 acme/math ^0.3.0）、acme/badeng（engines ^99.0）、
// acme/binary（含 .exe 条目）。
$registryDir = $workspace . '/registry';
@mkdir($registryDir . '/packages', 0777, true);

$pkgSrc = [
    'acme/math' => [
        'tphp.json' => '{"name":"acme/math","version":"%VER%"}',
        'Acme/Math.tp' => "namespace Acme;\n\nfunction add(int \$a, int \$b): int\n{\n    return \$a + \$b;\n}\n",
    ],
    'acme/extra' => [
        'tphp.json' => '{"name":"acme/extra","version":"0.1.0"}',
        'Acme/Extra/Boost.tp' => "namespace Acme\\Extra;\n\nuse function Acme\\add;\n\nfunction boost(int \$x): int\n{\n    return add(\$x, 10);\n}\n",
    ],
    'acme/conflict' => [
        'tphp.json' => '{"name":"acme/conflict","version":"0.1.0"}',
        'Acme/Conflict/Boom.tp' => "namespace Acme\\Conflict;\n\nfunction boom(): int\n{\n    return 1;\n}\n",
    ],
    'acme/badeng' => [
        'tphp.json' => '{"name":"acme/badeng","version":"0.1.0","engines":{"tphp":"^99.0"}}',
        'Acme/Bad/Fail.tp' => "namespace Acme\\Bad;\n\nfunction nope(): int\n{\n    return 2;\n}\n",
    ],
    'acme/binary' => [
        'tphp.json' => '{"name":"acme/binary","version":"0.1.0"}',
        'Acme/Bin/Fake.tp' => "namespace Acme\\Bin;\n\nfunction fake(): int\n{\n    return 3;\n}\n",
        'tool.exe' => "MZ-not-really",
    ],
];

foreach (['acme/math', 'acme/extra', 'acme/conflict', 'acme/badeng', 'acme/binary'] as $pkg) {
    $versions = $pkg === 'acme/math' ? PKG_TEST_REGISTRY_VERSIONS : ['0.1.0'];
    $versionsMeta = [];
    foreach ($versions as $ver) {
        $srcDir = $workspace . '/pkgsrc/' . str_replace('/', '-', $pkg) . '-' . $ver;
        @mkdir($srcDir . '/' . dirname(array_key_first(array_slice($pkgSrc[$pkg], 1))), 0777, true);
        foreach ($pkgSrc[$pkg] as $rel => $content) {
            $dst = $srcDir . '/' . $rel;
            @mkdir(dirname($dst), 0777, true);
            file_put_contents($dst, str_replace('%VER%', $ver, $content));
        }
        if ($pkg === 'acme/binary') {
            file_put_contents($srcDir . '/tool.exe', 'MZ-not-really'); // 顶层 .exe 条目
        }
        $zipPath = $workspace . '/zips/' . str_replace('/', '-', $pkg) . '-' . $ver . '.zip';
        @mkdir(dirname($zipPath), 0777, true);
        writeZip($zipPath, $srcDir);
        $versionsMeta[$ver] = [
            'version' => $ver,
            'dist' => [
                'shasum' => hash_file('sha256', $zipPath),
                'size' => filesize($zipPath),
                'url' => 'file:///' . str_replace('\\', '/', $zipPath),
            ],
            'namespaces' => $pkg === 'acme/math' ? ['Acme'] : [ucwords(str_replace('/', '\\', $pkg), '\\/')],
        ];
        if ($pkg === 'acme/extra') {
            $versionsMeta[$ver]['require'] = ['acme/math' => '^0.2.0']; // 与 root 空约束选中的 0.2.0 兼容
        }
        if ($pkg === 'acme/conflict') {
            $versionsMeta[$ver]['require'] = ['acme/math' => '^0.3.0']; // math 无 0.3.x，必然冲突
        }
        if ($pkg === 'acme/badeng') {
            $versionsMeta[$ver]['engines'] = ['tphp' => '^99.0'];
        }
        if ($pkg === 'acme/math') {
            $versionsMeta[$ver]['namespaces'] = ['Acme'];
        }
        if ($pkg === 'acme/binary') {
            $versionsMeta[$ver]['namespaces'] = ['Acme\\Bin'];
        }
    }
    $meta = ['name' => $pkg, 'description' => 'fixture ' . $pkg, 'versions' => $versionsMeta];
    file_put_contents(
        $registryDir . '/packages/' . str_replace('/', '-', $pkg) . '.json',
        json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n",
    );
}
// 修正 acme/math 等包的包名文件名（name 内 '/' 不能进文件名）：统一用 '-' 上面已处理；
// Registry 按 <name>.json（原样含 /）查找 → 需要建子目录形态文件
foreach (['acme/math', 'acme/extra', 'acme/conflict', 'acme/badeng', 'acme/binary'] as $pkg) {
    $dash = $registryDir . '/packages/' . str_replace('/', '-', $pkg) . '.json';
    $real = $registryDir . '/packages/' . $pkg . '.json';
    @mkdir(dirname($real), 0777, true);
    if (!is_file($real)) {
        @copy($dash, $real);
    }
}
// Registry 查找路径 = packages/<name>.json（含 '/'）→ Windows 上 '/' 即目录分隔，
// 上面的 copy 已把 'acme/math.json' 写进 packages/ 子路径。

$registryUrl = 'file:///' . str_replace('\\', '/', $registryDir);
$php = PHP_BINARY;
$pkgCmd = static fn (string $dir, string $args): string
    => escapeshellarg($php) . ' ' . escapeshellarg($main) . ' pkg ' . $args . ' --registry ' . escapeshellarg($registryUrl);

// ---------------------------------------------------------------- T1 SemVer
require $root . '/src/Pkg/SemVer.php';
ok(SemVer::satisfies('0.1.5', '^0.1.0'), 'semver caret 0.x same-minor');
ok(!SemVer::satisfies('0.2.0', '^0.1.0'), 'semver caret 0.x next-minor out');
ok(SemVer::satisfies('0.2.0', '^0.2.0'), 'semver caret 0.x same-minor new');
ok(SemVer::satisfies('0.3.0', '^0.3.0'), 'semver caret zero-major same-minor');
ok(!SemVer::satisfies('0.4.0', '^0.3.0'), 'semver caret zero-major next-minor out');
ok(SemVer::satisfies('1.2.5', '~1.2.3'), 'semver tilde in');
ok(!SemVer::satisfies('1.3.0', '~1.2.3'), 'semver tilde out');
ok(SemVer::satisfies('1.4.2', '1.x'), 'semver wildcard major');
ok(SemVer::satisfies('1.2.9', '1.2.x'), 'semver wildcard minor');
ok(SemVer::satisfies('1.5.0', '>=1.2.0 <2.0.0'), 'semver range AND');
ok(SemVer::satisfies('2.0.0', '^1.0.0 || ^2.0.0'), 'semver OR');
ok(SemVer::satisfies('1.0.0-alpha.1', '^1.0.0-alpha'), 'semver prerelease explicit');
ok(!SemVer::satisfies('1.0.0-alpha.1', '^1.0.0'), 'semver prerelease not picked by release constraint');
ok(SemVer::compare('1.0.0-alpha', '1.0.0-alpha.1') === -1, 'semver prerelease ordering');

// ---------------------------------------------------------------- T2 init
$project = $workspace . '/project';
@mkdir($project, 0777, true);
[$out, $code] = runInDir($project, $pkgCmd($project, 'init --name demo/app'));
ok($code === 0 && is_file($project . '/tphp.json'), 'pkg init creates tphp.json');
ok(str_contains($out, 'Created manifest'), 'pkg init prints confirmation');

// ---------------------------------------------------------------- T3 add
[$out, $code] = runInDir($project, $pkgCmd($project, 'add acme/math'));
ok($code === 0, 'pkg add acme/math exit 0');
$lock = json_decode((string)file_get_contents($project . '/tphp.lock'), true);
ok(($lock['packages']['acme/math']['version'] ?? '') === '0.2.0', 'resolver picks highest 0.2.0');
ok(is_file($project . '/vendor/acme/math/tphp.json'), 'package installed to vendor/acme/math');
ok(is_file($project . '/vendor/acme/math/Acme/Math.tp'), 'package namespace file extracted');
[$out, $code] = runInDir($project, $pkgCmd($project, 'add acme/math'));
ok($code === 0 && str_contains($out, 'kept'), 'pkg add idempotent (kept)');

// ---------------------------------------------------------------- T4 install --frozen
rmDirAll($project . '/vendor');
[$out, $code] = runInDir($project, $pkgCmd($project, 'install --frozen'));
ok($code === 0 && is_dir($project . '/vendor/acme/math'), 'install --frozen rebuilds vendor from lock');

// ---------------------------------------------------------------- T5 传递依赖
[$out, $code] = runInDir($project, $pkgCmd($project, 'add acme/extra'));
ok($code === 0, 'pkg add acme/extra exit 0');
$lock = json_decode((string)file_get_contents($project . '/tphp.lock'), true);
ok(isset($lock['packages']['acme/extra']) && isset($lock['packages']['acme/math']),
    'transitive dependency resolved into lock');
ok(($lock['packages']['acme/math']['version'] ?? '') === '0.2.0', 'transitive satisfies existing pick');

// ---------------------------------------------------------------- T6 编译器集成
file_put_contents($project . '/main.tp', <<<'TP'
use function Acme\add;
use function Acme\Extra\boost;

function main(): void
{
    println("add=" + strval(add(2, 3)));
    println("boost=" + strval(boost(5)));
}
TP);
[$out, $code] = runInDir($project, escapeshellarg($php) . ' ' . escapeshellarg($main) . ' run main.tp');
ok($code === 0, 'build+run with vendor package exit 0');
ok(str_contains($out, 'add=5') && str_contains($out, 'boost=15'), 'package functions execute correctly');

// ---------------------------------------------------------------- T7 冲突报告
[$out, $code] = runInDir($project, $pkgCmd($project, 'add acme/conflict'));
ok($code !== 0 && str_contains($out, '[resolver]'), 'conflicting constraint reported by resolver');

// ---------------------------------------------------------------- T8 engines
[$out, $code] = runInDir($project, $pkgCmd($project, 'add acme/badeng'));
ok($code !== 0 && str_contains($out, '[resolver]') && str_contains($out, 'engines'),
    'engines-incompatible package filtered at resolve time');
// 编译期 engines：直接改锁
$lock = json_decode((string)file_get_contents($project . '/tphp.lock'), true);
$lock['packages']['acme/math']['engines'] = ['tphp' => '^99.0'];
file_put_contents($project . '/tphp.lock', json_encode($lock, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
[$out, $code] = runInDir($project, escapeshellarg($php) . ' ' . escapeshellarg($main) . ' build main.tp');
ok($code !== 0 && str_contains($out, '[engines]'), 'compile-time engines check rejects lock');
// 恢复锁
unset($lock['packages']['acme/math']['engines']);
file_put_contents($project . '/tphp.lock', json_encode($lock, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

// ---------------------------------------------------------------- T9 sha 篡改
$lock = json_decode((string)file_get_contents($project . '/tphp.lock'), true);
$lock['packages']['acme/math']['sha256'] = str_repeat('0', 64);
file_put_contents($project . '/tphp.lock', json_encode($lock, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
rmDirAll($project . '/vendor');
[$out, $code] = runInDir($project, $pkgCmd($project, 'install'));
ok($code !== 0 && str_contains($out, '[integrity]'), 'sha256 mismatch rejected at install');
// 恢复锁（重装会删掉坏锁吗？不会——恢复原 sha 重装）
$lock['packages']['acme/math']['sha256'] = hash_file('sha256', $workspace . '/zips/acme-math-0.2.0.zip');
file_put_contents($project . '/tphp.lock', json_encode($lock, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
[$out, $code] = runInDir($project, $pkgCmd($project, 'install'));
ok($code === 0, 'install succeeds after lock restored');

// ---------------------------------------------------------------- T10 二进制条目
[$out, $code] = runInDir($project, $pkgCmd($project, 'add acme/binary'));
ok($code !== 0 && str_contains($out, '[extract]') && str_contains($out, '.exe'),
    'binary artifact entry rejected at install');
ok(!is_dir($project . '/vendor/acme/binary'), 'rejected package not placed in vendor');

// ---------------------------------------------------------------- T11 remove
// 先移除 binary（T10 在清单留下了装不上的依赖，先恢复干净状态）
[$out, $code] = runInDir($project, $pkgCmd($project, 'remove acme/binary'));
ok($code === 0, 'remove binary (unstallable dep) succeeds');
[$out, $code] = runInDir($project, $pkgCmd($project, 'remove acme/extra'));
ok($code === 0, 'pkg remove exit 0');
ok(!is_dir($project . '/vendor/acme/extra'), 'removed package directory cleaned');
$lock = json_decode((string)file_get_contents($project . '/tphp.lock'), true);
ok(!isset($lock['packages']['acme/extra']), 'removed package out of lock');

// ---------------------------------------------------------------- T12 list
[$out, $code] = runInDir($project, $pkgCmd($project, 'list --json'));
ok($code === 0 && str_contains($out, 'acme/math'), 'list --json outputs lockfile');
[$out, $code] = runInDir($project, $pkgCmd($project, 'list --tree'));
ok($code === 0 && str_contains($out, 'acme/math 0.2.0'), 'list --tree shows packages');

// ---------------------------------------------------------------- T13 无清单零回归
$plain = $workspace . '/plain';
@mkdir($plain, 0777, true);
file_put_contents($plain . '/hello.tp', <<<'TP'
function main(): void
{
    println("plain-ok");
}
TP);
[$out, $code] = runInDir($plain, escapeshellarg($php) . ' ' . escapeshellarg($main) . ' run hello.tp');
ok($code === 0 && str_contains($out, 'plain-ok'), 'no-manifest project builds unchanged');

// ---------------------------------------------------------------- 清理与汇总
rmDirAll($workspace);
echo "\n{$passes} 通过, {$failures} 失败\n";
exit($failures === 0 ? 0 : 1);
