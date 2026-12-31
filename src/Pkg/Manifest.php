<?php

declare(strict_types=1);

namespace Tphp\Pkg;

/**
 * 项目/包清单 `tphp.json`（RFC §5）：读取与严格校验。
 *
 * 已知字段：name（必需）、version（可选，存在则需合法）、description、license、
 * engines（可选 `{ "tphp": "约束" }`）、require（可选：v1 map 或 v2 数组
 * `[{name, version, url?}]`）、scripts（可选，v1.1 能力——v1 校验格式但不执行）、
 * build（可选，v1.1——v1 遇非空 build 报错提示升级，不静默忽略导致链接期困惑）、
 * type（v2：lib|app）、ignore（v2：黑名单相对路径）。未知字段忽略（向前兼容）。
 */
final class Manifest
{
    /** 包名约束（v1 registry）：vendor/name，全小写字母数字与连字符，段长 1–64。 */
    public const NAME_RE = '/^[a-z0-9][a-z0-9-]{0,63}\/[a-z0-9][a-z0-9-]{0,63}$/';

    /** 包名约束（v2 git 源，doc/ops/packages.md）：PascalCase 单段 `Name` 或两段 `Vendor/Name`
     *  （包名即命名空间根；单段名为顶层命名空间）。 */
    public const NAME_V2_RE = '/^[A-Z][a-zA-Z0-9]*(?:\/[A-Z][a-zA-Z0-9]*)?$/';

    /** 包名合法性：兼容 v1 registry 形态与 v2 git 形态（两条管道各自的规则）。 */
    public static function validName(string $name): bool
    {
        return preg_match(self::NAME_RE, $name) === 1 || preg_match(self::NAME_V2_RE, $name) === 1;
    }

    /** 单段包名是否与安装库 `lib/` 的顶层命名空间同名（大小写不敏感）。
     *  单段名直接占用顶层命名空间，命中安装库（含未来随包增补的库）一律拒绝。 */
    public static function collidesWithLibNamespace(string $name): bool
    {
        if (str_contains($name, '/')) {
            return false;
        }
        $root = class_exists(\Tphp\Install\Paths::class) ? \Tphp\Install\Paths::root() : dirname(__DIR__, 2);
        $lib = $root . '/lib';
        if (!is_dir($lib)) {
            return false;
        }
        foreach (scandir($lib) ?: [] as $e) {
            if ($e === '.' || $e === '..') {
                continue;
            }
            $cand = is_dir($lib . '/' . $e)
                ? $e
                : (str_ends_with($e, '.tp') ? substr($e, 0, -3) : null);
            if ($cand !== null && strcasecmp($cand, $name) === 0) {
                return true;
            }
        }
        return false;
    }

    /** 两个包名是否目录/命名空间前缀冲突（大小写不敏感）：同名或单段 `X` 与 `X/...`。 */
    public static function namesOverlap(string $a, string $b): bool
    {
        $al = strtolower($a);
        $bl = strtolower($b);
        return $al === $bl || str_starts_with($al, $bl . '/') || str_starts_with($bl, $al . '/');
    }

    /**
     * 在一组包名中找首个前缀冲突对（`X` 与 `X/...` 不能共存——vendor 目录嵌套且命名空间重叠）。
     *
     * @param list<string> $names
     * @return array{0:string,1:string}|null
     */
    public static function prefixConflict(array $names): ?array
    {
        $n = count($names);
        for ($i = 0; $i < $n; $i++) {
            for ($j = $i + 1; $j < $n; $j++) {
                if (self::namesOverlap($names[$i], $names[$j])) {
                    return [$names[$i], $names[$j]];
                }
            }
        }
        return null;
    }

    /** 编译输入默认忽略目录（doc/ops/packages.md）：钩子脚本/测试/构建产物不进编译。 */
    public const DEFAULT_BUILD_IGNORE = ['scripts/', 'tests/', '.tphp-build/'];

    /** 相对路径是否被编译输入忽略（默认集 + 清单 ignore，§4）。 */
    public function ignoredFromBuild(string $rel): bool
    {
        return self::matchBuildIgnore($rel, $this->ignore);
    }

