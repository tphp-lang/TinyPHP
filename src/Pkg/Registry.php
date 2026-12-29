<?php

declare(strict_types=1);

namespace Tphp\Pkg;

use Tphp\Install\Paths;

/**
 * 注册表客户端（RFC §8）：静态 registry。
 *
 * - 本地：`file://` 或裸绝对/相对路径；
 * - 网络：`https://`（生产）/ `http://`（开发与 fixture 测试）——静态布局
 *   `$root/packages/<name>.json`，归档 dist 支持 `$root` 相对路径与
 *   `file://`/`http(s)://` 绝对 URL。
 *
 * 网络层（RFC §9.3/§10.2）：连接/总超时 10s/120s、重定向 ≤ 3、响应上限
 * （元数据 2 MiB / 归档 64 MiB）、尊重 HTTPS_PROXY/HTTP_PROXY/NO_PROXY、
 * 幂等 GET 网络错误重试 2 次（指数退避）；`--verbose` 输出请求 URL（stderr）。
 */
final class Registry
{
    public const METADATA_LIMIT = 2 * 1024 * 1024;
    public const CONNECT_TIMEOUT = 10;
    public const TOTAL_TIMEOUT = 120;
    public const MAX_REDIRECTS = 3;

    private function __construct(
        public readonly string $url,     // 规范化 registry 根
        public readonly ?string $dir,    // 本地根对应目录（网络根为 null）
        public readonly bool $verbose,   // --verbose 诊断输出
    ) {}

    /** 解析 registry URL；非法返回 null（$err 带原因）。 */
    public static function open(string $url, ?string &$err = null, bool $verbose = false): ?self
    {
        $url = rtrim(trim($url), '/');
        if ($url === '') {
            $err = '[usage] registry URL is empty';
            return null;
        }
        if (str_starts_with($url, 'https://') || str_starts_with($url, 'http://')) {
            return new self($url, null, $verbose);
        }
        if (str_starts_with($url, 'file://')) {
            $path = substr($url, 7);
            // file://host/path 仅支持空 host
            if (str_starts_with($path, 'localhost/')) {
                $path = substr($path, strlen('localhost'));
            }
            if (!str_starts_with($path, '/')) {
                $err = "[usage] file:// URL must be an absolute path: {$url}";
                return null;
            }
            // Windows 盘符：file:///C:/... → /C:/... → C:/...
            if (preg_match('#^/([A-Za-z]):(/.*)$#', $path, $m) === 1) {
                $path = $m[1] . ':' . $m[2];
            }
        } elseif (str_starts_with($url, '/') || preg_match('/^[A-Za-z]:[\/\\\\]/', $url) === 1) {
            // POSIX 根路径或 Windows 盘符绝对路径（C:\... / C:/...）——后者原先被误当相对路径拼 cwd
            $path = $url;
        } else {
            // 相对路径按当前工作目录解析
            $path = getcwd() . '/' . $url;
        }
        $path = rtrim(str_replace('\\', '/', $path), '/');
        if (!is_dir($path)) {
            $err = "[network] registry directory not found: {$path}";
            return null;
        }
        return new self($url, $path, $verbose);
    }

    /**
     * 纯下载器（v2 git 源用）：只处理绝对 dist URL，不需要任何 registry 配置。
     * 相对 URL 会以占位根拼接而失败——git 源记录恒为绝对 URL（doc/ops/packages.md）。
     */
    public static function fetcher(bool $verbose = false): self
    {
        return new self('https://absolute-url-only.invalid/', null, $verbose);
    }

    /** 拉取单包元数据；缺失/非法返回 null（$err 带原因）。 */
    public function fetchPackage(string $name, ?string &$err = null): ?array
    {
        if (preg_match(Manifest::NAME_RE, $name) !== 1) {
            $err = "[usage] invalid package name: {$name}";
            return null;
        }
        if ($this->dir !== null) {
            $path = $this->dir . '/packages/' . $name . '.json';
            if (!is_file($path)) {
                $err = "[network] package not found in registry: {$name} (registry {$this->url})";
                return null;
            }
            $raw = file_get_contents($path);
            if ($raw === false) {
                $err = "[network] cannot read package metadata: {$path}";
                return null;
            }
        } else {
            $raw = $this->httpGet($this->url . '/packages/' . $name . '.json', $err, self::METADATA_LIMIT, self::CONNECT_TIMEOUT);
            if ($raw === null) {
                return null;
            }
        }
        if (strlen($raw) > self::METADATA_LIMIT) {
            $err = "[integrity] package metadata exceeds " . self::METADATA_LIMIT . " bytes limit: {$name}";
            return null;
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || ($data['name'] ?? null) !== $name || !is_array($data['versions'] ?? null)) {
            $err = "[integrity] package metadata is malformed: {$name}";
            return null;
        }
        $versions = [];
        foreach ($data['versions'] as $ver => $rec) {
            if (!is_string($ver) || SemVer::parse($ver) === null || !is_array($rec)) {
                $err = "[integrity] package metadata has invalid version entry '{$ver}': {$name}";
                return null;
            }
            if (!is_array($rec['dist'] ?? null)
                || !is_string($rec['dist']['shasum'] ?? null)
                || !preg_match('/^[0-9a-f]{64}$/', $rec['dist']['shasum'])
                || !is_string($rec['dist']['url'] ?? null)) {
                $err = "[integrity] package metadata {$name}@{$ver} missing valid dist (shasum/url)";
                return null;
            }
            $versions[$ver] = $rec;
        }
        if ($versions === []) {
            $err = "[network] package has no versions in registry: {$name}";
            return null;
        }
        return $versions;
    }

