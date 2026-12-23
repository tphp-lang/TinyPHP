<?php

declare(strict_types=1);

/*
 * android.json 打包配置校验测试（AppConfig 单元级，无 SDK 依赖）。
 *
 * 覆盖：默认值回填、字段映射（permissions 前缀归一 / keyPass 跟随 storePass）、
 * env 密码引用、未知字段拒绝、package/SDK/方向/图标/签名的显式报错。
 *
 * 用法：php tests/android.php（fixture 全部构建在系统临时目录，运行后清理）
 */

require __DIR__ . '/../src/Android/AppConfig.php';

use Tphp\Android\AppConfig;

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

function wantError(string $json, string $needle, string $name): void
{
    global $tmpDir;
    $path = $tmpDir . '/cfg.json';
    file_put_contents($path, $json);
    $err = null;
    $config = AppConfig::tryLoad($path, $err);
    ok($config === null && $err !== null && str_contains($err, $needle), $name);
}

function wantOk(string $json, string $name): ?AppConfig
{
    global $tmpDir;
    $path = $tmpDir . '/cfg.json';
    file_put_contents($path, $json);
    $err = null;
    $config = AppConfig::tryLoad($path, $err);
    if ($config === null) {
        ok(false, "{$name}（意外报错: {$err}）");
        return null;
    }
    ok(true, $name);
    return $config;
}

$tmpDir = sys_get_temp_dir() . '/tphp_android_test_' . getmypid();
if (!is_dir($tmpDir)) {
    mkdir($tmpDir, 0777, true);
}

// fixture：真实 png 头 + 伪 keystore 文件
file_put_contents($tmpDir . '/icon.png', "\x89PNG\r\n\x1a\n" . str_repeat('x', 32));
file_put_contents($tmpDir . '/release.keystore', str_repeat('k', 64));

// ---- 合法配置 ----

$c = wantOk('{}', 'minimal: 全默认值');
ok($c !== null && $c->package === AppConfig::DEFAULT_PACKAGE && $c->label === AppConfig::DEFAULT_LABEL
    && $c->versionCode === 1 && $c->orientation === 'portrait' && $c->permissions === []
    && $c->minSdk === 21 && $c->targetSdk === 35, 'minimal: 默认值字段齐全');

$c = wantOk('{"package":"com.kingbes.demo","label":"Demo & App","versionName":"1.2.0","versionCode":12,'
    . '"icon":"icon.png","orientation":"landscape","permissions":["INTERNET","com.extra.CUSTOM"],'
    . '"minSdk":24,"targetSdk":35}', 'full: 字段全部生效');
ok($c !== null && $c->icon !== null && realpath($c->icon) === realpath($tmpDir . '/icon.png'),
    'full: icon 相对路径按配置目录解析');
ok($c !== null && $c->permissions === ['android.permission.INTERNET', 'com.extra.CUSTOM'],
    'full: 权限短名自动补前缀、全名透传');

$c = wantOk('{"signing":{"keystore":"release.keystore","alias":"upload","storePassEnv":"KS_PASS"}}',
    'signing: env 密码引用');
ok($c !== null && $c->ksPassArg() === 'env:KS_PASS' && $c->keyPassArg() === 'env:KS_PASS',
    'signing: keyPass 缺省跟随 storePassEnv');

$c = wantOk('{"signing":{"keystore":"release.keystore","alias":"upload","storePass":"s1","keyPass":"k1"}}',
    'signing: 明文密码');
ok($c !== null && $c->ksPassArg() === 'pass:s1' && $c->keyPassArg() === 'pass:k1', 'signing: pass 取值');

// ---- 显式报错 ----

wantError('[]', 'root must be a JSON object', 'error: 根为数组');
wantError('{bad json', '', 'error: 非法 JSON');
wantError('{"pkg":"com.a.b"}', 'unknown field(s): pkg', 'error: 未知字段（拼写保护）');
wantError('{"package":"MyApp"}', "'package' must be an Android application id", 'error: 包名大写');
wantError('{"package":"onedot"}', "'package' must be an Android application id", 'error: 包名单段');
wantError('{"label":""}', "'label' must be a non-empty string", 'error: 空 label');
wantError('{"versionCode":0}', "'versionCode' must be an integer >= 1", 'error: versionCode=0');
wantError('{"versionCode":"3"}', "'versionCode' must be an integer >= 1", 'error: versionCode 非整数');
wantError('{"icon":"nope.png"}', "'icon' file not found", 'error: 图标不存在');
wantError('{"icon":"cfg.json"}', "'icon' is not a png file", 'error: 图标非 png');
wantError('{"orientation":"diagonal"}', "'orientation' must be one of", 'error: 非法方向');
wantError('{"permissions":"INTERNET"}', "'permissions' must be an array", 'error: 权限非数组');
wantError('{"minSdk":16}', "'minSdk' must be an integer >= 21", 'error: minSdk<21');
wantError('{"minSdk":24,"targetSdk":21}', "'targetSdk' must be an integer >= minSdk", 'error: targetSdk<minSdk');
wantError('{"signing":{"alias":"a","storePass":"x"}}', "requires non-empty 'keystore' and 'alias'",
    'error: signing 缺 keystore');
wantError('{"signing":{"keystore":"nope.keystore","alias":"a","storePass":"x"}}',
    'signing keystore not found', 'error: keystore 文件不存在');
wantError('{"signing":{"keystore":"release.keystore","alias":"a"}}',
    "requires 'storePassEnv' (recommended) or 'storePass'", 'error: 缺密码');
wantError('{"signing":{"keystore":"release.keystore","alias":"a","storePass":"x","bad":1}}',
    'unknown signing field(s): bad', 'error: signing 未知字段');

// ---- 清理 ----

$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmpDir, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    @unlink((string)$f);
}
@rmdir($tmpDir);

echo "\n{$passes} 通过, {$failures} 失败\n";
exit($failures === 0 ? 0 : 1);
