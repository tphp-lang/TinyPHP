# 标准库版图：缺口分析与路线

> 状态：**P0 + P1 已全部落地**（2026-12-21）；**Threads P0–P3 全量落地**（2026-12-23：
> 线程/锁/原子/条件同步/Event/RwLock/Once/Semaphore/Channel/线程池，15 用例 + TSan 轨道）；
> **P2 已落地 Uuid/Semver/Crypto/Io/Net 五项**（2026-12-24：Uuid v4/v5；Semver 纯 TP 全语义；
> Crypto HMAC-SHA256/constantTimeEq/CSPRNG；Io 常开流缓冲 Reader/Writer；Net TCP/UDP IPv4
> 阻塞原语——Uuid v4 同步升级 OS 熵源）；**Testing 断言库落地**（2026-12-24：纯 TP 零依赖，
> 失败即 panic + or 收集模式）。对照 TinyPHP 现有
> `lib/`、runtime 内建，与 Go / Rust / Zig / V（v0.5.3 `vlib/`）的模块划分，
> 给出「还缺哪些基础库」。原则沿用 Threads v2.1：**TP 优先；C 只在不得不或显著更快**；
> 无类型擦除。

## 1. 现状盘点

| 已有 | 覆盖 | 同类语言对应 |
| --- | --- | --- |
| **runtime 内建** | `println/print/printf`、转换 `strval/intval/...`、`cStr/strFromC/cAlloc/cFree`；字符串方法约 20 个；数组方法约 30 个 | Go 内建 + `strings`/`slices` 子集 |
| **Os** | 文件读写/目录/路径纯字符串/Process 两层 + `args/getenv/exit` | `os` + `path` + `os/exec` |
| **Sleep** | `sleep(ms)` | `time.Sleep` 的最小形态 |
| **Json** | encode/decode | `encoding/json` |
| **Net / Http** | TCP/UDP IPv4 阻塞原语（TcpListener/TcpStream/UdpSocket）+ Web 服务 + Client | `net` + `net/http` |
| **Db** | Sqlite / Mysql / Pg / Redis | `database/sql` 雏形 + 驱动 |
| **Threads** | **P0–P3 全量落地**（2026-12-23：spawn/scope + Mutex/RwLock/Once/Semaphore/CondVar/Event + AtomicInt/AtomicBool + WaitGroup + IntChan/StrChan + ThreadPool；join 错误重放、env 任务回收、退出检查，15 用例 + TSan 轨道入 CI） | `sync` + `thread` + `chan` |
| **Math / Time / Rand / Encoding / Log / Hash / Flag** | **P0 + P1 七件套**（2026-12-21 全落地）：libm 数值函数、`nowMs` + `Time` + `Duration` + ISO-8601、Park-Miller 随机、Base64/Hex、分级日志、CRC32/SHA-256（C 核心）+ SHA-1（纯 TP）、Go flag 克制形态 | `math`、`time`、`math/rand`、`encoding`、`log`、`hash`、`flag` |
| **Crypto / Semver / Io / Uuid** | **P2 四项**（2026-12-24）：HMAC-SHA256 + 常数时间比较 + CSPRNG、版本解析/比较/satisfies、Reader/Writer 缓冲流、UUID v4（CSPRNG）/ v5（SHA-1） | `crypto`、版本工具、`io`、uuid 库 |
| **Mylib** | 示例包 | — |

**字符串 / 数组内建已经够厚**（`split/trim/replace/sort/map/filter/reduce/...`），
不需要再做 `Strings`/`Slices` 库——P0/P1/P2 已补齐数值、时间、编码、日志、随机、
哈希、进程环境、加密、版本号、IO 流；剩余缺口见 §3（Net TCP 立项 + backlog）。

## 2. 对照各家（模块学什么）

