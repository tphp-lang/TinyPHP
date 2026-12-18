<?php

declare(strict_types=1);

namespace Tphp\Pkg;

/**
 * 语义化版本解析、比较与约束匹配（RFC §6，v1 子集）。
 *
 * 版本：`MAJOR.MINOR.PATCH[-pre]`（预发布可选，`-` 后为点分标识符）。
 * 约束（RFC §6.2）：空格 = AND、`||` = OR；运算子 `^`（同左非零段）
 * `~`（同 MAJOR.MINOR）`=`（精确）`>=`/`>`/`<=`/`<`；通配 `1.x` / `1.2.x` / `*`。
 * 预发布版本只被显式包含预发布的约束选中（含精确匹配），其余约束一律跳过。
 */
final class SemVer
{
    /**
     * 解析版本串为可比结构；非法返回 null。
     * @return array{major:int, minor:int, patch:int, pre:string}|null
     */
    public static function parse(string $s): ?array
    {
        $s = trim($s);
        if ($s === '' || strlen($s) > 64) {
            return null;
        }
        $pre = '';
        if (str_contains($s, '-')) {
            [$core, $pre] = explode('-', $s, 2);
            if ($core === '' || $pre === '' || !preg_match('/^[0-9A-Za-z.-]+$/', $pre)) {
                return null;
            }
        } else {
            $core = $s;
        }
        $parts = explode('.', $core);
        if (count($parts) !== 3) {
            return null;
        }
        foreach ($parts as $p) {
            if (!preg_match('/^\d+$/', $p) || strlen($p) > 9) {
                return null;
            }
        }
        return [
            'major' => (int)$parts[0],
            'minor' => (int)$parts[1],
            'patch' => (int)$parts[2],
            'pre' => $pre,
        ];
    }

    /** 规范化输出（去前导零，无则原样）。 */
    public static function normalize(string $s): ?string
    {
        $v = self::parse($s);
        if ($v === null) {
            return null;
        }
        $out = "{$v['major']}.{$v['minor']}.{$v['patch']}";
        return $v['pre'] === '' ? $out : $out . '-' . $v['pre'];
    }

    /**
     * 比较两个版本（SemVer 优先级 + 预发布低于正式版，标识符按数字/字符串混合比较）。
     * 返回 -1 / 0 / 1；任一非法返回 null。
     */
    public static function compare(string $a, string $b): ?int
    {
        $va = self::parse($a);
        $vb = self::parse($b);
        if ($va === null || $vb === null) {
            return null;
        }
        foreach (['major', 'minor', 'patch'] as $k) {
            if ($va[$k] !== $vb[$k]) {
                return $va[$k] <=> $vb[$k];
            }
        }
        // 预发布段：正式版 > 预发布
        if ($va['pre'] === '' && $vb['pre'] === '') {
            return 0;
        }
        if ($va['pre'] === '') {
            return 1;
        }
        if ($vb['pre'] === '') {
            return -1;
        }
        $idsA = explode('.', $va['pre']);
        $idsB = explode('.', $vb['pre']);
        $n = max(count($idsA), count($idsB));
        for ($i = 0; $i < $n; $i++) {
            $x = $idsA[$i] ?? null;
            $y = $idsB[$i] ?? null;
            if ($x === $y) {
                continue;
            }
            if ($x === null) {
                return -1; // 前缀短的小（1.0.0-alpha < 1.0.0-alpha.1）
            }
            if ($y === null) {
                return 1;
            }
            $nx = is_numeric($x);
            $ny = is_numeric($y);
            if ($nx && $ny) {
                return (int)$x <=> (int)$y;
            }
            if ($nx !== $ny) {
                return $nx ? -1 : 1; // 数字标识符低于字符串标识符
            }
            return strcmp($x, $y);
        }
        return 0;
    }

