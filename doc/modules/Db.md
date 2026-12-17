# Db

Sqlite 与 Mysql 数据库访问库。`Db\Sqlite` 自带 sqlite3 amalgamation（3.55，
公有领域）**零外部依赖**，三平台 + 交叉编译开箱即用；`Db\Mysql` 对接系统
libmysqlclient / MariaDB Connector/C（外部依赖，缺库即显式编译错、不静默降级）。
两后端方法签名平行对齐（鸭子约定，无虚表），共享行对象 `Db\Row`。

**防注入是底线**：全部查询走 prepared statement 参数绑定；`escape()` 仅为迁移
旧代码保留，不做字符串拼接 SQL 的官方通道。

## 激活与导入

`use` 只导入**单段名**（类/函数/常量），多段名一律全限定（规范 10 章）：

```php
use Db\Sqlite\Connection;         // 类导入 → new Connection(...)
use function Db\Sqlite\connect;   // 工厂函数导入 → connect($path)
use Db\Row;                       // 共享行对象（任一后端激活即随 lib/Db/ 载入）

$db = connect("app.db") or { println("open failed: " + ERR); return; };
```

Mysql 侧同理（`use Db\Mysql\Config; use Db\Mysql\Connection; use function
Db\Mysql\connect;`）。payload 不恒加载：`lib/Db/` 子目录层只有 `use` 命中才参与
编译链接，不用数据库的程序零体积零链接成本。

## Db\Row（共享行对象）

`query(): !Db\Row[]` 返回行数组；Row 为 class（含堆字段数组，引用语义 RC 通路）。
列取值语义（**边界显式报错不静默**）：

| 方法 | 越界/缺列 | SQL NULL | 非 NULL |
| ---- | ---- | ---- | ---- |
| `count(): int` | — | — | 列数 |
| `name(int $i): !string` | error | — | 列名 |
| `names(): string[]` | — | — | 列名数组副本 |
| `val(int $i): !string` | error | `""`（配 `isNull`） | 文本值 |
| `isNull(int $i): !bool` | error | `true` | `false` |
| `has(string $col): bool` | `false`（永不失败） | — | `true` |
| `get(string $col): !string` | error | `""` | 文本值 |
| `getNull(string $col): ?string` | **`null`** | `null` | 文本值 |
| `getInt(int $i): !i64` | error | error | 严格整串解析，非法 → error |
| `getF64(int $i): !f64` | error | error | 严格数值串解析，非法 → error |

语义说明：

- 边界报错方法均为 `!T` 签名（`error()` 只允许出现在 `!T` 函数体内，规范 15 章）。
  不写 `or` 时失败直接 panic，调用点保持干净（15 章：`!T` 不强制处理）。
- `getNull` 对**缺列与 SQL NULL 同返回 `null`**——规范 `!` 与 `?` 前缀不可组合
  （04/14 章），「缺列软 raise + NULL 值 null」无法共存于一个签名；区分缺席
  用 `has()`，或改用 `get()`（缺列 error）。
- 数值解析为严格整串语法（`"12x"` → error）；f64 支持
  `[+-]? digits [. digits] [e[+-]digits]`（不支持 inf/nan 字面与十六进浮点）。

## Db\Sqlite

```php
class Connection {
    public function __construct(string $path, int $busyTimeoutMs = 5000);
    public function open(): !void;        // 幂等：已打开直接返回
    public function isOpen(): bool;
    public function close(): void;        // 幂等：未打开为 no-op

    public function exec(string $sql, (?string)[] $params = []): !i64;
    public function query(string $sql, (?string)[] $params = []): !Db\Row[];
    public function queryOne(string $sql, (?string)[] $params = []): !Db\Row;

    public function lastInsertId(): !i64;
    public function affectedRows(): i64;

    public function begin(): !void;
    public function commit(): !void;
    public function rollback(): !void;

    public function journalMode(string $mode): !string;  // 白名单：wal/delete/…
}

function connect(string $path): !Connection;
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

### 构建说明

- Windows 一律 `SQLITE_THREADSAFE=0` 单线程构建（连接契约本就单线程，
  见「并发边界」）；POSIX 侧保留默认 serialized 构建（`-lpthread`）。
- tcc 的 win32 头缺 `GetTickCount64` 声明与 `__umulh` 内建，由 `#if tcc`
  旗标收敛：重定向 `GetTickCount`（仅随机种子熵混合一处消费）+
  `SQLITE_DISABLE_INTRINSIC`（sqlite 官方旋钮，走可移植 128 位乘法）。
- 编译成本：sqlite3.c 首次编译约 1–8 秒（按机器/编译器），之后经 `.o` 缓存
  直接链接复用（产物在**源旁边** `sqlite3.<os>-<arch>.o`，打包期随包预编译；
  只读安装目录回退用户级 `~/.tinyphp/o-cache/`，机制见 doc/ops/compiler.md）。

## Db\Mysql

```php
struct Config {
    public string $host;      // 缺省 "127.0.0.1"（connect() 判空补）
    public int $port;         // 缺省 3306（判 0 补）
    public string $user;      // 必填
    public string $password;
    public string $db;
    public string $charset;   // 缺省 "utf8mb4"（判空补）
}

class Connection {
    public function __construct(Config $config);
    // 生命周期/exec/query/queryOne/事务与 Sqlite 同签名，另加：
    public function escape(string $s): !string;    // 迁移旧代码保留，优先 prepared
    public function serverInfo(): !string;
}

function connect(Config $config): !Connection;     // new + 补缺省 + open
```

