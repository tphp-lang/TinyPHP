<?php

declare(strict_types=1);

namespace Tphp\Pkg;

/**
 * 安装器（RFC §10.2）：按锁逐包「缓存/下载 → sha 校验 → 解压 → 安全校验 →
 * 原子落位 vendor/<name>」，幂等（已装且 name/version/归档 sha256 匹配即跳过），并清理
 * vendor/ 中不再被锁引用的孤儿目录。安装期不执行包内任何代码/脚本——
 * scripts 是 v1.1 能力（RFC §13.2），v1 仅校验清单格式。
 *
 * 安全校验（RFC §12.2）：逐条目拒绝路径穿越/绝对路径/符号链接/二进制扩展名，
 * 归档大小与条目数设上限；归档根即包根（tphp.json 必须在 zip 顶层）。
 */
final class Installer
{
    public const MAX_ARCHIVE_BYTES = 64 * 1024 * 1024;
    public const MAX_ENTRIES = 10000;
    public const MAX_ENTRY_BYTES = 32 * 1024 * 1024;

    /** 落位后写入包根的安装标记（记录归档 sha256，供 kept 判定与同版本重打检出）。 */
    private const INSTALLED_MARKER = '.tphp-installed.json';

    /** 拒绝随包分发的可执行/库二进制扩展名（RFC §12.1，大小写不敏感）。 */
    private const BINARY_EXT = [
        '.exe', '.dll', '.so', '.dylib', '.a', '.lib', '.o', '.obj', '.com', '.sys', '.bin',
    ];

    private function __construct(
        private readonly string $projectRoot, // / 归一
        private readonly ?Cache $cache,
    ) {}

    public static function forProject(string $projectRoot, ?Cache $cache): self
    {
        return new self(rtrim(str_replace('\\', '/', $projectRoot), '/'), $cache);
    }

    private function vendorRoot(): string
    {
        return $this->projectRoot . '/vendor';
    }

    /**
     * 按锁安装。返回已处理包列表（name => 'installed'|'kept'）；失败返回 null。
     *
     * @param array<string, array<string, mixed>> $packages 锁 packages
     * @return array<string, string>|null
     */
    public function installPackages(array $packages, Registry $reg, ?string &$err = null): ?array
    {
        $badPair = Manifest::prefixConflict(array_keys($packages));
        if ($badPair !== null) {
            $err = "[conflict] packages {$badPair[0]} and {$badPair[1]} cannot coexist"
                . " (a single-segment package name conflicts with its X/... subpackages)";
            return null;
        }
        // 先清理不在新锁内的孤儿包（含单段/两段形态），再落位——避免旧单段包目录
        // 与新的 X/... 子包目录互相嵌套污染。
        $this->cleanOrphans(array_keys($packages));
        $status = [];
        foreach ($packages as $name => $rec) {
            $version = $rec['version'];
            $vendorPath = $this->vendorRoot() . '/' . $name;
            // 幂等：已装且包根清单 name/version、安装标记 sha256 与锁一致 → 跳过。
            // 标记缺失（旧版安装）或 sha 变化（同版本重打 ref）都重新落位。
            if ($this->installedMatches($vendorPath, $name, $version, (string)$rec['sha256'])) {
                $status[$name] = 'kept';
                continue;
            }
            $tmpDir = $this->obtainAndExtract($name, $rec, $reg, $err);
            if ($tmpDir === null) {
                return null;
            }
            // 命名空间冲突预检（新包 vs 已装包 + 安装库保留名）
            if (!$this->checkNsConflicts($tmpDir, $name, $err)) {
                self::rmDirAll($tmpDir);
                return null;
            }
            if (!$this->placePackage($tmpDir, $vendorPath, $err)) {
                self::rmDirAll($tmpDir);
                return null;
            }
            $marker = json_encode([
                'name' => $name,
                'version' => $version,
                'sha256' => $rec['sha256'],
            ], JSON_UNESCAPED_SLASHES) . "\n";
            if (!Manifest::atomicPut($vendorPath . '/' . self::INSTALLED_MARKER, $marker, $err)) {
                return null;
            }
            $status[$name] = 'installed';
        }
        // 清理孤儿：vendor/<vendor>/<name> 形态含 tphp.json 但不在锁中 → 删除（工具独占）
        $this->cleanOrphans(array_keys($packages));
        return $status;
    }

