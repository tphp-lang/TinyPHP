# Db 标准库设计稿：Sqlite 与 Mysql

> 状态：**设计稿（评审中，未实现）**；2026-12-16 对照规范与编译器实测核对修订
> （路径基准/参数类型死锁/struct 默认值缺陷等，见 §6/§12）。
> 目标：新增 `lib/Db/` 安装库，提供 `Db\Sqlite` 与 `Db\Mysql` 两个数据库访问命名空间。
> 参照：`lib/Os`（extern 直连、自由函数为原语 + class 门面）、`lib/Http`（自带 C payload +
> C 侧槽表规避句柄入属性限制）；分层思路参考 V 语言 `vlib/db`（Connection / Row 归一化、
> 后端各自独立模块），**不走 Json 的编译器内建路线**——Db 是纯 .tp 库，零内核特判。

---

## 1. 目标与非目标

**目标（首版）**

- `Db\Sqlite`：自带 sqlite3 amalgamation 源码，**零外部依赖**，三平台 + 交叉编译全可用；
- `Db\Mysql`：对接系统 libmysqlclient / MariaDB Connector/C（外部依赖，开发者自装）；
- prepared statement 参数绑定（防注入是底线，不做字符串拼接查询的官方通道）；
- 统一的 `Db\Row` 行对象与错误处理（`!T` + `or{}`）；
- 显式事务（begin / commit / rollback）。

**非目标（首版不做）**

- 连接池（TinyPHP 无协程/线程调度原语，单连接串行使用是默认形态）；
- ORM、schema 迁移、`Db\Value` 动态类型；
- savepoint、多语句（multi-statement）、SSL/TLS 连接参数透传（Mysql 后续按需）；
- 跨库统一 `Db\Driver` 接口——两后端方法签名平行对齐（鸭子约定 + 文档矩阵），
  不引入接口虚表间接；是否抽 `Db\Conn` 接口留作开放问题（§12）。

## 2. 目录结构与激活方式

```
lib/
  Db/
    Row.tp              # namespace Db; class Row（共享行对象）
    Sqlite/
      Sqlite.tp         # namespace Db\Sqlite; class Connection + connect() 工厂
      c.tp              # extern 声明 + #include/#flag（payload 声明面）
      sqlite_opt.c      # C 桥接助手（槽表 + SQLITE_TRANSIENT 绑定封装，参照 http_opt.c）
      sqlite_opt.h
      sqlite3/          # amalgamation（sqlite3.c / sqlite3.h，公有领域，随包分发）
    Mysql/
      Mysql.tp          # namespace Db\Mysql; class Connection + connect(Config) 工厂
      c.tp              # extern 声明 + #include/#flag
      mysql_opt.c       # C 桥接助手（槽表 + mysql_options 魔数封装）
      mysql_opt.h
      mysql_compat.h    # Windows/版本差异兼容（参照 vlib/db/mysql 的做法）
```

激活（安装库自动加载，规范 10 章 + doc/ops/compiler.md）：

- `use Db\Sqlite;` → 前缀逐段命中 `lib/Db/`（载入 `Row.tp`）→ 命中 `lib/Db/Sqlite/`
  （载入全部 .tp 与其 C payload）；
- `use Db\Mysql;` 同理；
- 共享类型 `Db\Row` 随任一后端激活而可用，用户侧类型引用写 `Db\Row`（全限定）或
  `use Db\Row;` 后写 `Row`。

**payload 不恒加载**：`lib/Db/` 是子目录层，只有 `use` 命中才参与编译链接——
不用数据库的程序零体积零链接成本（与 `lib/Json.tp` 的 use 触发同机制）。

## 3. C 依赖策略

### 3.1 Sqlite：自带 amalgamation（零外部依赖）

```php
// lib/Db/Sqlite/c.tp（要点）
#include "Db/Sqlite/sqlite3/sqlite3.h"; // 相对 lib/ 根（激活时 -I{TPHP_LIB} 自动加入）
#flag "sqlite3/sqlite3.c";              // 相对本文件目录（c.tp 在 lib/Db/Sqlite/）→ 绝对路径
#flag "sqlite_opt.c";                   // 槽表/绑定桥接助手（同目录）
#flag linux -lm;
```

