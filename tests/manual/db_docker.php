<?php
// Docker 真机手验驱动（tests/manual/）：
//   php tests/manual/db_docker.php
// 起 PostgreSQL + Redis 容器 → 构建运行 db_pg.tp / db_redis.tp → 校验标记 → 销毁容器。
// 依赖：Docker 已运行（首次自动拉取 postgres:16-alpine、redis:7-alpine）；
// Windows 运行 Pg 需 libpq.dll 及其依赖可定位（自动探测 PostgreSQL 安装的
// bin/ 并入 PATH，见 doc/modules/Db.md）。
// 容器端口：PostgreSQL 55432、Redis 55379（与用例内 Config 一致，避开默认端口）。

$root = dirname(__DIR__, 2);

function sh(string $cmd): array
{
    exec($cmd . ' 2>&1', $lines, $code);
    return [$code, implode("\n", $lines)];
}

function mustMarkers(string $label, string $out, array $markers): bool
{
    $ok = true;
    foreach ($markers as $m) {
        if (strpos($out, $m) === false) {
            echo "[FAIL] {$label}: missing marker {$m}\n";
            $ok = false;
        }
    }
    if (preg_match('/(-failed|fail-)/', $out, $mm)) {
        echo "[FAIL] {$label}: failure output detected ({$mm[0]})\n";
        $ok = false;
    }
    if ($ok) {
        echo "[PASS] {$label} (" . count($markers) . " markers)\n";
    } else {
        echo "----- {$label} output -----\n{$out}\n---------------------------\n";
    }
    return $ok;
}

// ---- 前置：Docker 可用 ----
[$code, $out] = sh('docker info --format {{.ServerVersion}}');
if ($code !== 0) {
    echo "[FAIL] Docker 不可用（请先启动 Docker Desktop）:\n{$out}\n";
    exit(1);
}
echo "[..] Docker {$out}\n";

// ---- 清理残留容器（幂等复跑） ----
sh('docker rm -f tphp-pg tphp-redis');

// ---- 启动容器 ----
[$code, $out] = sh('docker run -d --rm --name tphp-pg -e POSTGRES_PASSWORD=test123 -e POSTGRES_DB=testdb -p 55432:5432 postgres:16-alpine');
if ($code !== 0) {
    echo "[FAIL] 启动 PostgreSQL 容器失败:\n{$out}\n";
    exit(1);
}
[$code, $out] = sh('docker run -d --rm --name tphp-redis -p 55379:6379 redis:7-alpine redis-server --requirepass test123');
if ($code !== 0) {
    sh('docker rm -f tphp-pg');
    echo "[FAIL] 启动 Redis 容器失败:\n{$out}\n";
    exit(1);
}
echo "[..] 容器已启动（pg:55432 redis:55379），等待就绪...\n";

// ---- 就绪等待（各 60s 上限） ----
$ready = true;
for ($i = 0; $i < 60; $i++) {
    [$pc] = sh('docker exec tphp-pg pg_isready -U postgres');
    [$rc, $ro] = sh('docker exec tphp-redis redis-cli -a test123 ping');
    if ($pc === 0 && strpos($ro, 'PONG') !== false) {
        $ready = true;
        break;
    }
    $ready = false;
    sleep(1);
}
if (!$ready) {
    sh('docker rm -f tphp-pg tphp-redis');
    echo "[FAIL] 容器 60s 内未就绪\n";
    exit(1);
}
echo "[..] 服务就绪\n";

// ---- Windows：把 PostgreSQL bin/ 并入 PATH（libpq.dll 及其依赖） ----
if (PHP_OS_FAMILY === 'Windows') {
    $bins = glob('C:/Program Files/PostgreSQL/*/bin') ?: [];
    rsort($bins);
    if ($bins) {
        putenv('PATH=' . $bins[0] . ';' . getenv('PATH'));
        echo "[..] PATH += {$bins[0]}\n";
    } else {
        echo "[WARN] 未探测到 PostgreSQL 安装，Db\\Pg 运行时依赖可能缺失（见 Db.md）\n";
    }
}

$pass = true;

// ---- 跑用例（构建 + 运行，输出含标记） ----
[$code, $pgOut] = sh('php main.php run tests/manual/db_pg.tp');
$pass = mustMarkers('Db\\Pg (postgres:16-alpine)', $pgOut, [
    'pg-open', 'pg-version', 'pg-ddl', 'pg-insert', 'pg-insert2',
    'pg-select', 'pg-count', 'pg-tx-rollback', 'pg-lastid', 'pg-affected',
    'pg-error-caught', 'pg-escape', 'pg-close',
]) && $pass;

[$code, $rdOut] = sh('php main.php run tests/manual/db_redis.tp');
$pass = mustMarkers('Db\\Redis (redis:7-alpine, AUTH+SELECT)', $rdOut, [
    'redis-open', 'redis-ping', 'redis-set-get', 'redis-null', 'redis-incr',
    'redis-expire', 'redis-hset-hget', 'redis-lrange', 'redis-wrong-type',
    'redis-del-exists', 'redis-close',
]) && $pass;

// ---- 收尾：销毁容器 + 清理产物 ----
sh('docker rm -f tphp-pg tphp-redis');
@unlink($root . '/db_pg.exe');
@unlink($root . '/db_redis.exe');
echo "[..] 容器已销毁\n";

echo $pass ? "ALL PASS\n" : "FAILED\n";
exit($pass ? 0 : 1);
