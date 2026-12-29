# Db

Sqlite、Mysql、PostgreSQL 与 Redis 数据库访问库。`Db\Sqlite` **零外部依赖**，
三平台 + 交叉编译开箱即用；`Db\Mysql` 需系统 MySQL 客户端库、`Db\Pg` 需
libpq（缺库即显式编译错、不静默降级）；`Db\Redis` **零外部依赖**。
SQL 三后端方法签名平行对齐，共享行对象 `Db\Row`；Redis 为键值接口。

**防注入是底线**：全部查询走 prepared statement 参数绑定；`escape()` 仅为迁移
旧代码保留，不做字符串拼接 SQL 的官方通道。

## 激活与导入

`use` 只导入**单段名**（类/函数/常量），多段名一律全限定：

```php
use Db\Sqlite\Connection;         // 类导入 → new Connection(...)
use function Db\Sqlite\connect;   // 工厂函数导入 → connect($path)
use Db\Row;                       // 共享行对象（任一后端激活即随 lib/Db/ 载入）

$db = connect("app.db") or { println("open failed: " + ERR); return; };
```

Mysql/Pg 侧同理（`Db\Mysql\Config` / `Db\Pg\Config` 同形）；Redis 侧
`use Db\Redis\Config; use function Db\Redis\connect;`。payload 不恒加载：
`lib/Db/` 子目录层只有 `use` 命中才参与编译链接，不用数据库的程序零体积零链接成本。

## Db\Row（共享行对象）

`query(): !Db\Row[]` 返回行数组；Row 为 class（含堆字段数组，引用语义 RC 通路）。
列取值语义（**边界显式报错不静默**）：

| 方法 | 越界/缺列 | SQL NULL | 非 NULL |
| ---- | ---- | ---- | ---- |
| `count(): int` | — | — | 列数 |
| `name($i: int): !string` | error | — | 列名 |
| `names(): string[]` | — | — | 列名数组副本 |
| `val($i: int): !string` | error | `""`（配 `isNull`） | 文本值 |
| `isNull($i: int): !bool` | error | `true` | `false` |
| `has($col: string): bool` | `false`（永不失败） | — | `true` |
| `get($col: string): !string` | error | `""` | 文本值 |
| `getNull($col: string): ?string` | **`null`** | `null` | 文本值 |
| `getInt($i: int): !i64` | error | error | 严格整串解析，非法 → error |
| `getF64($i: int): !f64` | error | error | 严格数值串解析，非法 → error |

语义说明：

- 边界报错方法均为 `!T` 签名（`error()` 只允许出现在 `!T` 函数体内）。
  不写 `or` 时失败直接 panic。
- `getNull` 对**缺列与 SQL NULL 同返回 `null`**——规范 `!` 与 `?` 前缀不可组合
  （04/14 章），「缺列软 raise + NULL 值 null」无法共存于一个签名；区分缺席
  用 `has()`，或改用 `get()`（缺列 error）。
- 数值解析为严格整串语法（`"12x"` → error）；f64 支持
  `[+-]? digits [. digits] [e[+-]digits]`（不支持 inf/nan 字面与十六进浮点）。

## Db\Sqlite

```php
class Connection {
    public function __construct($path: string, $busyTimeoutMs: int = 5000);
    public function open(): !void;        // 幂等：已打开直接返回
    public function isOpen(): bool;
    public function close(): void;        // 幂等：未打开为 no-op

    public function exec($sql: string, $params: (?string)[] = []): !i64;
    public function query($sql: string, $params: (?string)[] = []): !Db\Row[];
    public function queryOne($sql: string, $params: (?string)[] = []): !Db\Row;

    public function lastInsertId(): !i64;
    public function affectedRows(): i64;

    public function begin(): !void;
    public function commit(): !void;
    public function rollback(): !void;

    public function journalMode($mode: string): !string;  // 白名单：wal/delete/…
}

function connect($path: string): !Connection;
```

- **构造器不做 IO**（与 `Http\Web` 同款）：`__construct` 只存配置，首次操作惰性
  `open`——打开失败必须发生在 `!T` 方法里才能进 `or{}`。`connect()` 工厂一步到位。
- **已显式 `close()` 的连接再操作 → 软 raise**（`error("Db\Sqlite: connection
  is closed")`）；从未打开过则惰性 open（两者可区分）。
- `exec` 返回受影响行数（逐步到 DONE 收尾，PRAGMA 等先回行的语句同样干净）；
  `queryOne` 无行 → `error("Db\Sqlite: no rows")`，业务兜底应回 `query()` 空数组。
- `journalMode` 白名单校验后拼接（PRAGMA 不走参数绑定）：`wal/delete/memory/off/
  truncate/persist/full`，返回设置后的现值。
