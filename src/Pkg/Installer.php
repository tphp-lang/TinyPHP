<?php

declare(strict_types=1);

namespace Tphp\Pkg;

/**
 * 安装器（RFC §10.2）：按锁逐包「缓存/下载 → sha 校验 → 解压 → 安全校验 →
 * 原子落位 vendor/<name>」，幂等（已装且 name/version 匹配即跳过），并清理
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
        $status = [];
        foreach ($packages as $name => $rec) {
            $version = $rec['version'];
            $vendorPath = $this->vendorRoot() . '/' . $name;
            // 幂等：已装且包根清单 name/version 与锁一致 → 跳过
            if ($this->installedMatches($vendorPath, $name, $version)) {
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
            $status[$name] = 'installed';
        }
        // 清理孤儿：vendor/<vendor>/<name> 形态含 tphp.json 但不在锁中 → 删除（工具独占）
        $this->cleanOrphans(array_keys($packages));
        return $status;
    }

    /** 已装包与锁记录一致（包根 tphp.json 的 name/version）。 */
    private function installedMatches(string $vendorPath, string $name, string $version): bool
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
        return $m->name === $name && $m->version === $version;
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
        $fail = function (string $msg) use (&$err, $tmpDir, $tmpFile): ?string {
            $err = $msg;
            self::rmDirAll($tmpDir);
            if ($tmpFile !== null) {
                @unlink($tmpFile);
            }
            return null;
        };

        // 先验全部中央目录元数据（数量/名称/单条与总解压字节/重复路径/符号链接/根清单），
        // 通过后才写任何文件——杜绝先把整包解压进内存再查总大小导致的 zip bomb OOM。
        if (class_exists('ZipArchive')) {
            $okExtract = $this->extractZipArchive($zipPath, $tmpDir, $err);
        } elseif (class_exists('PharData')) {
            $okExtract = $this->extractPharData($zipPath, $tmpDir, $err);
        } else {
            $okExtract = false;
            $err = '[extract] neither ZipArchive nor PharData is available in this PHP build';
        }
        if (!$okExtract) {
            return $fail($err ?? '[extract] archive extraction failed');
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
    private function validateEntriesMeta(array $meta, bool $hasRootManifest, ?string &$err): bool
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
        if (!$hasRootManifest) {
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
    private function extractZipArchive(string $zipPath, string $tmpDir, ?string &$err): bool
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
                if (method_exists($zip, 'getExternalAttributesIndex')) {
                    $opsys = 0;
                    $attr = 0;
                    if ($zip->getExternalAttributesIndex($i, $opsys, $attr)
                        && (((int)$attr >> 16) & 0170000) === 0120000) {
                        $err = '[extract] zip entry is a symlink (rejected, RFC 12.2): ' . $rawName;
                        return false;
                    }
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
            if (!$this->validateEntriesMeta($meta, $hasRoot, $err)) {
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
    private function extractPharData(string $zipPath, string $tmpDir, ?string &$err): bool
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
            if (!$this->validateEntriesMeta($meta, $hasRoot, $err)) {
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
                if ($content === false || strlen($content) !== $size || $size > self::MAX_ENTRY_BYTES) {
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
        $newNs = self::scanNsDirs($newPkgRoot);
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
        // 与已装包对比
        $vendor = $this->vendorRoot();
        if (is_dir($vendor)) {
            foreach (glob($vendor . '/*/*', GLOB_ONLYDIR) ?: [] as $otherRoot) {
                $otherName = str_replace('\\', '/', substr($otherRoot, strlen($vendor) + 1));
                if ($otherName === $newName || !is_file($otherRoot . '/tphp.json')) {
                    continue;
                }
                $otherNs = self::scanNsDirs($otherRoot);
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

    /** 扫描根下全部「含 .tp 文件的目录」相对路径集合（Acme/Http 形态）。 */
    public static function scanNsDirs(string $root): array
    {
        $out = [];
        if (!is_dir($root)) {
            return $out;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($it as $f) {
            if ($f->isFile() && str_ends_with($f->getFilename(), '.tp')) {
                $rel = str_replace('\\', '/', substr($f->getPathname(), strlen(rtrim(str_replace('\\', '/', $root), '/')) + 1));
                $segs = explode('/', $rel);
                // scripts/ 与 .tphp-build/ 非命名空间目录（RFC §13.2）：钩子脚本为
                // 全局命名空间入口、产物目录不参与映射
                if ($segs[0] === 'scripts' || $segs[0] === '.tphp-build') {
                    continue;
                }
                array_pop($segs);
                if ($segs !== []) {
                    $out[implode('/', $segs)] = true;
                }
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

    /** 清理不再被锁引用的孤儿包目录（vendor/<vendor>/<name> 含 tphp.json）。 */
    private function cleanOrphans(array $lockedNames): void
    {
        $vendor = $this->vendorRoot();
        if (!is_dir($vendor)) {
            return;
        }
        $locked = array_flip($lockedNames);
        foreach (glob($vendor . '/*/*', GLOB_ONLYDIR) ?: [] as $dir) {
            $rel = str_replace('\\', '/', substr($dir, strlen($vendor) + 1));
            if (isset($locked[$rel]) || !is_file($dir . '/tphp.json')) {
                continue;
            }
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