> 路径基准（规范 18 章 §4 + compiler.md，实测核对 2026-12-16）：`#include` 的本地头
> 走 `-I{TPHP_LIB}`（= `lib/` 根）搜索 → 写 `Db/Sqlite/sqlite3/sqlite3.h`；
> `#flag` 引号路径以**声明文件所在目录**解析 → 写 `sqlite3/sqlite3.c`。
> 两者基准不同，勿混写（早期稿把 include 写成 `sqlite3/sqlite3.h`、flag 写成
> `Sqlite/sqlite3.c`，两条都定位不到文件）。

- amalgamation 为公有领域单文件（约 25 万行），**随发布包真文件分发**，
  windows/linux/darwin + 交叉编译全部开箱即用；
- 选 `.c` 源而非预编译 `.o`：交叉编译（`-os`/`-arch`）时源码自动跟随目标架构，
  `.o` 则必须按目标预置一套；
- **诚实标注成本**：tcc 编译一次 sqlite3.c 约 3–8 秒（无优化单遍），每次编译含 Db
  的程序都要付；后续可按目标缓存 .o（`#flag "sqlite3.o"` 透传链接）作为优化项（P2）。
- 线程安全：amalgamation 默认 `SQLITE_THREADSAFE=1`（serialized），单连接仍约定
  单线程使用（§10）。

### 3.2 Mysql：系统客户端库（外部依赖，显式声明）

```php
// lib/Db/Mysql/c.tp（要点）
#include "mysql.h";
#flag -lmysqlclient;
#if windows {
    // Windows 无包管理器惯例：约定 vendor 目录随包（开发者放入头与库）
    #flag -I{TPHP_LIB}/Db/Mysql/vendor/include;
    #flag -L{TPHP_LIB}/Db/Mysql/vendor/lib;
    #flag -llibmysql;
}
#elseif darwin {
    // Homebrew 默认前缀；其他安装位置用 --cflag 覆盖
    #flag -I/opt/homebrew/include;
    #flag -L/opt/homebrew/lib;
}
#else {
    #pkgconfig mysqlclient;   // Linux：default-libmysqlclient-dev 提供
}
```

- **缺库即显式编译错**（`#include` 找不到头 / 链接失败），不做静默降级；
- MariaDB Connector/C 的 C API 兼容（`libmariadb`），其 pkg-config 名为 `libmariadb`，
  用户改一行 `#pkgconfig` 或 `--cflag` 即可（见 §12 开放问题 2）；
- `mysql_compat.h`：处理 Windows/旧版头差异（如 `my_socket`、`mysql_debug` 声明），
  参照 `vlib/db/mysql/mysql_compat.h` 的收敛手法。

## 4. 句柄生命周期：C 侧槽表（关键设计）

**约束**：规范 18 章 §6——C 句柄（`C_sqlite3` / `MYSQL` 等 `C_` 句柄、指针族）
**不能存入对象属性**（借用悬垂风险，编译错）。`Http` 的解法是 C 侧单槽全局
（`http_opt.c` 的 `ctx_set/ctx_get`）；数据库需要支持多连接，升级为**槽表**：

```c
/* 通用槽表（实现放各后端 *_opt.c，逻辑同源；id -> void* 动态数组 +
 * 线性查找——连接数少，O(n) 无所谓）
 * ⚠ 符号必须分后端命名（tphp_db_sqlite_slot_* / tphp_db_mysql_slot_*）：
 * 两份 *_opt.c 若用同名 tphp_db_slot_*，同时 use 两后端时 duplicate
 * symbol 链接错（C 全局符号无匿名空间）。 */
void  tphp_db_sqlite_slot_set (int64_t id, void* handle);  /* 注册（open 后） */
void *tphp_db_sqlite_slot_get (int64_t id);                /* 取用（无则 NULL） */
void *tphp_db_sqlite_slot_take(int64_t id);                /* 取出并清槽（close 路径） */
```

TPHP 侧声明面（`c.tp`，规范 18 章白名单数值写 `i64` 而非 C 的 `int64_t`）：

```php
extern fn C_tphp_db_sqlite_slot_set(i64 $id, voidptr $handle): void;
extern fn C_tphp_db_sqlite_slot_get(i64 $id): ?voidptr;
extern fn C_tphp_db_sqlite_slot_take(i64 $id): ?voidptr;
```