- 事务：`begin` 重复调用 / `commit|rollback` 无事务 → error；raw SQL 事务
  （`exec("BEGIN")`）是逃生舱，可能与内部 `$inTx` 状态脱钩。

## Db\Mysql

```php
struct Config {
    public $host: string;      // 缺省 "127.0.0.1"（connect() 判空补）
    public $port: int;         // 缺省 3306（判 0 补）
    public $user: string;      // 必填
    public $password: string;
    public $db: string;
    public $charset: string;   // 缺省 "utf8mb4"（判空补）
}

class Connection {
    public function __construct($config: Config);
    // 生命周期/exec/query/queryOne/事务与 Sqlite 同签名，另加：
    public function escape($s: string): !string;    // 迁移旧代码保留，优先 prepared
    public function serverInfo(): !string;
}

function connect($config: Config): !Connection;     // new + 补缺省 + open
```

- 依赖：Linux `default-libmysqlclient-dev`（`#pkgconfig mysqlclient`；MariaDB
  Connector/C 用户改 `libmariadb` 或 `--cflag` 覆盖）；macOS Homebrew 前缀；
  Windows 约定 `vendor/` 目录随包——`vendor/include`（mysql.h 及配套头）+
  `vendor/lib/libmysql.dll`（tcc 直连 DLL 生成导入）；**运行时** `libmysql.dll`
  及其依赖（VC 运行库、旧版 MySQL 的 `libeay32/ssleay32`）需在 exe 旁或 PATH。
- 带参查询走参数绑定（文本绑定 + NULL 元素）；取行自动扩容补取，长串全量
  传递，含 NUL 字节的二进制列完整保留。无参语句走文本协议（见「参数绑定与
  NULL 语义」）。
- `lastInsertId` 缓存**非零** insert_id，连接级语义与 Sqlite 一致（中间夹
  其他语句不清零）。

## Db\Pg

PostgreSQL 连接（需系统 libpq——外部依赖，缺库即显式编译错）。

### 依赖安装

- Linux：`libpq-dev`（Debian/Ubuntu）或 `postgresql-devel`（Fedora）；
- macOS：`brew install libpq`（keg-only，编译器按 Homebrew opt 路径查找；
  其他安装位置用 `--cflag` 覆盖）；
- Windows：自备 `lib/Db/Pg/vendor/`（git 与发布包均不带）——从 PostgreSQL
  安装目录把头文件（`libpq-fe.h`、`postgres_ext.h`、`pg_config_ext.h`）拷进
  `vendor/include/`、`libpq.dll` 拷进 `vendor/lib/`。**运行时** `libpq.dll`
  及其依赖（libintl、libssl/libcrypto、VC 运行库）需在 exe 旁或 PATH
  （PostgreSQL 安装的 `bin/` 目录即可）。

### API

```php
use Db\Pg\Config;
use Db\Pg\Connection;
use function Db\Pg\connect;

$cfg = Config{host: "127.0.0.1", port: 5432, user: "app", password: "…", db: "appdb"};
$db = connect($cfg) or { error(ERR); };
$db->exec("INSERT INTO t(name) VALUES($1)", ["alice"]) or { error(ERR); };
$rows = $db->query("SELECT id, name FROM t") or { error(ERR); };
$db->close();
```

| 成员 | 签名 | 说明 |
| --- | --- | --- |
| `connect(Config): !Connection` | 工厂：判空补 host/port 后打开（`db` 空 = 库名同用户名） |
| `open() / isOpen() / close()` | 同 Sqlite/Mysql（close 幂等） |
| `exec($sql: string, $params: (?string)[] = []): !i64` | 执行并返回影响行数 |
| `query($sql: string, $params: (?string)[] = []): !Db\Row[]` | 查询全部行；无结果集语句返回空数组 |
| `queryOne($sql: string, $params: (?string)[] = []): !Db\Row` | 单行；无行 → error |
| `begin() / commit() / rollback()` | 事务（重复 begin / 无事务 commit → error） |
| `lastInsertId(): !i64` | 本会话最近序列值（`lastval()`；尚无 nextval → error） |
| `affectedRows(): i64` | 最近 exec 的影响行数（缓存值） |
| `escape($s: string): !string` | 转义（迁移旧代码保留；优先参数绑定） |
| `serverInfo(): !string` | 服务器版本串（如 `"16.16"`） |

### 与 Sqlite/Mysql 的差异

- **占位符为 PostgreSQL 原生 `$1`、`$2`…（不是 `?`）**；
- 无参语句支持多语句串（简单协议）；带参语句单条执行；
- 结果按文本协议取值，`Db\Row` 的 `getInt`/`getF64` 严格解析语义一致；
- 无 COPY、游标、预编译语句封装（有需求再议）。

