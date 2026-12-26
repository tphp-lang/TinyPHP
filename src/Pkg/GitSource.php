<?php

declare(strict_types=1);

namespace Tphp\Pkg;

/**
 * git 源取包（doc/ops/packages.md，v2 阶段 1）。
 *
 * 主路径零 git 依赖：按平台归档端点下载源码 zip（宿主无需安装 git）。
 * 流程 = 解析 url → 归档 URL → 下载（http(s) 或 file:// fixture）→ 读归档内
 * 包根 tphp.json → 产出与 v1 锁记录兼容的记录（Installer 可直接安装）。
 */
final class GitSource
{
    /** 包根 tphp.json 体积上限（2 MiB）：读取归档内清单时流式限量，防压缩炸弹 OOM。 */
    private const MAX_MANIFEST_BYTES = 2 * 1024 * 1024;

    /**
     * 取一个 git 依赖的包元数据与锁记录。
     *
     * @param string $spec `<url>[:ref]`（RFC §6.2；ref 缺省 = 平台默认分支）
     * @return array{name:string, version:string, spec:string, record:array<string,mixed>,
     *               require:array<string,string>, sources:array<string,string>}|null
     */
    public static function fetchRecord(string $spec, ?string &$err = null, bool $verbose = false, bool $withGit = false): ?array
    {
        $g = GitUrl::parse($spec);
        if ($g === null) {
            $err = "[git] invalid package url: {$spec} (expect https://host/owner/repo[:ref] or git@host:owner/repo)";
            return null;
        }
        $archive = GitUrl::archiveUrl($g, GitUrl::platformOverride());
        if ($archive === null) {
            // git 兜底（RFC §6.6，阶段 3）：仅显式 --with-git 且无平台适配器时启用；
            // 主路径永远不需要 git。
            if ($withGit) {
                return self::gitCloneRecord($g, $err, $verbose);
            }
            $err = "[git] unsupported git host: {$g['host']} (register it via TPHP_PKG_PLATFORMS"
                . " host->archive-template, use a supported platform, or pass --with-git)";
            return null;
        }
        // 归档获取：file://（离线 fixture/自建）直读；其余走 Registry 绝对 URL 下载器
        $raw = null;
        if (str_starts_with($archive, 'file://')) {
            $p = substr($archive, 7);
            if (preg_match('#^/([A-Za-z]):(/.*)$#', $p, $m) === 1) {
                $p = $m[1] . ':' . $m[2];
            }
            $p = str_replace('\\', '/', $p);
            if (!is_file($p)) {
                $err = "[git] archive not found: {$p}";
                return null;
            }
            $size = @filesize($p);
            if ($size !== false && $size > Installer::MAX_ARCHIVE_BYTES) {
                $err = "[git] archive exceeds size limit: {$p}";
                return null;
            }
            $raw = file_get_contents($p);
            if ($raw === false) {
                $err = "[git] cannot read archive: {$p}";
                return null;
            }
        } else {
            $fetcher = Registry::fetcher($verbose);
            $raw = $fetcher->fetchDist($archive, $err);
            if ($raw === null) {
                return null;
            }
        }
        if (strlen($raw) > Installer::MAX_ARCHIVE_BYTES) {
            $err = "[git] archive exceeds size limit: {$archive}";
            return null;
        }
        $sha = hash('sha256', $raw);
        $tmp = sys_get_temp_dir() . '/tphp-git-' . getmypid() . '-' . bin2hex(random_bytes(4)) . '.zip';
        if (file_put_contents($tmp, $raw, LOCK_EX) === false) {
            $err = "[git] cannot persist archive to temp file: {$tmp}";
            return null;
        }
        try {
            $manifestRaw = self::readTopManifest($tmp, $err);
            if ($manifestRaw === null) {
                return null;
            }
            // 复用 Manifest::load 做完整校验（写临时文件）
            $mf = sys_get_temp_dir() . '/tphp-git-manifest-' . getmypid() . '-' . bin2hex(random_bytes(4)) . '.json';
            file_put_contents($mf, $manifestRaw);
            $m = null;
            $e2 = null;
            $ok = Manifest::load($mf, $m, $e2);
            @unlink($mf);
            if (!$ok || $m === null) {
                $err = "[git] package manifest invalid: {$e2}";
                return null;
            }
            // RFC §5.2：git 源包名必须是 PascalCase（包名即命名空间根，零变换）
            if (preg_match(Manifest::NAME_V2_RE, $m->name) !== 1) {
                $err = "[git] git-sourced package name must be PascalCase 'Name' or 'Vendor/Name'"
                    . " (doc/ops/packages.md): {$m->name}";
                return null;
            }
            if ($m->version === null) {
                $err = "[git] git-sourced package must declare 'version' in tphp.json: {$m->name}";
                return null;
            }
            $record = [
                'version' => $m->version,
                'url' => $archive,
                'sha256' => $sha,
                'size' => strlen($raw),
                'source' => [
                    'kind' => 'git-archive',
                    'url' => GitUrl::canonicalUrl($g),
                    'ref' => $g['ref'],
                ],
                'namespaces' => [],
                'require' => $m->require,
            ];
            if ($m->engines !== []) {
                $record['engines'] = $m->engines;
            }
            // 解析阶段已下载并校验的归档直接入内容寻址缓存：随后的 install 不再重复下载，
            // 也避免两次请求上游内容变化导致 add 中途 sha256 mismatch。
            $ce = null;
            $cache = Cache::open($ce);
            if ($cache !== null) {
                $cache->put($tmp, $sha); // 缓存非关键路径，失败忽略
            }
            return [
                'name' => $m->name,
                'version' => $m->version,
                'spec' => $spec,
                'record' => $record,
                'require' => $m->require,
                'sources' => $m->sources,
            ];
        } finally {
            @unlink($tmp);
        }
    }