    /** 静态版编译输入忽略判定：供目录输入展开（tphp build .）在尚无清单实例时使用。 */
    public static function matchBuildIgnore(string $rel, array $ignore = []): bool
    {
        return self::matchIgnore($rel, self::DEFAULT_BUILD_IGNORE)
            || self::matchIgnore($rel, $ignore);
    }

    /** 打包排除（§4）：默认 tests/ + 清单 ignore；scripts/ 需随包分发以支持钩子（§13.2）。 */
    public function ignoredFromPack(string $rel): bool
    {
        return self::matchIgnore($rel, ['tests/']) || self::matchIgnore($rel, $this->ignore);
    }

    /** 黑名单匹配：`dir/` 或裸目录名按目录前缀匹配，其余按文件/目录整体匹配。 */
    private static function matchIgnore(string $rel, array $list): bool
    {
        $rel = ltrim(str_replace('\\', '/', $rel), '/');
        foreach ($list as $ig) {
            $ig = ltrim(str_replace('\\', '/', (string)$ig), '/');
            if ($ig === '') {
                continue;
            }
            $dir = rtrim($ig, '/');
            if ($dir === '') {
                continue;
            }
            if ($rel === $dir || str_starts_with($rel, $dir . '/')) {
                return true;
            }
        }
        return false;
    }