- TPHP 侧 `Connection` 对象只持有 `i64 $slot`（进程内自增 id，TPHP 静态计数器），
  **C 句柄全程活在 C 侧**，18 章 §6 零违规；
- 每次操作：`C_tphp_db_sqlite_slot_get($slot)` 取句柄（**局部中转借用，合法**）→ 传给
  `C_sqlite3_*` extern → 用完即弃；
- `close()`：`take` 取出句柄 → `sqlite3_close_v2` / `mysql_close` → 槽位清空；
  已 close 的连接再操作 → C 侧 get 得 NULL → TPHP 侧软 raise
  `error("Db\\Sqlite: connection is closed")`（不用后即悬垂，显式报错）；
- **边界诚实标注**：忘记 `close()` 的连接由进程退出回收（C 侧内存不归 RC 统计，
  `--mem-stats` 不覆盖）；TinyPHP 对象 dtor 只释放字段、不能调 C 自定义逻辑，
  「析构自动关连接」做不到，文档明示。

## 5. TPHP 侧 API 总览

### 5.1 Sqlite

```php
namespace Db\Sqlite;

class Connection {
    // ---- 生命周期 ----
    public function __construct(string $path, int $busyTimeoutMs = 5000);
    public function open(): !void;        // 幂等：已打开直接返回
    public function isOpen(): bool;
    public function close(): void;        // 幂等：未打开为 no-op

    // ---- 执行与查询（未打开时惰性 open，失败软 raise） ----
    // 参数类型定案见 §6：(?string)[] = []，元素 null = SQL NULL
    public function exec(string $sql, (?string)[] $params = []): !i64;      // 受影响行数
    public function query(string $sql, (?string)[] $params = []): !Db\Row[];
    public function queryOne(string $sql, (?string)[] $params = []): !Db\Row; // 无行 → error

    // ---- 元信息 ----
    public function lastInsertId(): i64;
    public function affectedRows(): i64;

    // ---- 事务 ----
    public function begin(): !void;       // BEGIN
    public function commit(): !void;
    public function rollback(): !void;

    // ---- Sqlite 特有 ----
    public function journalMode(string $mode): !string;  // "wal"/"delete"/... 返回现值
}

/** 便利工厂：new + open，失败软 raise（自由函数为原语，参照 Os\File 模式） */
function connect(string $path): !Connection;
```

### 5.2 Mysql

```php
namespace Db\Mysql;

/** 连接配置（17 章值语义 struct，纯传参）
 *  注：struct 字段默认值缺陷已由 defaults-rfc D2 修复（2026-12-16，§12-7 已解），
 *  现在可直接写 `= expr`；当前仍按本稿定案把缺省补值统一放 connect() 工厂（值语义改副本）。 */
struct Config {
    public string $host;       // 缺省 "127.0.0.1"（connect() 判空补）
    public int $port;          // 缺省 3306（判 0 补）
    public string $user;       // 必填
    public string $password;
    public string $db;
    public string $charset;    // 缺省 "utf8mb4"（判空补）；经 mysql_options 在 real_connect 前设置
}

class Connection {
    public function __construct(Config $config);
    // 其余方法与 Sqlite 同名同签名（§5.3 对齐矩阵），另加：
    public function escape(string $s): !string;   // mysql_real_escape_string（惰性 open，失败软 raise）
    public function serverInfo(): !string;
}

/** 工厂：new + 判空补缺省（host/port/charset）+ open，失败软 raise */
function connect(Config $config): !Connection;
```

### 5.3 两后端对齐矩阵（同签名 = 可互换的调用面）

| 方法 | Sqlite | Mysql | 说明 |
| ---- | ------ | ----- | ---- |
| `open / isOpen / close` | ✓ | ✓ | 语义一致 |
| `exec(sql, params): !i64` | ✓ | ✓ | 受影响行数 |
| `query(sql, params): !Db\Row[]` | ✓ | ✓ | 空数组 = 空结果集 |
| `queryOne(sql, params): !Db\Row` | ✓ | ✓ | 无行 → `error("no rows")` |
| `lastInsertId / affectedRows` | ✓ | ✓ | i64 |
| `begin / commit / rollback` | ✓ | ✓ | MySQL 映射 START TRANSACTION |
| `journalMode` | ✓ | — | sqlite 特有 |
| `escape / serverInfo` | — | ✓ | mysql 特有 |