| 能力域 | Go | Rust | Zig | V (`vlib`) | TP 现状 |
| --- | --- | --- | --- | --- | --- |
| 数学 | `math` | `f64` 方法 + `std::f64` | `std.math` | `math`（很全） | ✅ `Math`（libm extern 零桥） |
| 时间 | `time` | `std::time` | `std.time` | `time`（Time/Duration/格式化） | ✅ `Time`（nowMs/Time/Duration/ISO-8601）+ `Sleep` |
| 随机 | `math/rand` | `rand` | `std.rand` | `rand`（wyrand 等） | ✅ `Rand`（纯 TP Park-Miller；CSPRNG 见 `Crypto`） |
| 编码 | `encoding/*` | `std::...` 分散 | `std.base64/hex` | `encoding/base64,hex,xml,...` | ✅ `Encoding`（Base64/Hex）+ `Json`；流式/UTF-8 校验后置 |
| 日志 | `log` | `log` crate（生态） | `std.log` | `log` | ✅ `Log`（debug/info/warn/error 分级） |
| 哈希 | `hash`, `crypto/sha256` | `std::hash`, `sha2` crate | `std.hash` | `hash/crc32` 等 | ✅ `Hash`（CRC32/SHA-256 C 核心 + SHA-1 纯 TP）；无 MD5 |
| 加密 | `crypto/*` | crates | `std.crypto` | `crypto` | ✅ `Crypto`（HMAC-SHA256/常数时间比较/CSPRNG） |
| 命令行 | `flag` | clap（生态） | — | `flag`（多风格） | ✅ `Flag`（Go flag 克制形态） |
| 环境/参数 | `os.Getenv/Args` | `std::env` | `std.process` | `os.getenv/args` | ✅ `Os\args/getenv/exit`；setenv 后置 |
| 同步 | `sync` | `std::sync/thread` | `std.Thread` | `sync`（很全） | ✅ `Threads` P0–P3 全量（锁/原子/Channel/线程池） |
| IO 流 | `io` | `std::io` | `std.io` | `io.b` | ✅ `Io`（Reader/Writer + 缓冲） |
| 正则 | `regexp` | `regex` crate | — | `regex` | ❌ 不急（纯 TP bug 面大 / pcre2 重） |
| 压缩 | `compress/*` | flate2 | `std.compress` | `compress` | ❌ C 依赖重，看需求 |
| 网络 | `net` | `std::net` | `std.net` | `net` | ✅ `Net`（TCP/UDP IPv4 阻塞原语 + 超时）+ `Http` |
| 测试 | `testing` | `#[test]` | `std.testing` | `v test` | ✅ `Testing` 用户态断言库（失败即 panic + or 收集模式） |
| 集合/容器 | `container/*` | `std::collections` | ArrayList 等 | `datatypes` | ⚠️ 数组够用，树/堆/有序 map 无 |

**学什么、不学什么**：

- Go：模块小而正交、命名克制；**不学** `interface{}`/反射。
- Rust：`Duration`/`Instant` 语义、错误显式；**不学** trait 生态依赖。
- Zig：显式、零隐藏分配、`std.math` 覆盖面；**不学** comptime 依赖过重的形态。
- V：`vlib` 实用主义（flag 多风格、log、encoding 全家）；**不学** `@[has_globals]` 式全局可变。

## 3. 缺口清单（按优先级）

### P0 —— 不够这些，写不了真程序

#### 3.1 `Math`（建议命名空间 `Math`）

**缺口**：`sqrt/pow/floor/ceil/round/abs/sin/cos/atan2/hypot/exp/log`
与整数 `abs/min/max/gcd`。目前只有运算符，没有函数级数学。

**C 依赖**：**零桥接**——libm 符号（`sqrt`/`pow`/`floor`/`fabs`/…）两平台
**同名同签名**，可走 Sleep/Os 的 extern 直连模式；`#flag linux -lm`（已有先例）。

```php
use function Math\sqrt;
use function Math\floor;
use function Math\abs;

$x = sqrt(2.0) + floor($y);
```

