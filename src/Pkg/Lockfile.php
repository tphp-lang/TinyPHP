<?php

declare(strict_types=1);

namespace Tphp\Pkg;

/**
 * 锁文件 `tphp.lock`（RFC §7）：结构 v1、原子读写、与清单一致性校验。
 *
 * 结构：
 * {
 *   "version": 1,
 *   "packages": { "<name>": { "version", "url", "sha256", "size",
 *                             "engines"?, "require"?, "scripts"?: {"install"|"remove": "<sha256>"},
 *                             "build"?: {"cxx", "include", "cxxflags", "archive"?} } },
 *   "tphp": "<生成工具版本（仅诊断）>"
 * }
 */
final class Lockfile
{
    public const SCHEMA_VERSION = 1;

    private function __construct(
        public readonly string $path,    // 绝对路径（/ 归一）
        public readonly array $packages, // name → 记录
        public readonly string $raw,     // 原始文本（存在时）
    ) {}

    /** 锁文件路径（项目根下）。 */
    public static function pathFor(string $projectRoot): string
    {
        return rtrim(str_replace('\\', '/', $projectRoot), '/') . '/tphp.lock';
    }

    /** 从已求解记录构造内存对象（不落盘；install 命令尾段用）。 */
    public static function fromPackages(string $projectRoot, array $packages): self
    {
        return new self(self::pathFor($projectRoot), self::sortedPackages($packages), '');
    }

    /** 读取锁文件；缺失返回 null；存在但非法返回 false（$err 带原因）。 */
    public static function load(string $projectRoot, ?self &$out = null, ?string &$err = null): bool|null
    {
        $path = self::pathFor($projectRoot);
        if (!is_file($path)) {
            return null;
        }
        $raw = file_get_contents($path);
        if ($raw === false) {
            $err = "[lock] cannot read lockfile: {$path}";
            return false;
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            $err = "[lock] lockfile is not valid JSON: {$path}";
            return false;
        }
        if (($data['version'] ?? null) !== self::SCHEMA_VERSION) {
            $err = "[lock] unsupported lockfile schema version: " . var_export($data['version'] ?? null, true)
                . " (expected " . self::SCHEMA_VERSION . ", re-run 'tphp pkg update')";
            return false;
        }
        $packages = $data['packages'] ?? [];
        if (!is_array($packages)) {
            $err = "[lock] lockfile field 'packages' must be an object: {$path}";
            return false;
        }
        foreach ($packages as $name => $rec) {
            if (!is_string($name) || !Manifest::validName($name) || !is_array($rec)) {
                $err = "[lock] lockfile package entry invalid: {$name}";
                return false;
            }
            foreach (['version', 'url', 'sha256'] as $k) {
                if (!is_string($rec[$k] ?? null) || $rec[$k] === '') {
                    $err = "[lock] lockfile package {$name} missing field '{$k}'";
                    return false;
                }
            }
            if (SemVer::parse($rec['version']) === null) {
                $err = "[lock] lockfile package {$name} has invalid version: {$rec['version']}";
                return false;
            }
            if (!preg_match('/^[0-9a-f]{64}$/', $rec['sha256'])) {
                $err = "[lock] lockfile package {$name} sha256 must be 64 hex chars";
                return false;
            }
            // build 镜像（RFC §11.5）：由 install 从已过 Manifest 严格校验的清单
            // 写入；此处轻校验防手改锁引入畸形结构（源列表形状在 CxxBuild 再验）
            if (isset($rec['build'])) {
                $b = $rec['build'];
                $bad = !is_array($b) || array_is_list($b)
                    || !is_array($b['cxx'] ?? null) || $b['cxx'] === [] || !array_is_list($b['cxx'])
                    || !self::listOfStrings($b['cxx'])
                    || !is_array($b['include'] ?? null) || !array_is_list($b['include'])
                    || !self::listOfStrings($b['include'])
                    || !is_array($b['cxxflags'] ?? null) || !array_is_list($b['cxxflags'])
                    || !self::listOfStrings($b['cxxflags'])
                    || ((($b['archive'] ?? null) !== null) && !is_string($b['archive']));
                if ($bad) {
                    $err = "[lock] lockfile package {$name} has an invalid build mirror";
                    return false;
                }
            }
            // source（v2，packages-v2-rfc §6.4）：kind 决定安装路径（git 归档需剥顶层目录）
            if (isset($rec['source'])) {
                $src = $rec['source'];
                if (!is_array($src) || !is_string($src['kind'] ?? null)
                    || !in_array($src['kind'], ['git-archive', 'git-clone', 'registry'], true)) {
                    $err = "[lock] lockfile package {$name} has an invalid source marker";
                    return false;
                }
            }
        }
        $out = new self($path, $packages, $raw);
        return true;
    }

    /** 列表全部为非空字符串（build 镜像校验用）。 */
    private static function listOfStrings(array $v): bool
    {
        foreach ($v as $item) {
            if (!is_string($item) || $item === '') {
                return false;
            }
        }
        return true;
    }

    /** 与清单一致性：require 的每项都在锁中且版本满足约束。返回错误消息或 null。 */
    public function checkConsistent(Manifest $manifest): ?string
    {
        foreach ($manifest->require as $dep => $con) {
            $rec = $this->packages[$dep] ?? null;
            if ($rec === null) {
                return "[lock] dependency {$dep} is listed in tphp.json but missing from tphp.lock"
                    . " (run 'tphp pkg install')";
            }
            if (!SemVer::satisfies($rec['version'], $con)) {
                return "[lock] locked version {$dep}@{$rec['version']} does not satisfy"
                    . " tphp.json constraint '{$con}' (run 'tphp pkg update')";
            }
        }
        return null;
    }

    /** 编译期 engines 校验（RFC §7 三处落地之三）：逐包比对当前编译器版本。 */
    public function checkEngines(string $currentVersion): ?string
    {
        foreach ($this->packages as $name => $rec) {
            $eng = $rec['engines']['tphp'] ?? null;
            if (!is_string($eng) || $eng === '') {
                continue;
            }
            if (!SemVer::satisfies($currentVersion, $eng)) {
                return "[engines] package {$name}@{$rec['version']} requires tphp {$eng},"
                    . " but current compiler is {$currentVersion} - upgrade tphp or adjust the dependency";
            }
        }
        return null;
    }

    /** 原子写锁文件。 */
    public static function write(string $projectRoot, array $packages, ?string &$err = null): bool
    {
        // TPHP_VERSION 由 main.php 定义；独立加载（测试/复用）时兜底，避免常量未定义报错
        $toolVersion = defined('TPHP_VERSION') ? TPHP_VERSION : '0.0.0-dev';
        $data = [
            'version' => self::SCHEMA_VERSION,
            'packages' => self::sortedPackages($packages),
            'tphp' => $toolVersion,
        ];
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            $err = '[lock] cannot encode lockfile';
            return false;
        }
        return Manifest::atomicPut(self::pathFor($projectRoot), $json . "\n", $err);
    }

    /** 按 ksort 排序输出（可复现）。 */
    public static function sortedPackages(array $packages): array
    {
        $out = [];
        foreach ($packages as $name => $rec) {
            $entry = [];
            foreach (['version', 'url', 'sha256', 'size', 'source', 'engines', 'require', 'scripts', 'build'] as $k) {
                if (isset($rec[$k]) && $rec[$k] !== '' && $rec[$k] !== []) {
                    $entry[$k] = $rec[$k];
                }
            }
            ksort($entry);
            $out[$name] = $entry;
        }
        ksort($out);
        return $out;
    }
}
