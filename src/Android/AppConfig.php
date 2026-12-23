<?php

declare(strict_types=1);

namespace Tphp\Android;

/**
 * android.json——APK 打包配置（doc/ops/android-target.md §「配置文件」）。
 *
 * 查找顺序（Builder 解析）：--config <path> 显式指定 > 入口 .tp 同目录
 * android.json 自动探测 > 无配置（全默认值，零配置可打包）。
 *
 * 校验风格对齐 Pkg\Manifest：显式报错不静默；未知字段报错（拼写保护）。
 * 相对路径（icon/keystore）以配置文件所在目录为基准解析。
 *
 * 稳定性三规则（用户侧约定，文档宣导）：同一应用升级必须保持
 * package 与签名密钥不变，versionCode 单调递增——否则触发重装/-7。
 */
final class AppConfig
{
    /** 默认值（零配置 = 原行为）。 */
    public const DEFAULT_PACKAGE = 'com.tphp.app';
    public const DEFAULT_LABEL = 'TinyPHP App';
    public const DEFAULT_VERSION_NAME = '1.0';
    public const DEFAULT_VERSION_CODE = 1;
    public const DEFAULT_MIN_SDK = 21;
    public const DEFAULT_TARGET_SDK = 35;

    /** screenOrientation 合法值（写入 manifest 原样透传）。 */
    private const ORIENTATIONS = ['portrait', 'landscape', 'sensor', 'unspecified'];

    private function __construct(
        public readonly string $package,
        public readonly string $label,
        public readonly string $versionName,
        public readonly int $versionCode,
        public readonly ?string $icon,          // 解析后的绝对路径；null = 内置 TinyPHP 图标
        public readonly string $orientation,
        /** @var list<string> 完整权限名（短名已补 android.permission. 前缀） */
        public readonly array $permissions,
        public readonly int $minSdk,
        public readonly int $targetSdk,
        public readonly ?string $keystore,      // null = ~/.android/debug.keystore（debug 签名）
        public readonly ?string $alias,
        /** @var array{storePass:?string,keyPass:?string,storePassEnv:?string,keyPassEnv:?string} */
        public readonly array $signing,
    ) {}

