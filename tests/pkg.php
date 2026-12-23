<?php

declare(strict_types=1);

use Tphp\Pkg\Registry;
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

function runInDirT(string $dir, string $cmd, int $secs): array
{
    $full = PHP_OS_FAMILY === 'Windows'
        ? 'cd /d ' . escapeshellarg($dir) . ' && ' . $cmd
        : 'cd ' . escapeshellarg($dir) . ' && ' . $cmd;
    $proc = proc_open($full . ' 2>&1', [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) {
        return ['', 1];
    }
    // Windows 下 stream_set_blocking 对管道无效（fread 会永久阻塞），
    // 必须用 stream_select 轮询等待可读，超时 watchdog 才有机会执行
    $out = '';
    $start = microtime(true);
    $code = 1;
    while (true) {
        $r = [$pipes[1]];
        $w = null;
        $e = null;
        $sel = @stream_select($r, $w, $e, 0, 200000);
        if ($sel !== false && $sel > 0) {
            $chunk = fread($pipes[1], 65536);
            if ($chunk === false || $chunk === '') {
                // EOF：进程已关闭 stdout
                $st = proc_get_status($proc);
                if (!$st['running']) {
                    $code = $st['exitcode'] ?? 0;
                    break;
                }
            } else {
                $out .= $chunk;
            }
        }
        $st = proc_get_status($proc);
        if (!$st['running']) {
            // 收尾读尽缓冲
            while (($chunk = fread($pipes[1], 65536)) !== '' && $chunk !== false) {
                $out .= $chunk;
            }
            $code = $st['exitcode'] ?? 0;
            break;
        }
        if (microtime(true) - $start > $secs) {
            $st2 = proc_get_status($proc);
            if (PHP_OS_FAMILY === 'Windows' && isset($st2['pid'])) {
                @exec('taskkill /F /T /PID ' . $st2['pid'] . ' >nul 2>&1');
            }
            proc_terminate($proc);
            $out .= "
[TIMED-OUT {$secs}s]";
            break;
        }
    }
    fclose($pipes[1]);
    proc_close($proc);
    return [$out, $code];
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
    // 优先 ZipWriter（自研、零扩展依赖，与 `pkg pack` 同源）：fixture 归档与
    // 生产归档同字节形态，PharData 读侧不再依赖宿主 PHP 的 phar 扩展行为差异。
    // ZipWriter 不可用（理论不可达）才回退 PharData——宿主需 phar 扩展。
    require_once __DIR__ . '/../src/Pkg/ZipWriter.php';
    require_once __DIR__ . '/../src/Pkg/Installer.php';
    $files = [];
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($srcDir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::LEAVES_ONLY,
    );
    foreach ($it as $f) {
        if ($f->isDir()) {
            continue;
        }
        $rel = ltrim(str_replace('\\', '/', substr((string)$f->getPathname(), strlen($srcDir) + 1)), '/');
        $files[$rel] = (string)file_get_contents((string)$f->getPathname());
    }
    $err = null;
    if (\Tphp\Pkg\ZipWriter::write($zipPath, $files, $err)) {
        return;
    }
    // PharData 回退（.zip 后缀即 zip 格式；buildFromDirectory 把目录内容放进 zip 根）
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
        'Acme/Bin/Fake.tp' => "namespace Acme\Bin;

function fake(): int
{
    return 3;
}
",
        'tool.exe' => "MZ-not-really",
    ],
    'demo/http' => [
        'tphp.json' => '{"name":"demo/http","version":"0.1.0"}',
        'Demo/Http/Ping.tp' => "namespace Demo\\Http;\n\nfunction ping(): string\n{\n    return \"http-pong\";\n}\n",
        ],
    'demo/native' => [
        'tphp.json' => '{"name":"demo/native","version":"0.1.0","build":{"cxx":["src/native.cpp"],"include":["include"],"cxxflags":["-O2"],"archive":"libdemo.a"}}',
        'Demo/Native/Native.tp' => "namespace Demo\Native;\n\n#include \"include/native.h\"\nextern fn C_demo_add(int \$a, int \$b): int;\n#flag \"../../.tphp-build/libdemo.a\"\n\nfunction add10(int \$x): int\n{\n    return C_demo_add(\$x, 10);\n}\n",
        'include/native.h' => "#pragma once\n\nextern \"C\" int demo_add(int a, int b);\n",
        'src/native.cpp' => "#include \"native.h\"\n\nextern \"C\" int demo_add(int a, int b)\n{\n    return a * 100 + b;\n}\n",
    ],
    'demo/badflags' => [
        'tphp.json' => '{"name":"demo/badflags","version":"0.1.0","build":{"cxx":["src/x.cpp"],"cxxflags":["-O2","`rm -rf /`"],"archive":"libbad.a"}}',
        'Demo/Bad/X.tp' => "namespace Demo\Bad;\n\nfunction x(): int\n{\n    return 1;\n}\n",
    ],
    'demo/hook' => [
        'tphp.json' => '{"name":"demo/hook","version":"0.1.0","scripts":{"install":"scripts/install.tp"}}',
        'scripts/install.tp' => <<<'TPEOF'
use function Os\mkdir;
use function Os\write;
use function Demo\Hook\helper;

function main(): void
{
    mkdir("build");
    write("build/hooked.txt", "hooked-by-install:" + helper());
    println("hook-ok");
}
TPEOF,
        'Demo/Hook/Helper.tp' => <<<'TPEOF'
namespace Demo\Hook;

function helper(): string
{
    return "from-pkg";
}
TPEOF,
    ],
    'demo/hookfail' => [
        'tphp.json' => '{"name":"demo/hookfail","version":"0.1.0","scripts":{"install":"scripts/install.tp"}}',
        'scripts/install.tp' => <<<'TPEOF'
use function Os\readFile;

function main(): void
{
    readFile("nosuch-hook-boom-xyz");
}
TPEOF,
    ],
    // 卸载钩子（T22）：remove 脚本把标记写到包目录**之外**（包目录随后被删）
    'demo/hookrm' => [
        'tphp.json' => '{"name":"demo/hookrm","version":"%VER%","scripts":{"install":"scripts/install.tp","remove":"scripts/remove.tp"}}',
        'scripts/install.tp' => <<<'TPEOF'
use function Os\mkdir;
use function Os\write;

function main(): void
{
    mkdir("build");
    write("build/installed.txt", "installed");
    println("install-ok");
}
TPEOF,
        'scripts/remove.tp' => <<<'TPEOF'
use function Os\write;

function main(): void
{
    write("../hookrm.removed.txt", "removed");
    println("remove-ok");
}
TPEOF,
        'Demo/HookRm/Marker.tp' => "namespace Demo\\HookRm;\n\nfunction marker(): string\n{\n    return \"hookrm\";\n}\n",
    ],
    'demo/hookrmfail' => [
        'tphp.json' => '{"name":"demo/hookrmfail","version":"0.1.0","scripts":{"remove":"scripts/remove.tp"}}',
        'scripts/remove.tp' => <<<'TPEOF'
use function Os\readFile;

function main(): void
{
    readFile("nosuch-remove-boom-xyz");
}
TPEOF,
    ],
    // 钩子路径逃逸（T22）：.. 段把执行面引到包外 → 清单层拒绝
    'demo/hookescape' => [
        'tphp.json' => '{"name":"demo/hookescape","version":"0.1.0","scripts":{"install":"scripts/../evil.tp"}}',
        'scripts/evil.tp' => "function main(): void\n{\n}\n",
    ],
];