    /** 已装包与锁记录一致（包根 tphp.json 的 name/version + 安装标记 sha256）。 */
    private function installedMatches(string $vendorPath, string $name, string $version, string $sha256): bool
    {
        $mPath = $vendorPath . '/tphp.json';
        if (!is_file($mPath)) {
            return false;
        }
        $m = null;
        $e = null;
        if (!Manifest::load($mPath, $m, $e)) {
            return false;
        }
        if ($m->name !== $name || $m->version !== $version) {
            return false;
        }
        $markerRaw = @file_get_contents($vendorPath . '/' . self::INSTALLED_MARKER);
        if (!is_string($markerRaw)) {
            return false;
        }
        $marker = json_decode($markerRaw, true);
        return is_array($marker)
            && ($marker['name'] ?? null) === $name
            && ($marker['version'] ?? null) === $version
            && ($marker['sha256'] ?? null) === $sha256;
    }

    /**
     * 取归档（缓存 → file:// 下载）并解压校验到 vendor/.tphp-tmp-*。
     * @return string|null 临时目录（调用方负责落位或清理）
     */
    private function obtainAndExtract(string $name, array $rec, Registry $reg, ?string &$err): ?string
    {
        $sha = $rec['sha256'];
        $expectedSize = is_int($rec['size'] ?? null) ? $rec['size'] : null;
        $zipPath = null;
        $fromCache = false;
        $tmpFile = null; // 网络 dist 下载落盘的临时文件（解压成功后清理）
        if ($this->cache !== null && $this->cache->has($sha)) {
            $zipPath = $this->cache->archivePath($sha);
            $fromCache = true;
        }
        if ($zipPath === null) {
            // dist 获取：本地路径直读；http(s) URL 下载落临时文件（RFC §10.2）
            $local = $reg->resolveLocalDist($rec['url']);
            if ($local === null) {
                $raw = $reg->fetchDist($rec['url'], $err);
                if ($raw === null) {
                    return null;
                }
                if (strlen($raw) > self::MAX_ARCHIVE_BYTES) {
                    $err = "[integrity] archive exceeds " . self::MAX_ARCHIVE_BYTES . " bytes limit: {$rec['url']}";
                    return null;
                }
                if (hash('sha256', $raw) !== $sha) {
                    $err = "[integrity] sha256 mismatch for {$name}@{$rec['version']} (download)"
                        . " (registry says {$sha})";
                    return null;
                }
                if ($expectedSize !== null && strlen($raw) !== $expectedSize) {
                    $err = "[integrity] size mismatch for {$name}@{$rec['version']}: {$rec['url']}"
                        . " (expected {$expectedSize} bytes)";
                    return null;
                }
                $tmpFile = sys_get_temp_dir() . '/tphp-pkg-dl-' . getmypid() . '-' . substr($sha, 0, 16) . '.zip';
                if (file_put_contents($tmpFile, $raw, LOCK_EX) === false) {
                    $err = "[fs] cannot persist downloaded archive: {$tmpFile}";
                    return null;
                }
                $local = $tmpFile;
            }
            if (!is_file($local)) {
                $err = "[network] dist file not found: {$local}";
                return null;
            }
            if (filesize($local) > self::MAX_ARCHIVE_BYTES) {
                $err = "[integrity] archive exceeds " . self::MAX_ARCHIVE_BYTES . " bytes limit: {$local}";
                return null;
            }
            if (hash_file('sha256', $local) !== $sha) {
                $err = "[integrity] sha256 mismatch for {$name}@{$rec['version']}: {$local}"
                    . " (registry says {$sha})";
                return null;
            }
            if ($expectedSize !== null && filesize($local) !== $expectedSize) {
                $err = "[integrity] size mismatch for {$name}@{$rec['version']}: {$local}"
                    . " (expected {$expectedSize} bytes)";
                return null;
            }
            $zipPath = $local;
            if ($this->cache !== null) {
                $this->cache->put($local, $sha); // 非关键路径，失败忽略
            }
        }
        if (filesize($zipPath) > self::MAX_ARCHIVE_BYTES) {
            $err = "[integrity] cached archive exceeds size limit: {$zipPath}";
            return null;
        }
        if (hash_file('sha256', $zipPath) !== $sha) {
            // 缓存损坏：删掉以便下次重取
            if ($fromCache) {
                @unlink($zipPath);
            }
            $err = "[integrity] sha256 mismatch for cached archive: {$zipPath}";
            return null;
        }

        $tmpRoot = $this->vendorRoot();
        if (!is_dir($tmpRoot) && !@mkdir($tmpRoot, 0777, true) && !is_dir($tmpRoot)) {
            $err = "[fs] cannot create vendor directory: {$tmpRoot}";
            return null;
        }
        $tmpDir = $tmpRoot . '/.tphp-tmp-' . getmypid() . '-' . bin2hex(random_bytes(4));
        if (!@mkdir($tmpDir, 0777, true)) {
            $err = "[fs] cannot create temp directory: {$tmpDir}";
            return null;
        }
        $fail = function (string $msg) use (&$err, &$tmpDir, $tmpFile): ?string {
            $err = $msg;
            self::rmDirAll($tmpDir);
            if ($tmpFile !== null) {
                @unlink($tmpFile);
            }
            return null;
        };

        // 先验全部中央目录元数据（数量/名称/单条与总解压字节/重复路径/符号链接/根清单），
        // 通过后才写任何文件——杜绝先把整包解压进内存再查总大小导致的 zip bomb OOM。
        // git 平台归档有单一顶层目录（`repo-sha/`）——根清单在剥层后才校验（§6.4），
        // 故预检时放宽「归档根含 tphp.json」这一 v1 registry 布局要求。
        $gitArchive = ($rec['source']['kind'] ?? '') === 'git-archive';
        if (class_exists('ZipArchive')) {
            $okExtract = $this->extractZipArchive($zipPath, $tmpDir, $err, !$gitArchive);
        } elseif (class_exists('PharData')) {
            $okExtract = $this->extractPharData($zipPath, $tmpDir, $err, !$gitArchive);
        } else {
            $okExtract = false;
            $err = '[extract] neither ZipArchive nor PharData is available in this PHP build';
        }
        if (!$okExtract) {
            return $fail($err ?? '[extract] archive extraction failed');
        }
        if ($gitArchive && !is_file($tmpDir . '/tphp.json')) {
            // 归档自带单一顶层目录（`repo-sha/`）→ 剥层；根即包根（pack pack 产物）
            // 则无需剥层，直接按 v1 布局校验。
            $stripped = $this->stripSingleTopDir($tmpDir, $tmpRoot, $err);
            if ($stripped === null) {
                return $fail($err ?? '[extract] cannot strip archive top-level directory');
            }
            self::rmDirAll($tmpDir);
            $tmpDir = $stripped;
        }
        if (!is_file($tmpDir . '/tphp.json')) {
            return $fail("[extract] archive root must contain tphp.json (archive root = package root, RFC 10.2): {$name}");
        }
        // 参数化校验：包根清单与计划一致
        $m = null;
        $e2 = null;
        if (!Manifest::load($tmpDir . '/tphp.json', $m, $e2)) {
            return $fail("[extract] extracted package manifest invalid: {$e2}");
        }
        if ($m->name !== $name || $m->version !== $rec['version']) {
            return $fail("[integrity] archive identity mismatch: manifest says {$m->name}@"
                . ($m->version ?? '(none)') . " but plan is {$name}@{$rec['version']}");
        }
        // v2 布局校验（阶段 2）：仅 PascalCase 包名（git 源）生效
        $layoutErr = null;
        if (!self::validateV2Layout($tmpDir, $name, $m, $layoutErr)) {
            return $fail($layoutErr ?? '[layout] invalid package layout');
        }
        if ($tmpFile !== null) {
            @unlink($tmpFile);
        }
        return $tmpDir;
    }

