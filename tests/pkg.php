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

/**
 * 手工构造中央目录声明大小的 ZIP（stored method=0），无需真实分配声明的未压缩字节。
 * 用于验证安装器在「读取/写盘前」就拒绝虚报超大解压尺寸/超大条目数的归档。
 * @param list<array{0:string, 1:int, 2:string}> $rows [name, declaredUncompressedSize, payload]
 */
function writeForgedZip(string $zipPath, array $rows): void
{
    $chunks = [];
    $central = [];
    $offset = 0;
    foreach ($rows as [$name, $usize, $payload]) {
        $nb = $name;
        $crc = crc32($payload);
        $csize = strlen($payload);
        $flags = 0x0800;
        $chunks[] = pack('VvvvvvVVVvv', 0x04034b50, 20, $flags, 0, 0, 0x0021, $crc, $csize, $usize, strlen($nb), 0) . $nb . $payload;
        $central[] = pack('VvvvvvvVVVvvvvvVV', 0x02014b50, (3 << 8) | 20, 20, $flags, 0, 0, 0x0021,
            $crc, $csize, $usize, strlen($nb), 0, 0, 0, 0, 0644 << 16, $offset) . $nb;
        $offset += strlen($chunks[count($chunks) - 1]);
    }
    $cd = implode('', $central);
    $count = count($central);
    $eocd = pack('VvvvvVVv', 0x06054b50, 0, 0, $count, $count, strlen($cd), $offset, 0);
    file_put_contents($zipPath, implode('', $chunks) . $cd . $eocd);
}

function countFilesIn(string $dir): int
{
    if (!is_dir($dir)) {
        return 0;
    }
    $n = 0;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if ($f->isFile()) {
            $n++;
        }
    }
    return $n;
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
        'include/native.h' => "#pragma once\n#define DEMO_MUL 100\n\nextern \"C\" int demo_add(int a, int b);\n",
        'src/native.cpp' => "#include \"native.h\"\n\nextern \"C\" int demo_add(int a, int b)\n{\n    return a * DEMO_MUL + b;\n}\n",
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
    // TPHP_VENDOR（规范 07 章）：包内引用点应指向自身 vendor 包根
    'demo/vc' => [
        'tphp.json' => '{"name":"demo/vc","version":"0.1.0"}',
        'Demo/Vc/Vc.tp' => <<<'TPEOF'
namespace Demo\Vc;

#flag -I{TPHP_VENDOR}
use function Os\isFile;

function vendorFile(): bool
{
    return isFile(TPHP_VENDOR + PATH_SEP + "Demo/Vc/Vc.tp");
}
TPEOF,
    ],
];

