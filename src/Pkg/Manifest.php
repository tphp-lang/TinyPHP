<?php

declare(strict_types=1);

namespace Tphp\Pkg;

/**
 * 项目/包清单 `tphp.json`（RFC §5）：读取与严格校验。
 *
 * 已知字段：name（必需）、version（可选，存在则需合法）、description、license、
 * engines（可选 `{ "tphp": "约束" }`）、require（可选 依赖表）、scripts（可选，
 * v1.1 能力——v1 校验格式但不执行）、build（可选，v1.1——v1 遇非空 build 报错
 * 提示升级，不静默忽略导致链接期困惑）。未知字段忽略（向前兼容）。
 */
final class Manifest
{
    /** 包名约束：vendor/name，全小写字母数字与连字符，段长 1–64。 */
    public const NAME_RE = '/^[a-z0-9][a-z0-9-]{0,63}\/[a-z0-9][a-z0-9-]{0,63}$/';

    private function __construct(
        public readonly string $path,      // 清单文件绝对路径（/ 归一）
        public readonly string $name,      // vendor/name
        public readonly ?string $version,  // 项目清单可缺省
        public readonly string $raw,       // 原始 JSON 文本
        public readonly array $data,       // 解码后的完整数据
        public readonly array $engines,    // { "tphp": "约束" }（缺省 = 空 = 无要求）
        public readonly array $require,    // name → 约束串
        public readonly array $scripts,    // 事件名 → .tp 脚本路径（v1.1）
        public readonly ?array $build,     // 声明式构建 { cxx, include, cxxflags, archive }（v1.1，RFC §11.5）
    ) {}

    /** 从文件加载并校验；失败返回错误消息（null = 成功）。 */
    public static function load(string $path, ?self &$out = null, ?string &$err = null): bool
    {
        $norm = rtrim(str_replace('\\', '/', $path), '/');
        if (!is_file($norm)) {
            $err = "[manifest] manifest not found: {$norm}";
            return false;
        }
        $raw = file_get_contents($norm);
        if ($raw === false) {
            $err = "[manifest] cannot read manifest: {$norm}";
            return false;
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            $err = "[manifest] manifest is not valid JSON: {$norm}";
            return false;
        }
        $name = $data['name'] ?? null;
        if (!is_string($name) || preg_match(self::NAME_RE, $name) !== 1) {
            $err = "[manifest] manifest field 'name' must be 'vendor/name' (lowercase letters/digits/hyphen): {$norm}";
            return false;
        }
        $version = null;
        if (array_key_exists('version', $data) && $data['version'] !== null) {
            if (!is_string($data['version']) || SemVer::parse($data['version']) === null) {
                $err = "[manifest] manifest field 'version' must be a valid semver: {$norm}";
                return false;
            }
            $version = SemVer::normalize($data['version']);
        }
        $engines = [];
        if (isset($data['engines'])) {
            if (!is_array($data['engines'])) {
                $err = "[manifest] manifest field 'engines' must be an object: {$norm}";
                return false;
            }
            foreach ($data['engines'] as $k => $v) {
                if ($k === 'tphp') {
                    if (!is_string($v) || self::validConstraint($v) === false) {
                        $err = "[manifest] engines.tphp must be a valid version constraint: {$norm}";
                        return false;
                    }
                    $engines['tphp'] = trim($v);
                }
                // 未知 engine 键忽略（向前兼容）
            }
        }
        $require = [];
        if (isset($data['require'])) {
            if (!is_array($data['require'])) {
                $err = "[manifest] manifest field 'require' must be an object: {$norm}";
                return false;
            }
            foreach ($data['require'] as $dep => $con) {
                if (!is_string($dep) || preg_match(self::NAME_RE, $dep) !== 1) {
                    $err = "[manifest] require key must be 'vendor/name': {$dep}";
                    return false;
                }
                if (!is_string($con) || !self::validConstraint($con)) {
                    $err = "[manifest] require constraint for {$dep} is not a valid version constraint";
                    return false;
                }
                $require[$dep] = trim($con);
            }
        }
        $scripts = [];
        if (isset($data['scripts'])) {
            if (!is_array($data['scripts']) || array_is_list($data['scripts'])) {
                $err = "[manifest] manifest field 'scripts' must be an object of event -> .tp script path"
                    . " (RFC 13.2; array form is invalid): {$norm}";
                return false;
            }
            foreach ($data['scripts'] as $event => $script) {
                if (!is_string($event) || !in_array($event, ['install', 'remove'], true)) {
                    $err = "[manifest] scripts event must be 'install' or 'remove': {$event}";
                    return false;
                }
                if (!is_string($script) || !str_ends_with($script, '.tp')) {
                    $err = "[manifest] scripts.{$event} must be a path ending in .tp (RFC 13.2)";
                    return false;
                }
                // 脚本按「包根 + 路径」拼接后编译执行：必须是包内相对路径——不回溯、
                // 不绝对、不用反斜杠（否则 .. 可把执行面引到包外）
                if ($script[0] === '/' || str_contains($script, '\\') || preg_match('/^[A-Za-z]:/', $script) === 1
                    || in_array('..', explode('/', $script), true)) {
                    $err = "[manifest] scripts.{$event} must be a package-relative path without '..': {$script}";
                    return false;
                }
                $scripts[$event] = $script;
            }
        }
        // build：声明式构建要求（RFC §11.5，v1.1）——cxx 源列表 / include 头目录 /
        // cxxflags / archive（可选，ar 归为静态库）。形式校验在清单层，存在性/工具链
        // 在构建器（Builder\CxxBuild）。
        $build = null;
        if (isset($data['build'])) {
            if (!is_array($data['build']) || array_is_list($data['build'])) {
                $err = "[manifest] field 'build' must be an object (cxx/include/cxxflags/archive, RFC 11.5): {$norm}";
                return false;
            }
            $cxx = $data['build']['cxx'] ?? null;
            if (!is_array($cxx) || $cxx === [] || array_is_list($cxx) === false) {
                $err = "[manifest] build.cxx must be a non-empty array of C++ source paths (RFC 11.5): {$norm}";
                return false;
            }
            foreach ($cxx as $src) {
                if (!is_string($src) || $src === '' || !preg_match('/\.(cpp|cc|cxx)$/i', $src)
                    || str_contains($src, '..') || str_starts_with($src, '/')) {
                    $err = "[manifest] build.cxx entries must be relative .cpp/.cc/.cxx paths: "
                        . (is_string($src) ? $src : '(non-string)');
                    return false;
                }
            }
            $include = $data['build']['include'] ?? [];
            if (!is_array($include) || !array_is_list($include)) {
                $err = "[manifest] build.include must be an array of header search dirs: {$norm}";
                return false;
            }
            foreach ($include as $inc) {
                if (!is_string($inc) || $inc === '' || str_contains($inc, '..')) {
                    $err = "[manifest] build.include entries must be relative dir paths";
                    return false;
                }
            }
            $cxxflags = $data['build']['cxxflags'] ?? [];
            if (!is_array($cxxflags) || !array_is_list($cxxflags)) {
                $err = "[manifest] build.cxxflags must be an array of flags: {$norm}";
                return false;
            }
            foreach ($cxxflags as $flag) {
                // 注入防呆：flags 只以数组参数透传（无 shell 拼接），但反引号/命令
                // 替换/分号一律拒绝——保持声明面纯粹（RFC §11.5）
                if (!is_string($flag) || preg_match('/[`|\$\(|;|\n]/', $flag) === 1) {
                    $err = "[manifest] build.cxxflags entries must be plain flags (no backtick/$()/;): "
                        . (is_string($flag) ? $flag : '(non-string)');
                    return false;
                }
            }
            $archive = $data['build']['archive'] ?? null;
            if ($archive !== null
                && (!is_string($archive) || !preg_match('#^lib[A-Za-z0-9_.-]+\.a$#', $archive))) {
                $err = "[manifest] build.archive must be a 'lib<name>.a' file name (placed under .tphp-build/): {$norm}";
                return false;
            }
            $build = [
                'cxx' => $cxx,
                'include' => $include,
                'cxxflags' => $cxxflags,
                'archive' => $archive,
            ];
        }
        $out = new self($norm, $name, $version, $raw, $data, $engines, $require, $scripts, $build);
        return true;
    }

