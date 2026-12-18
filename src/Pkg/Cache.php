<?php

declare(strict_types=1);

namespace Tphp\Pkg;

/**
 * 用户级包缓存（RFC §10.1）：`$TPHP_PKG_CACHE`（缺省 `~/.tinyphp/pkg-cache`）。
 * 归档按内容寻址：`archives/<sha256>.zip`——命中即免下载，校验天然成立。
 */
final class Cache
{
    private function __construct(
        public readonly string $dir, // / 归一绝对路径
    ) {}

    /** 打开（必要时创建）；不可用返回 null（安装器回退无缓存直取）。 */
    public static function open(?string &$err = null): ?self
    {
        $dir = getenv('TPHP_PKG_CACHE');
        if ($dir === false || $dir === '') {
            $home = getenv('USERPROFILE') ?: getenv('HOME');
            if ($home === false || $home === '') {
                $err = '[fs] cannot locate home directory (set TPHP_PKG_CACHE or HOME)';
                return null;
            }
            $dir = rtrim($home, '/\\') . '/.tinyphp/pkg-cache';
        }
        $dir = rtrim(str_replace('\\', '/', $dir), '/');
        $archives = $dir . '/archives';
        if (!is_dir($archives) && !@mkdir($archives, 0777, true) && !is_dir($archives)) {
            $err = "[fs] cannot create cache directory: {$archives}";
            return null;
        }
        return new self($dir);
    }

    /** 归档缓存路径。 */
    public function archivePath(string $sha256): string
    {
        return $this->dir . '/archives/' . $sha256 . '.zip';
    }

    /** 缓存命中（存在即视为有效——放入前已按 sha 校验）。 */
    public function has(string $sha256): bool
    {
        return is_file($this->archivePath($sha256));
    }

    /** 放入缓存（从临时文件复制）；失败仅返回 false（缓存非关键路径）。 */
    public function put(string $tmpFile, string $sha256): bool
    {
        return @copy($tmpFile, $this->archivePath($sha256));
    }

    /** 清空归档缓存（`pkg cache clean` 备用）。 */
    public function clean(): int
    {
        $n = 0;
        foreach (glob($this->dir . '/archives/*.zip') ?: [] as $f) {
            if (@unlink($f)) {
                $n++;
            }
        }
        return $n;
    }
}