    /**
     * 归档 URL → 字节内容：本地路径直读，http(s) 走网络下载（上限 MAX_ARCHIVE_BYTES）。
     * 失败返回 null（$err 带原因）。
     */
    public function fetchDist(string $url, ?string &$err = null): ?string
    {
        $local = $this->resolveLocalDist($url);
        if ($local !== null) {
            if (!is_file($local)) {
                $err = "[network] dist file not found: {$local}";
                return null;
            }
            $size = @filesize($local);
            if ($size !== false && $size > Installer::MAX_ARCHIVE_BYTES) {
                $err = "[integrity] archive exceeds " . Installer::MAX_ARCHIVE_BYTES . " bytes limit: {$local}";
                return null;
            }
            $raw = file_get_contents($local);
            if ($raw === false) {
                $err = "[network] cannot read dist file: {$local}";
                return null;
            }
            return $raw;
        }
        // 绝对 http(s) URL 原样下载（与 registry 根形态无关——v2 git 归档记录恒为绝对 URL）；
        // 相对路径按 registry 根拼接（静态布局）
        if (str_starts_with($url, 'https://') || str_starts_with($url, 'http://')) {
            return $this->httpGet($url, $err, Installer::MAX_ARCHIVE_BYTES, self::TOTAL_TIMEOUT);
        }
        if ($this->dir === null) {
            return $this->httpGet($this->url . '/' . ltrim(str_replace('\\', '/', $url), '/'), $err, Installer::MAX_ARCHIVE_BYTES, self::TOTAL_TIMEOUT);
        }
        $err = "[network] unsupported dist URL: {$url}";
        return null;
    }

    /** dist URL → 本地路径（file:// 或相对本地 registry 根）；非本地形式返回 null。 */
    public function resolveLocalDist(string $url): ?string
    {
        if (str_starts_with($url, 'file://')) {
            $p = substr($url, 7);
            if (!str_starts_with($p, '/')) {
                return null;
            }
            // Windows 盘符：/C:/... → C:/...
            if (preg_match('#^/([A-Za-z]):(/.*)$#', $p, $m) === 1) {
                $p = $m[1] . ':' . $m[2];
            }
            return str_replace('\\', '/', $p);
        }
        if (str_starts_with($url, 'https://') || str_starts_with($url, 'http://')) {
            return null;
        }
        // 相对 registry 根（网络根则不存在本地形式）
        $p = str_replace('\\', '/', $url);
        if (str_starts_with($p, '/')) {
            return $p;
        }
        return $this->dir === null ? null : $this->dir . '/' . $p;
    }

    /**
     * HTTP GET（stream wrapper）：超时/重定向/大小上限/代理（RFC §9.3）。
     * 网络层错误（无响应/超时）重试 2 次指数退避；HTTP 状态错误不重试。
     */
    private function httpGet(string $url, ?string &$err, int $limit, int $timeout = self::TOTAL_TIMEOUT): ?string
    {
        $ctx = $this->httpContext($timeout, $url);
        if ($this->verbose) {
            fwrite(STDERR, "tphp pkg: GET {$url}\n");
        }
        $attempt = 0;
        while (true) {
            $raw = @file_get_contents($url, false, $ctx, 0, $limit + 1);
            $hdrs = $http_response_header ?? null;
            $status = self::responseStatus($hdrs);
            // 先查状态码：ignore_errors 下 4xx/5xx 也有响应体，不能当内容返回
            if ($status !== null && $status >= 400) {
                $err = $status === 404
                    ? "[network] not found (404): {$url}"
                    : "[network] HTTP status {$status}: {$url}";
                return null;
            }
            if ($raw !== false) {
                if (strlen($raw) > $limit) {
                    $err = "[integrity] response exceeds {$limit} bytes limit: {$url}";
                    return null;
                }
                return $raw;
            }
            $attempt++;
            if ($attempt > 2) {
                $last = error_get_last()['message'] ?? 'network error';
                $err = "[network] request failed after {$attempt} attempt(s): {$url} ({$last})";
                return null;
            }
            sleep($attempt); // 指数退避：1s、2s
        }
    }