    /** 约束串合法性（v1 子集）：拆 || 与空格逐项试解析，全部可解析即合法。 */
    public static function validConstraint(string $c): bool
    {
        $c = trim($c);
        if ($c === '') {
            return true; // 空 = 任意
        }
        if (strlen($c) > 512) {
            return false;
        }
        foreach (explode('||', $c) as $orPart) {
            $terms = preg_split('/\s+/', trim($orPart)) ?: [];
            foreach ($terms as $term) {
                if ($term === '' || $term === '*') {
                    continue;
                }
                // 去运算子后应可解析为版本或通配（两段式按 npm 语义由 satisfies 展开）
                $t = preg_replace('/^(>=|<=|!=|\^|~|=|>|<)/', '', $term) ?? $term;
                if (preg_match('/^\d+\.\d+$/', $t) === 1) {
                    continue;
                }
                if (preg_match('/^\d+$/', $t) === 1) {
                    continue;
                }
                if (preg_match('/^(\d+)\.(\*|x)(\.(\*|x))?$/', $t, $m) === 1) {
                    continue;
                }
                if (preg_match('/^(\d+)\.(\*|x)\.(\*|x)$/', $t, $m) === 1) {
                    continue;
                }
                if (SemVer::parse($t) === null) {
                    return false;
                }
            }
        }
        return true;
    }

    /** 清单所在目录（= 项目根/包根）。 */
    public function dir(): string
    {
        return dirname($this->path);
    }

    /** 原子写清单（tmp + rename）；数据数组给定时先编码。 */
    public static function write(string $path, array $data, ?string &$err = null): bool
    {
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            $err = '[manifest] cannot encode manifest';
            return false;
        }
        return self::atomicPut($path, $json . "\n", $err);
    }

    /** 原子写文本：临时文件 + rename。 */
    public static function atomicPut(string $path, string $content, ?string &$err = null): bool
    {
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) {
            $err = "[fs] cannot create directory: {$dir}";
            return false;
        }
        $tmp = $dir . '/.tphp-tmp-' . getmypid() . '-' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $content) === false) {
            $err = "[fs] cannot write temp file: {$tmp}";
            return false;
        }
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            $err = "[fs] cannot move file into place: {$path}";
            return false;
        }
        return true;
    }
}