    private function __construct(
        public readonly string $path,      // 清单文件绝对路径（/ 归一）
        public readonly string $name,      // vendor/name（v1）或 PascalCase Name / Vendor/Name（v2）
        public readonly ?string $version,  // 项目清单可缺省
        public readonly string $raw,       // 原始 JSON 文本
        public readonly array $data,       // 解码后的完整数据
        public readonly array $engines,    // { "tphp": "约束" }（缺省 = 空 = 无要求）
        public readonly array $require,    // name → 约束串（v2 数组形态归一为 name→精确 version）
        public readonly array $scripts,    // 事件名 → .tp 脚本路径（v1.1）
        public readonly ?array $build,     // 声明式构建 { cxx, include, cxxflags, archive }（v1.1，RFC §11.5）
        public readonly array $sources = [],   // v2：name → git url[:ref]（数组 require 条目带 url）
        public readonly ?string $type = null,  // v2：lib | app
        public readonly array $ignore = [],    // v2：忽略的文件/目录（黑名单，scripts/ tests/ 默认）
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
        if (!is_string($name) || !self::validName($name)) {
            $err = "[manifest] manifest field 'name' must be 'vendor/name' (v1 lowercase form)"
                . " or v2 PascalCase 'Name' / 'Vendor/Name': {$norm}";
            return false;
        }
        if (self::collidesWithLibNamespace($name)) {
            $err = "[manifest] single-segment package name '{$name}' collides with install library"
                . " namespace (lib/{$name}); use 'Vendor/{$name}' or another name: {$norm}";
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
        $sources = [];
        if (isset($data['require'])) {
            if (!is_array($data['require'])) {
                $err = "[manifest] manifest field 'require' must be an object (v1) or array (v2): {$norm}";
                return false;
            }
            if (array_is_list($data['require'])) {
                // v2 数组形态（doc/ops/packages.md）：[{name, version, url?}]——
                // 归一为 require map（name → version 串）+ sources map（name → url）
                foreach ($data['require'] as $i => $entry) {
                    if (!is_array($entry) || array_is_list($entry)) {
                        $err = "[manifest] require[{$i}] must be an object {name, version, url?}: {$norm}";
                        return false;
                    }
                    $dep = $entry['name'] ?? null;
                    if (!is_string($dep) || !self::validName($dep)) {
                        $err = "[manifest] require[{$i}].name must be 'vendor/name' (v1) or"
                            . " PascalCase 'Name' / 'Vendor/Name' (v2): " . var_export($dep, true);
                        return false;
                    }
                    if (isset($require[$dep])) {
                        $err = "[manifest] duplicate require entry for {$dep}: {$norm}";
                        return false;
                    }
                    $con = $entry['version'] ?? '';
                    if (!is_string($con) || !self::validConstraint($con)) {
                        $err = "[manifest] require[{$i}].version for {$dep} is not a valid version: {$norm}";
                        return false;
                    }
                    $require[$dep] = trim($con);
                    $url = $entry['url'] ?? null;
                    if ($url !== null) {
                        if (!is_string($url) || preg_match('#^(https?://|git@)#', $url) !== 1) {
                            $err = "[manifest] require[{$i}].url for {$dep} must be an http(s):// or git@ url";
                            return false;
                        }
                        $sources[$dep] = $url;
                    }
                }
            } else {
                foreach ($data['require'] as $dep => $con) {
                    if (!is_string($dep) || !self::validName($dep)) {
                        $err = "[manifest] require key must be 'vendor/name' (v1) or"
                            . " PascalCase 'Name' / 'Vendor/Name' (v2): {$dep}";
                        return false;
                    }
                    if (!is_string($con) || !self::validConstraint($con)) {
                        $err = "[manifest] require constraint for {$dep} is not a valid version constraint";
                        return false;
                    }
                    $require[$dep] = trim($con);
                }
            }
            $badPair = self::prefixConflict(array_keys($require));
            if ($badPair !== null) {
                $err = "[manifest] packages {$badPair[0]} and {$badPair[1]} cannot coexist"
                    . " (a single-segment package name conflicts with its X/... subpackages): {$norm}";
                return false;
            }
        }
        // type（doc/ops/packages.md）：lib | app——根级 .tp 规则与编译输入过滤
        $type = null;
        if (isset($data['type'])) {
            if (!is_string($data['type']) || !in_array($data['type'], ['lib', 'app'], true)) {
                $err = "[manifest] manifest field 'type' must be 'lib' or 'app': {$norm}";
                return false;
            }
            $type = $data['type'];
        }
        // ignore（doc/ops/packages.md）：黑名单相对路径（目录以 / 结尾），不带入编译与打包
        $ignore = [];
        if (isset($data['ignore'])) {
            if (!is_array($data['ignore']) || !array_is_list($data['ignore'])) {
                $err = "[manifest] manifest field 'ignore' must be an array of paths: {$norm}";
                return false;
            }
            foreach ($data['ignore'] as $ig) {
                if (!is_string($ig) || $ig === '' || str_starts_with($ig, '/')
                    || str_contains($ig, '\\') || preg_match('/^[A-Za-z]:/', $ig) === 1
                    || in_array('..', explode('/', $ig), true)) {
                    $err = "[manifest] ignore entries must be relative paths without '..': "
                        . (is_string($ig) ? $ig : '(non-string)');
                    return false;
                }
                $ignore[] = $ig;
            }
        }
        $scripts = [];
        if (isset($data['scripts'])) {
            $rawObj = json_decode($raw, false);
            if (!is_array($data['scripts'])
                || !($rawObj instanceof \stdClass)
                || !property_exists($rawObj, 'scripts')
                || !($rawObj->scripts instanceof \stdClass)) {
                $err = "[manifest] manifest field 'scripts' must be an object of event -> .tp script path"
                    . " (RFC 13.2; array form is invalid): {$norm}";
                return false;
            }
            foreach ($data['scripts'] as $event => $script) {
                if (!is_string($event) || !in_array($event, ['install', 'remove', 'uninstall'], true)) {
                    $err = "[manifest] scripts event must be 'install', 'remove' or 'uninstall': {$event}";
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
                // 事件别名（v2 CLI 草案口径：install/uninstall）归一为 v1 事件名 remove
                $normalized = $event === 'uninstall' ? 'remove' : $event;
                if (isset($scripts[$normalized])) {
                    $err = "[manifest] scripts declares both '{$event}' and '{$normalized}'"
                        . " (uninstall is an alias of remove; keep only one)";
                    return false;
                }
                $scripts[$normalized] = $script;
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
        if (isset($data['scripts']) && $data['scripts'] === []) {
            $data['scripts'] = new \stdClass(); // 保留 JSON 空对象形态（{}），避免重写后变成 []
        }
        $out = new self($norm, $name, $version, $raw, $data, $engines, $require, $scripts, $build, $sources, $type, $ignore);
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