**命名空间定案（§7-2）**：一律 `Math\` 前缀，**不做**全局内建（改内建须先动
规范 04 章；真实热点再议）。

| 内容 | 形态 |
| --- | --- |
| 浮点 | `sqrt pow floor ceil round abs sin cos tan atan2 hypot exp log` |
| 整数 | `abs min max gcd clamp`（纯 TP 或内联） |
| 常量 | `PI E`（规范 07 章常量即可） |
| 非目标 | 复数/大整数/符号计算（V 的 `math/big` 不进 P0） |

**优先级依据**：任何涉及数值的服务/工具都卡；实现成本几乎为零。

#### 3.2 `Time`

**缺口**：时间戳、持续时长、格式化/解析。Http 日志、Db 时间戳、限流、
缓存过期全要时间。

**C 依赖**：`time()` / `clock()` 是 **C 标准、两平台同名**——可 extern 直连；
高精度 `clock_gettime` ↔ `QueryPerformanceCounter` 不同名（P1 再说，
P0 用秒/毫秒粒度即可）。日期运算（闰年、月长）是**纯 TP 算法**。

```php
use function Time\nowMs;
use Time\Time;
use Time\Duration;

$t = nowMs();                          // Unix 毫秒 i64（便捷层，§7-1）
$d = Duration::fromMs(1500);
$tm = Time::fromUnixMs($t);            // 日历字段（实体层）
println(Time\formatIso($tm));          // 2026-12-21T13:00:00Z
$tm2 = Time\parseIso("...") or { error(ERR); };
```

| 内容 | 形态 |
| --- | --- |
| `nowMs(): i64` | Unix 毫秒——便捷层（**定案 §7-1**） |
| `Time` | struct：year/month/day/hour/min/sec/ms + `unixMs()` / `fromUnixMs` |
| `Duration` | 纯值：`fromMs/seconds/asMs`、加减比较 |
| 格式 | ISO-8601 子集（`formatIso`/`parseIso`）；自定义格式 P1 |
| 睡眠 | **不动** `Sleep\sleep`（**定案 §7-4**），Time 文档交叉引用，不设别名 |

**优先级依据**：与 Threads 并列的「基础时间轴」；Http/Db 反过来会用到。

#### 3.3 `Rand`

**缺口**：随机数。测试夹具、ID、采样、重试抖动都要。

**C 依赖**：**零**——wyrand/xoshiro 在纯 TP 可实现（V 的 `rand/wyrand` 同款）；
种子用 `Time\now()` 混合即可。密码学随机放 P2（`crypto/rand`）。

```php
use function Rand\int;       // int(lo, hi) → i64，[lo, hi)（定案 §7-3）
use function Rand\float;     // [0, 1)
use function Rand\bytes;     // u8[]