    /**
     * zip 条目名安全检查：归一 `/` 后拒绝穿越段、绝对路径、盘符、NUL。
     * @return bool true = 通过
     */
    private function safeEntryName(string $rel, ?string &$err): bool
    {
        if (str_contains($rel, "\0")) {
            $err = "[extract] zip entry contains NUL byte: {$rel}";
            return false;
        }
        $norm = str_replace('\\', '/', $rel);
        if ($norm !== $rel && str_contains($rel, '\\')) {
            // Windows 路径分隔符条目一律拒绝（防止混入的条目在目标系统变形）
            $err = "[extract] zip entry must use '/' as separator: {$rel}";
            return false;
        }
        if (str_starts_with($norm, '/') || preg_match('/^[A-Za-z]:/', $norm) === 1) {
            $err = "[extract] zip entry must be a relative path: {$rel}";
            return false;
        }
        foreach (explode('/', $norm) as $seg) {
            if ($seg === '..' || $seg === '.') {
                $err = "[extract] zip entry contains path traversal segment: {$rel}";
                return false;
            }
            if ($seg === '') {
                $err = "[extract] zip entry has empty path segment: {$rel}";
                return false;
            }
        }
        return true;
    }

    public static function isBinaryEntry(string $rel): bool
    {
        $ext = strtolower(strrchr($rel, '.') ?: '');
        return in_array($ext, self::BINARY_EXT, true);
    }

