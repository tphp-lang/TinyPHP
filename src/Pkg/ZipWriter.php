<?php

declare(strict_types=1);

namespace Tphp\Pkg;

/**
 * 可复现 zip 写入器（RFC §13.3）：同源码必产同字节归档。
 *
 * - 条目按名称排序；目录条目按路径段自动补齐；
 * - 固定时间戳 1980-01-01、固定权限位（文件 0644 / 目录 0755）、固定
 *   UTF-8 旗标与版本字段；压缩 deflate（raw，gzdeflate），压缩无收益回退 stored；
 * - 无 zip64：上限内（≤ 64 MiB 总量 / 10000 条目，复用 Installer 常量）。
 */
final class ZipWriter
{
    private function __construct() {}

    /**
     * 写 zip。$files = 相对路径（/ 分隔）→ 内容；目录条目自动生成。
     * 失败返回 false（$err 带原因），成功前不落最终文件（tmp + rename）。
     *
     * @param array<string, string> $files
     */
    public static function write(string $zipPath, array $files, ?string &$err = null): bool
    {
        uksort($files, 'strcmp');
        $dirs = [];
        foreach ($files as $rel => $content) {
            $rel = str_replace('\\', '/', $rel);
            if ($rel === '' || str_starts_with($rel, '/') || str_contains($rel, '..') || str_ends_with($rel, '/')) {
                $err = "[extract] invalid entry path: {$rel}";
                return false;
            }
            $segs = explode('/', $rel);
            array_pop($segs);
            $acc = '';
            foreach ($segs as $seg) {
                $acc = $acc === '' ? $seg : "{$acc}/{$seg}";
                $dirs[$acc] = true;
            }
        }
        // 目录条目排在文件条目之前合并排序（zip 无顺序要求，固定即可）
        $entries = [];
        foreach ($dirs as $d => $_) {
            $entries[$d . '/'] = null; // null = 目录
        }
        foreach ($files as $rel => $content) {
            $entries[$rel] = $content;
        }
        uksort($entries, 'strcmp');
        if (count($entries) > Installer::MAX_ENTRIES) {
            $err = '[integrity] archive exceeds ' . Installer::MAX_ENTRIES . ' entry limit';
            return false;
        }

        $chunks = [];
        $central = [];
        $offset = 0;
        foreach ($entries as $name => $content) {
            $isDir = $content === null;
            $raw = $isDir ? '' : $content;
            if (strlen($raw) > Installer::MAX_ENTRY_BYTES) {
                $err = "[integrity] entry exceeds " . Installer::MAX_ENTRY_BYTES . " bytes: {$name}";
                return false;
            }
            if ($isDir) {
                $method = 0;
                $data = '';
                $crc = 0;
            } else {
                $deflated = gzdeflate($raw, 9);
                if ($deflated !== false && strlen($deflated) < strlen($raw)) {
                    $method = 8;
                    $data = $deflated;
                } else {
                    $method = 0;
                    $data = $raw;
                }
                $crc = crc32($raw);
            }
            $time = 0;      // 1980-01-01 00:00:00（DOS time/date 的零点）
            $date = 0x0021; // (1980-1980)<<9 | 1<<5 | 1
            $flags = 0x0800; // UTF-8 文件名
            $extAttr = ($isDir ? 0o755 : 0o644) << 16;

            $nameBytes = $name;
            $local = pack('VvvvvvVVVvv', 0x04034b50, 20, $flags, $method, $time, $date, $crc,
                strlen($data), strlen($raw), strlen($nameBytes), 0) . $nameBytes . $data;
            $central[] = pack('VvvvvvvVVVvvvvvVV', 0x02014b50, (3 << 8) | 20, 20, $flags, $method,
                $time, $date, $crc, strlen($data), strlen($raw), strlen($nameBytes), 0, 0, 0, 0,
                $extAttr, $offset) . $nameBytes;
            $chunks[] = $local;
            $offset += strlen($local);
        }

        $cd = implode('', $central);
        $total = $offset + strlen($cd) + 22;
        if ($total > Installer::MAX_ARCHIVE_BYTES) {
            $err = '[integrity] archive exceeds ' . Installer::MAX_ARCHIVE_BYTES . ' bytes limit';
            return false;
        }
        $eocd = pack('VvvvvVVv', 0x06054b50, 0, 0, count($central), count($central),
            strlen($cd), $offset, 0);

        $tmp = $zipPath . '.tmp-' . getmypid();
        $ok = file_put_contents($tmp, implode('', $chunks) . $cd . $eocd, LOCK_EX) !== false;
        if ($ok && filesize($tmp) !== $total) {
            $ok = false;
        }
        if (!$ok) {
            @unlink($tmp);
            $err = "[fs] cannot write archive: {$zipPath}";
            return false;
        }
        if (!rename($tmp, $zipPath)) {
            @unlink($tmp);
            $err = "[fs] cannot finalize archive: {$zipPath}";
            return false;
        }
        return true;
    }
}
