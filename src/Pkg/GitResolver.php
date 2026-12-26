<?php

declare(strict_types=1);

namespace Tphp\Pkg;

/**
 * git 源依赖解析（doc/ops/packages.md）。
 *
 * 与 v1 Resolver 的差别：
 *   - 无版本求解——每条依赖的 version 是精确值，同名包出现不同版本即冲突报错
 *     （RFC §8：冲突即报错，由人改清单）；
 *   - 传递依赖靠包清单自带的 url（无中心索引也能解析）；
 *   - 不带 url 的传递依赖 = registry 管道，单独返回给调用方走 v1 Resolver。
 */
final class GitResolver
{
    /**
     * @param array<string,string> $rootSources name → git spec（url[:ref]）
     * @param array<string,string> $rootRequire name → 精确 version（仅用于冲突诊断）
     * @param bool $withGit 宿主没有归档适配器时允许 git 兜底（RFC §6.6，--with-git）
     * @return array{git:array<string,array<string,mixed>>, registry:array<string,string>}|null
     *         git = name → 锁记录；registry = name → 约束（无 url 的依赖，交给 v1）
     */
    public static function resolve(
        array $rootSources,
        array $rootRequire,
        ?string &$err = null,
        bool $verbose = false,
        bool $withGit = false,
    ): ?array {
        $queue = $rootSources;       // name → spec
        $wanted = $rootRequire;      // name → 期望版本（冲突诊断）
        $resolved = [];              // name → record
        $registry = [];              // name → 约束（无 url）
        $badPair = Manifest::prefixConflict(array_keys($rootSources));
        if ($badPair !== null) {
            $err = "[conflict] packages {$badPair[0]} and {$badPair[1]} cannot coexist"
                . " (a single-segment package name conflicts with its X/... subpackages)";
            return null;
        }

        while ($queue !== []) {
            $name = (string) array_key_first($queue);
            $spec = (string) $queue[$name];
            unset($queue[$name]);
            if (isset($resolved[$name])) {
                continue; // 已解析（同一 spec 的重复入队）
            }
            $info = GitSource::fetchRecord($spec, $err, $verbose, $withGit);
            if ($info === null) {
                return null;
            }
            if ($info['name'] !== $name) {
                $err = "[git] manifest name mismatch: url {$spec} declares '{$info['name']}'"
                    . " but is required as '{$name}'";
                return null;
            }
            // 单版本约束（RFC §8）：同名不同版本 → 冲突即报错
            $want = $wanted[$name] ?? null;
            if ($want !== null && $want !== '' && $want !== $info['version']
                && !SemVer::satisfies($info['version'], $want)) {
                $err = "[git] version conflict for {$name}: required {$want}"
                    . " but {$spec} provides {$info['version']} (single version per package;"
                    . " pin versions to match)";
                return null;
            }
            $resolved[$name] = $info['record'];
            $wanted[$name] = $info['version'];
            // 传递依赖：带 url → 继续 git 队列；不带 → registry 管道
            foreach ($info['require'] as $dep => $constraint) {
                if (!isset($info['sources'][$dep])) {
                    $registry[$dep] = $constraint;
                    continue;
                }
                $spec = $info['sources'][$dep];
                if (isset($resolved[$dep])) {
                    // 已解析版本 vs 本包要求（RFC §8：同名全局单版本，冲突即报错）
                    if ($constraint !== '' && $resolved[$dep]['version'] !== $constraint
                        && !SemVer::satisfies($resolved[$dep]['version'], $constraint)) {
                        $err = "[git] version conflict for {$dep}: {$name} requires {$constraint}"
                            . " but {$dep}@{$resolved[$dep]['version']} is already resolved"
                            . " (single version per package; pin versions to match)";
                        return null;
                    }
                    continue;
                }
                if (isset($queue[$dep])) {
                    // 同一 name 从两个不同 url 引入 → 撞名（fork），报错
                    $a = GitUrl::parse($queue[$dep]);
                    $b = GitUrl::parse($spec);
                    if ($a !== null && $b !== null
                        && GitUrl::canonicalUrl($a) !== GitUrl::canonicalUrl($b)) {
                        $err = "[git] {$dep} is required from two different urls:"
                            . " {$queue[$dep]} and {$spec} (same name from a different url requires a rename)";
                        return null;
                    }
                    continue;
                }
                $queue[$dep] = $spec;
                $wanted[$dep] = $constraint;
            }
        }
        $badPair = Manifest::prefixConflict(array_keys($resolved));
        if ($badPair !== null) {
            $err = "[conflict] packages {$badPair[0]} and {$badPair[1]} cannot coexist"
                . " (a single-segment package name conflicts with its X/... subpackages)";
            return null;
        }
        return ['git' => $resolved, 'registry' => $registry];
    }
}