    /**
     * 元数据统一预检（在读取/写出任何条目内容之前执行）：
     * 条目数、单条与总未压缩字节上限、安全路径、重复/大小写冲突路径、根 tphp.json 存在性。
     *
     * @param list<array{name:string, size:int, isDir:bool}> $meta
     */
    private function validateEntriesMeta(array $meta, bool $hasRootManifest, ?string &$err, bool $requireRootManifest = true): bool
    {
        if (count($meta) > self::MAX_ENTRIES) {
            $err = '[extract] archive exceeds ' . self::MAX_ENTRIES . ' entry limit';
            return false;
        }
        $total = 0;
        $seen = []; // 规范化小写键 → 原始相对路径：同时拦截重复条目与 Windows 大小写碰撞覆盖
        foreach ($meta as $entry) {
            $rel = $entry['name'];
            if ($rel === 'tphp.json' && !$entry['isDir']) {
                $hasRootManifest = true;
            }
            if (!$this->safeEntryName($rel, $err)) {
                return false;
            }
            $lower = strtolower($rel);
            if (isset($seen[$lower])) {
                $err = "[extract] duplicate or case-colliding zip entry path: {$seen[$lower]} vs {$rel}";
                return false;
            }
            $seen[$lower] = $rel;
            if ($entry['size'] < 0 || $entry['size'] > self::MAX_ENTRY_BYTES) {
                $err = "[extract] zip entry exceeds per-entry size limit: {$rel}";
                return false;
            }
            if (!$entry['isDir'] && self::isBinaryEntry($rel)) {
                $err = "[extract] binary artifact entries are not allowed in packages (RFC 12.1): {$rel}"
                    . " - ship sources and build locally instead";
                return false;
            }
            $total += $entry['size'];
            if ($total > self::MAX_ARCHIVE_BYTES) {
                $err = '[extract] archive uncompressed size exceeds limit';
                return false;
            }
        }
        if (!$hasRootManifest && $requireRootManifest) {
            $err = '[extract] archive root must contain tphp.json';
            return false;
        }
        return true;
    }

    /** 建目标父目录（所有路径已由 safeEntryName 校验且在全新临时目录内写，无符号链接可跟随）。 */
    private function prepareTarget(string $tmpDir, string $rel, ?string &$err): ?string
    {
        $target = $tmpDir . '/' . $rel;
        $parent = dirname($target);
        if (!is_dir($parent) && !@mkdir($parent, 0777, true) && !is_dir($parent)) {
            $err = "[fs] cannot create directory: {$parent}";
            return null;
        }
        return $target;
    }