- 依赖：Linux `default-libmysqlclient-dev`（`#pkgconfig mysqlclient`；MariaDB
  Connector/C 用户改 `libmariadb` 或 `--cflag` 覆盖）；macOS Homebrew 前缀；
  Windows 约定 `vendor/` 目录（开发者自备，**git 与发布包均不带**）——
  `vendor/include`（mysql.h 及配套头）+ `vendor/lib/libmysql.lib` **静态版**。
  **产物必须零 DLL 依赖（单文件独立）**：静态宏 `MYSQL_STATIC`/`LIBMARIADB_STATIC`
  已由 c.tp 定义；DLL 导入库（MySQL 官方 Windows 只发这个）不可用——能链过
  但产物运行时依赖 `libmysql.dll`，违背独立性。静态客户端用 Connector/C 源码
  构建（MySQL `-DWITH_SSL=system` 静态目标 / MariaDB Connector/C 静态目标）；
  静态链接的系统库常见集已由 c.tp 带上（ws2_32/shlwapi/crypt32 等，系统库非
  外部依赖），缺符号按链接报错补 `--cflag -l...`。
- 带参查询走 `mysql_stmt` 参数绑定（文本绑定 + NULL 元素）；取行经桥接层
  可增长缓冲（截断自动扩容补取，长串全量传递）；取值按 `(指针, col_len)`
  经 `strFromC($p, $len)` 构造，含 NUL 字节的二进制列同样完整保留。
  无参语句走文本协议（见「参数绑定与 NULL 语义」）。
- `lastInsertId` 缓存**非零** insert_id，连接级语义与 Sqlite 一致（MySQL 客户端
  原生 `mysql_insert_id` 仅最近 INSERT/UPDATE 语句后有效，中间夹其他语句归零）。

## 参数绑定与 NULL 语义

- `$params` 类型 `(?string)[] $params = []`：空数组 = 无绑定（可省略）；元素
  `null` = SQL NULL；非空元素按**文本绑定**（sqlite 带 len + SQLITE_TRANSIENT
  复制；mysql MYSQL_TYPE_STRING）。
- **无参语句走文本协议，带参恒走 prepared**：事务控制（`START TRANSACTION`）
  等命令在 MySQL 的 prepared statement 协议不支持（MariaDB 支持，存在平台差异），
  且 `SHOW` 等命令受限——无参 = 无注入面，文本协议与 prepared 同等安全且支持
  全部命令；只要带参数绑定就必须走 prepared（防注入底线）。
- 整数/f64：调用侧 `strval($n)` 转文本绑定（元素类型恒 `?string`，`[0]` 是
  `int[]` 编译错）——SQLite 文本进 INTEGER 亲和列无损，MySQL 由服务端按目标列
  转换；f64 建议 `"%.17g"` 格式化保证往返精度。
- 多语句不支持（sqlite 桥接层拒绝尾部非注释残余；mysql 单语句天然成立）。

## 错误处理（15 章 `!T` + or{}）

全部可能失败的 API 返回 `!T`，错误消息英文、前缀 `Db\Sqlite:` / `Db\Mysql:` /
`Db\Row:`，内容拼接底层库原始消息（`sqlite3_errmsg` / `mysql_stmt_error`）：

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

    // queryOne 无行是错误；or{} 兜底值必须是 Row 类型（15 章求值规则 3）
    $one = $db->queryOne("SELECT name FROM t WHERE id = ?", ["1"]) or {
        println("no row: " + ERR);
        new Row();
    };
    $db->close();
}
```

- **`!T` 调用无隐式传播**（15 章）：函数内部调用其他 `!T` 函数必须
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
- C 侧连接槽表上限 64 个（两后端各自固定表）：满槽时 `open()` 归还句柄并软
  raise `connection slot table full`（不会留下悬空 slot id）。

## 测试与手验

| 项 | 内容 | CI |
| ---- | ---- | ---- |
| `tests/cases/lib_db_sqlite.tp` | `:memory:` 全链路：建表/绑定插入（NULL 元素与 `[]` 两形态）/事务/queryOne/NULL 列/缺列 error/getInt/getF64/lastInsertId/关闭后再操作/journalMode | ✓ |
| `tests/cases/lib_db_sqlite_err.tp` | 坏 SQL 未兜底 → `expect-panic:` | ✓ |
| `tests/cases/lib_db_row.tp` | Row 边界：越界/缺列/NULL 显式语义、严格数值解析非法 → error | ✓ |
| `tests/manual/db_mysql.tp` | Mysql 声明面冒烟：`php main.php tests/manual/db_mysql.tp --emit-c`（不进 C 编译，无需客户端库） | 手动 |
| `tests/manual/db_mysql.tp` | Mysql 运行手验：需真实 MySQL/MariaDB + 客户端库（凭据按本地改） | ✗ |

公开沙箱手验（2026-12：MySQL 9.7.2，`mysql.playground.border0.io`，Tailscale PAM
sandbox 公开测试实例）覆盖连接/serverInfo、临时表、事务提交/回滚、NULL 绑定、
prepared 与文本协议二进制 BLOB（含 NUL 全量）、escape、关闭后软 raise；测试同时
定位并修复了 SSO 变量实参在 MySQL 输入绑定层悬垂（绑定指针须拷贝持有）。凭据
以公开文档为准，不入库。
