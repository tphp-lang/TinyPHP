<?php

declare(strict_types=1);

namespace Tphp\Pkg;

/**
 * git 源 URL 解析与平台归档端点生成（packages-v2-rfc.md §6，v2 阶段 1）。
 *
 * 零 git 依赖：主路径 = 各平台「按 ref 下载源码归档」的 HTTP 端点
 * （RFC §6.1），宿主无需安装 git。平台 URL 形态以实测 fixture 锁定
 * （RFC §13），本表是其代码化身。
 */
final class GitUrl
{
    /** ref 缺省 = 平台默认分支（锁记 HEAD，不锁分支名——RFC §6.4）。 */
    public const DEFAULT_REF = 'HEAD';

    /** 内置平台归档 URL 模板：%1$s=owner（可多段 group）、%2$s=repo、%3$s=ref。 */
    private const ARCHIVE = [
        'github' => 'https://github.com/%1$s/%2$s/archive/%3$s.zip',
        'gitee' => 'https://gitee.com/%1$s/%2$s/repository/archive/%3$s.zip',
        'gitlab' => 'https://%4$s/%1$s/%2$s/-/archive/%3$s/%2$s-%3$s.zip',
        'bitbucket' => 'https://bitbucket.org/%1$s/%2$s/get/%3$s.zip',
    ];

    /** 已知 git 平台 host → 平台键（host 小写匹配）。 */
    private const HOSTS = [
        'github.com' => 'github',
        'gitee.com' => 'gitee',
        'gitlab.com' => 'gitlab',
        'bitbucket.org' => 'bitbucket',
    ];

    /**
     * 解析依赖 spec `url[:ref]`（RFC §6.2）。
     *
     * @return array{platform:string, host:string, owner:string, repo:string, ref:string}|null
     *         null = 形态不合法（调用方给可读错误）
     */
    public static function parse(string $spec): ?array
    {
        $spec = trim($spec);
        if ($spec === '') {
            return null;
        }
        [$url, $ref] = self::splitRef($spec);

        // ssh 形态 git@host:owner/repo(.git) → https://host/owner/repo(.git)
        if (preg_match('/^git@([^:\/]+):(.+)$/', $url, $m) === 1) {
            $url = 'https://' . $m[1] . '/' . $m[2];
        }
        // 协议白名单：https 主、http 仅回环（RFC §6.2）
        if (preg_match('#^https?://#i', $url) !== 1) {
            return null;
        }
        $u = parse_url($url);
        if ($u === false || !isset($u['host'], $u['path'])) {
            return null;
        }
        $host = strtolower($u['host']);
        if (str_starts_with($url, 'http://')
            && !in_array($host, ['127.0.0.1', 'localhost', '[::1]'], true)) {
            return null; // 明文 http 仅回环
        }
        // 路径段：剥前导/尾随 /，剥 .git 后缀；最后一段 = repo，其余 = owner（GitLab 多段 group）
        $segs = array_values(array_filter(explode('/', trim($u['path'], '/')), static fn ($s) => $s !== ''));
        if (count($segs) < 2) {
            return null;
        }
        $repo = array_pop($segs);
        if (str_ends_with($repo, '.git')) {
            $repo = substr($repo, 0, -4);
        }
        if ($repo === '' || $segs === []) {
            return null;
        }
        $owner = implode('/', $segs);
        // 端口保留在 host 里（gitlab 自建可带端口）
        $hostPort = $host . (isset($u['port']) ? ':' . $u['port'] : '');

        $platform = self::HOSTS[$host] ?? null;
        if ($platform === null) {
            // 自建平台：按 host 形态猜 gitlab 系（多数自建 git 用 GitLab 归档形态），
            // 猜不中 = unknown（RFC §6.3：用户可在 pkg.json platforms 注册，v1 先报错引导）
            $platform = str_contains($host, 'gitlab') ? 'gitlab' : 'unknown';
        }
        return [
            'platform' => $platform,
            'host' => $hostPort,
            'owner' => $owner,
            'repo' => $repo,
            'ref' => $ref,
        ];
    }

    /**
     * 归档下载 URL（RFC §6.3）。
     *
     * $platforms：host → 自定义模板（`{owner}`/`{repo}`/`{ref}` 占位），
     * 来自环境变量 `TPHP_PKG_PLATFORMS`（测试/自建平台覆盖；RFC §6.3 用户可扩展）。
     * 模板可为 file://（离线 fixture）或 http(s)。
     *
     * @param array{platform:string, host:string, owner:string, repo:string, ref:string} $g
     * @param array<string,string> $platforms
     */
    public static function archiveUrl(array $g, array $platforms = []): ?string
    {
        $custom = $platforms[$g['host']] ?? null;
        if (is_string($custom) && $custom !== '') {
            return strtr($custom, [
                '{owner}' => $g['owner'],
                '{repo}' => $g['repo'],
                '{ref}' => rawurlencode($g['ref']),
            ]);
        }
        $tpl = self::ARCHIVE[$g['platform']] ?? null;
        if ($tpl === null) {
            return null;
        }
        return sprintf($tpl, $g['owner'], $g['repo'], rawurlencode($g['ref']), $g['host']);
    }

    /** 环境变量平台覆盖表（JSON host→模板；非法 JSON 视为空）。 */
    public static function platformOverride(): array
    {
        $raw = getenv('TPHP_PKG_PLATFORMS');
        if ($raw === false || $raw === '') {
            return [];
        }
        $d = json_decode($raw, true);
        if (!is_array($d)) {
            return [];
        }
        $out = [];
        foreach ($d as $host => $tpl) {
            if (is_string($host) && is_string($tpl) && $tpl !== '') {
                $out[strtolower($host)] = $tpl;
            }
        }
        return $out;
    }

    /** 规范化回写形态（清单 url 字段存这个：https + 无 .git + 无 ref）。 */
    public static function canonicalUrl(array $g): string
    {
        return 'https://' . $g['host'] . '/' . $g['owner'] . '/' . $g['repo'];
    }

    /**
     * 拆 `url[:ref]`。要点（RFC §6.2）：
     * - url 含 `:`（协议/端口）——只能按**最后一个** `:` 拆；
     * - 之后的段含 `/`（路径继续）→ 那是路径不是 ref；
     * - 纯数字段 → 端口（`host:8080/path`）不是 ref；
     * - ssh 形态 `git@host:path` 的 `:` 在 `@` 后——先让 regex整体处理，
     *   拆分对 `git@host:o/r:v1` 同样按最后 `:` 成立（v1 不含 `/`）。
     *
     * @return array{0:string,1:string} [url, ref]
     */
    private static function splitRef(string $spec): array
    {
        $pos = strrpos($spec, ':');
        if ($pos === false) {
            return [$spec, self::DEFAULT_REF];
        }
        $tail = substr($spec, $pos + 1);
        if ($tail === '' || str_contains($tail, '/') || preg_match('/^\d+$/', $tail) === 1) {
            return [$spec, self::DEFAULT_REF]; // 无 ref / 端口 / 路径继续
        }
        return [substr($spec, 0, $pos), $tail];
    }
}