    /**
     * ZipArchive 主路径：先只读中央目录元数据做预检；预检全过后逐条流式拷贝落盘，
     * 边读边核对累计字节不超过声明大小，峰值内存只有一个 64 KiB 缓冲块。
     */
    private function extractZipArchive(string $zipPath, string $tmpDir, ?string &$err, bool $requireRootManifest = true): bool
    {
        $zip = new \ZipArchive();
        $code = $zip->open($zipPath, \ZipArchive::RDONLY);
        if ($code !== true) {
            $err = "[extract] cannot open zip (ZipArchive code {$code}): {$zipPath}";
            return false;
        }
        try {
            $n = $zip->numFiles;
            if ($n > self::MAX_ENTRIES) {
                $err = '[extract] archive exceeds ' . self::MAX_ENTRIES . ' entry limit';
                return false;
            }
            $meta = [];
            $hasRoot = false;
            for ($i = 0; $i < $n; $i++) {
                $rawName = $zip->getNameIndex($i);
                if ($rawName === false || $rawName === '') {
                    continue;
                }
                // 符号链接条目一律拒绝（Unix mode 高 16 位的文件类型位 == S_IFLNK）
                $opsys = 0;
                $attr = 0;
                if ($zip->getExternalAttributesIndex($i, $opsys, $attr)
                    && (((int)$attr >> 16) & 0170000) === 0120000) {
                    $err = '[extract] zip entry is a symlink (rejected, RFC 12.2): ' . $rawName;
                    return false;
                }
                $stat = $zip->statIndex($i);
                $size = is_array($stat) ? (int)$stat['size'] : 0;
                $isDir = str_ends_with($rawName, '/');
                $rel = rtrim($rawName, '/');
                if ($rel === 'tphp.json' && !$isDir) {
                    $hasRoot = true;
                }
                $meta[] = ['name' => $rel, 'size' => $size, 'isDir' => $isDir, 'raw' => $rawName];
            }
            if (!$this->validateEntriesMeta($meta, $hasRoot, $err, $requireRootManifest)) {
                return false;
            }

            // 元数据全过才开始落盘（$meta 只含小标量描述符，不含文件内容）
            foreach ($meta as $entry) {
                $rel = $entry['name'];
                $parentTarget = $tmpDir . '/' . $rel;
                if ($entry['isDir']) {
                    if (!is_dir($parentTarget) && !@mkdir($parentTarget, 0777, true) && !is_dir($parentTarget)) {
                        $err = "[fs] cannot create directory: {$parentTarget}";
                        return false;
                    }
                    continue;
                }
                $target = $this->prepareTarget($tmpDir, $rel, $err);
                if ($target === null) {
                    return false;
                }
                $in = $zip->getStream((string)$entry['raw']);
                if ($in === false) {
                    $err = "[extract] cannot open zip entry stream: {$rel}";
                    return false;
                }
                $out = @fopen($target, 'wb');
                if ($out === false) {
                    fclose($in);
                    $err = "[fs] cannot write extracted file: {$target}";
                    return false;
                }
                $written = 0;
                $okCopy = true;
                try {
                    while (!feof($in)) {
                        $buf = fread($in, 65536);
                        if ($buf === false) {
                            $okCopy = false;
                            break;
                        }
                        if ($buf === '') {
                            continue;
                        }
                        $written += strlen($buf);
                        if ($written > (int)$entry['size'] || $written > self::MAX_ENTRY_BYTES) {
                            $okCopy = false; // 实际流超出声明大小：立即停止，防伪造头部放大写盘
                            break;
                        }
                        $off = 0;
                        $len = strlen($buf);
                        while ($off < $len) {
                            $nw = fwrite($out, substr($buf, $off));
                            if ($nw === false || $nw === 0) {
                                $okCopy = false;
                                break 2;
                            }
                            $off += $nw;
                        }
                    }
                } finally {
                    fclose($in);
                    fclose($out);
                }
                if (!$okCopy || $written !== (int)$entry['size']) {
                    $err = "[extract] cannot read zip entry (size mismatch or stream error): {$rel}";
                    return false;
                }
            }
            return true;
        } finally {
            $zip->close();
        }
    }

    /**
     * PharData 回退路径（micro 无 zip 扩展时用）：与 ZipArchive 同一元数据预检。
     * 第一遍迭代只收集 name/size/isDir 标量（绝不调 getContent），预检全过后第二遍
     * 逐条读取并立即写盘释放，峰值驻留内存至多 1 个已通过 ≤32 MiB 预检的条目（总量 ≤64 MiB）。
     */
    private function extractPharData(string $zipPath, string $tmpDir, ?string &$err, bool $requireRootManifest = true): bool
    {
        try {
            $phar = new \PharData($zipPath);
        } catch (\Exception $e) {
            $err = '[extract] cannot open zip (PharData): ' . $e->getMessage();
            return false;
        }
        try {
            // 相对路径一律取迭代器 getSubPathName（与 phar:// 头形态、盘符大小写/短路径无关）
            $meta = [];
            $hasRoot = false;
            $it1 = new \RecursiveIteratorIterator($phar, \RecursiveIteratorIterator::LEAVES_ONLY);
            foreach ($it1 as $f) {
                if (!$f instanceof \PharFileInfo) {
                    continue;
                }
                $rel = str_replace('\\', '/', $it1->getSubPathName());
                if ($rel === '' || $rel === '.' || $rel === '..' || str_starts_with($rel, '/')) {
                    $err = "[extract] zip entry has unexpected relative path (PharData): '{$rel}'";
                    return false;
                }
                if ($f->isLink()) {
                    $err = "[extract] zip entry is a symlink (rejected, RFC 12.2): {$rel}";
                    return false;
                }
                $isDir = $f->isDir();
                if ($rel === 'tphp.json' && !$isDir) {
                    $hasRoot = true;
                }
                $meta[] = ['name' => $rel, 'size' => $f->getSize(), 'isDir' => $isDir];
            }
            if (!$this->validateEntriesMeta($meta, $hasRoot, $err, $requireRootManifest)) {
                return false;
            }

            $it2 = new \RecursiveIteratorIterator($phar, \RecursiveIteratorIterator::LEAVES_ONLY);
            foreach ($it2 as $f) {
                if (!$f instanceof \PharFileInfo || $f->isDir()) {
                    continue;
                }
                $rel = str_replace('\\', '/', $it2->getSubPathName());
                $target = $this->prepareTarget($tmpDir, $rel, $err);
                if ($target === null) {
                    return false;
                }
                $content = $f->getContent();
                $size = $f->getSize();
                if (strlen($content) !== $size || $size > self::MAX_ENTRY_BYTES) {
                    $content = null;
                    $err = "[extract] cannot read zip entry: {$rel}";
                    return false;
                }
                $okWrite = @file_put_contents($target, $content) === $size;
                $content = null; // 立即释放本条内容后再取下一条
                if (!$okWrite) {
                    $err = "[fs] cannot write extracted file: {$target}";
                    return false;
                }
            }
            return true;
        } catch (\Exception $e) {
            // 兼容面异常显式转错误（与 ZipArchive fail-fast 一致）
            $err = '[extract] cannot read zip entries (PharData): ' . $e->getMessage();
            return false;
        }
    }