    /**
     * 加载并校验配置。失败返回 null 并填充 $err（含 "android.json:" 前缀），
     * 由调用方显式退出——不静默降级。
     *
     * @param string $path 配置文件路径（--config 或探测到的 android.json）
     * @param string|null $err 输出：首条错误
     */
    public static function tryLoad(string $path, ?string &$err = null): ?self
    {
        if (!is_file($path)) {
            $err = "android.json: config file not found: {$path}";
            return null;
        }
        $raw = file_get_contents($path);
        if ($raw === false) {
            $err = "android.json: cannot read file: {$path}";
            return null;
        }
        // 根必须为 JSON object：解码前按首字符判（{} 与 [] 解码后同为空数组，
        // 解码后无法区分；空对象合法 = 全默认值）
        $trimmed = ltrim($raw);
        if ($trimmed === '' || $trimmed[0] === '[') {
            $err = 'android.json: root must be a JSON object';
            return null;
        }
        $data = json_decode($raw, true);
        // 空对象 {} 解码为空数组（array_is_list 也为 true）——合法，全默认值
        if (!is_array($data) || ($data !== [] && array_is_list($data))) {
            $err = 'android.json: root must be a JSON object';
            return null;
        }

        // ---- 未知字段（拼写保护） ----
        $known = ['package', 'label', 'versionName', 'versionCode', 'icon', 'orientation',
            'permissions', 'minSdk', 'targetSdk', 'signing'];
        $unknown = array_diff(array_keys($data), $known);
        if ($unknown !== []) {
            $err = 'android.json: unknown field(s): ' . implode(', ', $unknown)
                . ' (known: ' . implode(', ', $known) . ')';
            return null;
        }

        $dir = dirname(realpath($path) ?: $path);

        // ---- package：Android 包名（至少两段小写） ----
        $package = self::DEFAULT_PACKAGE;
        if (isset($data['package'])) {
            if (!is_string($data['package'])
                || !preg_match('/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+$/', $data['package'])) {
                $err = "android.json: 'package' must be an Android application id like com.example.app"
                    . ' (lowercase segments, at least two)';
                return null;
            }
            $package = $data['package'];
        }

        // ---- label ----
        $label = self::DEFAULT_LABEL;
        if (isset($data['label'])) {
            if (!is_string($data['label']) || trim($data['label']) === '') {
                $err = "android.json: 'label' must be a non-empty string";
                return null;
            }
            $label = $data['label'];
        }

        // ---- versionName / versionCode ----
        $versionName = self::DEFAULT_VERSION_NAME;
        if (isset($data['versionName'])) {
            if (!is_string($data['versionName']) || trim($data['versionName']) === '') {
                $err = "android.json: 'versionName' must be a non-empty string";
                return null;
            }
            $versionName = $data['versionName'];
        }
        $versionCode = self::DEFAULT_VERSION_CODE;
        if (isset($data['versionCode'])) {
            if (!is_int($data['versionCode']) || $data['versionCode'] < 1) {
                $err = "android.json: 'versionCode' must be an integer >= 1";
                return null;
            }
            $versionCode = $data['versionCode'];
        }

        // ---- icon：png 存在性 + 魔数 ----
        $icon = null;
        if (isset($data['icon'])) {
            if (!is_string($data['icon']) || $data['icon'] === '') {
                $err = "android.json: 'icon' must be a png path string";
                return null;
            }
            $icon = self::resolvePath($dir, $data['icon']);
            if (!is_file($icon)) {
                $err = "android.json: 'icon' file not found: {$icon}";
                return null;
            }
            $head = (string)file_get_contents($icon, false, null, 0, 8);
            if (!str_starts_with($head, "\x89PNG")) {
                $err = "android.json: 'icon' is not a png file: {$icon}";
                return null;
            }
        }

        // ---- orientation ----
        $orientation = 'portrait';
        if (isset($data['orientation'])) {
            if (!is_string($data['orientation']) || !in_array($data['orientation'], self::ORIENTATIONS, true)) {
                $err = "android.json: 'orientation' must be one of: " . implode(' / ', self::ORIENTATIONS);
                return null;
            }
            $orientation = $data['orientation'];
        }

        // ---- permissions：短名自动补 android.permission. 前缀 ----
        $permissions = [];
        if (isset($data['permissions'])) {
            if (!is_array($data['permissions']) || array_is_list($data['permissions']) === false) {
                $err = "android.json: 'permissions' must be an array of strings";
                return null;
            }
            foreach ($data['permissions'] as $perm) {
                if (!is_string($perm) || $perm === '') {
                    $err = "android.json: 'permissions' entries must be non-empty strings";
                    return null;
                }
                $permissions[] = str_contains($perm, '.') ? $perm : 'android.permission.' . $perm;
            }
        }

        // ---- SDK 级别 ----
        $minSdk = self::DEFAULT_MIN_SDK;
        if (isset($data['minSdk'])) {
            if (!is_int($data['minSdk']) || $data['minSdk'] < 21) {
                $err = "android.json: 'minSdk' must be an integer >= 21 (native_app_glue baseline)";
                return null;
            }
            $minSdk = $data['minSdk'];
        }
        $targetSdk = self::DEFAULT_TARGET_SDK;
        if (isset($data['targetSdk'])) {
            if (!is_int($data['targetSdk']) || $data['targetSdk'] < $minSdk) {
                $err = "android.json: 'targetSdk' must be an integer >= minSdk ({$minSdk})";
                return null;
            }
            $targetSdk = $data['targetSdk'];
        }

        // ---- signing：keystore/alias 必填，密码 env 优先（避免明文入库） ----
        $keystore = null;
        $alias = null;
        $signing = ['storePass' => null, 'keyPass' => null, 'storePassEnv' => null, 'keyPassEnv' => null];
        if (isset($data['signing'])) {
            $s = $data['signing'];
            if (!is_array($s) || array_is_list($s)) {
                $err = "android.json: 'signing' must be an object";
                return null;
            }
            $sKnown = ['keystore', 'alias', 'storePass', 'keyPass', 'storePassEnv', 'keyPassEnv'];
            $sUnknown = array_diff(array_keys($s), $sKnown);
            if ($sUnknown !== []) {
                $err = "android.json: unknown signing field(s): " . implode(', ', $sUnknown);
                return null;
            }
            if (!isset($s['keystore']) || !is_string($s['keystore']) || $s['keystore'] === ''
                || !isset($s['alias']) || !is_string($s['alias']) || $s['alias'] === '') {
                $err = "android.json: 'signing' requires non-empty 'keystore' and 'alias'";
                return null;
            }
            $keystore = self::resolvePath($dir, $s['keystore']);
            if (!is_file($keystore)) {
                $err = "android.json: signing keystore not found: {$keystore}";
                return null;
            }
            $alias = $s['alias'];
            foreach (['storePass', 'keyPass', 'storePassEnv', 'keyPassEnv'] as $k) {
                if (isset($s[$k])) {
                    if (!is_string($s[$k]) || $s[$k] === '') {
                        $err = "android.json: signing '{$k}' must be a non-empty string";
                        return null;
                    }
                    $signing[$k] = $s[$k];
                }
            }
            if ($signing['storePass'] === null && $signing['storePassEnv'] === null) {
                $err = "android.json: signing requires 'storePassEnv' (recommended) or 'storePass'";
                return null;
            }
            // keyPass 缺省跟随 store 侧（常规 keystore 两者一致）
            if ($signing['keyPass'] === null && $signing['keyPassEnv'] === null) {
                $signing['keyPass'] = $signing['storePass'];
                $signing['keyPassEnv'] = $signing['storePassEnv'];
            }
        }

        return new self($package, $label, $versionName, $versionCode, $icon, $orientation,
            $permissions, $minSdk, $targetSdk, $keystore, $alias, $signing);
    }

    /** 相对路径以配置文件目录为基准解析。 */
    private static function resolvePath(string $baseDir, string $path): string
    {
        if (preg_match('~^([A-Za-z]:|/)~', $path) === 1) {
            return $path;   // 绝对路径（windows 盘符或 posix 根）
        }
        return $baseDir . '/' . $path;
    }

    /** apksigner 的 --ks-pass / --key-pass 取值（env:VAR 优先）。 */
    public function ksPassArg(): string
    {
        return $this->signing['storePassEnv'] !== null
            ? 'env:' . $this->signing['storePassEnv']
            : 'pass:' . (string)$this->signing['storePass'];
    }

    public function keyPassArg(): string
    {
        return $this->signing['keyPassEnv'] !== null
            ? 'env:' . $this->signing['keyPassEnv']
            : 'pass:' . (string)$this->signing['keyPass'];
    }
}
