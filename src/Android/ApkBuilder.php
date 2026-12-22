<?php
declare(strict_types=1);

namespace Tphp\Android;

/**
 * APK 打包器：aapt2 + zipalign + apksigner。
 *
 * 产物形态：完整 APK（自绘 UI，NativeActivity）。
 * 外部依赖：ANDROID_SDK 环境变量（build-tools）。
 * 签名：debug keystore（自动生成，开发用）。
 */
final class ApkBuilder
{
    private string $sdkPath;
    private string $buildTools;

    public function __construct(string $sdkPath)
    {
        $this->sdkPath = $sdkPath;
        // 优先取最高版本 build-tools
        $btDir = $sdkPath . '/build-tools';
        $versions = glob($btDir . '/3*') ?: [];
        rsort($versions);
        $this->buildTools = $versions[0] ?? ($btDir . '/34.0.0');
    }

    /**
     * 打包 APK。
     *
     * @param string $soPath   .so 文件路径（lib/arm64-v8a/libapp.so）
     * @param string $outApk   输出 APK 路径
     * @param string $pkgName  包名（如 com.tphp.app）
     * @param string $appName  应用名
     * @param string $workDir  临时工作目录
     * @param string $version  版本名
     * @param int $versionCode 版本号
     * @param string|null $assetsDir assets 目录（原样打包进 APK assets/；null 跳过）
     * @return bool 成功返回 true
     */
    public function build(string $soPath, string $outApk, string $pkgName = 'com.tphp.app',
        string $appName = 'TinyPHP App', string $workDir = '',
        string $version = '1.0', int $versionCode = 1, ?string $assetsDir = null): bool
    {
        if (!file_exists($soPath)) {
            fwrite(STDERR, "TinyPHP: .so not found: {$soPath}\n");
            return false;
        }
        if ($workDir === '') {
            $workDir = sys_get_temp_dir() . '/tphp_apk_' . getmypid();
        }
        if (!is_dir($workDir)) {
            mkdir($workDir, 0777, true);
        }

        // 1. 生成 AndroidManifest.xml
        $manifest = $workDir . '/AndroidManifest.xml';
        $this->writeManifest($manifest, $pkgName, $appName, $version, $versionCode);

        // 2. aapt2 链接（生成 base APK）
        //    注：不用 aapt2 -A 打 assets——Windows 版会把反斜杠写进 zip 条目名，
        //    Android 端 AAssetManager 找不到；改用 injectAssets 自写条目
        $baseApk = $workDir . '/base.apk';
        if (!$this->aapt2Link($manifest, $baseApk)) {
            return false;
        }

        // 3. 注入 assets（字体等，assetsDir null 时跳过）
        if ($assetsDir !== null && is_dir($assetsDir) && !$this->injectAssets($baseApk, $assetsDir)) {
            return false;
        }

        // 4. 注入 .so
        if (!$this->injectSo($baseApk, $soPath, $workDir)) {
            return false;
        }

        // 5. zipalign
        $aligned = $workDir . '/aligned.apk';
        if (!$this->zipalign($baseApk, $aligned)) {
            return false;
        }

        // 6. 签名（debug keystore）
        if (!$this->sign($aligned, $outApk, $workDir)) {
            return false;
        }

        // 清理临时目录
        $this->removeDir($workDir);

        fwrite(STDERR, "TinyPHP: APK generated: {$outApk}\n");
        return true;
    }

    private function writeManifest(string $path, string $pkgName, string $appName): void
    {
        $xml = <<<XML
<?xml version="1.0" encoding="utf-8"?>
<manifest xmlns:android="http://schemas.android.com/apk/res/android"
    package="{$pkgName}"
    android:versionCode="1"
    android:versionName="1.0">
    <uses-sdk android:minSdkVersion="21" android:targetSdkVersion="35"/>
    <application
        android:icon="@mipmap/ic_launcher"
        android:label="{$appName}"
        android:hasCode="false"
        android:theme="@android:style/Theme.NoTitleBar.Fullscreen">
        <activity
            android:name="android.app.NativeActivity"
            android:screenOrientation="portrait"
            android:configChanges="orientation|screenSize|keyboardHidden"
            android:exported="true">
            <meta-data android:name="android.app.lib_name" android:value="app"/>
            <intent-filter>
                <action android:name="android.intent.action.MAIN"/>
                <category android:name="android.intent.category.LAUNCHER"/>
            </intent-filter>
        </activity>
    </application>
</manifest>
XML;
        file_put_contents($path, $xml);
    }

