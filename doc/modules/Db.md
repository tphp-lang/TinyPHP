# Db

Sqlite 与 Mysql 数据库访问库。`Db\Sqlite` 自带 sqlite3 amalgamation（3.55，
公有领域）**零外部依赖**，三平台 + 交叉编译开箱即用；`Db\Mysql` 对接系统
libmysqlclient / MariaDB Connector/C（外部依赖，缺库即显式编译错、不静默降级）。
分层参照 `lib/Os`（extern 直连 + class 门面）与 `lib/Http`（C payload + 槽表）；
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

**实现偏差（对照设计稿，如实标注）**：

- `getNull` 的「缺列 → error」不可表达——规范 04/14 章 `!` 与 `?` 前缀不可组合
  （`!?string` 为语法错误），「缺列软 raise + NULL 值 null」无法共存于一个签名。
  定案：缺列与 SQL NULL 同为 `null`，区分缺席用 `has()` 或改用 `get()`（缺列 error）。
- 边界报错方法均为 `!T` 签名——`error()` 只允许出现在 `!T` 函数体内（规范 15 章，
  编译强制）。不写 `or` 时失败直接 panic，调用点保持干净（15 章：`!T` 不强制处理）。
- 数值解析为严格整串语法（`"12x"` → error）；f64 简化实现支持
  `[+-]? digits [. digits] [e[+-]digits]`（不支持 inf/nan 字面与十六进浮点），
  常规值够用——强类型绑定通道（bindInt/bindF64/bindBlob）留 P2。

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

### 构建注记（Windows / tcc）

- Windows 一律 `SQLITE_THREADSAFE=0` 单线程构建：tcc 自带 win32 头无 SRWLOCK
  （Vista+），且连接契约本就单线程——二进制更小更快，语义一致。POSIX 侧保留
  默认 serialized 构建（`-lpthread`）。
- tcc 自带 win32 头另缺 `GetTickCount64` 声明与 `__umulh` 内建：经
  `#flag tcc` 重定向 `GetTickCount`（仅随机种子熵混合一处消费，截断只增熵无害）
  + `SQLITE_DISABLE_INTRINSIC`（sqlite 官方旋钮，走可移植 128 位乘法）。
- 编译成本诚实标注：tcc 编译一次 sqlite3.c 约 3–8 秒，每次编译含 Db 的程序都要
  付（.o 缓存优化留 P2）。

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
    // 生命周期/exec/query/queryOne/事务与 Sqlite 同签名（对齐矩阵），另加：
    public function escape(string $s): !string;    // 迁移旧代码保留，优先 prepared
    public function serverInfo(): !string;
}

function connect(Config $config): !Connection;     // new + 补缺省 + open
```

- 依赖：Linux `default-libmysqlclient-dev`（`#pkgconfig mysqlclient`；MariaDB
  Connector/C 用户改 `libmariadb` 或 `--cflag` 覆盖）；macOS Homebrew 前缀；
  Windows 约定 `vendor/` 目录随包（头与库开发者自放）。
- 全部查询走 `mysql_stmt` 参数绑定（文本绑定 + NULL 元素）；取行经桥接层
  可增长缓冲（截断自动扩容补取，BLOB/长串全量传递）。
- `lastInsertId` 缓存**非零** insert_id（对齐 Sqlite 连接级语义——MySQL 客户端的
  `mysql_insert_id` 仅最近 INSERT/UPDATE 语句后有效，中间夹其他语句归零）。

## 参数绑定与 NULL 语义

- `$params` 类型 `(?string)[] $params = []`：空数组 = 无绑定（可省略）；元素
  `null` = SQL NULL；非空元素按**文本绑定**（sqlite 带 len + SQLITE_TRANSIENT
  复制；mysql MYSQL_TYPE_STRING）。
- 整数/f64：调用侧 `strval($n)` 转文本绑定（元素类型恒 `?string`，`[0]` 是
  `int[]` 编译错）——SQLite 文本进 INTEGER 亲和列无损，MySQL 由服务端按目标列
  转换；f64 建议 `"%.17g"` 格式化保证往返精度（强类型绑定通道留 P2）。
- 多语句不支持（sqlite 桥接层拒绝尾部非注释残余；mysql_stmt 单语句天然成立）。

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
  `or { error(ERR); }` 转换重新失败，否则内部失败直接 panic——库内全部
  内部调用已按此收口。
- 错误路径资源安全：exec/query 失败前 statement 已收尾（finalize / stmt_close）；
  `commit/rollback` 失败不自动回滚，由调用方决定（`rollback() or {}` 兜底）。

## 并发边界（诚实标注）

- **Connection 不跨线程共享**（无锁）：Http 多工作线程场景每线程自开连接；
  sqlite Windows 侧为单线程构建，跨线程共享是契约违规。
- 全局量仅两个：槽表（C 侧，连接数级）与 slot 自增计数——open/close/exec
  必须发生在单线程；多线程连接注册的原子化留运行时补原子原语后放开（P2）。
- 事务状态（`$inTx`）是 Connection 实例字段，随「单连接单线程」约定一并约束。
- **忘记 `close()` 的连接由进程退出回收**（C 侧内存不归 RC 统计，`--mem-stats`
  不覆盖）——TinyPHP 对象 dtor 只释放字段、不能调 C 自定义逻辑，「析构自动关
  连接」做不到，如实标注。

## 测试与手验

| 项 | 内容 | 进 CI |
| ---- | ---- | ---- |
| `tests/cases/lib_db_sqlite.tp` | `:memory:` 全链路：建表/绑定插入（NULL 元素与 `[]` 两形态）/事务/queryOne/NULL 列/缺列 error/getInt/getF64/lastInsertId/关闭后再操作/journalMode，`// expect:` + `leaks=0` | ✓ |
| `tests/cases/lib_db_sqlite_err.tp` | 坏 SQL 未兜底 → `expect-panic:` | ✓ |
| `tests/cases/lib_db_row.tp` | Row 边界：越界/缺列/NULL 显式语义、严格数值解析非法 → error | ✓ |
| Mysql 声明面冒烟 | `php main.php tests/manual/db_mysql.tp --emit-c`（不进 C 编译，无需客户端库） | 手动 |
| Mysql 运行手验 | 需真实 MySQL/MariaDB + 客户端库：`tests/manual/db_mysql.tp`（凭据按本地改）——已在 MariaDB 11.8 端到端实测（建表/绑定/事务/NULL/escape/closed） | ✗（诚实标注） |

## 实现注记（编译器侧）

- **ERR 短名回退**（CheckExprTrait）：命名空间内 `or { error(ERR); }` 此前编译错
  （裸名被 Ns 限定后找不到块内注入的 `ERR`）——已修，限定名短名回退与全局回退
  同语义。
- `(?string)[] $params = []` 参数默认值依赖 defaults-rfc D1（空数组字面量可作
  参数默认值）；数组字面量实参按形参元素类型上下文定型（`["a", null]`）。

## 路线（P2，按需立项）

强类型绑定通道（`bindInt`/`bindF64`/`bindBlob`）、sqlite 目标 .o 缓存（编译提速）、
savepoint、`getIntOr(i64 $def)` 变体、多线程连接注册原子化。