## 参数绑定与 NULL 语义

- `$params` 类型 `(?string)[] $params = []`：空数组 = 无绑定（可省略）；元素
  `null` = SQL NULL；非空元素按**文本绑定**。
- **无参语句走文本协议，带参恒走 prepared**：事务控制（`START TRANSACTION`）
  等命令在 MySQL 的 prepared statement 协议不支持（MariaDB 支持，存在平台差异），
  且 `SHOW` 等命令受限——无参 = 无注入面，文本协议与 prepared 同等安全且支持
  全部命令；只要带参数绑定就必须走 prepared（防注入底线）。
- 整数/f64：调用侧 `strval($n)` 转文本绑定（元素类型恒 `?string`，`[0]` 是
  `int[]` 编译错）——SQLite 文本进 INTEGER 亲和列无损，MySQL 由服务端按目标列
  转换；f64 建议 `"%.17g"` 格式化保证往返精度。
- 多语句不支持（仅单条 SQL）。

## 错误处理（`!T` + `or{}`）

全部可能失败的 API 返回 `!T`，错误消息英文、前缀 `Db\Sqlite:` / `Db\Mysql:` /
`Db\Row:`：

```php
use Db\Sqlite\Connection;
use Db\Row;

function main(): void {
    $db = new Connection(":memory:");
    $db->exec("CREATE TABLE t(id INTEGER PRIMARY KEY, name TEXT)") or { error(ERR); };
    $db->exec("INSERT INTO t(name) VALUES(?)", ["alice"]) or { error(ERR); };

    $rows = $db->query("SELECT id, name FROM t WHERE id > ?", ["0"]) or { error(ERR); };
    for ($i = 0; $i < $rows->length(); $i++) {
        $r = $rows[$i];
        println(strval($r->getInt(0) or { error(ERR); }) + " " + ($r->get("name") or { error(ERR); }));
    }

    // queryOne 无行是错误；or{} 兜底值必须是 Row 类型
    $one = $db->queryOne("SELECT name FROM t WHERE id = ?", ["1"]) or {
        println("no row: " + ERR);
        new Row();
    };
    $db->close();
}
```

- **`!T` 调用无隐式传播**：函数内部调用其他 `!T` 函数必须
  `or { error(ERR); }` 转换重新失败，否则内部失败直接 panic。
- 错误路径资源安全：exec/query 失败前 statement 已收尾（finalize / stmt_close）；
  `commit/rollback` 失败不自动回滚，由调用方决定（`rollback() or {}` 兜底）。

## 并发边界

- **Connection 不跨线程共享**（无锁）：Http 多工作线程场景每线程自开连接；
  sqlite Windows 侧为单线程构建，跨线程共享是契约违规。
- open/close/exec 必须发生在单线程（全局量仅槽表与 slot 自增计数两处）；
  事务状态（`$inTx`）是 Connection 实例字段，随单线程约定一并约束。
- **忘记 `close()` 的连接由进程退出回收**（C 侧内存不归 RC 统计，`--mem-stats`
  不覆盖）——对象 dtor 只释放字段、不调 C 自定义逻辑，无析构自动关连接。
- C 侧连接槽表上限 64 个（Sqlite/Mysql/Pg 各自固定表）：满槽时 `open()` 归还句柄并软
  raise `connection slot table full`（不会留下悬空 slot id）；Redis 走 Net 连接无槽表。

## Db\Redis

Redis 连接（RESP2，**零外部依赖**）：`connect(Config)` + 类型化助手 +
通用 `command()`。

```php
use Db\Redis\Config;
use function Db\Redis\connect;

$cfg = Config{host: "127.0.0.1", port: 6379, password: "", db: 0};
$r = connect($cfg) or { error(ERR); };
$r->set("name", "Alice") or { error(ERR); };
$v = $r->get("name") or { error(ERR); };   // "Alice"
$r->close();
```

### API

| 成员 | 签名 | 说明 |
| --- | --- | --- |
| `connect(Config): !Connection` | 工厂：判空补 host/port；`password` 非空自动 `AUTH`，`db != 0` 自动 `SELECT` |
| `open() / isOpen() / close()` | 同其他后端（close 幂等） |
| `ping(): !string` | 状态串（`"PONG"`） |
| `get($key: string): !string` | 值；**键不存在 → error**（判在场用 `exists`，或 `command` 查 `KIND_NULL`） |
| `set($key: string, $value: string): !string` | 状态（通常 `"OK"`） |
| `del(...$keys: string): !i64` | 删除个数 |
| `exists(...$keys: string): !i64` | 存在个数 |
| `incr($key: string): !i64` / `decr($key: string): !i64` | 自增/自减后的值 |
| `expire($key: string, $seconds: int): !bool` | 是否设置过期 |
| `hset($key: string, $field: string, $value: string): !i64` | 新字段个数（字段已存在为 0） |
| `hget($key: string, $field: string): !string` | 字段值；**字段不存在 → error**（同 `get`） |
| `lpush($key: string, ...$values: string): !i64` / `rpush(...)` | 追加后列表长度 |
| `lrange($key: string, $start: int, $stop: int): !string[]` | 闭区间元素（含 stop） |
| `command(...$args: string): !Reply` | 通用命令（如 `command("TTL", "k")`）；服务器 `-ERR` → error 通道 |