    private function aapt2Link(string $manifest, string $outApk): bool
    {
        $aapt2 = $this->buildTools . "/aapt2.exe";
        if (!file_exists($aapt2)) {
            $aapt2 = $this->buildTools . "/aapt2";
        }
        $workDir = dirname($manifest);
        $resDir = $workDir . "/res";
        $compiledRes = $workDir . "/compiled_res";
        if (!is_dir($compiledRes)) {
            mkdir($compiledRes, 0777, true);
        }
        // 生成图标资源
        $this->generateIcons($resDir);
        // compile 资源
        $cmd = escapeshellarg($aapt2) . " compile --dir " . escapeshellarg($resDir) . " -o " . escapeshellarg($compiledRes);
        exec($cmd, $output, $code);
        if ($code !== 0) {
            fwrite(STDERR, "TinyPHP: aapt2 compile failed (exit {$code})\n" . implode("\n", $output) . "\n");
            return false;
        }
        // link 生成 APK
        $cmd = escapeshellarg($aapt2) . " link"
            . " --manifest " . escapeshellarg($manifest)
            . " -o " . escapeshellarg($outApk)
            . " -I " . escapeshellarg($this->sdkPath . "/platforms/android-35/android.jar")
            . " --min-sdk-version 21 --target-sdk-version 35"
            . " --auto-add-overlay";
        // 逐个添加编译后的资源文件
        $flatFiles = glob($compiledRes . "/*.flat");
        foreach ($flatFiles as $ff) {
            $cmd .= " -R " . escapeshellarg($ff);
        }
        exec($cmd, $output, $code);
        if ($code !== 0) {
            fwrite(STDERR, "TinyPHP: aapt2 link failed (exit {$code})\n" . implode("\n", $output) . "\n");
            return false;
        }
        return file_exists($outApk);
    }


    /** 生成应用图标（TinyPHP 蓝底白 T 字） */
    private function generateIcons(string $resDir): void
    {
        $mipmapDirs = ["mipmap-mdpi", "mipmap-hdpi", "mipmap-xhdpi", "mipmap-xxhdpi", "mipmap-xxxhdpi"];
        $sizes = [48, 72, 96, 144, 192];
        foreach ($mipmapDirs as $idx => $dir) {
            $fullDir = $resDir . "/" . $dir;
            if (!is_dir($fullDir)) {
                mkdir($fullDir, 0777, true);
            }
            $png = $this->makeTinyphpIcon($sizes[$idx]);
            file_put_contents($fullDir . "/ic_launcher.png", $png);
        }
    }

    /** TinyPHP 图标：蓝底 + 白色 T 字 */
    private function makeTinyphpIcon(int $size): string
    {
        $w = $size;
        $h = $size;
        $raw = "";
        for ($y = 0; $y < $h; $y++) {
            $raw .= chr(0); // filter none
            for ($x = 0; $x < $w; $x++) {
                // 蓝色渐变背景
                $bgR = 25; $bgG = 118; $bgB = 210;
                // 白色 T 字（居中，宽度 ~60%，高度 ~70%）
                $isT = false;
                $tx = ($x - $w * 0.2) / ($w * 0.6);  // 0..1
                $ty = ($y - $h * 0.15) / ($h * 0.7); // 0..1
                if ($tx >= 0 && $tx <= 1 && $ty >= 0 && $ty <= 1) {
                    if ($ty < 0.25) {
                        // T 的横线
                        $isT = true;
                    } elseif ($tx >= 0.35 && $tx <= 0.65) {
                        // T 的竖线
                        $isT = true;
                    }
                }
                if ($isT) {
                    $raw .= chr(255) . chr(255) . chr(255) . chr(255);
                } else {
                    $raw .= chr($bgR) . chr($bgG) . chr($bgB) . chr(255);
                }
            }
        }
        $idat = gzcompress($raw, 9);
        $ihdr = pack("NN", $w, $h) . chr(8) . chr(6) . chr(0) . chr(0) . chr(0);
        return "\x89PNG\r\n\x1a\n"
            . $this->pngChunk("IHDR", $ihdr)
            . $this->pngChunk("IDAT", $idat)
            . $this->pngChunk("IEND", "");
    }