## 6. 参数绑定与 NULL 语义（防注入是底线）

- `$params` 类型 `(?string)[] $params = []`：空数组 = 无绑定；元素 `null` = SQL NULL；
  非空元素按**文本绑定**（`sqlite3_bind_text` 带 len / `mysql_stmt` MYSQL_TYPE_STRING）；
- **类型定案与编译器前置（实测核对 2026-12-16）**——「数组本身可空 + 元素可空」
  在当前类型系统**不可直接表达**，逐条实测：

  | 写法 | 结果 |
  | ---- | ---- |
  | `?string[] $params = null` | 编译过，但元素类型非空——`["a", null]` 编译错，**表达不了 SQL NULL** |
  | `?((?string)[])` / `?(?string)[]` | 解析错（`?` 后不接受 `(` 分组） |
  | `(?string)[] $params = null` | 类型错（数组不可空，null 装不进） |
  | `(?string)[] $params = []` | ~~类型对，但 `parameter default must be a scalar or null literal`~~ **已解**（defaults-rfc D1，2026-12-16）：空数组字面量可作参数/属性默认值；数组字面量实参（`["a"]`、`["a", null]`）按形参元素类型上下文定型 |

  定案 `(?string)[] $params = []` 的编译器前置**已落地**（defaults-rfc D1，
  2026-12-16）——`[]` 默认可省略，数组字面量实参可按形参元素类型传
  （`["a"]` / `["a", null]` 均通过，调用位上下文定型为同批修复）。
- 整数/f64：调用侧 `strval($n)` 转文本绑定，或直接写字面量（`["0"]`——元素类型
  恒为 string，`[0]` 是 `int[]` 编译错，实测）——SQLite 文本进 INTEGER 亲和列无损
  （64 位整数全量保留），MySQL 由服务端按目标列类型转换；f64 同理（建议
  `"%.17g"` 格式化保证往返精度，或等 P2 的强类型绑定通道）；
- **边界诚实标注**：文本绑定有逐次转换成本；`i64` 极值、二进制 BLOB（string 二进制
  安全、C 桥接按 len 全量传递）首版可用但强类型绑定（bindInt/bindF64/bindBlob）
  在 P2 提供专用通道；**不做也不文档化字符串拼接 SQL 的官方通道**（Mysql 的
  `escape` 仅为迁移旧代码保留，注释标注「优先 prepared」）。

## 7. Db\Row 设计

**为什么是 class 不是 struct**：`Row` 含 `string[]` 堆字段，而「元素为堆字段 struct
的数组」被 Checker 拒绝（doc/guide/type.md §数组：struct 字段级引用计数属后续阶段）——
`query(): !Row[]` 必须要求 Row 为引用语义。`Http\Web` 用平行静态数组绕过 struct 限制，
本库直接用 class（`Row[]` 元素走对象 unref 通路，完整 RC 支持）。

```php
namespace Db;

class Row {
    // ---- 列元信息 ----
    public function count(): int;             // 列数
    public function name(int $i): string;     // 列名（越界 → error）
    public function names(): string[];        // 列名数组

    // ---- 取值（NULL 显式化，参照用户偏好：边界显式报错不静默） ----
    public function val(int $i): string;      // 文本值；NULL → ""（配 isNull 用）
    public function isNull(int $i): bool;     // 显式判 NULL
    public function has(string $col): bool;   // 列是否存在
    public function get(string $col): string; // 按列名；**缺列 → error**（不静默 ""）
    public function getNull(string $col): ?string;  // 缺列 → error；NULL 列 → null
    public function getInt(int $i): i64;      // 文本转 i64（strtol，非法 → error()，见下）
    public function getF64(int $i): f64;      // 文本转 f64（同上）
}
```

- 两后端 Row 同一实现（sqlite 有 `sqlite3_column_type` 判 NULL；MySQL 文本协议
  统一 `isNull = (指针 == NULL)`），对上层 API 完全一致；
- `getInt/getF64` 的非法文本策略：**首版定 `getInt` 转换失败 → `error()`**（显式
  报错原则）；如嫌吵可后补 `getIntOr(i64 $def)` 变体——见 §12 开放问题 3。