    /**
     * git 兜底（RFC §6.6，阶段 3）：宿主 `git` 克隆 → 打 zip → 内容寻址缓存 →
     * 锁记录（source.kind=git-clone，url 指向缓存内归档）。仅 `--with-git` 显式启用，
     * 主路径（平台归档 HTTP）永不依赖 git。
     *
     * 可复现性：锁仍以归档 sha256 为真相；克隆产物按内容寻址入缓存，安装时从缓存
     * 直读（无需 git）。缓存被清理后需重新 `pkg update --with-git` 取回归档。
     */
    private static function gitCloneRecord(array $g, ?string &$err, bool $verbose): ?array
    {
        $url = GitUrl::canonicalUrl($g);
        $ref = $g['ref'];
        $probe = [];
        $probeCode = 0;
        @exec('git --version 2>&1', $probe, $probeCode);
        if ($probeCode !== 0) {
            $err = "[git] host {$g['host']} has no archive adapter and git is not installed"
                . " (install git to use --with-git, or use a supported platform url)";
            return null;
        }
        $tmp = sys_get_temp_dir() . '/tphp-git-clone-' . getmypid() . '-' . bin2hex(random_bytes(4));
        if (!@mkdir($tmp, 0777, true)) {
            $err = "[fs] cannot create clone directory: {$tmp}";
            return null;
        }
        try {
            // init + fetch <ref> 对 branch/tag/sha 一致有效（--depth 1 浅取）
            if (!self::gitRun(['init', '--quiet', $tmp], $verbose, $err)) {
                return null;
            }
            if (!self::gitRun(['-C', $tmp, 'remote', 'add', 'origin', $url], $verbose, $err)) {
                return null;
            }
            if (!self::gitRun(['-C', $tmp, 'fetch', '--quiet', '--depth', '1', 'origin', $ref], $verbose, $err)) {
                $err = "[git] cannot fetch ref '{$ref}' from {$url}: {$err}";
                return null;
            }
            if (!self::gitRun(['-C', $tmp, 'checkout', '--quiet', '--detach', 'FETCH_HEAD'], $verbose, $err)) {
                return null;
            }
            $m = null;
            $e2 = null;
            if (!Manifest::load($tmp . '/tphp.json', $m, $e2)) {
                $err = "[git] cloned repository must contain tphp.json at its root: {$e2}";
                return null;
            }
            if (preg_match(Manifest::NAME_V2_RE, $m->name) !== 1) {
                $err = "[git] git-sourced package name must be PascalCase 'Name' or 'Vendor/Name'"
                    . " (doc/ops/packages.md): {$m->name}";
                return null;
            }
            if ($m->version === null) {
                $err = "[git] git-sourced package must declare 'version' in tphp.json: {$m->name}";
                return null;
            }
            // 克隆树 → zip（排除 .git/），与归档管道同一安全底座
            $files = [];
            $total = 0;
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($tmp, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::LEAVES_ONLY,
            );
            foreach ($it as $f) {
                if (!$f->isFile()) {
                    continue;
                }
                $rel = str_replace('\\', '/', substr((string)$f->getPathname(), strlen($tmp) + 1));
                if ($rel === '.git' || str_starts_with($rel, '.git/')) {
                    continue;
                }
                if ($f->getSize() > Installer::MAX_ENTRY_BYTES) {
                    $err = "[git] cloned file exceeds per-entry size limit: {$rel}";
                    return null;
                }
                $files[$rel] = (string)file_get_contents((string)$f->getPathname());
                $total += strlen($files[$rel]);
                if ($total > Installer::MAX_ARCHIVE_BYTES) {
                    $err = '[git] cloned repository exceeds archive size limit';
                    return null;
                }
            }
            $cache = Cache::open($ce);
            if ($cache === null) {
                $err = $ce ?? '[fs] package cache unavailable for --with-git';
                return null;
            }
            $zipTmp = $tmp . '.zip';
            $e3 = null;
            if (!ZipWriter::write($zipTmp, $files, $e3)) {
                $err = $e3 ?? '[git] cannot pack cloned repository';
                return null;
            }
            $sha = (string)hash_file('sha256', $zipTmp);
            $size = (int)filesize($zipTmp);
            $target = $cache->archivePath($sha);
            if (!@rename($zipTmp, $target)) {
                if (!@copy($zipTmp, $target)) {
                    $err = "[fs] cannot store cloned archive in cache: {$target}";
                    return null;
                }
                @unlink($zipTmp);
            }
            $archiveUrl = preg_match('#^[A-Za-z]:/#', $target) === 1
                ? 'file:///' . $target
                : 'file://' . $target;
            $record = [
                'version' => $m->version,
                'url' => $archiveUrl,
                'sha256' => $sha,
                'size' => $size,
                'source' => [
                    'kind' => 'git-clone',
                    'url' => $url,
                    'ref' => $ref,
                ],
                'namespaces' => [],
                'require' => $m->require,
            ];
            if ($m->engines !== []) {
                $record['engines'] = $m->engines;
            }
            return [
                'name' => $m->name,
                'version' => $m->version,
                'spec' => $url . ($ref !== GitUrl::DEFAULT_REF ? ':' . $ref : ''),
                'record' => $record,
                'require' => $m->require,
                'sources' => $m->sources,
            ];
        } finally {
            Installer::rmDirAll($tmp);
        }
    }