    /**
     * 版本是否满足约束串（v1 子集语法，RFC §6.2）。
     * 空/`*` = 任意。约束项非法 = 整体不匹配（调用方校验阶段已报错，此处兜底）。
     */
    public static function satisfies(string $version, string $constraint): bool
    {
        $v = self::parse($version);
        if ($v === null) {
            return false;
        }
        foreach (explode('||', $constraint) as $orPart) {
            $and = self::matchAnd($version, trim($orPart));
            if ($and !== null && $and) {
                return true;
            }
            // null = 该 OR 分支含非法项；其余分支可能合法，继续
        }
        return false;
    }

    /** 单个 OR 分支（空格分隔的 AND 列表）的匹配结果；含非法项返回 null。 */
    private static function matchAnd(string $version, string $andPart): ?bool
    {
        $andPart = trim($andPart);
        if ($andPart === '' || $andPart === '*') {
            // 任意版本：预发布仍需显式（空约束不选中预发布）
            return !str_contains($version, '-');
        }
        $terms = preg_split('/\s+/', $andPart) ?: [];
        $hasPre = false;
        $result = true;
        foreach ($terms as $term) {
            $r = self::matchTerm($version, $term);
            if ($r === null) {
                return null;
            }
            if (str_contains($term, '-')) {
                $hasPre = true;
            }
            $result = $result && $r;
        }
        // 预发布版本只被显式含预发布的 AND 项选中
        if (str_contains($version, '-') && !$hasPre) {
            return false;
        }
        return $result;
    }

    /**
     * 单个约束项匹配。非法返回 null。
     * 支持：`^x.y.z`、`~x.y.z`、`=x.y.z`、`>=`/`>`/`<=`/`<`、通配 `1.x`/`1.2.x`、精确裸版本。
     */
    private static function matchTerm(string $version, string $term): ?bool
    {
        if ($term === '' || $term === '*') {
            return !str_contains($version, '-');
        }
        // 两段式规范化（npm/Composer 语义）：^a.b ≡ ^a.b.0（caret 只看首个非零段）、
        // ~a.b ≡ ~a.b.0、范围运算子补 .0 边界、=a.b 精确 a.b.0、裸 a.b ≡ a.b.x 通配
        if (preg_match('/^(>=|<=|!=|\^|~|=|>|<)?(\d+)\.(\d+)$/', $term, $mm) === 1) {
            $op = $mm[1] ?? '';
            if ($op === '') {
                return self::matchTerm($version, $mm[2] . '.' . $mm[3] . '.x');
            }
            if ($op === '=') {
                return self::matchTerm($version, '=' . $mm[2] . '.' . $mm[3] . '.0');
            }
            return self::matchTerm($version, $op . $mm[2] . '.' . $mm[3] . '.0');
        }
        // 单段式规范化：>=2 ≡ >=2.0.0、<2 ≡ <2.0.0、~2 ≡ ~2.0.0；裸 2 ≡ 2.x.x
        if (preg_match('/^(>=|<=|!=|\^|~|=|>|<)?(\d+)$/', $term, $mm) === 1) {
            $op = $mm[1] ?? '';
            if ($op === '' || $op === '=') {
                return self::matchTerm($version, ($op === '=' ? '=' : '') . $mm[2] . '.x.x');
            }
            return self::matchTerm($version, $op . $mm[2] . '.0.0');
        }
        // 通配：1.x / 1.2.x / 1.2.* / 1.*
        if (preg_match('/^(\d+)\.(\d+|\*|x)\.(\d+|\*|x)$/', $term, $m) === 1
            || preg_match('/^(\d+)\.(\*|x)$/', $term, $m) === 1) {
            $maj = (int)$m[1];
            $v = self::parse($version);
            if ($v === null) {
                return false;
            }
            if ($v['major'] !== $maj) {
                return false;
            }
            if (($m[2] ?? 'x') === '*' || ($m[2] ?? 'x') === 'x') {
                return !str_contains($version, '-');
            }
            if ((int)$m[2] !== $v['minor']) {
                return false;
            }
            if (!isset($m[3]) || $m[3] === '*' || $m[3] === 'x') {
                return !str_contains($version, '-');
            }
            return (int)$m[3] === $v['patch'] && !str_contains($version, '-');
        }
        // 运算子前缀（长优先）
        foreach (['>=', '<=', '!=', '^', '~', '=', '>', '<'] as $op) {
            if (str_starts_with($term, $op)) {
                $ver = substr($term, strlen($op));
                if ($ver === '') {
                    return null;
                }
                $v = self::parse($version);
                $c = self::parse($ver);
                if ($v === null || $c === null) {
                    return null;
                }
                return match ($op) {
                    '>=' => self::cmp($v, $c) >= 0,
                    '>' => self::cmp($v, $c) > 0,
                    '<=' => self::cmp($v, $c) <= 0,
                    '<' => self::cmp($v, $c) < 0,
                    '!=' => self::cmp($v, $c) !== 0,
                    '=' => self::cmp($v, $c) === 0,
                    '^' => self::matchCaret($v, $c),
                    '~' => self::matchTilde($v, $c),
                    default => null,
                };
            }
        }
        // 裸版本 = 精确
        $v = self::parse($version);
        $c = self::parse($term);
        if ($v === null || $c === null) {
            return null;
        }
        return self::cmp($v, $c) === 0;
    }