## 8. 错误处理（15 章 `!T` + or{}）

全部可能失败的 API 返回 `!T`，错误消息英文、前缀 `Db\Sqlite:` / `Db\Mysql:`，
错误内容拼接底层库原始消息（`sqlite3_errmsg` / `mysql_error`）：

```php
use Db\Sqlite;

function main(): void {
    $db = Sqlite\connect("app.db") or { println("open failed: " + ERR); return; };

    $db->exec("CREATE TABLE t(id INTEGER PRIMARY KEY, name TEXT)") or { error(ERR); };
    $db->exec("INSERT INTO t(name) VALUES(?)", ["alice"]) or { error(ERR); };

    // 参数元素须为 string：整数显式转文本（§6；[0] 是 int[] 会类型错，实测）
    $rows = $db->query("SELECT id, name FROM t WHERE id > ?", ["0"]) or { error(ERR); };
    for ($i = 0; $i < $rows->length(); $i++) {
        $r = $rows[$i];
        println(strval($r->getInt(0)) + " " + $r->get("name"));
    }

    // queryOne：无行是错误。or{} 兜底值必须是 Row 类型（15 章求值规则 3），
    // 字符串兜底是编译错——转 panic 用 error(ERR)，要业务兜底应回 query() 空数组
    $one = $db->queryOne("SELECT name FROM t WHERE id = ?", ["1"]) or { error(ERR) };
    println($one->get("name"));

    $db->close();
}
```

错误路径资源安全：`exec/query` 失败时 statement 已 `finalize`（TPHP 侧 defer 语义
由代码路径保证：step 循环用完即 finalize，错误提前 return 前显式收尾）；
事务中 `commit/rollback` 失败不自动回滚——由调用方决定（文档示例展示
`rollback() or {}` 兜底写法）。

## 9. 完整用法示例（设计验收基准，落地后进 tests/cases）

> 无参调用（`exec($sql)`）依赖 §6 默认值前置；降级形态下显式传 `[]`。

```php
// examples/db_demo.tp —— sqlite :memory: 全链路
use Db\Sqlite;

function main(): void {
    $db = new Sqlite\Connection(":memory:");   // 构造不 IO（见 §10 注）

    $db->exec("CREATE TABLE user(id INTEGER PRIMARY KEY, name TEXT, score REAL)") or { error(ERR); };

    $db->begin() or { error(ERR); };
    $db->exec("INSERT INTO user(name, score) VALUES(?, ?)", ["alice", "98.5"]) or { error(ERR); };
    $db->exec("INSERT INTO user(name, score) VALUES(?, ?)", ["bob", "61"]) or { error(ERR); };
    $db->commit() or { error(ERR); };

    println("rows=" + strval($db->affectedRows()));
    println("lastid=" + strval($db->lastInsertId()));

    $r = $db->queryOne("SELECT * FROM user WHERE name = ?", ["alice"]) or { error(ERR); };
    println($r->get("name") + " score=" + strval($r->getF64(2)));

    $db->close();
}
```

> **构造器不做 IO**（与 `Http\Web` 同款决策）：`__construct` 只存配置，首次操作惰性
> `open`。原因：TinyPHP 构造器无 `!self` 失败通道，构造失败无法软 raise——打开失败
> 必须发生在 `!void`/`!T` 方法里才能进 `or{}`。`connect()` 工厂函数提供一步到位写法。

## 10. 并发边界（诚实标注）

- **Connection 不跨线程共享**（无锁）：Http 多工作线程场景下每线程自开连接；
  sqlite serialized 模式下 technically 安全但性能塌陷，约定层面直接禁止；
- 全局量仅两个：槽表（C 侧，连接数级别）与 slot 自增计数（open 路径，短暂窗口）——
  首版明确「open/close/exec 必须发生在单线程」；多线程连接注册的原子化留待
  运行时补原子原语后放开（P2，依赖 RC 原子基础设施已有，工作量小）；
- 事务状态（`$inTx: bool`）是 Connection 实例字段，随「单连接单线程」约定一并约束。

## 11. 测试计划