    /**
     * 命名空间冲突预检（RFC §11.3 / §10.2 步骤 3）：新包 ns 目录 vs 已装包
     * （前缀重叠即错）+ 安装根 lib/ 保留名（精确/前缀重叠）。
     */
    private function checkNsConflicts(string $newPkgRoot, string $newName, ?string &$err): bool
    {
        $newManifest = null;
        $me = null;
        Manifest::load($newPkgRoot . '/tphp.json', $newManifest, $me);
        $newNs = self::scanNsDirs($newPkgRoot, $newManifest);
        if ($newNs === []) {
            return true;
        }
        // 与安装根 lib/ 对比（保留命名空间）
        $libRoot = \Tphp\Install\Paths::root() . '/lib';
        if (is_dir($libRoot)) {
            $libNs = self::scanNsDirs($libRoot);
            $hit = self::prefixOverlap(array_keys($newNs), array_keys($libNs));
            if ($hit !== null) {
                $err = "[conflict] package {$newName} namespace '{$hit}' collides with the install library"
                    . " (lib/{$hit}) - the install library takes priority, rename the package namespace";
                return false;
            }
        }
        // 清理孤儿（含单段/两段包根；包内嵌套目录无 tphp.json 不会被误认）
        $vendor = $this->vendorRoot();
        if (is_dir($vendor)) {
            foreach (self::scanInstalledPackageNames($vendor) as $otherName) {
                if ($otherName === $newName) {
                    continue;
                }
                $otherRoot = $vendor . '/' . $otherName;
                $otherManifest = null;
                $oe = null;
                Manifest::load($otherRoot . '/tphp.json', $otherManifest, $oe);
                $otherNs = self::scanNsDirs($otherRoot, $otherManifest);
                $hit = self::prefixOverlap(array_keys($newNs), array_keys($otherNs));
                if ($hit !== null) {
                    $err = "[conflict] namespace '{$hit}' is provided by both {$newName} and"
                        . " {$otherName} (cross-root providers must be unique, RFC 11.3)";
                    return false;
                }
            }
        }
        return true;
    }

    /**
     * 扫描 vendor/ 下实际落盘的包根（单段 `vendor/Name` 与两段 `vendor/Vendor/Name`）。
     * 只认含 tphp.json 的目录；单段包根内不再下钻（单段与其 X/... 子包不能共存）。
     *
     * @return list<string> 相对 vendor/ 的包名（排序）
     */
    public static function scanInstalledPackageNames(string $vendor): array
    {
        $out = [];
        $vendor = rtrim(str_replace('\\', '/', $vendor), '/');
        if (!is_dir($vendor)) {
            return $out;
        }
        foreach (glob($vendor . '/*', GLOB_ONLYDIR) ?: [] as $d1) {
            $n1 = basename(str_replace('\\', '/', $d1));
            if ($n1 === '' || $n1[0] === '.') {
                continue;
            }
            $d1 = str_replace('\\', '/', $d1);
            if (is_file($d1 . '/tphp.json')) {
                $out[] = $n1;
                continue;
            }
            foreach (glob($d1 . '/*', GLOB_ONLYDIR) ?: [] as $d2) {
                $n2 = basename(str_replace('\\', '/', $d2));
                if ($n2 === '' || $n2[0] === '.') {
                    continue;
                }
                if (is_file(str_replace('\\', '/', $d2) . '/tphp.json')) {
                    $out[] = $n1 . '/' . $n2;
                }
            }
        }
        sort($out);
        return $out;
    }