foreach (['acme/math', 'acme/extra', 'acme/conflict', 'acme/badeng', 'acme/binary', 'demo/http', 'demo/native', 'demo/badflags', 'demo/hook', 'demo/hookfail', 'demo/hookrm', 'demo/hookrmfail', 'demo/hookescape', 'demo/vc'] as $pkg) {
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
foreach (['acme/math', 'acme/extra', 'acme/conflict', 'acme/badeng', 'acme/binary', 'demo/http', 'demo/native', 'demo/badflags', 'demo/hook', 'demo/hookfail', 'demo/hookrm', 'demo/hookrmfail', 'demo/hookescape', 'demo/vc'] as $pkg) {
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
require $root . '/src/Install/Paths.php'; // Registry 网络层的 CA 定位用（本入口无 autoloader）
require $root . '/src/Pkg/SemVer.php';
require $root . '/src/Pkg/Manifest.php';
require $root . '/src/Pkg/Registry.php';
require $root . '/src/Pkg/GitUrl.php';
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

// ---------------------------------------------------------------- T3 colon constraint syntax (+ legacy @ compat)
$colonProj = $workspace . '/colonproj';
@mkdir($colonProj, 0777, true);
runInDir($colonProj, $pkgCmd($colonProj, 'init --name demo/colon'));
[$out, $code] = runInDir($colonProj, $pkgCmd($colonProj, 'add acme/math:~0.1'));
$colonLock = json_decode((string)@file_get_contents($colonProj . '/tphp.lock'), true);
$colonMan = json_decode((string)@file_get_contents($colonProj . '/tphp.json'), true);
ok($code === 0 && ($colonLock['packages']['acme/math']['version'] ?? '') === '0.1.0'
    && ($colonMan['require']['acme/math'] ?? '') === '~0.1',
    'pkg add <name>:<constraint> resolves and writes the v1 constraint');

$legacyProj = $workspace . '/legacyproj';
@mkdir($legacyProj, 0777, true);
runInDir($legacyProj, $pkgCmd($legacyProj, 'init --name demo/legacy'));
[$out, $code] = runInDir($legacyProj, $pkgCmd($legacyProj, 'add acme/math@0.1.0'));
$legacyLock = json_decode((string)@file_get_contents($legacyProj . '/tphp.lock'), true);
ok($code === 0 && ($legacyLock['packages']['acme/math']['version'] ?? '') === '0.1.0',
    'pkg add <name>@<constraint> remains supported as legacy syntax');
[$out, $code] = runInDir($legacyProj, $pkgCmd($legacyProj, 'add acme/math:'));
ok($code !== 0 && str_contains($out, 'invalid package spec'),
    'pkg add rejects an empty colon constraint');
[$out, $code] = runInDir($legacyProj, $pkgCmd($legacyProj, 'add acme/math:~0.1@x'));
ok($code !== 0 && str_contains($out, 'not valid'),
    'pkg add rejects malformed mixed colon/at constraint');

// ---------------------------------------------------------------- T3b add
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

// ---------------------------------------------------------------- T6b TPHP_VENDOR（规范 07 章：引用点包根）
[$out, $code] = runInDir($project, $pkgCmd($project, 'add demo/vc'));
ok($code === 0 && is_dir($project . '/vendor/demo/vc'), 'pkg add demo/vc exit 0');
file_put_contents($project . '/vendorcheck.tp', <<<'TP'
use function Demo\Vc\vendorFile;
use function Os\isFile;

function main(): void
{
    println("app=" + (TPHP_VENDOR == TPHP_USE ? "true" : "false"));
    println("appfile=" + (isFile(TPHP_VENDOR + PATH_SEP + "tphp.json") ? "true" : "false"));
    println("pkg=" + (vendorFile() ? "true" : "false"));
}
TP);
[$out, $code] = runInDir($project, escapeshellarg($php) . ' ' . escapeshellarg($main) . ' run vendorcheck.tp');
ok($code === 0 && str_contains($out, 'app=true') && str_contains($out, 'appfile=true'),
    'TPHP_VENDOR (app) anchored at exe dir holding the manifest');
ok(str_contains($out, 'pkg=true'), 'TPHP_VENDOR (package) points at its own vendor root');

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
$binMan = json_decode((string)file_get_contents($project . '/tphp.json'), true);
$binLock = json_decode((string)file_get_contents($project . '/tphp.lock'), true);
ok($code !== 0 && str_contains($out, '[extract]') && str_contains($out, '.exe'),
    'binary artifact entry rejected at install');
ok(!is_dir($project . '/vendor/acme/binary'), 'rejected package not placed in vendor');
ok(!isset($binMan['require']['acme/binary']) && !isset($binLock['packages']['acme/binary']),
    'failed add rolls back manifest and lockfile');

// ---------------------------------------------------------------- T10b 解压元数据预检（防 zip bomb OOM）与双读取器独立验证
require_once $root . '/src/Pkg/Installer.php';
$instObj = \Tphp\Pkg\Installer::forProject($workspace . '/zip-unit-inst', null);
$refInst = new ReflectionClass(\Tphp\Pkg\Installer::class);
$callExtract = static function (string $method, string $zip, string $dst, ?string &$err) use ($instObj, $refInst): bool {
    $m = $refInst->getMethod($method);
    $args = [$zip, $dst, &$err];
    return (bool)$m->invokeArgs($instObj, $args);
};

// ZipArchive 直调用例需要 ext-zip；无 ext-zip 的宿主（如 CI 精简 php-cli）改测 PharData
// 同语义——两条解压路径共用 validateEntriesMeta（entry limit / case-colliding /
// 总解压字节门禁），安全预检等价。参照 embedded 轨道哲学：按环境降级，永不 fatal。
$hasZipExt = class_exists('ZipArchive');

// 1) PharData 正常嵌套解压（不经 ZipArchive 间接验证，单独覆盖回退分支的目录结构）
$okSrc = $workspace . '/zok-src';
@mkdir($okSrc . '/Acme/Deep', 0777, true);
file_put_contents($okSrc . '/tphp.json', '{"name":"acme/zok","version":"0.1.0"}');
file_put_contents($okSrc . '/Acme/Deep/Nested.tp', "namespace Acme\\Deep;\nfunction v(): int { return 1; }\n");
file_put_contents($okSrc . '/Acme/Top.tp', "namespace Acme;\nfunction w(): int { return 2; }\n");
$okZip = $workspace . '/zok.zip';
writeZip($okZip, $okSrc);
$okDst = $workspace . '/zok-phar-dst';
@mkdir($okDst, 0777, true);
$e = null;
$okP = $callExtract('extractPharData', $okZip, $okDst, $e);
ok($okP && is_file($okDst . '/Acme/Deep/Nested.tp') && is_file($okDst . '/Acme/Top.tp'), 'PharData extractor preserves nested paths after metadata gate');

// 2) PharData 二进制条目预检拒绝：一个文件都不写出
$binDst = $workspace . '/zbin-phar-dst';
@mkdir($binDst, 0777, true);
$e = null;
$okBinP = $callExtract('extractPharData', $workspace . '/zips/acme-binary-0.1.0.zip', $binDst, $e);
ok(!$okBinP && $e !== null && str_contains($e, 'binary artifact') && countFilesIn($binDst) === 0,
    'PharData rejects binary entry during pre-check (zero files written)');

// 3) 伪造声明未压缩总大小 75 MiB（单条 25 MiB < 32 MiB 单条上限，合计 > 64 MiB 总上限）：
//    两条解压器路径都必须报「uncompressed size exceeds limit」，且目标目录 0 文件落盘。
$m = '{"name":"acme/bomb","version":"0.1.0"}';
$bombRows = [['tphp.json', strlen($m), $m]];
for ($i = 0; $i < 3; $i++) {
    $bombRows[] = ['Acme/Big' . $i . '.tp', 25 * 1024 * 1024, 'x'];
}
$bombZip = $workspace . '/bomb-total.zip';
writeForgedZip($bombZip, $bombRows);
foreach ($hasZipExt ? ['extractZipArchive', 'extractPharData'] : ['extractPharData'] as $extractor) {
    $dst = $workspace . '/bomb-dst-' . $extractor;
    @mkdir($dst, 0777, true);
    $e = null;
    $r = $callExtract($extractor, $bombZip, $dst, $e);
    ok(!$r && $e !== null && str_contains($e, 'archive uncompressed size exceeds limit') && countFilesIn($dst) === 0,
        "{$extractor} rejects inflated total size before reading/writing any entry"
        . ($hasZipExt ? '' : ' (no ext-zip on host, ZipArchive case covered via shared gate)'));
}

// 4) 完整 installPackages 路径解压炸弹失败：vendor 内无包目录、无残留 .tphp-tmp-*、无任何残留文件
$bombProj = $workspace . '/bomb-install-proj';
@mkdir($bombProj, 0777, true);
$inst2 = \Tphp\Pkg\Installer::forProject($bombProj, null);
$regLocal = Registry::open($registryDir, $e);
$recBomb = [[
    'version' => '0.1.0',
    'url' => 'file:///' . str_replace('\\', '/', $bombZip),
    'sha256' => hash_file('sha256', $bombZip),
    'size' => filesize($bombZip),
]];
$recByName = ['acme/bomb' => $recBomb[0]];
$e = null;
$instRes = $regLocal !== null ? $inst2->installPackages($recByName, $regLocal, $e) : null;
$tmpLeftovers = glob($bombProj . '/vendor/.tphp-tmp-*') ?: [];
ok($instRes === null && $e !== null && str_contains($e, 'uncompressed size exceeds limit')
    && !is_dir($bombProj . '/vendor/acme/bomb') && $tmpLeftovers === [] && countFilesIn($bombProj . '/vendor') === 0,
    'installPackages cleans temp dir and leaves vendor clean on bomb rejection');

// 5) 条目数超限（>10000）：先拒绝条目数，不解压任何条目
$manyRows = [['tphp.json', strlen($m), $m]];
for ($i = 0; $i < 10001; $i++) {
    $manyRows[] = ['Acme/F' . $i . '.tp', 1, 'a'];
}
$manyZip = $workspace . '/bomb-count.zip';
writeForgedZip($manyZip, $manyRows);
foreach ($hasZipExt ? ['extractZipArchive', 'extractPharData'] : ['extractPharData'] as $extractor) {
    $dst = $workspace . '/count-dst-' . $extractor;
    @mkdir($dst, 0777, true);
    $e = null;
    $r = $callExtract($extractor, $manyZip, $dst, $e);
    ok(!$r && $e !== null && str_contains($e, 'entry limit') && countFilesIn($dst) === 0,
        "{$extractor} rejects >MAX_ENTRIES before extracting"
        . ($hasZipExt ? '' : ' (no ext-zip on host, ZipArchive case covered via shared gate)'));
}

// 6) 大小写碰撞条目（Windows 上会互相覆盖）拒绝
$colSrc = $workspace . '/col-src';
@mkdir($colSrc, 0777, true);
$colZip = $workspace . '/col.zip';
// ZipWriter 允许大小写不同的键同时写入
require_once $root . '/src/Pkg/ZipWriter.php';
$ze = null;
\Tphp\Pkg\ZipWriter::write($colZip, [
    'tphp.json' => $m,
    'Acme/Name.tp' => 'a',
    'acme/name.tp' => 'b',
], $ze);
$colDst = $workspace . '/col-dst';
@mkdir($colDst, 0777, true);
$e = null;
$okCol = $callExtract($hasZipExt ? 'extractZipArchive' : 'extractPharData', $colZip, $colDst, $e);
ok(!$okCol && $e !== null && str_contains($e, 'case-colliding') && countFilesIn($colDst) === 0,
    'case-colliding entry names rejected before extraction'
    . ($hasZipExt ? '' : ' (via PharData, no ext-zip on host)'));

// ---------------------------------------------------------------- T11 remove
// T10 的失败 add 已回滚，清单保持干净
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
ok($code === 0 && str_contains($out, 'OK: 2 package'), 'validate passes consistent project');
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
    // 重定向/CONNECT 头链状态码必须取末条（旧实现取首条 302 会漏报后续 404）
    $rsM = (new ReflectionClass(Registry::class))->getMethod('responseStatus');
    $chainCode = $rsM->invoke(null, ['HTTP/1.1 200 Connection established', 'HTTP/1.1 302 Found', 'HTTP/1.1 404 Not Found']);
    ok($chainCode === 404, 'HTTP redirect/proxy header chain uses final status code');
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
// 再解析新增其他依赖时，kept 包的 build 镜像必须保留在锁里（否则编译期报 lock 无镜像）
[$out, $code] = runInDirT($nativeProj, $pkgCmd($nativeProj, 'add acme/math'), 120);
$lock = json_decode((string)file_get_contents($nativeProj . '/tphp.lock'), true);
ok($code === 0 && ($lock['packages']['demo/native']['build']['archive'] ?? null) === 'libdemo.a',
    'pkg add re-resolution preserves existing build mirror');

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

    // 只改头文件（不动 .cpp，不 sleep 跨秒）：内容哈希 stamp 必须失效并重编出新行为
    $stampRaw1 = (string)file_get_contents($nativeProj . '/vendor/demo/native/.tphp-build/build.stamp');
    $hdrPath = $nativeProj . '/vendor/demo/native/include/native.h';
    $hdrSrc = (string)file_get_contents($hdrPath);
    file_put_contents($hdrPath, str_replace('#define DEMO_MUL 100', '#define DEMO_MUL 200', $hdrSrc));
    [$out, $code] = $runNative();
    $stampRaw2 = (string)file_get_contents($nativeProj . '/vendor/demo/native/.tphp-build/build.stamp');
    ok($code === 0 && str_contains($out, 'native=1010') && $stampRaw1 !== $stampRaw2,
        'header-only change invalidates C++ build cache and updates linked binary');
}

// ---------------------------------------------------------------- T20b C++ 同名源对象名与 AR 覆盖
if (!$hasCxx) {
    ok(true, 'same-basename cpp object isolation skipped (no C++ toolchain)'); // SKIP
    ok(true, 'AR env override honored skipped (no C++ toolchain)'); // SKIP
} else {
    require_once $root . '/src/Pref/Pref.php';
    require_once $root . '/src/Builder/ProcRunner.php';
    require_once $root . '/src/Builder/CxxBuild.php';
    $prefU = \Tphp\Pref\Pref::parse(['tphp', 'build', 'dummy.tp']);
    $uDir = $workspace . '/cxx-same-basename';
    @mkdir($uDir . '/src/a', 0777, true);
    @mkdir($uDir . '/src/b', 0777, true);
    file_put_contents($uDir . '/src/a/unit.cpp', "extern \"C\" int from_a(){return 11;}\n");
    file_put_contents($uDir . '/src/b/unit.cpp', "extern \"C\" int from_b(){return 22;}\n");
    $uBuild = ['cxx' => ['src/a/unit.cpp', 'src/b/unit.cpp'], 'include' => [], 'cxxflags' => [], 'archive' => 'libboth.a'];
    $ue = null;
    $utool = null;
    $okU = \Tphp\Builder\CxxBuild::buildForPackage($uDir, $uBuild, $prefU, $ue, $utool);
    $objFiles = glob($uDir . '/.tphp-build/*.o') ?: [];
    $linkOk = false;
    if ($okU && count($objFiles) === 2 && $utool !== null) {
        file_put_contents($uDir . '/check.cpp', "extern \"C\" int from_a(); extern \"C\" int from_b();\nint main(){return (from_a()+from_b()==33)?0:1;}\n");
        $appName = PHP_OS_FAMILY === 'Windows' ? 'check.exe' : './check';
        $outBin = PHP_OS_FAMILY === 'Windows' ? 'check.exe' : 'check';
        [$lo, $lc] = runInDirT($uDir, escapeshellarg($utool) . ' check.cpp .tphp-build/libboth.a -o ' . escapeshellarg($outBin), 60);
        if ($lc === 0) {
            [, $rc] = runInDirT($uDir, $appName, 30);
            $linkOk = $rc === 0;
        }
    }
    ok($okU && count($objFiles) === 2 && $linkOk, 'same-basename cpp files produce distinct objects and both link');

    // AR 环境变量显式指定不可用工具：不静默回退，给出含 AR 提示的显式错误
    putenv('AR=tphp-definitely-missing-ar-xyz');
    $ue2 = null;
    $ut2 = null;
    $u2Dir = $workspace . '/cxx-ar-env';
    @mkdir($u2Dir, 0777, true);
    file_put_contents($u2Dir . '/x.cpp', 'int x(){return 1;}');
    $okArBad = \Tphp\Builder\CxxBuild::buildForPackage($u2Dir,
        ['cxx' => ['x.cpp'], 'include' => [], 'cxxflags' => [], 'archive' => 'libx.a'], $prefU, $ue2, $ut2);
    putenv('AR');
    ok($okArBad === false && $ue2 !== null && str_contains($ue2, 'AR'), 'AR env override honored (invalid explicit AR fails explicitly)');
}

// 钩子缓存工具链源指纹：lib/runtime 源文件变动须改变指纹（避免命中陈旧钩子二进制）
require_once $root . '/src/Pkg/Cache.php';
$fpRoot = sys_get_temp_dir() . '/tphp-pkg-fp-' . getmypid();
@mkdir($fpRoot . '/lib/Sub', 0777, true);
@mkdir($fpRoot . '/runtime', 0777, true);
file_put_contents($fpRoot . '/lib/Sub/A.tp', 'namespace Sub;');
file_put_contents($fpRoot . '/lib/Sub/impl.h', '#define A 1');
file_put_contents($fpRoot . '/runtime/prelude.h', '#define R 1');
file_put_contents($fpRoot . '/lib/Sub/readme.txt', 'doc');
$fp1 = \Tphp\Pkg\Cache::toolchainHash($fpRoot);
$fp2 = \Tphp\Pkg\Cache::toolchainHash($fpRoot . '/');
ok($fp1 === $fp2 && preg_match('/^[0-9a-f]{64}$/', $fp1) === 1, 'toolchain hash deterministic');
file_put_contents($fpRoot . '/lib/Sub/readme.txt', 'doc changed');
ok(\Tphp\Pkg\Cache::toolchainHash($fpRoot) === $fp1, 'toolchain hash ignores non-source files');
file_put_contents($fpRoot . '/lib/Sub/impl.h', '#define A 2');
$fp3 = \Tphp\Pkg\Cache::toolchainHash($fpRoot);
ok($fp3 !== $fp1, 'toolchain hash changes when lib header changes');
file_put_contents($fpRoot . '/runtime/prelude.h', '#define R 2');
ok(\Tphp\Pkg\Cache::toolchainHash($fpRoot) !== $fp3, 'toolchain hash changes when runtime header changes');
\Tphp\Pkg\Installer::rmDirAll($fpRoot);

// ---------------------------------------------------------------- T21 scripts 钩子（默认关闭 + opt-in）
$hookProj = $workspace . '/hookproj';
@mkdir($hookProj, 0777, true);
runInDir($hookProj, $pkgCmd($hookProj, 'init --name demo/hookapp'));
[$out, $code] = runInDirT($hookProj, $pkgCmd($hookProj, 'add demo/hook'), 120);
if ($code !== 0) { fwrite(STDERR, "T21-DBG exit={$code} out={$out}\n"); }
$hooked = is_file($hookProj . '/vendor/demo/hook/build/hooked.txt')
    && str_contains((string)file_get_contents($hookProj . '/vendor/demo/hook/build/hooked.txt'), 'hooked-by-install:from-pkg');
ok($code === 0 && $hooked && str_contains($out, 'hook-ok'), 'hooks run automatically by default');
$lockJson = json_decode((string)file_get_contents($hookProj . '/tphp.lock'), true);
ok(isset($lockJson['packages']['demo/hook']['scripts']['install']), 'scripts hash recorded in lockfile');
// --no-scripts 跳过执行
@unlink($hookProj . '/vendor/demo/hook/build/hooked.txt');
[$out, $code] = runInDirT($hookProj, $pkgCmd($hookProj, 'install --no-scripts'), 90);
ok($code === 0 && !is_file($hookProj . '/vendor/demo/hook/build/hooked.txt') && str_contains($out, '--no-scripts'),
    '--no-scripts skips hooks (notice printed)');
$hookScriptPath = $hookProj . '/vendor/demo/hook/scripts/install.tp';
$hookScriptSrc = (string)file_get_contents($hookScriptPath);
file_put_contents($hookScriptPath, $hookScriptSrc . "\n// tampered");
[$out, $code] = runInDirT($hookProj, $pkgCmd($hookProj, 'install'), 90);
ok($code !== 0 && str_contains($out, '[integrity]') && str_contains($out, 'hash mismatch'),
    'tampered hook script rejected by lock hash');
file_put_contents($hookScriptPath, $hookScriptSrc); // 恢复后继续测试钩子失败回滚
// 钩子失败：add 默认执行 → 直接失败并回滚该包
[$out, $code] = runInDirT($hookProj, $pkgCmd($hookProj, 'add demo/hookfail'), 120);
ok($code !== 0 && str_contains($out, '[hook]') && str_contains($out, 'rolled back'),
    'failing hook fails add and rolls back package directory');
ok(!is_dir($hookProj . '/vendor/demo/hookfail'), 'rolled-back package absent from vendor');
$lockJson = json_decode((string)file_get_contents($hookProj . '/tphp.lock'), true);
ok(isset($lockJson['packages']['demo/hook']['scripts']['install']),
    'failed add re-resolution preserves existing scripts hash baseline');

// ---------------------------------------------------------------- T22 卸载钩子 scripts.remove
// 卸载钩子须先于包目录删除执行；哈希基线 = 改锁前的旧锁记录（新锁已无该包）
$rmProj = $workspace . '/rmproj';
@mkdir($rmProj, 0777, true);
runInDir($rmProj, $pkgCmd($rmProj, 'init --name demo/rmapp'));
$rmMarker = $rmProj . '/vendor/demo/hookrm.removed.txt';
[$out, $code] = runInDirT($rmProj, $pkgCmd($rmProj, 'add demo/hookrm@0.1.0'), 120);
$lockJson = json_decode((string)file_get_contents($rmProj . '/tphp.lock'), true);
ok($code === 0 && isset($lockJson['packages']['demo/hookrm']['scripts']['remove']),
    'remove script hash recorded in lockfile');
ok(is_file($rmProj . '/vendor/demo/hookrm/build/installed.txt'), 'install hook runs automatically by default');
[$out, $code] = runInDirT($rmProj, $pkgCmd($rmProj, 'remove demo/hookrm'), 120);
ok($code === 0 && str_contains($out, 'remove-ok') && is_file($rmMarker)
    && (string)file_get_contents($rmMarker) === 'removed'
    && !is_dir($rmProj . '/vendor/demo/hookrm'), 'remove hook runs automatically before directory removal');
// --no-scripts 跳过两个方向的钩子
@unlink($rmMarker); // 清掉上一轮 remove 钩子写的标记
[$out, $code] = runInDirT($rmProj, $pkgCmd($rmProj, 'add demo/hookrm@0.1.0 --no-scripts'), 90);
ok($code === 0 && !is_file($rmProj . '/vendor/demo/hookrm/build/installed.txt')
    && str_contains($out, '--no-scripts'), 'add --no-scripts skips install hook');
[$out, $code] = runInDirT($rmProj, $pkgCmd($rmProj, 'remove demo/hookrm --no-scripts'), 90);
ok($code === 0 && !is_file($rmMarker) && !is_dir($rmProj . '/vendor/demo/hookrm'),
    'remove --no-scripts skips hook, package removed');
// 篡改已装包的 remove 脚本 → 审计拒绝、整体失败、目录保留
[$out, $code] = runInDirT($rmProj, $pkgCmd($rmProj, 'add demo/hookrm@0.1.0'), 120);
@unlink($rmMarker);
$rmScript = $rmProj . '/vendor/demo/hookrm/scripts/remove.tp';
$rmScriptSrc = (string)file_get_contents($rmScript);
file_put_contents($rmScript, $rmScriptSrc . "\n// tampered");
[$out, $code] = runInDirT($rmProj, $pkgCmd($rmProj, 'remove demo/hookrm'), 90);
ok($code !== 0 && str_contains($out, '[integrity]') && str_contains($out, 'nothing removed')
    && is_dir($rmProj . '/vendor/demo/hookrm') && !is_file($rmMarker), 'tampered remove script rejected, nothing removed');
file_put_contents($rmScript, $rmScriptSrc);
// 升级替换：旧版的 remove 钩子先于替换执行（基线取改锁前的旧锁）
$rmManifest = json_decode((string)file_get_contents($rmProj . '/tphp.json'), true);
$rmManifest['require']['demo/hookrm'] = '>=0.1.0';
file_put_contents($rmProj . '/tphp.json', json_encode($rmManifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
[$out, $code] = runInDirT($rmProj, $pkgCmd($rmProj, 'update demo/hookrm'), 120);
$lockJson = json_decode((string)file_get_contents($rmProj . '/tphp.lock'), true);
ok($code === 0 && is_file($rmMarker) && ($lockJson['packages']['demo/hookrm']['version'] ?? '') === '0.2.0',
    'update runs old version remove hook before replacing the package');
// remove 钩子失败 → 整体失败、目录保留；--no-scripts 的 remove 照常卸载
[$out, $code] = runInDirT($rmProj, $pkgCmd($rmProj, 'add demo/hookrmfail'), 90);
ok($code === 0, 'remove-only hook package installs (no install hook declared)');
[$out, $code] = runInDirT($rmProj, $pkgCmd($rmProj, 'remove demo/hookrmfail'), 120);
ok($code !== 0 && str_contains($out, '[hook]') && str_contains($out, 'nothing removed')
    && is_dir($rmProj . '/vendor/demo/hookrmfail'), 'failing remove hook aborts removal');
[$out, $code] = runInDirT($rmProj, $pkgCmd($rmProj, 'remove demo/hookrmfail --no-scripts'), 90);
ok($code === 0 && !is_dir($rmProj . '/vendor/demo/hookrmfail'), 'remove --no-scripts removes the package');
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

// ---------------------------------------------------------------- T24 v2 git 源（零 git 归档下载）
// URL 解析矩阵（doc/ops/packages.md）：四平台 × https/ssh/.git 后缀 × ref 三态
$g = Tphp\Pkg\GitUrl::parse('https://github.com/Acme/Util');
ok($g !== null && $g['platform'] === 'github' && $g['owner'] === 'Acme'
    && $g['repo'] === 'Util' && $g['ref'] === 'HEAD', 'git url: github https parses owner/repo/HEAD');
$g = Tphp\Pkg\GitUrl::parse('https://gitee.com/Acme/Util.git');
ok($g !== null && $g['platform'] === 'gitee' && $g['repo'] === 'Util', 'git url: gitee + .git suffix stripped');
$g = Tphp\Pkg\GitUrl::parse('https://gitlab.com/group/sub/Util');
ok($g !== null && $g['platform'] === 'gitlab' && $g['owner'] === 'group/sub', 'git url: gitlab nested group owner');
$g = Tphp\Pkg\GitUrl::parse('https://bitbucket.org/Acme/Util');
ok($g !== null && $g['platform'] === 'bitbucket', 'git url: bitbucket host recognized');
$g = Tphp\Pkg\GitUrl::parse('git@github.com:Acme/Util.git');
ok($g !== null && $g['platform'] === 'github' && Tphp\Pkg\GitUrl::canonicalUrl($g) === 'https://github.com/Acme/Util',
    'git url: ssh form normalized to https');
$g = Tphp\Pkg\GitUrl::parse('https://github.com/Acme/Util:v1.2.0');
ok($g !== null && $g['ref'] === 'v1.2.0', 'git url: :ref tag parsed');
$g = Tphp\Pkg\GitUrl::parse('https://github.com/Acme/Util:a1b2c3d');
ok($g !== null && $g['ref'] === 'a1b2c3d', 'git url: :ref commit sha parsed');
$g = Tphp\Pkg\GitUrl::parse('https://127.0.0.1:8080/Acme/Util');
ok($g !== null && $g['ref'] === 'HEAD' && $g['host'] === '127.0.0.1:8080', 'git url: port does not become a ref');
ok(Tphp\Pkg\GitUrl::parse('http://github.com/Acme/Util') === null, 'git url: plain http non-loopback rejected');
ok(Tphp\Pkg\GitUrl::parse('ftp://github.com/Acme/Util') === null, 'git url: non-http scheme rejected');
ok(Tphp\Pkg\GitUrl::parse('https://github.com/Acme') === null, 'git url: missing repo segment rejected');
$g = Tphp\Pkg\GitUrl::parse('https://example.test/acme/util');
$arc = Tphp\Pkg\GitUrl::archiveUrl($g, ['example.test' => 'file:///tmp/{owner}/{repo}/{ref}.zip']);
ok($arc === 'file:///tmp/acme/util/HEAD.zip', 'git archive: host template override renders placeholders');
$g = Tphp\Pkg\GitUrl::parse('https://github.com/Acme/Util:v1.0.0');
ok(Tphp\Pkg\GitUrl::archiveUrl($g) === 'https://github.com/Acme/Util/archive/v1.0.0.zip', 'git archive: github template');
$g = Tphp\Pkg\GitUrl::parse('https://gitee.com/Acme/Util:v1.0.0');
ok(Tphp\Pkg\GitUrl::archiveUrl($g) === 'https://gitee.com/Acme/Util/repository/archive/v1.0.0.zip', 'git archive: gitee template');
$g = Tphp\Pkg\GitUrl::parse('https://gitlab.com/group/sub/Util:v1.0.0');
ok(Tphp\Pkg\GitUrl::archiveUrl($g) === 'https://gitlab.com/group/sub/Util/-/archive/v1.0.0/Util-v1.0.0.zip',
    'git archive: gitlab template');
$g = Tphp\Pkg\GitUrl::parse('https://bitbucket.org/Acme/Util:v1.0.0');
ok(Tphp\Pkg\GitUrl::archiveUrl($g) === 'https://bitbucket.org/Acme/Util/get/v1.0.0.zip', 'git archive: bitbucket template');
$g = Tphp\Pkg\GitUrl::parse('https://unknown.test/Acme/Util');
ok(Tphp\Pkg\GitUrl::archiveUrl($g) === null, 'git archive: unknown host without override reports null');

// v2 清单（数组 require + type + ignore）解析
$v2ManDir = $workspace . '/v2man';
@mkdir($v2ManDir, 0777, true);
$v2ManPath = $v2ManDir . '/tphp.json';
file_put_contents($v2ManPath, json_encode([
    'name' => 'Acme/Greet',
    'version' => '0.0.1',
    'type' => 'lib',
    'require' => [
        ['name' => 'Acme/Util', 'version' => '1.0.0', 'url' => 'https://example.test/acme/util:v1.0.0'],
        ['name' => 'acme/legacy', 'version' => '^0.1.0'],
    ],
    'ignore' => ['document/', 'draft.tp'],
]));
$vm = null;
$ve = null;
ok(Tphp\Pkg\Manifest::load($v2ManPath, $vm, $ve), 'manifest v2: array require loads');
ok($vm !== null && $vm->require === ['Acme/Util' => '1.0.0', 'acme/legacy' => '^0.1.0']
    && $vm->sources === ['Acme/Util' => 'https://example.test/acme/util:v1.0.0'],
    'manifest v2: require/sources normalized');
ok($vm !== null && $vm->type === 'lib' && $vm->ignore === ['document/', 'draft.tp'], 'manifest v2: type/ignore parsed');
file_put_contents($v2ManPath, json_encode(['name' => 'Acme/Greet', 'require' => [
    ['name' => 'Acme/Util', 'version' => '1.0.0'],
    ['name' => 'Acme/Util', 'version' => '2.0.0'],
]]));
$vm = null;
ok(!Tphp\Pkg\Manifest::load($v2ManPath, $vm, $ve) && str_contains((string)$ve, 'duplicate'),
    'manifest v2: duplicate require names rejected');
file_put_contents($v2ManPath, json_encode(['name' => 'Acme/Greet', 'require' => [
    ['name' => 'Acme/Util', 'version' => '1.0.0', 'url' => 'ftp://x/y'],
]]));
$vm = null;
ok(!Tphp\Pkg\Manifest::load($v2ManPath, $vm, $ve), 'manifest v2: non-http require url rejected');
file_put_contents($v2ManPath, json_encode(['name' => 'Acme/Greet', 'type' => 'cli']));
$vm = null;
ok(!Tphp\Pkg\Manifest::load($v2ManPath, $vm, $ve) && str_contains((string)$ve, "'lib' or 'app'"),
    'manifest v2: invalid type rejected');
file_put_contents($v2ManPath, json_encode(['name' => 'Acme/Greet', 'ignore' => ['../escape.tp']]));
$vm = null;
ok(!Tphp\Pkg\Manifest::load($v2ManPath, $vm, $ve), 'manifest v2: ignore path escaping rejected');

// 归档 fixture：git 平台形态 = 单一顶层目录 <repo>-<ref>/（§6.3）
function writeGitArchive(string $zipPath, string $top, array $files): void
{
    $tmp = sys_get_temp_dir() . '/tphp-gitarc-' . bin2hex(random_bytes(4));
    foreach ($files as $rel => $content) {
        $dst = $tmp . '/' . $top . '/' . $rel;
        @mkdir(dirname($dst), 0777, true);
        file_put_contents($dst, $content);
    }
    @mkdir(dirname($zipPath), 0777, true);
    writeZip($zipPath, $tmp);
    rmDirAll($tmp);
}

$gitFixtures = $workspace . '/gitfixtures';
$utilTp = "namespace Acme\\Util;\n\nfunction upper(string \$s): string\n{\n    return \$s;\n}\n";
$appManifest = json_encode([
    'name' => 'Acme/App',
    'version' => '0.1.0',
    'type' => 'lib',
    'require' => [
        ['name' => 'Acme/Util', 'version' => '1.0.0', 'url' => 'https://example.test/acme/util:v1.0.0'],
    ],
]);
writeGitArchive($gitFixtures . '/acme/util/v1.0.0.zip', 'util-v1.0.0', [
    'tphp.json' => '{"name":"Acme/Util","version":"1.0.0","type":"lib"}',
    'Str.tp' => $utilTp,
]);
writeGitArchive($gitFixtures . '/acme/util/v1.1.0.zip', 'util-v1.1.0', [
    'tphp.json' => '{"name":"Acme/Util","version":"1.1.0","type":"lib"}',
    'Str.tp' => $utilTp,
]);
writeGitArchive($gitFixtures . '/acme/app/HEAD.zip', 'app-HEAD', [
    'tphp.json' => $appManifest,
    'Hello.tp' => "namespace Acme\\App;\n\nfunction hello(): string\n{\n    return \"hi\";\n}\n",
]);
writeGitArchive($gitFixtures . '/acme/needs/HEAD.zip', 'needs-HEAD', [
    'tphp.json' => '{"name":"Acme/Needs","version":"0.1.0","require":'
        . '[{"name":"Acme/Util","version":"1.1.0","url":"https://example.test/acme/util:v1.1.0"}]}',
    'N.tp' => "namespace Acme\\Needs;\n\nfunction n(): int\n{\n    return 1;\n}\n",
]);
writeGitArchive($gitFixtures . '/acme/badname/HEAD.zip', 'badname-HEAD', [
    'tphp.json' => '{"name":"acme/lower","version":"1.0.0"}',
]);
writeGitArchive($gitFixtures . '/acme/nover/HEAD.zip', 'nover-HEAD', [
    'tphp.json' => '{"name":"Acme/NoVer"}',
]);

// pkg.json platforms + 环境变量覆盖优先级（临时隔离 HOME/USERPROFILE）
$platHome = $workspace . '/plathome';
@mkdir($platHome . '/.tinyphp', 0777, true);
file_put_contents($platHome . '/.tinyphp/pkg.json', json_encode([
    'platforms' => ['Fake.Test' => 'file:///cfg/{owner}/{repo}/{ref}.zip'],
]));
$oldHome = getenv('HOME');
$oldUserProfile = getenv('USERPROFILE');
$oldPlatEnv = getenv('TPHP_PKG_PLATFORMS');
putenv('HOME=' . $platHome);
putenv('USERPROFILE=' . $platHome);
putenv('TPHP_PKG_PLATFORMS');
$ov = Tphp\Pkg\GitUrl::platformOverride();
ok(($ov['fake.test'] ?? '') === 'file:///cfg/{owner}/{repo}/{ref}.zip',
    'git platforms: pkg.json platforms loaded (host lowercased)');
putenv('TPHP_PKG_PLATFORMS=' . json_encode(['fake.test' => 'file:///env/{owner}/{repo}/{ref}.zip']));
$ov = Tphp\Pkg\GitUrl::platformOverride();
ok(($ov['fake.test'] ?? '') === 'file:///env/{owner}/{repo}/{ref}.zip',
    'git platforms: env overrides pkg.json');
putenv($oldPlatEnv === false ? 'TPHP_PKG_PLATFORMS' : 'TPHP_PKG_PLATFORMS=' . $oldPlatEnv);
putenv($oldHome === false ? 'HOME' : 'HOME=' . $oldHome);
putenv($oldUserProfile === false ? 'USERPROFILE' : 'USERPROFILE=' . $oldUserProfile);

// 离线 e2e：file:// 平台模板 + 零 registry 配置（无 --registry、无 TPHP_REGISTRY）
putenv('TPHP_PKG_PLATFORMS=' . json_encode([
    'example.test' => 'file:///' . str_replace('\\', '/', $gitFixtures) . '/{owner}/{repo}/{ref}.zip',
]));
putenv('TPHP_PKG_CACHE=' . $workspace . '/gitcache');
putenv('TPHP_REGISTRY');
$v2Cmd = static fn (string $dir, string $args): string
    => escapeshellarg($php) . ' ' . escapeshellarg($main) . ' pkg ' . $args;

$gitProj = $workspace . '/gitproj';
@mkdir($gitProj, 0777, true);
[$out, $code] = runInDir($gitProj, $v2Cmd($gitProj, 'init Acme/Demo --type app'));
$gitMan = json_decode((string)file_get_contents($gitProj . '/tphp.json'), true);
ok($code === 0 && ($gitMan['name'] ?? '') === 'Acme/Demo' && ($gitMan['type'] ?? '') === 'app',
    'v2: pkg init accepts PascalCase positional name and --type');

[$out, $code] = runInDir($gitProj, $v2Cmd($gitProj, 'add https://example.test/acme/util:v1.0.0'));
ok($code === 0, 'v2: pkg add <git url>:<ref> works without registry');
ok(is_file($gitProj . '/vendor/Acme/Util/tphp.json')
    && is_file($gitProj . '/vendor/Acme/Util/Str.tp'),
    'v2: archive top-level dir stripped, package placed at vendor/Acme/Util');
$gitLock = json_decode((string)file_get_contents($gitProj . '/tphp.lock'), true);
$urec = $gitLock['packages']['Acme/Util'] ?? [];
ok(($urec['version'] ?? '') === '1.0.0', 'v2: lock records manifest version');
ok(preg_match('/^[0-9a-f]{64}$/', $urec['sha256'] ?? '') === 1, 'v2: lock records archive sha256');
ok(is_file($workspace . '/gitcache/archives/' . ($urec['sha256'] ?? '') . '.zip'),
    'v2: fetch phase caches archive for install reuse');
ok(($urec['source']['kind'] ?? '') === 'git-archive'
    && ($urec['source']['url'] ?? '') === 'https://example.test/acme/util'
    && ($urec['source']['ref'] ?? '') === 'v1.0.0', 'v2: lock records git source kind/url/ref');
$gitMan = json_decode((string)file_get_contents($gitProj . '/tphp.json'), true);
ok(($gitMan['require'][0]['name'] ?? '') === 'Acme/Util'
    && ($gitMan['require'][0]['version'] ?? '') === '1.0.0'
    && ($gitMan['require'][0]['url'] ?? '') === 'https://example.test/acme/util:v1.0.0',
    'v2: manifest require written as array entry with url');

[$out, $code] = runInDir($gitProj, $v2Cmd($gitProj, 'add https://example.test/acme/util:v1.0.0'));
ok($code === 0 && str_contains($out, 'kept'), 'v2: repeated git add is idempotent (kept)');

rmDirAll($gitProj . '/vendor');
[$out, $code] = runInDir($gitProj, $v2Cmd($gitProj, 'install --frozen'));
ok($code === 0 && is_file($gitProj . '/vendor/Acme/Util/tphp.json'),
    'v2: install --frozen restores git package without registry');

[$out, $code] = runInDir($gitProj, $v2Cmd($gitProj, 'list'));
ok($code === 0 && str_contains($out, 'Acme/Util 1.0.0 (git https://example.test/acme/util#v1.0.0)'),
    'v2: pkg list shows git source');

// 传递依赖：App 清单带 Util 的 url（无中心索引也能解析）
[$out, $code] = runInDir($gitProj, $v2Cmd($gitProj, 'add https://example.test/acme/app'));
ok($code === 0 && is_file($gitProj . '/vendor/Acme/App/Hello.tp'), 'v2: add git package with default ref HEAD');
$gitLock = json_decode((string)file_get_contents($gitProj . '/tphp.lock'), true);
ok(isset($gitLock['packages']['Acme/App'], $gitLock['packages']['Acme/Util']),
    'v2: transitive git dependency resolved into lock');
$gitMan = json_decode((string)file_get_contents($gitProj . '/tphp.json'), true);
$directNames = array_column($gitMan['require'] ?? [], 'name');
ok($directNames === ['Acme/Util', 'Acme/App'], 'v2: transitive deps stay out of the root manifest');

// 冲突即报错（RFC §8）：Needs 要 Util@1.1.0，根已钉 1.0.0
[$out, $code] = runInDir($gitProj, $v2Cmd($gitProj, 'add https://example.test/acme/needs'));
ok($code !== 0 && str_contains($out, 'version conflict'), 'v2: conflicting transitive version is an error');
$gitMan = json_decode((string)file_get_contents($gitProj . '/tphp.json'), true);
ok(count($gitMan['require'] ?? []) === 2, 'v2: failed add leaves the manifest unchanged');

// 错误面：包名非 PascalCase / 缺 version / ref 不存在 / 平台不支持
[$out, $code] = runInDir($gitProj, $v2Cmd($gitProj, 'add https://example.test/acme/badname'));
ok($code !== 0 && str_contains($out, 'PascalCase'), 'v2: git package name must be PascalCase');
[$out, $code] = runInDir($gitProj, $v2Cmd($gitProj, 'add https://example.test/acme/nover'));
ok($code !== 0 && str_contains($out, 'must declare'), 'v2: git package must declare version');
[$out, $code] = runInDir($gitProj, $v2Cmd($gitProj, 'add https://example.test/acme/util:v9.9.9'));
ok($code !== 0 && str_contains($out, 'archive not found'), 'v2: missing ref reports archive not found');
[$out, $code] = runInDir($gitProj, $v2Cmd($gitProj, 'add https://unknown.test/acme/util'));
ok($code !== 0 && str_contains($out, 'unsupported git host'), 'v2: unsupported host reports actionable error');

// remove 支持 url 形态（RFC §3），移除最后一个 git 依赖后清单回到空 map
[$out, $code] = runInDir($gitProj, $v2Cmd($gitProj, 'remove https://example.test/acme/app'));
ok($code === 0 && !is_dir($gitProj . '/vendor/Acme/App') && is_dir($gitProj . '/vendor/Acme/Util'),
    'v2: remove by url keeps unrelated git deps');
[$out, $code] = runInDir($gitProj, $v2Cmd($gitProj, 'remove https://example.test/acme/util:v1.0.0'));
$gitMan = json_decode((string)file_get_contents($gitProj . '/tphp.json'), true);
ok($code === 0 && !is_dir($gitProj . '/vendor/Acme/Util')
    && $gitMan['require'] === [], 'v2: removing the last git dep empties require');

// 重打检出（G2）：归档内容变化 → sha256 与锁不符即失败（全新缓存模拟另一台机器）
[$out, $code] = runInDir($gitProj, $v2Cmd($gitProj, 'add https://example.test/acme/util:v1.0.0'));
ok($code === 0, 'v2: re-add util before the retag check');
writeGitArchive($gitFixtures . '/acme/util/v1.0.0.zip', 'util-v1.0.0', [
    'tphp.json' => '{"name":"Acme/Util","version":"1.0.0","type":"lib"}',
    'Str.tp' => $utilTp . "// retagged\n",
]);
rmDirAll($workspace . '/gitcache');
rmDirAll($gitProj . '/vendor');
[$out, $code] = runInDir($gitProj, $v2Cmd($gitProj, 'install --frozen'));
ok($code !== 0 && str_contains($out, 'sha256 mismatch'), 'v2: ref rewritten upstream is detected by lock sha256');
ok(!is_dir($gitProj . '/vendor/Acme/Util'), 'v2: failed integrity check leaves vendor untouched');

// ---------------------------------------------------------------- T25 v2 布局校验（阶段 2）
writeGitArchive($gitFixtures . '/acme/layoutlib/HEAD.zip', 'layoutlib-HEAD', [
    'tphp.json' => '{"name":"Acme/LayoutLib","version":"1.0.0"}',
    'main.tp' => "function main(): void\n{\n}\n",
]);
writeGitArchive($gitFixtures . '/acme/lowerdir/HEAD.zip', 'lowerdir-HEAD', [
    'tphp.json' => '{"name":"Acme/LowerDir","version":"1.0.0"}',
    'sub/Foo.tp' => "namespace Acme\\LowerDir\\sub;\n\nfunction foo(): int\n{\n    return 1;\n}\n",
]);
writeGitArchive($gitFixtures . '/acme/nsmismatch/HEAD.zip', 'nsmismatch-HEAD', [
    'tphp.json' => '{"name":"Acme/NsMismatch","version":"1.0.0"}',
    'Foo.tp' => "namespace Acme\\Other;\n\nfunction foo(): int\n{\n    return 1;\n}\n",
]);
writeGitArchive($gitFixtures . '/acme/approot/HEAD.zip', 'approot-HEAD', [
    'tphp.json' => '{"name":"Acme/AppRoot","version":"1.0.0","type":"app"}',
    'main.tp' => "function main(): void\n{\n}\n",
    'Lib.tp' => "namespace Acme\\AppRoot;\n\nfunction lib(): int\n{\n    return 7;\n}\n",
]);
$layoutProj = $workspace . '/layoutproj';
@mkdir($layoutProj, 0777, true);
$resetLayout = static function () use ($layoutProj): void {
    @unlink($layoutProj . '/tphp.json');
    @unlink($layoutProj . '/tphp.lock');
    rmDirAll($layoutProj . '/vendor');
    file_put_contents($layoutProj . '/tphp.json', json_encode([
        'name' => 'Local/LayoutDemo',
        'version' => '0.1.0',
        'type' => 'app',
        'require' => new stdClass(),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
};
$resetLayout();
[$out, $code] = runInDir($layoutProj, $v2Cmd($layoutProj, 'add https://example.test/acme/layoutlib'));
$layoutMan = json_decode((string)@file_get_contents($layoutProj . '/tphp.json'), true);
$layoutTmpLeft = glob($layoutProj . '/vendor/.tphp-tmp-*') ?: [];
ok($code !== 0 && str_contains($out, 'namespace mapping mismatch')
    && str_contains($out, 'requires namespace Acme\\LayoutLib')
    && !is_dir($layoutProj . '/vendor/Acme/LayoutLib')
    && ($layoutMan['require'] ?? null) === []
    && !is_file($layoutProj . '/tphp.lock')
    && $layoutTmpLeft === [],
    'v2 layout: lib package root-level .tp without namespace rejected at install without dirty manifest/lock/temp');
$resetLayout();
[$out, $code] = runInDir($layoutProj, $v2Cmd($layoutProj, 'add https://example.test/acme/lowerdir'));
ok($code !== 0 && str_contains($out, 'PascalCase'), 'v2 layout: non-PascalCase directory segment rejected');
$resetLayout();
[$out, $code] = runInDir($layoutProj, $v2Cmd($layoutProj, 'add https://example.test/acme/nsmismatch'));
ok($code !== 0 && str_contains($out, 'namespace mapping mismatch'),
    'v2 layout: namespace/directory mismatch rejected');
$resetLayout();
[$out, $code] = runInDir($layoutProj, $v2Cmd($layoutProj, 'add https://example.test/acme/approot'));
ok($code === 0 && is_file($layoutProj . '/vendor/Acme/AppRoot/main.tp')
    && is_file($layoutProj . '/vendor/Acme/AppRoot/Lib.tp'),
    'v2 layout: app package allows root-level global entry and root namespace .tp');
file_put_contents($layoutProj . '/main.tp',
    "use function Acme\\AppRoot\\lib;\n\nfunction main(): void\n{\n    println(strval(lib()));\n}\n");
[$out, $code] = runInDir($layoutProj, escapeshellarg($php) . ' ' . escapeshellarg($main) . ' run main.tp');
ok($code === 0 && str_contains($out, '7'), 'v2 layout: app package library compiles and runs');

// ---------------------------------------------------------------- T26 ignore 生效（编译输入 + 打包）
writeGitArchive($gitFixtures . '/acme/ignorepkg/HEAD.zip', 'ignorepkg-HEAD', [
    'tphp.json' => '{"name":"Acme/IgnorePkg","version":"1.0.0","ignore":["Draft/"]}',
    'Keep.tp' => "namespace Acme\\IgnorePkg;\n\nfunction keep(): int\n{\n    return 7;\n}\n",
    'Draft/Bad.tp' => "namespace Wrong\\Draft;\n\nfunction bad(): int\n{\n    return 1;\n}\n",
    'tests/Broken.tp' => "namespace this is not valid tp\n",
]);
$ignoreProj = $workspace . '/ignoreproj';
@mkdir($ignoreProj, 0777, true);
file_put_contents($ignoreProj . '/tphp.json', json_encode([
    'name' => 'Local/IgnoreDemo',
    'version' => '0.1.0',
    'type' => 'app',
    'require' => new stdClass(),
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
[$out, $code] = runInDir($ignoreProj, $v2Cmd($ignoreProj, 'add https://example.test/acme/ignorepkg'));
ok($code === 0 && is_file($ignoreProj . '/vendor/Acme/IgnorePkg/tests/Broken.tp'),
    'v2 ignore: ignored invalid files install (files kept on disk)');
$im = null;
$ie = null;
$imOk = Tphp\Pkg\Manifest::load($ignoreProj . '/vendor/Acme/IgnorePkg/tphp.json', $im, $ie);
$nsScan = $imOk && $im !== null
    ? \Tphp\Pkg\Installer::scanNsDirs($ignoreProj . '/vendor/Acme/IgnorePkg', $im)
    : [];
ok(!isset($nsScan['Draft']) && isset($nsScan['Acme/IgnorePkg']),
    'v2 ignore: ignored dirs excluded from namespace scan');
file_put_contents($ignoreProj . '/main.tp',
    "use function Acme\\IgnorePkg\\keep;\n\nfunction main(): void\n{\n    println(strval(keep()));\n}\n");
[$out, $code] = runInDir($ignoreProj, escapeshellarg($php) . ' ' . escapeshellarg($main) . ' build main.tp');
ok($code === 0, 'v2 ignore: ignored invalid test files do not enter compilation');
// pack 排除：项目自身的 ignore 条目与 tests/ 不进包（scripts/ 保留给钩子）
$packProj = $workspace . '/packproj-v2';
@mkdir($packProj . '/Draft', 0777, true);
@mkdir($packProj . '/tests', 0777, true);
@mkdir($packProj . '/MyLib', 0777, true);
file_put_contents($packProj . '/tphp.json', json_encode([
    'name' => 'Local/PackDemo',
    'version' => '0.1.0',
    'type' => 'app',
    'ignore' => ['Draft/'],
    'require' => new stdClass(),
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
file_put_contents($packProj . '/Draft/Local.tp', "namespace Wrong\\Draft;\n\nfunction local(): int\n{\n    return 1;\n}\n");
file_put_contents($packProj . '/tests/Broken.tp', "namespace this is not valid tp\n");
file_put_contents($packProj . '/MyLib/Keep.tp', "namespace Local\\PackDemo\\MyLib;\n\nfunction keep(): int\n{\n    return 1;\n}\n");
[$out, $code] = runInDir($packProj, $v2Cmd($packProj, 'pack --out ' . escapeshellarg($workspace . '/pack.zip')));
$packNames = [];
if (is_file($workspace . '/pack.zip')) {
    if (class_exists('ZipArchive')) {
        $pz = new ZipArchive();
        if ($pz->open($workspace . '/pack.zip') === true) {
            for ($i = 0; $i < $pz->numFiles; $i++) {
                $packNames[] = $pz->getNameIndex($i);
            }
            $pz->close();
        }
    } elseif (class_exists('PharData')) {
        // 精简 PHP（CI）无 ext-zip：用 PharData 读取 ZipWriter 产物条目
        $pz = new PharData($workspace . '/pack.zip');
        $pit = new RecursiveIteratorIterator($pz, RecursiveIteratorIterator::LEAVES_ONLY);
        foreach ($pit as $pf) {
            if ($pf instanceof PharFileInfo && !$pf->isDir()) {
                $packNames[] = str_replace('\\', '/', $pit->getSubPathName());
            }
        }
    }
}
ok($code === 0 && !in_array('Draft/Local.tp', $packNames, true)
    && !in_array('tests/Broken.tp', $packNames, true)
    && in_array('MyLib/Keep.tp', $packNames, true),
    'v2 pack: ignore entries and tests/ excluded, package files kept');

// 本地 type: lib 包源码根直接 tphp run ./tests/xx.tp 自测本包源码 + tests/ ignore 布局豁免
$libSelf = $workspace . '/libselftest';
@mkdir($libSelf . '/tests', 0777, true);
@mkdir($libSelf . '/Extra', 0777, true);
@mkdir($libSelf . '/Draft', 0777, true);
file_put_contents($libSelf . '/tphp.json', json_encode([
    'name' => 'GreetSelf',
    'version' => '1.0.0',
    'type' => 'lib',
    'ignore' => ['Draft/'],
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
file_put_contents($libSelf . '/Lib.tp', "namespace GreetSelf;\nfunction add(\$a: int, \$b: int): int\n{\n    return \$a + \$b;\n}\n");
file_put_contents($libSelf . '/Extra/Calc.tp', "namespace GreetSelf\\Extra;\nfunction twice(\$v: int): int\n{\n    return \$v * 2;\n}\n");
file_put_contents($libSelf . '/tests/01demo.tp',
    "use function GreetSelf\\add;\nuse function GreetSelf\\Extra\\twice;\n\n"
    . "function main(): void\n{\n    println(\"selftest-\" + strval(twice(add(20, 1))));\n}\n");
file_put_contents($libSelf . '/tests/BrokenOther.tp', "namespace wrong layout and broken\nfunction main(): void { \$x: int = \"bad\"; }\n");
[$out, $code] = runInDir($libSelf, escapeshellarg($php) . ' ' . escapeshellarg($main) . ' run ./tests/01demo.tp');
if ($code !== 0) {
    echo $out . "\n";
}
ok($code === 0 && str_contains($out, 'selftest-42'),
    'lib self-test: tphp run ./tests/01demo.tp inside local type:lib repo compiles own package via use and ignores sibling tests');

file_put_contents($libSelf . '/Draft/Wip.tp', "function draftHelper(): int\n{\n    return 1;\n}\n");
[$out, $code] = runInDir($libSelf, escapeshellarg($php) . ' ' . escapeshellarg($main) . ' build ./Draft/Wip.tp --no-main --emit-c');
if ($code !== 0) {
    echo $out . "\n";
}
ok($code === 0, 'layout exempt: explicit file inside manifest ignore dir skips namespace mapping check');

file_put_contents($libSelf . '/BadRootNs.tp', "namespace WrongNs;\nfunction badNs(): int\n{\n    return 1;\n}\n");
[$out, $code] = runInDir($libSelf, escapeshellarg($php) . ' ' . escapeshellarg($main) . ' build ./BadRootNs.tp --no-main --emit-c');
ok($code !== 0 && str_contains($out, 'namespace mapping mismatch'),
    'layout guard kept: non-ignored root package file with wrong namespace still rejected', $out);

// ---------------------------------------------------------------- T27 pkg migrate（v1 map → v2 数组）
$migProj = $workspace . '/migproj';
@mkdir($migProj, 0777, true);
file_put_contents($migProj . '/tphp.json', json_encode([
    'name' => 'local/migratedemo',
    'version' => '0.1.0',
    'require' => ['acme/math' => '^0.1.0'],
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
[$out, $code] = runInDir($migProj, $v2Cmd($migProj, 'migrate --dry-run'));
ok($code === 0 && str_contains($out, '"name": "acme/math"'), 'migrate: dry-run prints the v2 array form');
[$out, $code] = runInDir($migProj, $v2Cmd($migProj, 'migrate'));
$mig = json_decode((string)file_get_contents($migProj . '/tphp.json'), true);
ok($code === 0 && is_array($mig['require'] ?? null) && array_is_list($mig['require'])
    && ($mig['require'][0]['name'] ?? '') === 'acme/math',
    'migrate: map require converted to the v2 array');
[$out, $code] = runInDir($migProj, $v2Cmd($migProj, 'migrate'));
ok($code === 0 && str_contains($out, 'already uses the v2 array form'), 'migrate: idempotent');
[$out, $code] = runInDir($migProj, $pkgCmd($migProj, 'install'));
ok($code === 0 && is_dir($migProj . '/vendor/acme/math'), 'migrate: migrated registry deps still install');

// ---------------------------------------------------------------- T28 scripts uninstall 别名
$uniMan = $workspace . '/uniman/tphp.json';
@mkdir(dirname($uniMan), 0777, true);
file_put_contents($uniMan, '{"name":"Acme/HookAlias","scripts":{}}');
$um = null;
ok(Tphp\Pkg\Manifest::load($uniMan, $um, $ue) && $um->scripts === []
    && ($um->data['scripts'] ?? null) instanceof stdClass,
    'scripts: empty object accepted and preserved as object');
file_put_contents($uniMan, '{"name":"Acme/HookAlias","scripts":[]}');
$um = null;
ok(!Tphp\Pkg\Manifest::load($uniMan, $um, $ue) && str_contains((string)$ue, 'array form is invalid'),
    'scripts: empty array form still rejected');
file_put_contents($uniMan, json_encode(['name' => 'Acme/HookAlias', 'scripts' => ['uninstall' => 'scripts/rm.tp']]));
$um = null;
$ue = null;
ok(Tphp\Pkg\Manifest::load($uniMan, $um, $ue) && ($um->scripts['remove'] ?? '') === 'scripts/rm.tp',
    'scripts: uninstall is normalized to remove');
file_put_contents($uniMan, json_encode(['name' => 'Acme/HookAlias', 'scripts' => [
    'remove' => 'scripts/a.tp',
    'uninstall' => 'scripts/b.tp',
]]));
$um = null;
ok(!Tphp\Pkg\Manifest::load($uniMan, $um, $ue) && str_contains((string)$ue, 'alias'),
    'scripts: remove + uninstall conflict rejected');

// ---------------------------------------------------------------- T29 --with-git 兜底（阶段 3）
$gitVerOut = [];
$gitVerCode = 1;
@exec('git --version 2>&1', $gitVerOut, $gitVerCode);
$gitModern = $gitVerCode === 0
    && preg_match('/(\d+)\.(\d+)/', (string)($gitVerOut[0] ?? ''), $gm) === 1
    && ((int)$gm[1] > 2 || ((int)$gm[1] === 2 && (int)$gm[2] >= 31));
if (!$gitModern) {
    ok(true, '--with-git skipped (git >= 2.31 not available)');
} else {
    $cloneRepo = $workspace . '/clonerepo';
    @mkdir($cloneRepo, 0777, true);
    file_put_contents($cloneRepo . '/tphp.json', '{"name":"Acme/Cloned","version":"1.0.0"}');
    file_put_contents($cloneRepo . '/X.tp',
        "namespace Acme\\Cloned;\n\nfunction x(): int\n{\n    return 42;\n}\n");
    [$out, $code] = runInDir($cloneRepo, 'git init -q && git config user.email t@t && git config user.name t'
        . ' && git add -A && git commit -qm init');
    if ($code !== 0) {
        ok(true, '--with-git skipped (cannot create local git fixture)');
    } else {
        // insteadOf 把未知 host 重写到本地仓库：离线验证 clone 兜底全链路
        // （Git for Windows 不接受 file:///C:/ 形态，基址直接用本地路径）
        putenv('GIT_CONFIG_COUNT=1');
        putenv('GIT_CONFIG_KEY_0=url.' . str_replace('\\', '/', $cloneRepo) . '/.insteadOf');
        putenv('GIT_CONFIG_VALUE_0=https://unknown.test/Acme/Cloned');
        $wgProj = $workspace . '/wgproj';
        @mkdir($wgProj, 0777, true);
        file_put_contents($wgProj . '/tphp.json', json_encode([
            'name' => 'Local/WithGitDemo',
            'version' => '0.1.0',
            'type' => 'app',
            'require' => new stdClass(),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        [$out, $code] = runInDir($wgProj, $v2Cmd($wgProj, 'add https://unknown.test/Acme/Cloned --with-git'));
        ok($code === 0 && is_file($wgProj . '/vendor/Acme/Cloned/tphp.json'),
            '--with-git: clones an unsupported host and installs');
        $wgLock = json_decode((string)@file_get_contents($wgProj . '/tphp.lock'), true);
        $wgRec = $wgLock['packages']['Acme/Cloned'] ?? [];
        ok(($wgRec['source']['kind'] ?? '') === 'git-clone'
            && str_starts_with((string)($wgRec['url'] ?? ''), 'file://'),
            '--with-git: lock records git-clone source with cached archive url');
        rmDirAll($wgProj . '/vendor');
        [$out, $code] = runInDir($wgProj, $v2Cmd($wgProj, 'install --frozen'));
        ok($code === 0 && is_file($wgProj . '/vendor/Acme/Cloned/X.tp'),
            '--with-git: cached archive reinstalls without git');
        // remove 也接受 --with-git：保留 git-clone 依赖时移除其他依赖不能卡死
        [$out, $code] = runInDir($wgProj, $v2Cmd($wgProj, 'add https://example.test/acme/util:v1.0.0 --with-git'));
        ok($code === 0 && is_file($wgProj . '/vendor/Acme/Util/tphp.json'),
            '--with-git: add regular git-archive dep alongside git-clone dep');
        [$out, $code] = runInDir($wgProj, $v2Cmd($wgProj, 'remove Acme/Util --with-git'));
        ok($code === 0 && !is_dir($wgProj . '/vendor/Acme/Util')
            && is_file($wgProj . '/vendor/Acme/Cloned/tphp.json'),
            '--with-git: pkg remove accepts fallback flag and keeps git-clone dep');
        putenv('GIT_CONFIG_COUNT');
        putenv('GIT_CONFIG_KEY_0');
        putenv('GIT_CONFIG_VALUE_0');
    }
}
// 兜底关闭时仍应给出可读错误（同一未知 host，无 --with-git）
$noGitProj = $workspace . '/nogitproj';
@mkdir($noGitProj, 0777, true);
file_put_contents($noGitProj . '/tphp.json', json_encode([
    'name' => 'Local/NoGitDemo',
    'version' => '0.1.0',
    'require' => new stdClass(),
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
[$out, $code] = runInDir($noGitProj, $v2Cmd($noGitProj, 'add https://unknown.test/Acme/Cloned'));
ok($code !== 0 && str_contains($out, '--with-git'), 'without --with-git unsupported host gives actionable error');

// ---------------------------------------------------------------- T30 auth 位（阶段 3）
putenv('TPHP_PKG_AUTH=' . json_encode(['example.test' => 'tok-abc123']));
$rc = new ReflectionClass(Tphp\Pkg\Registry::class);
$hc = $rc->getMethod('httpContext');
$regObj = Tphp\Pkg\Registry::fetcher();
$ctxAuth = $hc->invoke($regObj, 10, 'https://example.test/acme/util');
$authHdr = (string)(stream_context_get_options($ctxAuth)['http']['header'] ?? '');
ok(str_contains($authHdr, 'Authorization: Bearer tok-abc123'), 'auth: token injected for the configured host');
$ctxOther = $hc->invoke($regObj, 10, 'https://other.test/acme/util');
$otherHdr = (string)(stream_context_get_options($ctxOther)['http']['header'] ?? '');
ok(!str_contains($otherHdr, 'Authorization'), 'auth: token not sent to other hosts');
putenv('TPHP_PKG_AUTH');

// ---------------------------------------------------------------- T31 单段 PascalCase 包名
$singleTmp = $workspace . '/singletmp';
@mkdir($singleTmp, 0777, true);
$sMan = $singleTmp . '/tphp.json';
$sm = null;
$se = null;
file_put_contents($sMan, '{"name":"Greet","version":"1.0.0"}');
ok(Tphp\Pkg\Manifest::load($sMan, $sm, $se) && ($sm->name ?? '') === 'Greet',
    'single: Manifest accepts single-segment PascalCase name');
$sm = null;
foreach (['greet' => 'lowercase', 'Json' => 'library namespace', 'Acme/Util/Extra' => 'three segments'] as $bad => $why) {
    file_put_contents($sMan, json_encode(['name' => $bad, 'version' => '1.0.0']));
    ok(!Tphp\Pkg\Manifest::load($sMan, $sm, $se),
        "single: Manifest rejects {$bad} ({$why})");
}
ok(Tphp\Pkg\Manifest::prefixConflict(['Greet', 'Greet/Util']) === ['Greet', 'Greet/Util']
    && Tphp\Pkg\Manifest::prefixConflict(['Greet', 'greet/util']) === ['Greet', 'greet/util']
    && Tphp\Pkg\Manifest::prefixConflict(['Greet', 'Acme/Util']) === null,
    'single: prefix conflict catches X vs X/... case-insensitively');

$singleInitDir = $workspace . '/singleinit';
@mkdir($singleInitDir, 0777, true);
[$out, $code] = runInDir($singleInitDir, $v2Cmd($singleInitDir, 'init Greet --type lib'));
ok($code === 0 && (json_decode((string)@file_get_contents($singleInitDir . '/tphp.json'), true)['name'] ?? '') === 'Greet',
    'single: pkg init accepts single-segment PascalCase name');

$badInitDir = $workspace . '/badinit';
@mkdir($badInitDir, 0777, true);
[$out, $code] = runInDir($badInitDir, $v2Cmd($badInitDir, 'init Json'));
ok($code !== 0 && str_contains($out, 'collides with install library')
    && !is_file($badInitDir . '/tphp.json'),
    'single: pkg init rejects a name reserved by lib/');

writeGitArchive($gitFixtures . '/acme/greet/v1.0.0.zip', 'greet-v1.0.0', [
    'tphp.json' => '{"name":"Greet","version":"1.0.0","type":"lib"}',
    'Hello.tp' => "namespace Greet;\n\nfunction hi(): string\n{\n    return \"hi-greet\";\n}\n",
    'Other/Extra.tp' => "namespace Greet\\Other;\n\nfunction extra(): string\n{\n    return \"extra-greet\";\n}\n",
]);
writeGitArchive($gitFixtures . '/acme/greetutil/v1.0.0.zip', 'greetutil-v1.0.0', [
    'tphp.json' => '{"name":"Greet/Util","version":"1.0.0","type":"lib"}',
    'Str.tp' => "namespace Greet\\Util;\n\nfunction u(): int\n{\n    return 1;\n}\n",
]);

$singleProj = $workspace . '/singleproj';
@mkdir($singleProj, 0777, true);
[$out, $code] = runInDir($singleProj, $v2Cmd($singleProj, 'init SingleDemo --type app'));
ok($code === 0 && (json_decode((string)@file_get_contents($singleProj . '/tphp.json'), true)['name'] ?? '') === 'SingleDemo',
    'single: pkg init still accepts a normal app name');
[$out, $code] = runInDir($singleProj, $v2Cmd($singleProj, 'add https://example.test/acme/greet:v1.0.0'));
ok($code === 0 && is_file($singleProj . '/vendor/Greet/tphp.json')
    && is_file($singleProj . '/vendor/Greet/Hello.tp')
    && is_file($singleProj . '/vendor/Greet/Other/Extra.tp')
    && !is_dir($singleProj . '/vendor/Greet/Greet')
    && str_contains($out, 'Greet'),
    'single: git package installs root namespace files at vendor/Greet/');
$sLock = json_decode((string)file_get_contents($singleProj . '/tphp.lock'), true);
ok(isset($sLock['packages']['Greet']) && !isset($sLock['packages']['Greet/Util']),
    'single: lock records the single-segment package key');
[$out, $code] = runInDir($singleProj, $v2Cmd($singleProj, 'validate'));
ok($code === 0, 'single: pkg validate passes for single-segment dependency');
file_put_contents($singleProj . '/main.tp',
    "use function Greet\\Other\\extra;\nuse function Greet\\hi;\n\nfunction main(): void\n{\n    println(hi() + \"|\" + extra());\n}\n");
[$out, $code] = runInDir($singleProj, escapeshellarg($php) . ' ' . escapeshellarg($main) . ' run main.tp');
ok($code === 0 && str_contains($out, 'hi-greet|extra-greet'),
    'single: project compiles and runs with root namespace and subdirectory files');

// 单段与 X/... 子包不得共存
[$out, $code] = runInDir($singleProj, $v2Cmd($singleProj, 'add https://example.test/acme/greetutil:v1.0.0'));
$sMan2 = json_decode((string)file_get_contents($singleProj . '/tphp.json'), true);
ok($code !== 0 && str_contains($out, 'cannot coexist')
    && count($sMan2['require'] ?? []) === 1 && !is_dir($singleProj . '/vendor/Greet/Util'),
    'single: adding X/... child package alongside X is rejected without mutating the manifest');

// 孤儿清理识别单段包目录（含残留的旧单段目录），保留正常单段包
@mkdir($singleProj . '/vendor/Stale', 0777, true);
file_put_contents($singleProj . '/vendor/Stale/tphp.json', '{"name":"Stale","version":"1.0.0"}');
[$out, $code] = runInDir($singleProj, $v2Cmd($singleProj, 'validate'));
ok($code !== 0 && str_contains($out, 'vendor/Stale'), 'single: validate reports stale single-segment directory');
[$out, $code] = runInDir($singleProj, $v2Cmd($singleProj, 'install --frozen'));
ok($code === 0 && !is_dir($singleProj . '/vendor/Stale')
    && is_file($singleProj . '/vendor/Greet/Hello.tp'),
    'single: install prunes stale single-segment directory and keeps the locked package');
[$out, $code] = runInDir($singleProj, $v2Cmd($singleProj, 'remove Greet'));
ok($code === 0 && !is_dir($singleProj . '/vendor/Greet'),
    'single: pkg remove cleans up a single-segment package');

// ---------------------------------------------------------------- T32 解析健壮性（URL / 清单读取上限 / update）
ok(Tphp\Pkg\GitUrl::parse('HTTP://github.com/acme/util') === null,
    'git url: uppercase public HTTP rejected');
ok(Tphp\Pkg\GitUrl::parse('http://localhost:8080/acme/util') !== null,
    'git url: loopback HTTP stays allowed');
ok(Tphp\Pkg\GitUrl::parse('https://github.com/acme/../evil') === null
    && Tphp\Pkg\GitUrl::parse('https://github.com/acme/util?x=1') === null
    && Tphp\Pkg\GitUrl::parse('https://github.com/acme/util#frag') === null,
    'git url: path traversal and query/fragment rejected');

@mkdir($gitFixtures . '/acme/bomb', 0777, true);
writeForgedZip($gitFixtures . '/acme/bomb/HEAD.zip', [
    ['bomb-HEAD/tphp.json', 4 * 1024 * 1024, '{}'],
]);
$bombProj = $workspace . '/bombproj';
@mkdir($bombProj, 0777, true);
runInDir($bombProj, $v2Cmd($bombProj, 'init BombDemo --type app'));
[$out, $code] = runInDir($bombProj, $v2Cmd($bombProj, 'add https://example.test/acme/bomb'));
ok($code !== 0 && str_contains($out, 'manifest exceeds'),
    'git archive: oversized package manifest rejected before decompression');

$upArmor = static fn (string $label): string
    => "namespace Acme\\Updatable;\n\nfunction label(): string\n{\n    return \"{$label}\";\n}\n";
writeGitArchive($gitFixtures . '/acme/updatable/HEAD.zip', 'updatable-HEAD', [
    'tphp.json' => '{"name":"Acme/Updatable","version":"1.0.0","type":"lib"}',
    'Up.tp' => $upArmor('one'),
]);
$upProj = $workspace . '/updateproj';
@mkdir($upProj, 0777, true);
runInDir($upProj, $v2Cmd($upProj, 'init UpdateDemo --type app'));
[$out, $code] = runInDir($upProj, $v2Cmd($upProj, 'add https://example.test/acme/updatable'));
ok($code === 0, 'update: add git HEAD package before upstream bump');
file_put_contents($upProj . '/main.tp',
    "use function Acme\\Updatable\\label;\n\nfunction main(): void\n{\n    println(label());\n}\n");
[$out, $code] = runInDir($upProj, escapeshellarg($php) . ' ' . escapeshellarg($main) . ' run main.tp');
ok($code === 0 && str_contains($out, 'one'), 'update: initial package runs');

writeGitArchive($gitFixtures . '/acme/updatable/HEAD.zip', 'updatable-HEAD', [
    'tphp.json' => '{"name":"Acme/Updatable","version":"1.1.0","type":"lib"}',
    'Up.tp' => $upArmor('two'),
]);
[$out, $code] = runInDir($upProj, $v2Cmd($upProj, 'update'));
$upMan = json_decode((string)file_get_contents($upProj . '/tphp.json'), true);
$upLock = json_decode((string)file_get_contents($upProj . '/tphp.lock'), true);
ok($code === 0 && ($upMan['require'][0]['version'] ?? '') === '1.1.0'
    && ($upLock['packages']['Acme/Updatable']['version'] ?? '') === '1.1.0'
    && ($upLock['packages']['Acme/Updatable']['source']['ref'] ?? '') === 'HEAD',
    'update: git ref version bump syncs manifest exact version and lock');
[$out, $code] = runInDir($upProj, $v2Cmd($upProj, 'validate'));
ok($code === 0, 'update: validate passes after syncing manifest version');
[$out, $code] = runInDir($upProj, escapeshellarg($php) . ' ' . escapeshellarg($main) . ' run main.tp');
ok($code === 0 && str_contains($out, 'two'), 'update: upgraded git package code runs');

$oldSha = $upLock['packages']['Acme/Updatable']['sha256'] ?? '';
writeGitArchive($gitFixtures . '/acme/updatable/HEAD.zip', 'updatable-HEAD', [
    'tphp.json' => '{"name":"Acme/Updatable","version":"1.1.0","type":"lib"}',
    'Up.tp' => $upArmor('three'),
]);
[$out, $code] = runInDir($upProj, $v2Cmd($upProj, 'update'));
$upLock2 = json_decode((string)file_get_contents($upProj . '/tphp.lock'), true);
$newSha = $upLock2['packages']['Acme/Updatable']['sha256'] ?? '';
ok($code === 0 && $newSha !== '' && $newSha !== $oldSha,
    'update: same-version retagged ref refreshes lock sha256');
[$out, $code] = runInDir($upProj, escapeshellarg($php) . ' ' . escapeshellarg($main) . ' run main.tp');
ok($code === 0 && str_contains($out, 'three'),
    'update: same-version archive change reinstalls package (installed marker sha)');
[$out, $code] = runInDir($upProj, $v2Cmd($upProj, 'install --frozen'));
ok($code === 0 && str_contains($out, 'kept'), 'update: frozen install stays idempotent after refresh');

// ---------------------------------------------------------------- 清理与汇总
rmDirAll($workspace);
echo "\n{$passes} 通过, {$failures} 失败\n";
exit($failures === 0 ? 0 : 1);