| 项 | 内容 | 进 CI |
| ---- | ---- | ---- |
| `tests/cases/lib_db_sqlite.tp` | `:memory:` 全链路：建表/绑定插入（含 NULL 元素绑定与空参 `[]` 两形态）/事务/queryOne/NULL 列/缺列 error/getInt/lastInsertId，`// expect:` 断言输出 + `leaks=0` | ✓ |
| `tests/cases/lib_db_sqlite_err.tp` | 错误路径：坏 SQL → `expect-panic:`（or{} 未兜底）；closed 后操作 → 软 raise | ✓ |
| `tests/cases/lib_db_row.tp` | Row 边界：`name(99)` 越界 error、`get` 缺列 error、`isNull` | ✓ |
| Mysql 编译冒烟 | 无服务器依赖的 `--emit-c` 用例（不链接）验证声明面语法 | 视 CI 环境 |
| Mysql 运行用例 | 需要真实 server + 客户端库，**不进 CI**；本地手验，文档给手验脚本 | ✗（诚实标注） |

## 12. 开放问题（请拍板）

1. **`Db\Conn` 公共接口**：首版不做（无虚表开销、文档矩阵对齐），还是直接上接口
   为将来换后端留缝？——倾向不做，接口在静态单程序里收益低；
2. **Mysql POSIX 侧 pkg-config 名**：默认 `mysqlclient`（Oracle 官方客户端），
   MariaDB 用户改 `libmariadb`。是否要做成两个都试？`#pkgconfig` 失败即编译错、
   无 fallback 机制——建议首版固定 `mysqlclient`，文档写明改法；
3. **`getInt/getF64` 非法文本**：~~error() 还是返回 0/0.0~~ **已定案 `error()`**
   （显式报错原则，§7 落定；`getIntOr` 变体留 P2，此条仅存档）；
4. **sqlite amalgamation 版本**：取当前稳定 3.4x 最新版，确认随包体积（约 +9MB
   源码）可接受；
5. **`Db\Row` 归属**：放 `lib/Db/Row.tp`（`namespace Db`，任一后端激活自动可用），
   还是在两后端各自复制一份避免 `Db` 中间层？——倾向前者，中间层 `Db` 命名空间
   也为将来 `Db\Pool`、`Db\Conn` 接口留位；
6. **参数默认值编译器前置（P0 依赖，§6）**：~~放开 `[]` 空数组字面量作参数默认值~~
   **已解**（defaults-rfc D1，2026-12-16）：参数/属性/接口属性默认值接受 `[]`，
   数组字面量实参按形参元素类型上下文定型；§6 探针用例落 `tests/cases/04_param_default_empty_array.tp`；
7. **struct 字段默认值不生效（编译器缺陷，Db 之外的通用问题）**：~~实测 2026-12-16~~
   **已修**（defaults-rfc D2，2026-12-16）：`zeroValue` + `genStructLit` 接通字段默认值
   （默认值优先、零值兜底，四路径一致），用例 `tests/cases/17_struct_field_default.tp`。
   本稿 Config 的 connect() 判空补缺省仍保留（不依赖隐式默认）；
8. **编译器类型显示歧义（顺带发现）**：`?string[]` 一词两义（`?(string[])` 数组
   可空 vs `(?string)[]` 元素可空），实测类型错信息出现 `expected ?string[],
   got ?string[]`——不阻塞本库，报编译器侧改进。

## 13. 实现拆步

| 阶段 | 内容 | 验收 |
| ---- | ---- | ---- |
| P0 前置 | 编译器放开 `[]` 作参数默认值（§12-6；跳过则用降级形态） ✅ 已完成（defaults-rfc D1，2026-12-16） | 本稿 §6 探针用例过 |
| P0 | 槽表 C 助手（符号分后端，§4）+ Sqlite：Connection 生命周期/exec/query/queryOne/Row/事务 | `lib_db_sqlite.tp` 全绿 + 158 用例零回归 |
| P1 | Mysql：Config/Connection 全套对齐 + escape + compat 头 + connect() 判空补缺省（§5.2） | 本地（有 server）手验 + 编译冒烟 |
| P2 | 强类型绑定通道（bindInt/bindF64/bindBlob）、sqlite .o 缓存、savepoint、`getIntOr` 变体 | 按需立项 |
| 文档 | 实现后把本稿转正式 `doc/modules/Db.md` + README 文档导航加行 | — |