    /** 扫描根下全部命名空间提供者（含 .tp 的目录相对路径集合，Acme/Http 形态）。
     *  v2 包（PascalCase 名）包根即命名空间根：根级 .tp 提供 `name` 命名空间，
     *  子目录提供 `name/Sub`；v1 包与 lib/ 仍按目录路径扫描。
     *  给定包清单时按 ignore/默认忽略集过滤（§4：被忽略内容不带入编译输入）。 */
    public static function scanNsDirs(string $root, ?Manifest $manifest = null): array
    {
        $out = [];
        if (!is_dir($root)) {
            return $out;
        }
        $v2Base = ($manifest !== null && preg_match(Manifest::NAME_V2_RE, $manifest->name) === 1)
            ? $manifest->name
            : null;
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($it as $f) {
            if ($f->isFile() && str_ends_with($f->getFilename(), '.tp')) {
                $rel = str_replace('\\', '/', substr($f->getPathname(), strlen(rtrim(str_replace('\\', '/', $root), '/')) + 1));
                if ($manifest !== null && $manifest->ignoredFromBuild($rel)) {
                    continue;
                }
                $segs = explode('/', $rel);
                // scripts/ 与 .tphp-build/ 非命名空间目录（RFC §13.2）：钩子脚本为
                // 全局命名空间入口、产物目录不参与映射
                if ($segs[0] === 'scripts' || $segs[0] === '.tphp-build') {
                    continue;
                }
                array_pop($segs);
                if ($segs === []) {
                    if ($v2Base !== null) {
                        // app 包根级无 namespace 的 .tp 是全局入口，不提供包命名空间
                        if (($manifest->type ?? 'lib') === 'app') {
                            $src = @file_get_contents((string)$f->getPathname());
                            if ($src === false || self::declaredNamespace($src) === null) {
                                continue;
                            }
                        }
                        $out[$v2Base] = true;
                    }
                    continue;
                }
                $relDir = implode('/', $segs);
                $out[$v2Base !== null ? $v2Base . '/' . $relDir : $relDir] = true;
            }
        }
        return $out;
    }

    /** 两个 ns 集合的**同目录双源**检测（大小写不敏感）：同一相对目录由两个根同时
     * 提供才会静默丢失另一根的文件（use 首命中即停）；跨根的父/子段协作（A 提供
     * Acme、B 提供 Acme/Extra）是合法的，不算冲突。返回首个冲突目录（null = 无）。 */
    public static function prefixOverlap(array $a, array $b): ?string
    {
        $lower = [];
        foreach ($b as $y) {
            $lower[strtolower($y)] = $y;
        }
        foreach ($a as $x) {
            $k = strtolower($x);
            if (isset($lower[$k])) {
                return $x;
            }
        }
        return null;
    }