    /** 生成纯色 PNG（最小有效 PNG，无依赖） */
    private function makeSimplePng(int $size, int $r, int $g, int $b): string
    {
        $ihdr = pack("NN", $size, $size) . chr(8) . chr(6) . chr(0) . chr(0) . chr(0);
        $raw = "";
        for ($y = 0; $y < $size; $y++) {
            $raw .= chr(0);
            for ($x = 0; $x < $size; $x++) {
                $raw .= chr($r) . chr($g) . chr($b) . chr(255);
            }
        }
        $idat = gzcompress($raw, 9);
        return "�PNG

"
            . $this->pngChunk("IHDR", $ihdr)
            . $this->pngChunk("IDAT", $idat)
            . $this->pngChunk("IEND", "");
    }

    private function pngChunk(string $type, string $data): string
    {
        $len = pack("N", strlen($data));
        $crc = pack("N", crc32($type . $data));
        return $len . $type . $data . $crc;
    }
    /**
     * 注入 assets 目录（递归，条目名统一正斜杠；DEFLATE 压缩）。
     * 不用 aapt2 -A：Windows 版 aapt2 把反斜杠写进 zip 条目名，
     * Android 端 AAssetManager_open 用正斜杠查不到。
     */
    private function injectAssets(string $apkPath, string $assetsDir): bool
    {
        $zip = new \ZipArchive();
        if ($zip->open($apkPath) !== true) {
            fwrite(STDERR, "TinyPHP: cannot open APK: {$apkPath}\n");
            return false;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($assetsDir, \FilesystemIterator::SKIP_DOTS)
        );
        $count = 0;
        foreach ($it as $file) {
            /** @var \SplFileInfo $file */
            if (!$file->isFile()) {
                continue;
            }
            $rel = str_replace('\\', '/', substr($file->getPathname(), strlen(rtrim($assetsDir, '/\\')) + 1));
            $data = file_get_contents($file->getPathname());
            if ($data === false || !$zip->addFromString('assets/' . $rel, $data)) {
                $zip->close();
                fwrite(STDERR, "TinyPHP: cannot add asset: {$rel}\n");
                return false;
            }
            $count++;
        }
        $zip->close();
        fwrite(STDERR, "TinyPHP: assets injected: {$count} file(s)\n");
        return true;
    }

    private function injectSo(string $apkPath, string $soPath, string $workDir): bool
    {
        // PHP ZipArchive 注入 .so（STORE 模式，不压缩——Android 要求）
        $zip = new \ZipArchive();
        if ($zip->open($apkPath) !== true) {
            fwrite(STDERR, "TinyPHP: cannot open APK: {$apkPath}\n");
            return false;
        }
        // 删除旧的 lib 条目
        for ($i = $zip->numFiles - 1; $i >= 0; $i--) {
            $name = $zip->getNameIndex($i);
            if (str_starts_with($name, "lib/")) {
                $zip->deleteName($name);
            }
        }
        // 添加 .so（STORE 模式 = 不压缩）
        $soData = file_get_contents($soPath);
        if ($soData === false) {
            $zip->close();
            return false;
        }
        $zip->addFromString("lib/arm64-v8a/libapp.so", $soData);
        // 设置 STORE 模式（不压缩）
        $zip->setCompressionName("lib/arm64-v8a/libapp.so", \ZipArchive::CM_STORE);
        $zip->close();
        return true;
    }