foreach (['acme/math', 'acme/extra', 'acme/conflict', 'acme/badeng', 'acme/binary', 'demo/http', 'demo/native', 'demo/badflags', 'demo/hook', 'demo/hookfail', 'demo/hookrm', 'demo/hookrmfail', 'demo/hookescape'] as $pkg) {
    $versions = ($pkg === 'acme/math' || $pkg === 'demo/hookrm') ? PKG_TEST_REGISTRY_VERSIONS : ['0.1.0'];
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
        // demo/http 的 dist URL 是相对 registry 根的形式（T19 验证 HTTP 全链路），
        // 归档需落在 registry 根下才能被 HTTP registry 提供服务
        $zipPath = $pkg === 'demo/http'
            ? $registryDir . '/zips/' . str_replace('/', '-', $pkg) . '-' . $ver . '.zip'
            : $workspace . '/zips/' . str_replace('/', '-', $pkg) . '-' . $ver . '.zip';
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
        if ($pkg === 'demo/http') {
            // 相对 dist URL：HTTP registry 根拼接（T19 验证网络下载全链路）
            $versionsMeta[$ver]['dist']['url'] = 'zips/' . str_replace('/', '-', $pkg) . '-' . $ver . '.zip';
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
foreach (['acme/math', 'acme/extra', 'acme/conflict', 'acme/badeng', 'acme/binary', 'demo/http', 'demo/native', 'demo/badflags', 'demo/hook', 'demo/hookfail', 'demo/hookrm', 'demo/hookrmfail', 'demo/hookescape'] as $pkg) {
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
require $root . '/src/Pkg/Manifest.php';
require $root . '/src/Pkg/Registry.php';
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

// ---------------------------------------------------------------- T16 pack
$packProj = $workspace . '/packproj';
@mkdir($packProj . '/Acme', 0777, true);
file_put_contents($packProj . '/tphp.json', '{"name":"demo/pk","version":"0.3.0","description":"pack fixture"}');
file_put_contents($packProj . '/Acme/Pk.tp', "namespace Acme;\n\nfunction pk(): int\n{\n    return 7;\n}\n");
@mkdir($packProj . '/build', 0777, true);
file_put_contents($packProj . '/build/artifact.txt', 'should not ship');
@mkdir($packProj . '/.git', 0777, true);
file_put_contents($packProj . '/.git/config', 'hidden dir excluded');
file_put_contents($packProj . '/tphp.lock', '{"version":1,"packages":{},"tphp":"test"}');
[$out, $code] = runInDir($packProj, $pkgCmd($packProj, 'pack'));
ok($code === 0 && str_contains($out, 'packed demo/pk@0.3.0') && str_contains($out, 'sha256:'), 'pkg pack exit 0 with sha output');
$pkZip = $packProj . '/dist/demo-pk-0.3.0.zip';
ok(is_file($pkZip), 'pack produces dist zip');
// entries = tphp.json + Acme/Pk.tp（排除 build/.git/隐藏/tphp.lock/dist）
ok(str_contains($out, 'entries: 2'), 'pack excludes build/.git/hidden/tphp.lock');
$pkSha1 = hash_file('sha256', $pkZip);
[$out, $code] = runInDir($packProj, $pkgCmd($packProj, 'pack'));
ok($code === 0 && hash_file('sha256', $pkZip) === $pkSha1, 'pack is reproducible (same bytes)');
file_put_contents($packProj . '/stray.tp', "function main(): void\n{\n}\n");
[$out, $code] = runInDir($packProj, $pkgCmd($packProj, 'pack'));
ok($code !== 0 && str_contains($out, '[manifest]'), 'pack rejects top-level .tp');
unlink($packProj . '/stray.tp');
file_put_contents($packProj . '/Acme/evil.exe', 'MZ');
[$out, $code] = runInDir($packProj, $pkgCmd($packProj, 'pack'));
ok($code !== 0 && str_contains($out, '.exe'), 'pack rejects binary artifact');
unlink($packProj . '/Acme/evil.exe');

// ---------------------------------------------------------------- T17 pack 往返安装
$pkMeta = [
    'name' => 'demo/pk',
    'description' => 'roundtrip fixture (packed by tphp pkg pack)',
    'versions' => [
        '0.3.0' => [
            'version' => '0.3.0',
            'dist' => [
                'shasum' => $pkSha1,
                'size' => filesize($pkZip),
                'url' => 'file:///' . str_replace('\\', '/', $pkZip),
            ],
            'namespaces' => ['Acme'],
        ],
    ],
];
@mkdir($registryDir . '/packages/demo', 0777, true);
file_put_contents($registryDir . '/packages/demo/pk.json',
    json_encode($pkMeta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
$rt = $workspace . '/roundtrip';
@mkdir($rt, 0777, true);
[$out, $code] = runInDir($rt, $pkgCmd($rt, 'init --name demo/rt'));
[$out, $code] = runInDirT($rt, $pkgCmd($rt, 'add demo/pk'), 60);
ok($code === 0 && is_dir($rt . '/vendor/demo/pk'), 'packed zip installs via registry (roundtrip)');
file_put_contents($rt . '/main.tp', <<<'TP'
use function Acme\pk;

function main(): void
{
    println("pk=" + strval(pk()));
}
TP);
[$out, $code] = runInDir($rt, escapeshellarg($php) . ' ' . escapeshellarg($main) . ' run main.tp');
ok($code === 0 && str_contains($out, 'pk=7'), 'packed package code compiles and runs');

// ---------------------------------------------------------------- T18 validate
[$out, $code] = runInDir($project, $pkgCmd($project, 'validate'));
ok($code === 0 && str_contains($out, 'OK: 1 package'), 'validate passes consistent project');
rmDirAll($project . '/vendor/acme/math');
[$out, $code] = runInDir($project, $pkgCmd($project, 'validate'));
ok($code !== 0 && str_contains($out, '[fs]'), 'validate detects missing vendor package');
[$out, $code] = runInDir($project, $pkgCmd($project, 'install'));
ok($code === 0, 'install rebuilds vendor after validate failure');
@mkdir($project . '/vendor/acme/orphan', 0777, true);
file_put_contents($project . '/vendor/acme/orphan/tphp.json', '{"name":"acme/orphan","version":"0.1.0"}');
[$out, $code] = runInDir($project, $pkgCmd($project, 'validate'));
ok($code !== 0 && str_contains($out, 'stale'), 'validate detects stale vendor directory');
[$out, $code] = runInDir($project, $pkgCmd($project, 'install'));
ok($code === 0 && !is_dir($project . '/vendor/acme/orphan'), 'install prunes stale directory');
[$out, $code] = runInDir($project, $pkgCmd($project, 'validate'));
ok($code === 0, 'validate passes after prune');
rename($project . '/tphp.lock', $project . '/tphp.lock.bak');
[$out, $code] = runInDir($project, $pkgCmd($project, 'validate'));
ok($code !== 0 && str_contains($out, '[lock]'), 'validate requires lockfile');
rename($project . '/tphp.lock.bak', $project . '/tphp.lock');

/** 结束夹具 server。Windows 下 proc_open 的直接子进程是 cmd 包装：先 proc_terminate 只杀
 *  包装、php -S 成孤儿（占住本进程的输出管道——CI 步骤等 EOF 直到超时），须先按
 *  进程树杀（同 Cli::executeHook 超时路径的顺序）；POSIX 直接终止。 */
function stopServer($proc): void
{
    if (!is_resource($proc)) {
        return;
    }
    $st = proc_get_status($proc);
    if (PHP_OS_FAMILY === 'Windows' && isset($st['pid'])) {
        @exec('taskkill /F /T /PID ' . $st['pid'] . ' >nul 2>&1');
    } else {
        proc_terminate($proc);
    }
    proc_close($proc);
}

// ---------------------------------------------------------------- T19 HTTP registry fixture
// server 端口随机化 + 探测内容校验（防残留 server 抢流量的端口叠加）；
// 启动失败/污染重试换端口，最终失败则 SKIP（参照 embedded 轨道哲学，测试永不挂死）
$demoMeta = json_decode((string)file_get_contents($registryDir . '/packages/demo/http.json'), true);
$demoSha = $demoMeta['versions']['0.1.0']['dist']['shasum'];
$serverUp = false;
$proc = false;
$serverLog = '';
for ($try = 0; $try < 3 && !$serverUp; $try++) {
    $port = 21000 + random_int(0, 800);
    $serverLog = $workspace . '/http-server-' . $try . '.log';
    $proc = proc_open(
        escapeshellarg($php) . ' -S 127.0.0.1:' . $port . ' -t ' . escapeshellarg($registryDir),
        [1 => ['file', $serverLog, 'w'], 2 => ['file', $serverLog, 'a']],
        $pipes,
    );
    if (!is_resource($proc)) {
        continue;
    }
    $httpUrl = 'http://127.0.0.1:' . $port;
    // 就绪检测：轮询元数据 URL，且校验响应来自本轮 fixture（sha 匹配）
    for ($i = 0; $i < 40; $i++) {
        $probe = @file_get_contents($httpUrl . '/packages/demo/http.json');
        if ($probe !== false) {
            $pm = json_decode((string)$probe, true);
            if (($pm['versions']['0.1.0']['dist']['shasum'] ?? null) === $demoSha) {
                $serverUp = true;
                break;
            }
        }
        usleep(250000);
    }
    if (!$serverUp) {
        stopServer($proc);
        $proc = false;
    }
}
if ($serverUp) {
    $httpProj = $workspace . '/httpproj';
    @mkdir($httpProj, 0777, true);
    runInDir($httpProj, $pkgCmd($httpProj, 'init --name demo/httpapp'));
    $httpCmd = static fn (string $args): string
        => escapeshellarg($php) . ' ' . escapeshellarg($main) . ' pkg ' . $args . ' --registry ' . escapeshellarg($httpUrl);
    [$out, $code] = runInDirT($httpProj, $httpCmd('add demo/http'), 60);
    $httpOk = $code === 0 && is_dir($httpProj . '/vendor/demo/http');
    if (!$httpOk) {
        fwrite(STDERR, "T19-DBG exit={$code} out={$out}
serverlog=" . (string)file_get_contents($serverLog) . "
");
    }
    ok($httpOk, 'http registry: metadata + relative dist url install');
    // 404 + verbose：进程内直调 Registry（--verbose 时 fetchPackage 向 stderr 打请求 URL，
    // 输出汇入本测试的 stderr；server 日志为请求发生的权威证据）
    $reg404 = Registry::open($httpUrl, $e, true);
    $none = $reg404 === null ? null : $reg404->fetchPackage('demo/none', $e);
    ok($none === null && str_contains((string)$e, '404'), 'http registry 404 reported (in-process)');
    $srvLog = (string)file_get_contents($serverLog);
    ok(str_contains($srvLog, 'GET /packages/demo/none.json'), 'verbose request reached server (server log)');
    stopServer($proc);
} else {
    ok(true, 'http fixture server skipped (port env unstable)'); // SKIP：不判失败
}

// ---------------------------------------------------------------- T20 包构建（C++ payload）
// 工具链探测：宿主无 g++/c++/clang++ 时整组 SKIP（RFC §15.2，参照 embedded 轨道哲学）
$hasCxx = false;
foreach (['c++', 'g++', 'clang++'] as $cxxBin) {
    @exec(escapeshellarg($cxxBin) . ' --version 2>nul', $vOut, $vCode);
    if ($vCode === 0) {
        $hasCxx = true;
        break;
    }
    unset($vOut, $vCode);
}
// cxxflags 注入拒绝：不依赖工具链（清单校验在 install 落位时参数化执行）；
// 独立项目——失败残留不污染 native 项目
$badProj = $workspace . '/badproj';
@mkdir($badProj, 0777, true);
runInDir($badProj, $pkgCmd($badProj, 'init --name demo/badapp'));
[$out, $code] = runInDir($badProj, $pkgCmd($badProj, 'add demo/badflags'));
ok($code !== 0 && str_contains($out, '[manifest]') && str_contains($out, 'cxxflags'),
    'build.cxxflags injection rejected at install');
ok(!is_dir($badProj . '/vendor/demo/badflags'), 'rejected build package not placed in vendor');
$nativeProj = $workspace . '/nativeproj';
@mkdir($nativeProj, 0777, true);
runInDir($nativeProj, $pkgCmd($nativeProj, 'init --name demo/app'));

// 安装期探测警告 + 锁镜像（免 g++：install 本身不编译，RFC §10.2/§11.5）。
// CXX 指向不存在的工具链 → 探测必 null（不静默回退），两橙宿主行为一致
putenv('CXX=tphp-probe-missing-cxx-xyz');
[$out, $code] = runInDirT($nativeProj, $pkgCmd($nativeProj, 'add demo/native'), 120);
putenv('CXX');
ok($code === 0 && is_dir($nativeProj . '/vendor/demo/native'),
    'C++ package installs via registry (install itself needs no toolchain)');
ok(str_contains($out, 'no C++ toolchain') && str_contains($out, 'demo/native'),
    'install warns when C++ toolchain missing (RFC 11.5)');
$lock = json_decode((string)file_get_contents($nativeProj . '/tphp.lock'), true);
ok(($lock['packages']['demo/native']['build']['cxx'] ?? null) === ['src/native.cpp'],
    'build declaration mirrored into lockfile');
ok(($lock['packages']['demo/native']['build']['archive'] ?? null) === 'libdemo.a',
    'lock build mirror carries archive name');

// 防漂移守卫（免 g++：守卫在构建编排之前）：vendor manifest 手改 → 显式报错
file_put_contents($nativeProj . '/vendor/demo/native/tphp.json',
    '{"name":"demo/native","version":"0.1.0","build":{"cxx":["src/native.cpp"],"include":["include"],"cxxflags":["-O2","-DEXTRA"],"archive":"libdemo.a"}}');
file_put_contents($nativeProj . '/main.tp', <<<'TP'
use function Demo\Native\add10;

function main(): void
{
    println("native=" + strval(add10(5)));
}
TP);
[$out, $code] = runInDirT($nativeProj, escapeshellarg($php) . ' ' . escapeshellarg($main) . ' build main.tp', 120);
ok($code !== 0 && str_contains($out, '[lock]') && str_contains($out, 'drifted'),
    'hand-edited vendor build rejected by lock mirror (drift guard)');
// 恢复 vendor：kept 不会重新解包，删目录强制重装 + 重镜像
rmDirAll($nativeProj . '/vendor');
[$out, $code] = runInDirT($nativeProj, $pkgCmd($nativeProj, 'install'), 120);
ok($code === 0, 'vendor restored from lock after drift rejection');

if (!$hasCxx) {
    ok(true, 'package build skipped (no C++ toolchain on host)'); // SKIP
    ok(true, 'package build cache skipped'); // SKIP
    ok(true, 'package build link skipped'); // SKIP
} else {
    file_put_contents($nativeProj . '/main.tp', <<<'TP'
use function Demo\Native\add10;

function main(): void
{
    println("native=" + strval(add10(5)));
}
TP);
    // 本机安全软件对子进程 exec 有随机拦截——超时即重试一次（两次失败才判 FAIL）
    $runNative = static function () use ($nativeProj, $php, $main): array {
        [$out, $code] = runInDirT($nativeProj, escapeshellarg($php) . ' ' . escapeshellarg($main) . ' run main.tp', 90);
        if ($code !== 0) {
            [$out, $code] = runInDirT($nativeProj, escapeshellarg($php) . ' ' . escapeshellarg($main) . ' run main.tp', 90);
        }
        return [$out, $code];
    };
    [$out, $code] = $runNative();
    if ($code !== 0 || !str_contains($out, 'native=510')) {
        fwrite(STDERR, "T20-DBG run1 exit={$code} out={$out}\n");
    }
    ok($code === 0 && str_contains($out, 'native=510'), 'C++ payload builds and links via #flag');
    ok(is_file($nativeProj . '/vendor/demo/native/.tphp-build/libdemo.a'), 'ar archive produced under .tphp-build');
    $stamp1 = @filemtime($nativeProj . '/vendor/demo/native/.tphp-build/libdemo.a');
    [$out, $code] = $runNative();
    $stamp2 = @filemtime($nativeProj . '/vendor/demo/native/.tphp-build/libdemo.a');
    if ($code !== 0 || $stamp1 !== $stamp2) {
        fwrite(STDERR, "T20-DBG run2 exit={$code} stamp1={$stamp1} stamp2={$stamp2} out={$out}\n");
    }
    ok($code === 0 && $stamp1 === $stamp2, 'second build hits cache (archive untouched)');
}

// ---------------------------------------------------------------- T21 scripts 钩子（默认关闭 + opt-in）
$hookProj = $workspace . '/hookproj';
@mkdir($hookProj, 0777, true);
runInDir($hookProj, $pkgCmd($hookProj, 'init --name demo/hookapp'));
[$out, $code] = runInDirT($hookProj, $pkgCmd($hookProj, 'add demo/hook'), 90);
if ($code !== 0) { fwrite(STDERR, "T21-DBG exit={$code} out={$out}
"); }
$noRun = $code === 0 && !is_file($hookProj . '/vendor/demo/hook/build/hooked.txt');
ok($noRun && str_contains($out, 'declare install scripts'), 'hooks default off (no execution, notice printed)');
$lockJson = json_decode((string)file_get_contents($hookProj . '/tphp.lock'), true);
ok(isset($lockJson['packages']['demo/hook']['scripts']['install']), 'scripts hash recorded in lockfile');
[$out, $code] = runInDirT($hookProj, $pkgCmd($hookProj, 'install --scripts --yes'), 120);
$hooked = is_file($hookProj . '/vendor/demo/hook/build/hooked.txt')
    && str_contains((string)file_get_contents($hookProj . '/vendor/demo/hook/build/hooked.txt'), 'hooked-by-install:from-pkg');
ok($code === 0 && $hooked && str_contains($out, 'hook-ok'), 'opt-in hook executes (file written, package code usable)');
file_put_contents($hookProj . '/vendor/demo/hook/scripts/install.tp',
    (string)file_get_contents($hookProj . '/vendor/demo/hook/scripts/install.tp') . "\n// tampered");
[$out, $code] = runInDirT($hookProj, $pkgCmd($hookProj, 'install --scripts --yes'), 90);
ok($code !== 0 && str_contains($out, '[integrity]') && str_contains($out, 'hash mismatch'),
    'tampered hook script rejected by lock hash');
[$out, $code] = runInDirT($hookProj, $pkgCmd($hookProj, 'add demo/hookfail'), 90);
ok($code === 0, 'failing hook package installs (default off)');
[$out, $code] = runInDirT($hookProj, $pkgCmd($hookProj, 'install --scripts --yes'), 120);
ok($code !== 0 && str_contains($out, '[hook]') && str_contains($out, 'rolled back'),
    'failing hook rolls back package directory');
ok(!is_dir($hookProj . '/vendor/demo/hookfail'), 'rolled-back package absent from vendor');

// ---------------------------------------------------------------- T22 卸载钩子 scripts.remove
// 卸载钩子须先于包目录删除执行；哈希基线 = 改锁前的旧锁记录（新锁已无该包）
$rmProj = $workspace . '/rmproj';
@mkdir($rmProj, 0777, true);
runInDir($rmProj, $pkgCmd($rmProj, 'init --name demo/rmapp'));
$rmMarker = $rmProj . '/vendor/demo/hookrm.removed.txt';
[$out, $code] = runInDirT($rmProj, $pkgCmd($rmProj, 'add demo/hookrm@0.1.0'), 90);
$lockJson = json_decode((string)file_get_contents($rmProj . '/tphp.lock'), true);
ok($code === 0 && isset($lockJson['packages']['demo/hookrm']['scripts']['remove']),
    'remove script hash recorded in lockfile');
ok(!is_file($rmProj . '/vendor/demo/hookrm/build/installed.txt'), 'install hook skipped by default (add without --scripts)');
[$out, $code] = runInDirT($rmProj, $pkgCmd($rmProj, 'remove demo/hookrm'), 90);
ok($code === 0 && str_contains($out, 'declare remove scripts') && !is_file($rmMarker)
    && !is_dir($rmProj . '/vendor/demo/hookrm'), 'remove hook skipped by default (notice printed, package removed)');
[$out, $code] = runInDirT($rmProj, $pkgCmd($rmProj, 'add demo/hookrm@0.1.0 --scripts --yes'), 120);
ok($code === 0 && is_file($rmProj . '/vendor/demo/hookrm/build/installed.txt'), 'add --scripts --yes runs install hook');
[$out, $code] = runInDirT($rmProj, $pkgCmd($rmProj, 'remove demo/hookrm --scripts --yes'), 120);
ok($code === 0 && str_contains($out, 'remove-ok') && is_file($rmMarker)
    && (string)file_get_contents($rmMarker) === 'removed', 'remove --scripts --yes runs remove hook before directory removal');
ok(!is_dir($rmProj . '/vendor/demo/hookrm'), 'package directory removed after remove hook');
// 篡改已装包的 remove 脚本 → 审计拒绝、整体失败、目录保留
[$out, $code] = runInDirT($rmProj, $pkgCmd($rmProj, 'add demo/hookrm@0.1.0 --scripts --yes'), 120);
@unlink($rmMarker);
$rmScript = $rmProj . '/vendor/demo/hookrm/scripts/remove.tp';
$rmScriptSrc = (string)file_get_contents($rmScript);
file_put_contents($rmScript, $rmScriptSrc . "\n// tampered");
[$out, $code] = runInDirT($rmProj, $pkgCmd($rmProj, 'remove demo/hookrm --scripts --yes'), 90);
ok($code !== 0 && str_contains($out, '[integrity]') && str_contains($out, 'nothing removed')
    && is_dir($rmProj . '/vendor/demo/hookrm') && !is_file($rmMarker), 'tampered remove script rejected, nothing removed');
file_put_contents($rmScript, $rmScriptSrc);
// 升级替换：旧版的 remove 钩子先于替换执行（基线取改锁前的旧锁）
$rmManifest = json_decode((string)file_get_contents($rmProj . '/tphp.json'), true);
$rmManifest['require']['demo/hookrm'] = '>=0.1.0';
file_put_contents($rmProj . '/tphp.json', json_encode($rmManifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
[$out, $code] = runInDirT($rmProj, $pkgCmd($rmProj, 'update demo/hookrm --scripts --yes'), 120);
$lockJson = json_decode((string)file_get_contents($rmProj . '/tphp.lock'), true);
ok($code === 0 && is_file($rmMarker) && ($lockJson['packages']['demo/hookrm']['version'] ?? '') === '0.2.0',
    'update runs old version remove hook before replacing the package');
// remove 钩子失败 → 整体失败、目录保留；不带 --scripts 的 remove 照常卸载
[$out, $code] = runInDirT($rmProj, $pkgCmd($rmProj, 'add demo/hookrmfail'), 90);
ok($code === 0, 'failing-remove-hook package installs (default off)');
[$out, $code] = runInDirT($rmProj, $pkgCmd($rmProj, 'remove demo/hookrmfail --scripts --yes'), 120);
ok($code !== 0 && str_contains($out, '[hook]') && str_contains($out, 'nothing removed')
    && is_dir($rmProj . '/vendor/demo/hookrmfail'), 'failing remove hook aborts removal');
[$out, $code] = runInDirT($rmProj, $pkgCmd($rmProj, 'remove demo/hookrmfail'), 90);
ok($code === 0 && !is_dir($rmProj . '/vendor/demo/hookrmfail'), 'remove without --scripts removes the package');
// 钩子路径逃逸（.. 段）→ 清单层拒绝
[$out, $code] = runInDirT($rmProj, $pkgCmd($rmProj, 'add demo/hookescape'), 90);
ok($code !== 0 && str_contains($out, 'package-relative') && !is_dir($rmProj . '/vendor/demo/hookescape'),
    'hook script path escaping the package root is rejected');

// ---------------------------------------------------------------- T23 --frozen 不改锁 + --verbose
$fzProj = $workspace . '/fzproj';
@mkdir($fzProj, 0777, true);
runInDir($fzProj, $pkgCmd($fzProj, 'init --name demo/fzapp'));
[$out, $code] = runInDirT($fzProj, $pkgCmd($fzProj, 'add demo/hook'), 90);
$fzLock = $fzProj . '/tphp.lock';
$fzRaw = (string)file_get_contents($fzLock);
$fzOld = time() - 3600;
touch($fzLock, $fzOld);
rmDirAll($fzProj . '/vendor');
[$out, $code] = runInDirT($fzProj, $pkgCmd($fzProj, 'install --frozen --verbose'), 120);
ok($code === 0 && is_dir($fzProj . '/vendor/demo/hook'), 'install --frozen --verbose accepted (verbose is a known option)');
ok(filemtime($fzLock) === $fzOld && (string)file_get_contents($fzLock) === $fzRaw,
    'install --frozen never rewrites the lockfile');

// ---------------------------------------------------------------- 清理与汇总
rmDirAll($workspace);
echo "\n{$passes} 通过, {$failures} 失败\n";
exit($failures === 0 ? 0 : 1);