    /**
     * v2 包布局校验（doc/ops/packages.md）：包名即命名空间根、零变换。
     * 仅对 PascalCase 包名（git 源）生效——v1 registry 包沿用编译期 v1 规则（§10）。
     *  - 包根级 .tp 声明的 namespace = 包名（如 Hello.tp → namespace Hello;）
     *  - 包内目录段必须 PascalCase（`^[A-Z][a-zA-Z0-9]*$`）
     *  - 任意 .tp 的 namespace = 包名（\）+ 相对目录段（大小写敏感）
     *  - 例外：type=app 的包根级 .tp 可无 namespace（全局入口，如 main.tp）
     * ignore 命中（含默认 scripts//tests/）的文件不参与校验——不带入编译输入（§4）。
     */
    public static function validateV2Layout(string $pkgRoot, string $name, Manifest $manifest, ?string &$err = null): bool
    {
        if (preg_match(Manifest::NAME_V2_RE, $name) !== 1) {
            return true; // v1 registry 包：命名空间变换规则保留给 registry 管道
        }
        $root = rtrim(str_replace('\\', '/', $pkgRoot), '/');
        if (!is_dir($root)) {
            $err = "[layout] package directory not found: {$root}";
            return false;
        }
        $type = $manifest->type ?? 'lib';
        $nameSegs = explode('/', $name);
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY,
        );
        foreach ($it as $f) {
            if (!$f->isFile() || !str_ends_with($f->getFilename(), '.tp')) {
                continue;
            }
            $rel = str_replace('\\', '/', substr((string)$f->getPathname(), strlen($root) + 1));
            if ($manifest->ignoredFromBuild($rel)) {
                continue;
            }
            $src = (string)file_get_contents((string)$f->getPathname());
            $segs = explode('/', $rel);
            array_pop($segs); // 去文件名 → 目录段
            foreach ($segs as $seg) {
                if (preg_match('/^[A-Z][a-zA-Z0-9]*$/', $seg) !== 1) {
                    $err = "[layout] package {$name} directory segment must be PascalCase"
                        . " (doc/ops/packages.md): {$rel}";
                    return false;
                }
            }
            $ns = self::declaredNamespace($src);
            // app 包根级无 namespace 的 .tp 是全局入口（如 main.tp）
            if ($segs === [] && $type === 'app' && $ns === null) {
                continue;
            }
            $expected = implode('\\', array_merge($nameSegs, $segs));
            if ($ns !== $expected) {
                $err = "[layout] namespace mapping mismatch: {$name}/{$rel} requires namespace {$expected},"
                    . " but declares " . ($ns === null ? '(missing)' : $ns)
                    . " (doc/ops/packages.md)";
                return false;
            }
        }
        return true;
    }

    /** 轻量读 .tp 的 namespace 声明（安装期静态校验 / 包根全局入口过滤用）。 */
    public static function declaredNamespace(string $src): ?string
    {
        if (preg_match('/^[ \t]*namespace[ \t]+([A-Za-z_][A-Za-z0-9_\\\\]*)[ \t]*;/m', $src, $m) === 1) {
            return $m[1];
        }
        return null;
    }

    /**
     * git 归档剥单一顶层目录（doc/ops/packages.md）：解压结果须恰有一个顶层目录
     * 且其下含 tphp.json；成功返回新临时目录（内容 = 该顶层目录内容）。
     */
    private function stripSingleTopDir(string $tmpDir, string $tmpRoot, ?string &$err): ?string
    {
        $entries = @scandir($tmpDir);
        if ($entries === false) {
            $err = "[extract] cannot list extracted archive: {$tmpDir}";
            return null;
        }
        $dirs = [];
        foreach ($entries as $e) {
            if ($e === '.' || $e === '..') {
                continue;
            }
            if (is_dir($tmpDir . '/' . $e)) {
                $dirs[] = $e;
            }
        }
        if (count($dirs) !== 1) {
            $err = '[extract] git archive must contain exactly one top-level directory (found '
                . count($dirs) . ')';
            return null;
        }
        $top = $tmpDir . '/' . $dirs[0];
        if (!is_file($top . '/tphp.json')) {
            $err = "[extract] git archive top-level directory must contain tphp.json: {$dirs[0]}";
            return null;
        }
        $final = $tmpRoot . '/.tphp-tmp-' . getmypid() . '-' . bin2hex(random_bytes(4));
        if (!@rename($top, $final)) {
            $err = "[fs] cannot move stripped package dir into place: {$final}";
            return null;
        }
        return $final;
    }

    /** 临时目录原子落位（先移除旧目录再 rename）。 */
    private function placePackage(string $tmpDir, string $vendorPath, ?string &$err): bool
    {
        $parent = dirname($vendorPath);
        if (!is_dir($parent) && !@mkdir($parent, 0777, true) && !is_dir($parent)) {
            $err = "[fs] cannot create directory: {$parent}";
            return false;
        }
        if (is_dir($vendorPath) && !self::rmDirAll($vendorPath)) {
            $err = "[fs] cannot remove old package directory: {$vendorPath}";
            return false;
        }
        if (!@rename($tmpDir, $vendorPath)) {
            $err = "[fs] cannot move package into place: {$vendorPath}";
            return false;
        }
        return true;
    }

    /** 清理不再被锁引用的孤儿包目录（单段/两段含 tphp.json 的包根）。 */
    private function cleanOrphans(array $lockedNames): void
    {
        $vendor = $this->vendorRoot();
        if (!is_dir($vendor)) {
            return;
        }
        $locked = array_flip($lockedNames);
        foreach (self::scanInstalledPackageNames($vendor) as $rel) {
            if (isset($locked[$rel])) {
                continue;
            }
            $dir = $vendor . '/' . $rel;
            if (self::rmDirAll($dir)) {
                fwrite(STDERR, "tphp pkg: warning: removed stale package directory vendor/{$rel}"
                    . " (not in lockfile)\n");
            }
        }
        // 顺带清理残留临时目录
        foreach (glob($vendor . '/.tphp-tmp-*') ?: [] as $tmp) {
            self::rmDirAll($tmp);
        }
    }

    /** 递归删除目录；失败返回 false。 */
    public static function rmDirAll(string $dir): bool
    {
        if (!is_dir($dir)) {
            return false;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $f) {
            if ($f->isDir() && !$f->isLink()) {
                if (!@rmdir($f->getPathname())) {
                    return false;
                }
            } elseif (!@unlink($f->getPathname())) {
                return false;
            }
        }
        return @rmdir($dir);
    }
}