    private function zipalign(string $inApk, string $outApk): bool
    {
        $zipalign = $this->buildTools . '/zipalign.exe';
        if (!file_exists($zipalign)) {
            $zipalign = $this->buildTools . '/zipalign';
        }
        $cmd = escapeshellarg($zipalign) . ' -f 4 ' . escapeshellarg($inApk) . ' ' . escapeshellarg($outApk);
        exec($cmd, $output, $code);
        return $code === 0 && file_exists($outApk);
    }

    private function sign(string $inApk, string $outApk, string $workDir): bool
    {
        // debug keystore：持久化到 ~/.android/debug.keystore（Android SDK 标准位置）——
        // 每次打包复用同一把，签名稳定，覆盖安装不再报
        // INSTALL_FAILED_UPDATE_INCOMPATIBLE(-7)。（旧方案在临时目录随机生成，
        // 临时目录随打包丢弃，重装必须先卸载）
        $home = getenv('USERPROFILE') ?: (getenv('HOME') ?: $workDir);
        $keystore = $home . '/.android/debug.keystore';
        if (!file_exists($keystore)) {
            $keytool = $this->findKeytool();
            if ($keytool === null) {
                fwrite(STDERR, "TinyPHP: keytool not found (need JDK)\n");
                return false;
            }
            if (!is_dir(dirname($keystore))) {
                mkdir(dirname($keystore), 0777, true);
            }
            $cmd = escapeshellarg($keytool)
                . ' -genkeypair -v'
                . ' -keystore ' . escapeshellarg($keystore)
                . ' -alias androiddebugkey'
                . ' -keypass android -storepass android'
                . ' -keyalg RSA -keysize 2048 -validity 10000'
                . ' -dname "CN=Android Debug,O=Android,C=US"';
            exec($cmd, $output, $code);
            if ($code !== 0) {
                fwrite(STDERR, "TinyPHP: keytool failed (exit {$code})\n");
                return false;
            }
            fwrite(STDERR, "TinyPHP: debug keystore generated: {$keystore}\n");
        }

        // apksigner 签名
        $apksigner = $this->buildTools . '/apksigner.bat';
        if (!file_exists($apksigner)) {
            $apksigner = $this->buildTools . '/apksigner';
        }
        $cmd = escapeshellarg($apksigner) . ' sign'
            . ' --ks ' . escapeshellarg($keystore)
            . ' --ks-pass pass:android'
            . ' --ks-key-alias androiddebugkey'
            . ' --key-pass pass:android'
            . ' --out ' . escapeshellarg($outApk)
            . ' ' . escapeshellarg($inApk);
        // 用 proc_open 直接执行（cmd //c 在 exec 里会开新提示符）
        $descriptors = [1 => ["pipe", "w"], 2 => ["pipe", "w"]];
        $proc = proc_open($cmd, $descriptors, $pipes);
        if (!is_resource($proc)) {
            fwrite(STDERR, "TinyPHP: proc_open failed\n");
            return false;
        }
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        if ($code !== 0) {
            fwrite(STDERR, "TinyPHP: apksigner failed (exit {$code})\n{$stdout}\n{\}\n");
            return false;
        }
        return file_exists($outApk);
    }

    private function findKeytool(): ?string
    {
        // 优先从 JAVA_HOME 找
        $javaHome = getenv('JAVA_HOME');
        if ($javaHome !== false && $javaHome !== '') {
            $kt = $javaHome . '/bin/keytool.exe';
            if (file_exists($kt)) {
                return $kt;
            }
            $kt = $javaHome . '/bin/keytool';
            if (file_exists($kt)) {
                return $kt;
            }
        }
        // PATH 里找
        $kt = trim((string)shell_exec('where keytool 2>/dev/null || which keytool 2>/dev/null'));
        return $kt !== '' ? $kt : null;
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $iter = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iter as $file) {
            if ($file->isDir()) {
                rmdir($file->getRealPath());
            } else {
                unlink($file->getRealPath());
            }
        }
        rmdir($dir);
    }
}