### Reply（`command` 返回值）

`Reply` 为 class，字段：`kind`（见 `KIND_*` 常量）、`str`（status/error/bulk 内容）、
`num`（int 值）、`items`（array 元素，`string[]`）。

```php
use Db\Redis\Reply;
use function Db\Redis\connect;
use const Db\Redis\KIND_NULL;

$r = connect($cfg) or { error(ERR); };
$rep = $r->command("GET", "maybe-missing") or { error(ERR); };
if ($rep->kind == KIND_NULL) {
    println("missing");   // 键不存在的显式判空
}
```

### 限制

- 单连接同步使用：无管道、无 MULTI/EXEC、无 Pub/Sub、无集群（有需求再议）；
- RESP2；数组元素仅标量——嵌套数组（如 EXEC）与数组内 null（如 MGET 部分
  缺失）→ error，不静默降级；
- `get`/`hget` 的键/字段缺失为 error（非 null 返回）——需要区分「缺失」与
  「读失败」时用 `exists` 或 `command` + `KIND_NULL`；
- 连接不跨线程共享（同其他后端的单线程契约）。

## 测试与手验

| 项 | 内容 | CI |
| ---- | ---- | ---- |
| `tests/cases/lib_db_sqlite.tp` | `:memory:` 全链路：建表/绑定插入（NULL 元素与 `[]` 两形态）/事务/queryOne/NULL 列/缺列 error/getInt/getF64/lastInsertId/关闭后再操作/journalMode | ✓ |
| `tests/cases/lib_db_sqlite_err.tp` | 坏 SQL 未兜底 → `expect-panic:` | ✓ |
| `tests/cases/lib_db_row.tp` | Row 边界：越界/缺列/NULL 显式语义、严格数值解析非法 → error | ✓ |
| `tests/manual/db_mysql.tp` | Mysql 声明面冒烟：`php main.php tests/manual/db_mysql.tp --emit-c`（不进 C 编译，无需客户端库） | 手动 |
| `tests/manual/db_mysql.tp` | Mysql 运行手验：需真实 MySQL/MariaDB + 客户端库（凭据按本地改） | ✗ |
| `tests/cases/lib_db_redis.tp` | RESP2 编解码与助手：进程内 mock（预排队回复 + 请求字节回验）——ping/set/get/空值/int/大数组跨段/错误通道/幂等 close，`leaks=0` | ✓ |
| `tests/manual/db_pg.tp` | Pg 运行手验：需真实 PostgreSQL + libpq（凭据按本地改） | ✗ |
| `tests/manual/db_redis.tp` | Redis 真机手验：Docker redis（`--requirepass` + SELECT db1）——AUTH/类型化助手/WRONGTYPE/批量 del 真实语义 | ✗ |
| `tests/manual/db_docker.php` | 一键驱动：起 PG+Redis 容器 → 跑 `db_pg.tp`/`db_redis.tp` → 标记校验 → 销毁容器（`php tests/manual/db_docker.php`） | ✗ |

公开沙箱手验（2026-12：MySQL 9.7.2，`mysql.playground.border0.io`，Tailscale PAM
sandbox 公开测试实例）覆盖连接/serverInfo、临时表、事务提交/回滚、NULL 绑定、
prepared 与文本协议二进制 BLOB（含 NUL 全量）、escape、关闭后软 raise；测试同时
定位并修复了 SSO 变量实参在 MySQL 输入绑定层悬垂（绑定指针须拷贝持有）。凭据
以公开文档为准，不入库。Pg/Redis 真机手验一键驱动：`php tests/manual/db_docker.php`
（起 Docker `postgres:16-alpine` + `redis:7-alpine` → 跑 `db_pg.tp`/`db_redis.tp`
→ 标记校验 → 销毁容器；首次自动拉取镜像）。Pg 覆盖 DDL、`$1` 参数绑定、
NULL 与含 NUL 列、事务回滚、`lastval`、错误通道、escape 与幂等关闭；Redis
覆盖 `--requirepass` AUTH、SELECT db1、类型化助手、WRONGTYPE 错误通道与
批量 del/exists。