$port = Rand\int(10000, 20000);   // 10000..19999
```

| 内容 | 形态 |
| --- | --- |
| `int(lo, hi)` | 均匀整数，**半开 `[lo, hi)`**；`lo >= hi` → error |
| `float()` | `[0.0, 1.0)` |
| `bool()` | 便利 |
| `bytes(n)` | 伪随机字节 |
| `shuffle` / `choice` | 数组方法或自由函数 |
| seed | `seed(u64)`；默认 `Time\nowMs()` 自动播种 |
| 非目标 | 密码学 CSPRNG、分布全家桶（正态等 P2） |

**优先级依据**：实现小（~100 行 TP）、无 C、用得多。

#### 3.4 `Encoding`（Base64 / Hex）

**缺口**：`Json` 之外最常用的编解码。Token、指纹、调试输出。

**C 依赖**：**零**——Base64/Hex 是纯 TP 循环（V `encoding/base64` 同款）。

```php
use function Encoding\base64Encode;
use function Encoding\base64Decode;   // !u8[]
use function Encoding\hexEncode;
use function Encoding\hexDecode;
```

| 内容 | P0 | P1 |
| --- | --- | --- |
| Base64 | 标准 + URL-safe | 流式 |
| Hex | encode/decode | |
| UTF-8 校验 | （字符串已有 `charLength`） | 完整校验 |
| CSV / XML / INI | — | P2 |

### P1 —— 服务/CLI 常见，补上体验完整

#### 3.5 `Log`

分级日志：`debug/info/warn/error`，可配阈值、可切 stderr/stdout。
纯 TP（`println` 底座），~80 行。对齐 Go `log` / Zig `std.log` 的克制形态。

```php
Log\info("started on port " + strval($port));
Log\error("db failed: " + ERR);
```

**顺带**：Http 访问日志可选用 `Log`（可选依赖，不硬绑）。

#### 3.6 `Hash`

| 算法 | 依赖 | 用途 |
| --- | --- | --- |
| CRC32 | 纯 TP（查表） | 校验和 |
| SHA-256 | 纯 TP（~150 行）或 C（性能） | 完整性、内容寻址 |
| MD5 | 纯 TP | 兼容旧协议（标「非密码学」） |

对齐 V `hash/crc32`、Go `hash/crc32` + `crypto/sha256`。

#### 3.7 `Os` 补齐：`args` / `env` / `exit`

Os 是现成库，补缺口即可（**不要**另开 `Cli` 独占环境）：

| 函数 | C 依赖 | 说明 |
| --- | --- | --- |
| `Os\args(): string[]` | `argc/argv`——主线程已有；或 `GetCommandLine`↔`/proc` | 缺口 |
| `Os\getenv(string): ?string` | `getenv` **两平台同名** | 零桥 |
| `Os\setenv` / `unsetenv` | `putenv`/`SetEnvironmentVariable` 不同名（薄桥） | 可后置 |
| `Os\exit(int)` | `exit` 同名 | 平凡 |

#### 3.8 `Flag`（命令行解析）

Go `flag` 的克制形态（非 V 的全风格全家桶）：

```php
use Flag\Parser;

$p = new Parser("myapp");
$port = $p->int("port", 8080, "listen port");
$name = $p->string("name", "tphp", "app name");
$p->parse(Os\args()) or { error(ERR); };
```

纯 TP。依赖 `Os\args()`（3.7）。

### P2 —— 有真实需求再做

| 库 | 说明 | 备注 |
| --- | --- | --- |
| **Crypto** | HMAC、常数时间比较、CSPRNG | ✅ 已落地（HMAC-SHA256 + constantTimeEq + randomBytes，见 `doc/modules/Crypto.md`） |
| **Net（TCP/UDP）** | 自定义协议 | ✅ 已落地（TCP/UDP IPv4 阻塞原语 + connect/读写/UDP 接收超时，见 `doc/modules/Net.md`） |
| **Io** | `BufReader/Writer`、`copy` | ✅ 已落地（Reader/Writer 常开流 + 缓冲 + fflush，纯 TP 缓冲逻辑，见 `doc/modules/Io.md`） |
| **StrChannel/IntChannel** | 线程通信 | ✅ 已随 Threads P2 落地（`IntChan`/`StrChan` + spawnInt/spawnStr 返回值通道） |
| **Uuid** | v4/v5 | ✅ 已落地（纯 TP + `Hash\sha1`，见 `doc/modules/Uuid.md`） |
| **Semver** | 版本号 | ✅ 已落地（纯 TP 解析/比较/satisfies，对齐 pkg 语义，见 `doc/modules/Semver.md`） |
| **Compress** | gzip/deflate | C 依赖重（miniz 等），再议 |
| **Yaml / Toml** | 配置 | 与 Json 定位重叠，看需求 |
| **Regex** | 正则 | 纯 TP 子集 bug 面大；C 绑 pcre2 又重。**不急** |
| **容器** | 堆/双端队列/有序 map | 数组+排序够用一阵 |
| **Testing** | 用户态 `assertEq` 等 | ✅ 已落地 `lib/Testing`（2026-12-24）：纯 TP 零依赖，按类型命名断言 + or 收集模式 |

### P3 / 明确不做

| 项 | 原因 |
| --- | --- |
| ORM | Db 已有 prepared statement；ORM 是应用层 |
| 模板引擎 | 应用层 |
| GUI / 图像 | 不属基础库 |
| 协程 / async | 另一调度体系 |
| 反射 / 动态类型 | 违反 AOT 约束 |
| `sync.Map` 类型擦除容器 | 同上 |

## 4. C 依赖总表（对齐「少用 C」原则）

| 库 | C | 理由 |
| --- | --- | --- |
| **Math** | ❌ 0 | libm 同名 extern + `#flag -lm` |
| **Time** | ⚠️ ~30 行 | `time()` 同名；日期算法纯 TP |
| **Rand** | ❌ 0 | 纯 TP PRNG |
| **Encoding** | ❌ 0 | 纯 TP |
| **Log** | ❌ 0 | 纯 TP |
| **Hash** | ⚠️ C 核心 | CRC32 查表 + SHA-256 在 `hash_impl.h`（位运算 TP 缺失）；SHA-1 纯 TP 算术模拟 |
| **Os args/env** | ⚠️ 个别 | `getenv` 同名；`args` 视平台 |
| **Flag** | ❌ 0 | 纯 TP |
| **Threads** | ✅ 已落地 | bridge.c 单 C 岛（thread/mutex/cond/atomic + 任务队列/Channel 底座，见 Threads.md） |
| **Crypto** | ⚠️ 刀口小 | HMAC ipad/opad XOR + CSPRNG 平台熵源（`crypto_impl.h`）；constantTimeEq 纯 TP |
| **Io** | ⚠️ 薄桥 | `io_impl.h` FILE* 句柄 i64 过桥；缓冲逻辑纯 TP |
| **Net** | ⚠️ C 岛 | `net_impl.h` winsock/BSD socket 桥；TP 侧纯封装（Windows `-lws2_32`） |
| **Semver** | ❌ 0 | 纯 TP |
| **Uuid** | ❌ 0 | v4 用 Crypto 熵源、v5 用纯 TP SHA-1 |

