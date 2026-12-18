<?php

declare(strict_types=1);

namespace Tphp\Pkg;

/**
 * 依赖求解器（RFC §6.3）：单版本策略——整棵依赖树每包只允许一个版本。
 * 每包选「满足全部已积累约束的最高版本」，候选排除 yanked 与 engines 不满足项；
 * 冲突（无单一版本满足所有约束）显式报错并给出约束来源链，不做回溯
 * （单版本策略下回溯会掩盖约束矛盾，用户调整约束才是正解）。
 */
final class Resolver
{
    /**
     * 求解。返回 name → 锁记录草稿（version/url/sha256/size/engines/require）。
     * 失败返回 null（$err 带类别前缀）。
     *
     * @param array<string, string> $rootRequire 清单 require（name → 约束）
     * @param array<string, string> $pins 额外精确约束（name → "=x.y.z"，如 update
     *        时未点名包按锁内版本 pin 保持不动）
     */
    public static function resolve(array $rootRequire, Registry $reg, string $currentVersion, ?string &$err = null, array $pins = []): ?array
    {
        $chosen = [];       // name => version
        $records = [];      // name => 元数据记录（含 dist/require/engines）
        $constraints = [];  // name => list<{constraint, from}>
        foreach ($rootRequire as $name => $con) {
            $constraints[$name][] = ['constraint' => trim($con), 'from' => 'tphp.json'];
        }
        foreach ($pins as $name => $con) {
            if (!isset($constraints[$name])) {
                $constraints[$name] = [];
            }
            $constraints[$name][] = ['constraint' => trim($con), 'from' => 'tphp.lock (pinned)'];
        }
        $queue = array_values(array_unique(array_merge(array_keys($rootRequire), array_keys($pins))));

        while ($queue !== []) {
            $name = array_shift($queue);
            if (isset($chosen[$name])) {
                // 已选：新约束必须也被满足，否则冲突（单版本策略不回溯）
                foreach ($constraints[$name] as $c) {
                    if (!SemVer::satisfies($chosen[$name], $c['constraint'])) {
                        $err = self::conflictReport($name, $constraints[$name], $chosen[$name]);
                        return null;
                    }
                }
                continue;
            }
            $versions = $reg->fetchPackage($name, $err);
            if ($versions === null) {
                return null;
            }
            $pick = self::pick($name, $versions, $constraints[$name], $currentVersion, $err);
            if ($pick === null) {
                return null;
            }
            [$version, $rec] = $pick;
            $chosen[$name] = $version;
            $records[$name] = $rec;
            // 该版本的直接依赖入队/复验
            foreach ($rec['require'] ?? [] as $dep => $con) {
                if (!is_string($dep) || preg_match(Manifest::NAME_RE, $dep) !== 1 || !is_string($con)) {
                    $err = "[integrity] package {$name}@{$version} has an invalid require entry";
                    return null;
                }
                $constraints[$dep][] = ['constraint' => trim($con), 'from' => "{$name}@{$version}"];
                // 新约束给已选包也入队重验（冲突在此暴露）；未选包正常处理
                if (!in_array($dep, $queue, true)) {
                    $queue[] = $dep;
                }
            }
        }

        // 组装锁记录草稿
        $out = [];
        foreach ($records as $name => $rec) {
            $dist = $rec['dist'];
            $entry = [
                'version' => $chosen[$name],
                'url' => $dist['url'],
                'sha256' => $dist['shasum'],
                'size' => is_int($dist['size'] ?? null) ? $dist['size'] : null,
            ];
            if (isset($rec['engines']) && is_array($rec['engines']) && ($rec['engines']['tphp'] ?? null) !== null) {
                $entry['engines'] = ['tphp' => $rec['engines']['tphp']];
            }
            if (isset($rec['require']) && is_array($rec['require']) && $rec['require'] !== []) {
                $entry['require'] = $rec['require'];
            }
            if (!empty($rec['yanked'])) {
                $entry['yanked'] = true;
            }
            $out[$name] = $entry;
        }
        return $out;
    }

    /** 已选版本是否满足约束集（版本未定返回 true——选版时统一校验）。 */
    private static function satisfiesAll(?string $version, array $constraints): bool
    {
        if ($version === null) {
            return true;
        }
        foreach ($constraints as $c) {
            if (!SemVer::satisfies($version, $c['constraint'])) {
                return false;
            }
        }
        return true;
    }

    /**
     * 从候选中选最高：满足全部约束、未 yank、engines 满足当前编译器。
     * 无候选时给出带约束链的错误。
     *
     * @param list<array{constraint: string, from: string}> $constraints
     * @return array{string, array}|null
     */
    private static function pick(string $name, array $versions, array $constraints, string $currentVersion, ?string &$err): ?array
    {
        $candidates = [];
        foreach ($versions as $ver => $rec) {
            if (!empty($rec['yanked'])) {
                continue;
            }
            $ok = true;
            foreach ($constraints as $c) {
                if (!SemVer::satisfies($ver, $c['constraint'])) {
                    $ok = false;
                    break;
                }
            }
            if (!$ok) {
                continue;
            }
            $eng = $rec['engines']['tphp'] ?? null;
            if (is_string($eng) && $eng !== '' && !SemVer::satisfies($currentVersion, $eng)) {
                continue; // engines 预筛（RFC §6.3）
            }
            $candidates[$ver] = $rec;
        }
        if ($candidates === []) {
            $err = self::noCandidateReport($name, $versions, $constraints, $currentVersion);
            return null;
        }
        uksort($candidates, fn ($a, $b) => SemVer::compare($b, $a) ?? 0);
        foreach ($candidates as $ver => $rec) {
            return [$ver, $rec];
        }
        return null; // 不可达
    }

    private static function constraintLines(array $constraints): string
    {
        $lines = [];
        foreach ($constraints as $c) {
            $lines[] = "  - {$c['from']} requires {$c['constraint']}";
        }
        return implode("\n", $lines);
    }

    private static function noCandidateReport(string $name, array $versions, array $constraints, string $currentVersion): string
    {
        $avail = implode(', ', array_keys($versions));
        if ($avail === '') {
            $avail = '(none)';
        }
        return "[resolver] no version of {$name} satisfies all constraints:\n"
            . self::constraintLines($constraints)
            . "\n  available: {$avail}"
            . (count($constraints) === 1 && ($constraints[0]['constraint'] ?? '') === ''
                ? "\n  (only yanked or engines-incompatible versions exist - check 'engines' requirements)"
                : "\n  (single-version policy: adjust constraints to a common range)");
    }

    private static function conflictReport(string $name, array $constraints, string $chosen): string
    {
        return "[resolver] version conflict for {$name}: already picked {$chosen} but a new constraint\n"
            . self::constraintLines($constraints)
            . "\n  does not accept it (single-version policy: align the constraint ranges)";
    }
}