    private function httpContext(int $timeout, ?string $url = null)
    {
        $opts = [
            'method' => 'GET',
            'timeout' => $timeout,
            'follow_location' => 1,
            'max_redirects' => self::MAX_REDIRECTS,
            'ignore_errors' => true,
            'header' => "User-Agent: tphp-pkg/" . (defined('TPHP_VERSION') ? TPHP_VERSION : '0.0.0-dev') . "\r\n"
                . "Accept: application/json, application/zip\r\n",
        ];
        // 私有仓库凭据（RFC §6.5，阶段 3）：按目标 host 注入 Bearer 头
        if ($url !== null) {
            $host = (string)(parse_url($url, PHP_URL_HOST) ?? '');
            $port = parse_url($url, PHP_URL_PORT);
            if ($host !== '') {
                $token = self::authToken($host . (is_int($port) ? ':' . $port : ''));
                if ($token !== null) {
                    $opts['header'] .= 'Authorization: Bearer ' . $token . "\r\n";
                }
            }
        }
        $proxy = self::proxyFor($url ?? $this->url);
        if ($proxy !== null) {
            $opts['proxy'] = $proxy;
            $opts['request_fulluri'] = true;
        }
        $ssl = ['verify_peer' => true, 'verify_peer_name' => true];
        // CA bundle 随包分发（runtime/cacert.pem）：micro 精简构建无默认 CA，
        // 缺失时 certificate verify failed（Failed to open stream: operation failed）。
        // SSL_CERT_FILE 用户显式指定时优先（PHP stream 不读该环境变量，需转成 cafile）。
        $ca = getenv('SSL_CERT_FILE');
        if ($ca === false || $ca === '') {
            $ca = Paths::root() . '/runtime/cacert.pem';
        }
        if (is_file($ca)) {
            $ssl['cafile'] = $ca;
        }
        return stream_context_create([
            'http' => $opts,
            'ssl' => $ssl,
        ]);
    }

    /**
     * 私有仓库凭据（RFC §6.5，阶段 3）：host（可含端口）→ token。
     * 来源优先级：环境变量 `TPHP_PKG_AUTH`（JSON）> `~/.tinyphp/pkg.json` 的 `auth` 对象。
     * token 中的 CR/LF 被剔除（防头注入）；不进入任何日志/锁文件。
     */
    public static function authToken(string $host): ?string
    {
        $map = [];
        $env = getenv('TPHP_PKG_AUTH');
        $data = ($env === false || $env === '') ? null : json_decode($env, true);
        if (!is_array($data)) {
            $data = [];
            $home = getenv('USERPROFILE') ?: getenv('HOME');
            $cfgFile = $home === false ? null : rtrim($home, '/\\') . '/.tinyphp/pkg.json';
            if ($cfgFile !== null && is_file($cfgFile)) {
                $cfg = json_decode((string)file_get_contents($cfgFile), true);
                if (is_array($cfg) && is_array($cfg['auth'] ?? null)) {
                    $data = $cfg['auth'];
                }
            }
        }
        foreach ($data as $h => $t) {
            if (is_string($h) && is_string($t) && $t !== '') {
                $map[strtolower($h)] = str_replace(["\r", "\n"], '', $t);
            }
        }
        $key = strtolower($host);
        if (isset($map[$key])) {
            return $map[$key];
        }
        $bare = preg_replace('/:\d+$/', '', $key) ?? $key;
        return $map[$bare] ?? null;
    }

    /** 标准代理环境变量（RFC §9.3）；NO_PROXY 按 host 匹配豁免。 */
    private static function proxyFor(string $url): ?string
    {
        $isHttps = str_starts_with($url, 'https://');
        $env = getenv($isHttps ? 'HTTPS_PROXY' : 'HTTP_PROXY');
        if ($env === false || $env === '') {
            $env = getenv($isHttps ? 'https_proxy' : 'http_proxy');
        }
        if ($env === false || $env === '') {
            return null;
        }
        $noProxy = getenv('NO_PROXY') ?: getenv('no_proxy') ?: '';
        $host = parse_url($url, PHP_URL_HOST) ?? '';
        foreach (explode(',', $noProxy) as $pat) {
            $pat = strtolower(trim($pat));
            if ($pat === '' || $host === '') {
                continue;
            }
            if ($pat === '*' || $host === $pat || str_ends_with($host, '.' . ltrim($pat, '.'))) {
                return null;
            }
        }
        // http(s)://host:port → tcp://host:port（stream wrapper 形式）
        $p = parse_url($env);
        if (!isset($p['host'])) {
            return null;
        }
        $proxy = 'tcp://' . $p['host'] . ':' . ($p['port'] ?? ($p['scheme'] === 'https' ? 443 : 80));
        return $proxy;
    }

    /** 最终一次 HTTP 响应的状态码（重定向/CONNECT 代理链会有多条 HTTP/... 头，须取末条而非首条）。 */
    private static function responseStatus(?array $headers): ?int
    {
        $status = null;
        foreach ($headers ?? [] as $h) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m) === 1) {
                $status = (int)$m[1];
            }
        }
        return $status;
    }
}