**结论**：P0 四件套（Math / Time / Rand / Encoding）**几乎零 C**，
比 Threads 更轻，完全符合「TP 语言不是 C 语言」的取向；
P2 中 Crypto/Io 各有一小块 C 岛（熵源/stdio 桥），Semver/Uuid 零 C。

## 5. 落地进度

### P0 —— 2026-12-21 全部完成 ✅

| # | 库 | 提交 | 依赖 | 状态 |
| --- | --- | --- | --- | --- |
| ① | Math | `d52436e` | 零桥（libm extern） | ✅ |
| ② | Time | `4bbf26c` | `time_impl.h` 5 行 | ✅ |
| ③ | Rand | `07ac222` | 纯 TP（Park-Miller f64） | ✅ |
| ④ | Encoding | `07ac222` | 纯 TP（Base64/Hex） | ✅ |

### P1 —— 2026-12-21 全部完成 ✅

| # | 库 | 提交 | 依赖 | 状态 |
| --- | --- | --- | --- | --- |
| ⑤ | Log | `08e8ce3` | 纯 TP（println 底座） | ✅ |
| ⑥ | Os args/env/exit | `51e983c` | 零桥 | ✅ |
| ⑦ | Hash | `526978e` | C 核心（位运算 TP 缺失） | ✅ |
| ⑧ | Flag | `526978e` | 纯 TP（Go flag） | ✅ |

### P2 —— 进行中

| # | 内容 | 依赖 | 状态 |
| --- | --- | --- | --- |
| ⑨ | Uuid（v4/v5） | `Crypto\randomBytes` + 新增纯 TP `Hash\sha1` | ✅ 2026-12-23（v4 熵源 12-24 升级），见 `doc/modules/Uuid.md` |
| ⑨b | Semver 提取 / Channel 特化 / 作业队列 | — | ✅ Semver 2026-12-24（纯 TP 解析/比较/satisfies，对齐 pkg 语义）；Channel 特化与作业队列已随 Threads P2/P3 落地 |
| ⑩ | Crypto（HMAC/CSPRNG） | Hash 已有 | ✅ 2026-12-24（HMAC-SHA256 + constantTimeEq + randomBytes），见 `doc/modules/Crypto.md` |
| ⑪ | Net TCP/UDP | — | ✅ 2026-12-24（IPv4 阻塞原语，见 `doc/modules/Net.md`） |
| ⑫ | Io（Reader/Writer 缓冲流） | Os 句柄 i64 过桥 | ✅ 2026-12-24，见 `doc/modules/Io.md` |

