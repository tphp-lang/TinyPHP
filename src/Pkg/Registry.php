<?php

declare(strict_types=1);

namespace Tphp\Pkg;

/**
 * 注册表客户端（RFC §8）：v1 支持本地 `file://` registry；HTTPS 客户端为
 * 阶段 3 工作（遇到 `https://` 显式报错并提示，不静默降级）。
 *
 * 布局：`<root>/packages/<name>.json`（name 中 `/` 原样保留）：
 * {
 *   "name": "acme/math",
 *   "description": "...",
 *   "versions": { "0.2.0": { "version", "dist": {"shasum","size","url"},
 *                            "namespaces": [...], "engines"?, "require"? , "yanked"?} }
 * }
 */
final class Registry
{
    private function __construct(
        public readonly string $url,     // 规范化 registry 根
        public readonly string $dir,     // file:// 对应的本地目录（/ 归一）
    ) {}

    /** 解析 registry URL；仅支持 file:// 与裸本地路径。非法返回 null（$err 带原因）。 */
    public static function open(string $url, ?string &$err = null): ?self
    {
        $url = rtrim(trim($url), '/');
        if ($url === '') {
            $err = '[usage] registry URL is empty';
            return null;
        }
        if (str_starts_with($url, 'https://') || str_starts_with($url, 'http://')) {
            $err = "[network] HTTPS registry support is not available yet (planned stage 3 of the pkg RFC);"
                . " use a local file:// registry for now";
            return null;
        }
        if (str_starts_with($url, 'file://')) {
            $path = substr($url, 7);
            // file://host/path 仅支持空 host
            if (str_starts_with($path, 'localhost/')) {
                $path = substr($path, strlen('localhost'));
            }
            if (!str_starts_with($path, '/')) {
                $err = "[usage] file:// URL must be an absolute path: {$url}";
                return null;
            }
            // Windows 盘符：file:///C:/... → /C:/... → C:/...
            if (preg_match('#^/([A-Za-z]):(/.*)$#', $path, $m) === 1) {
                $path = $m[1] . ':' . $m[2];
            }
        } elseif (str_starts_with($url, '/')) {
            $path = $url;
        } else {
            // 相对路径按当前工作目录解析
            $path = getcwd() . '/' . $url;
        }
        $path = rtrim(str_replace('\\', '/', $path), '/');
        if (!is_dir($path)) {
            $err = "[network] registry directory not found: {$path}";
            return null;
        }
        return new self($url, $path);
    }

    /** 拉取单包元数据；缺失/非法返回 null（$err 带原因）。 */
    public function fetchPackage(string $name, ?string &$err = null): ?array
    {
        if (preg_match(Manifest::NAME_RE, $name) !== 1) {
            $err = "[usage] invalid package name: {$name}";
            return null;
        }
        $path = $this->dir . '/packages/' . $name . '.json';
        if (!is_file($path)) {
            $err = "[network] package not found in registry: {$name} (registry {$this->url})";
            return null;
        }
        $raw = file_get_contents($path);
        if ($raw === false) {
            $err = "[network] cannot read package metadata: {$path}";
            return null;
        }
        if (strlen($raw) > 2 * 1024 * 1024) {
            $err = "[integrity] package metadata exceeds 2 MiB limit: {$path}";
            return null;
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || ($data['name'] ?? null) !== $name || !is_array($data['versions'] ?? null)) {
            $err = "[integrity] package metadata is malformed: {$path}";
            return null;
        }
        $versions = [];
        foreach ($data['versions'] as $ver => $rec) {
            if (!is_string($ver) || SemVer::parse($ver) === null || !is_array($rec)) {
                $err = "[integrity] package metadata has invalid version entry '{$ver}': {$path}";
                return null;
            }
            if (!is_array($rec['dist'] ?? null)
                || !is_string($rec['dist']['shasum'] ?? null)
                || !preg_match('/^[0-9a-f]{64}$/', $rec['dist']['shasum'])
                || !is_string($rec['dist']['url'] ?? null)) {
                $err = "[integrity] package metadata {$name}@{$ver} missing valid dist (shasum/url): {$path}";
                return null;
            }
            $versions[$ver] = $rec;
        }
        if ($versions === []) {
            $err = "[network] package has no versions in registry: {$name}";
            return null;
        }
        return $versions;
    }

    /** 归档 URL → 本地路径（file:// 或相对 registry 根）；不支持的形式返回 null。 */
    public function resolveDistUrl(string $url): ?string
    {
        if (str_starts_with($url, 'file://')) {
            $p = substr($url, 7);
            if (!str_starts_with($p, '/')) {
                return null;
            }
            // Windows 盘符：/C:/... → C:/...
            if (preg_match('#^/([A-Za-z]):(/.*)$#', $p, $m) === 1) {
                $p = $m[1] . ':' . $m[2];
            }
            return str_replace('\\', '/', $p);
        }
        if (str_starts_with($url, 'https://') || str_starts_with($url, 'http://')) {
            return null; // 阶段 3
        }
        // 相对 registry 根
        $p = str_replace('\\', '/', $url);
        if (str_starts_with($p, '/')) {
            return $p;
        }
        return $this->dir . '/' . $p;
    }
}