    /** 执行 git 命令（参数数组 + escapeshellarg，无 shell 拼接注入面）。 */
    private static function gitRun(array $args, bool $verbose, ?string &$err): bool
    {
        $cmd = 'git';
        foreach ($args as $a) {
            $cmd .= ' ' . escapeshellarg($a);
        }
        if ($verbose) {
            fwrite(STDERR, "tphp pkg: exec {$cmd}\n");
        }
        $out = [];
        $code = 0;
        @exec($cmd . ' 2>&1', $out, $code);
        if ($code !== 0) {
            $err = "[git] git command failed: {$cmd}\n  " . implode("\n  ", array_slice($out, -4));
            return false;
        }
        return true;
    }

    /**
     * 从归档中读包根 tphp.json 原文。
     * git 平台归档有单一顶层目录（`repo-sha/` 或 `repo-ref/`）——优先深度 2；
     * 兼容无顶层目录的深度 1（自建 zip 便于验证）。两条深度都有时取深度 1。
     * 读取前校验条目数/声明大小并流式限量，避免伪造 zip 在安装预检前耗爆内存。
     */
    private static function readTopManifest(string $zipPath, ?string &$err): ?string
    {
        $depth1 = null;
        $depth2 = null;
        if (class_exists('ZipArchive')) {
            $zip = new \ZipArchive();
            $code = $zip->open($zipPath, \ZipArchive::RDONLY);
            if ($code !== true) {
                $err = "[git] cannot open archive (ZipArchive code {$code}): {$zipPath}";
                return null;
            }
            try {
                if ($zip->numFiles > Installer::MAX_ENTRIES) {
                    $err = '[git] archive exceeds ' . Installer::MAX_ENTRIES . ' entry limit';
                    return null;
                }
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $rawName = $zip->getNameIndex($i);
                    if (!is_string($rawName)) {
                        continue;
                    }
                    $n = str_replace('\\', '/', $rawName);
                    $isRoot = $n === 'tphp.json';
                    $isDepth2 = preg_match('#^[^/]+/tphp\.json$#', $n) === 1;
                    if (!$isRoot && !$isDepth2) {
                        continue;
                    }
                    if ($isRoot || $depth2 === null) {
                        $stat = $zip->statIndex($i);
                        $declared = is_array($stat) ? (int)$stat['size'] : -1;
                        if ($declared < 0 || $declared > self::MAX_MANIFEST_BYTES) {
                            $err = "[git] package manifest exceeds " . self::MAX_MANIFEST_BYTES . ' bytes limit';
                            return null;
                        }
                        $content = self::readZipEntryLimited($zip, $rawName, self::MAX_MANIFEST_BYTES, $err);
                        if ($content === null) {
                            return null;
                        }
                        if ($isRoot) {
                            $depth1 = $content;
                        } else {
                            $depth2 = $content;
                        }
                    }
                }
            } finally {
                $zip->close();
            }
        } elseif (class_exists('PharData')) {
            try {
                $phar = new \PharData($zipPath);
                $it = new \RecursiveIteratorIterator($phar, \RecursiveIteratorIterator::LEAVES_ONLY);
                $count = 0;
                foreach ($it as $file) {
                    if (!$file instanceof \PharFileInfo || $file->isDir()) {
                        continue;
                    }
                    if (++$count > Installer::MAX_ENTRIES) {
                        $err = '[git] archive exceeds ' . Installer::MAX_ENTRIES . ' entry limit';
                        return null;
                    }
                    $rel = str_replace('\\', '/', $it->getSubPathName());
                    $isRoot = $rel === 'tphp.json';
                    $isDepth2 = preg_match('#^[^/]+/tphp\.json$#', $rel) === 1;
                    if (!$isRoot && !$isDepth2) {
                        continue;
                    }
                    if ($isRoot || $depth2 === null) {
                        $size = $file->getSize();
                        if ($size > self::MAX_MANIFEST_BYTES) {
                            $err = "[git] package manifest exceeds " . self::MAX_MANIFEST_BYTES . ' bytes limit';
                            return null;
                        }
                        $content = $file->getContent();
                        if (strlen($content) > self::MAX_MANIFEST_BYTES) {
                            $err = "[git] package manifest exceeds " . self::MAX_MANIFEST_BYTES . ' bytes limit';
                            return null;
                        }
                        if ($isRoot) {
                            $depth1 = $content;
                        } else {
                            $depth2 = $content;
                        }
                    }
                }
            } catch (\Throwable $ex) {
                $err = "[git] cannot open archive (PharData): " . $ex->getMessage();
                return null;
            }
        } else {
            $err = '[git] neither ZipArchive nor PharData is available in this PHP build';
            return null;
        }
        $m = $depth1 ?? $depth2;
        if (!is_string($m)) {
            $err = '[git] archive root must contain tphp.json (package root = archive root or single top-level dir)';
            return null;
        }
        return $m;
    }

    /** 流式读取单个 zip 条目并限制总字节（声明大小可伪造，读侧再兜底）。 */
    private static function readZipEntryLimited(\ZipArchive $zip, string $rawName, int $limit, ?string &$err): ?string
    {
        $in = $zip->getStream($rawName);
        if ($in === false) {
            $err = "[git] cannot open archive entry: {$rawName}";
            return null;
        }
        $out = '';
        try {
            while (!feof($in)) {
                $chunk = fread($in, 65536);
                if ($chunk === false) {
                    $err = "[git] cannot read archive entry: {$rawName}";
                    return null;
                }
                if ($chunk === '') {
                    continue;
                }
                $out .= $chunk;
                if (strlen($out) > $limit) {
                    $err = "[git] package manifest exceeds {$limit} bytes limit";
                    return null;
                }
            }
        } finally {
            fclose($in);
        }
        return $out;
    }
}