### 并行项

| 项 | 状态 | 文档 |
| --- | --- | --- |
| **Threads** | **P0–P3 全量落地** | spawn/scope + Mutex/RwLock/Once/Semaphore/CondVar/Event + Atomic + WaitGroup + Channel + ThreadPool（15 用例 + TSan） |
| **Ui** | **P0+P1 落地** | 纯绘画 API（raylib 风格）+ TTF 中文字体（stb_truetype）+ 脏区优化，真机已跑 |
| **Android（-os android）** | **已落地**（MuMu 真机验证） | `doc/ops/android-target.md` |
| 测试规模 | 158 → 227 | P0+P1 新增 47；Ui/Android 补至 207；Threads +15；Semver/Crypto/Io +4（Uuid 随 P2 落地） |

与 **Threads** 的关系：Threads 是并发底座（**P0–P3 全量落地**）；P0 ①–④ 不依赖 Threads。
Http 计数器场景会同时用到 Threads + Math/Time。
**Ui** P0+P1 已落地：纯绘画 API（Window/Input/Theme + 20+ 绘图原语）、TTF 中文字体（stb_truetype 按需光栅化）、脏区优化，Win32+Linux+Android 窗口桥；见 `doc/modules/Ui.md`。中文渲染真机验证通过。
**Android（-os android）** 已落地：NDK clang 编译链路 + APK 打包（aapt2/zipalign/apksigner + assets 注入）+ ANativeWindow 桥 + NativeActivity 入口，MuMu/Android 15 真机验证通过；P1 全屏适配（init(0,0)）、触摸事件泵、TTF 中文（APK assets 内置 NotoSansSC——ROM CJK 字体是 CFF2 可变字体，stb 不支持）全部落地并真机验证。

## 6. 命名与目录约定（沿用既有）

```
lib/<Name>/          # 命名空间 = 目录名
  c.tp               # 仅 #include / extern / #flag / #if（若需要）
  *.tp               # 自由函数或实体类，一文件一类
```

- 自由函数：`Math\sqrt`、`Time\now`、`Rand\int`（`use function Math\sqrt;`）
- 实体：`Time\Duration`、`Flag\Parser`（`use Time\Duration;`）
- 根级免 `use` 只留给「全语言都用」的极小集（如 `Sleep`）；**不**再扩大
- 文档一律 `doc/modules/<Name>.md`，先设计后实现（Threads 同款流程）

## 7. 口径定案（2026-12-21 已拍板）

1. **时间双层**（对齐 Os 便捷/实体）：
   - `Time\nowMs(): i64` —— Unix 毫秒，最常用形态；
   - `Time\Time` struct —— 日历字段 + `unixMs()`，配 `Time\fromUnixMs` / 格式化。
2. **Math 进命名空间**：`Math\sqrt` / `Math\floor` / …（`use function Math\sqrt;`）。
   **不做**全局内建——内建名单须先改规范 04 章，等真实热点再议。
3. **`Rand\int(lo, hi)` 为半开区间 `[lo, hi)`**：与 Go/V 一致；`lo == hi` → error，
   `lo > hi` → error（边界显式报错不静默）。
4. **`Sleep` 保留不破坏**：`Sleep\sleep` 原语义不动；`Time` 文档交叉引用它，
   不另造 `Time\sleep` 别名（避免双入口）。

实现期自查（不挡设计）：SHA-256 先纯 TP，性能不够再落 C。