    /** `^`：同最左非零段（0.2.3 → <0.3.0；0.0.3 → =0.0.3）。 */
    private static function matchCaret(array $v, array $c): bool
    {
        if ($c['major'] > 0) {
            return $v['major'] === $c['major'] && self::cmp($v, $c) >= 0;
        }
        if ($c['minor'] > 0) {
            return $v['major'] === 0 && $v['minor'] === $c['minor'] && self::cmp($v, $c) >= 0;
        }
        return $v['major'] === 0 && $v['minor'] === 0 && $v['patch'] === $c['patch']
            && self::cmp($v, $c) >= 0;
    }

    /** `~`：同 MAJOR.MINOR（~1.2.3 → >=1.2.3 <1.3.0）。 */
    private static function matchTilde(array $v, array $c): bool
    {
        return $v['major'] === $c['major'] && $v['minor'] === $c['minor'] && self::cmp($v, $c) >= 0;
    }

    /** 已解析结构比较。 */
    private static function cmp(array $a, array $b): int
    {
        foreach (['major', 'minor', 'patch'] as $k) {
            if ($a[$k] !== $b[$k]) {
                return $a[$k] <=> $b[$k];
            }
        }
        if ($a['pre'] === '' && $b['pre'] === '') {
            return 0;
        }
        if ($a['pre'] === '') {
            return 1;
        }
        if ($b['pre'] === '') {
            return -1;
        }
        return strcmp($a['pre'], $b['pre']) === 0 ? 0 : (self::preCmp($a['pre'], $b['pre']) < 0 ? -1 : 1);
    }

    /** 预发布标识符比较（数字 < 字符串；数字按数值；前缀短者小）。 */
    private static function preCmp(string $a, string $b): int
    {
        $idsA = explode('.', $a);
        $idsB = explode('.', $b);
        $n = max(count($idsA), count($idsB));
        for ($i = 0; $i < $n; $i++) {
            $x = $idsA[$i] ?? null;
            $y = $idsB[$i] ?? null;
            if ($x === $y) {
                continue;
            }
            if ($x === null) {
                return -1;
            }
            if ($y === null) {
                return 1;
            }
            $nx = is_numeric($x);
            $ny = is_numeric($y);
            if ($nx && $ny) {
                return (int)$x <=> (int)$y;
            }
            if ($nx !== $ny) {
                return $nx ? -1 : 1;
            }
            return strcmp($x, $y);
        }
        return 0;
    }
}
