# 待解决问题清单（TODO）

> 2026-12-09 Linux 稳定性/性能检查（vs webman 对比实测）发现的未决问题。
> 已修复/已结项见 git log：`8533ed5`（BOM）、`7ec015e`（POSIX TLS 分支）、`9d5092d`（并发隔离/原子化/CAS）、
> `412e5d5`（Http 边界防护）、`bcbf52b`（**P1 引用计数原子化** + CI macos-aarch64）、
> `89f01a6`（clang 警告清零）、`65151d1`（P2 性能定位结案）、
> **本次提交（.htpasswd 探测 opt-in 宏 + clang -Wunused-value 清零）**。

## ✅ P1：Linux 并发负载下间歇性段错误（已修复）

- **根因（gdb 坐实）**：引用计数 `++/--` 非原子。civetweb 多工作线程并发执行
  `dispatch` 时对 `self::$routes` 的 `tphp_arr_ref` 并发递增**丢失更新** → 某次
  `tphp_arr_unref` 把 rc 打到 0 → 路由表（Array 对象 + data 缓冲）被 free 而
  静态指针悬垂 → 后续请求读到 tcache/fastbin 元数据（fd = 块地址>>12，即崩溃
  现场的 `0x19214`/`0x1db1c` 类小值）→ `tphp_str_eq` 解引用 → SIGSEGV。
- **崩溃现场证据**（gdb 复现 dump）：routes Array 对象 `length` 字段 =
  `0x1db1c`（= 块地址>>12 的 safe-linking fd，next=NULL）、`capacity`=0、
  `refcount` 残留旧值 1 —— 典型 **fastbin freed** 特征；生成代码中
  `tphp_arr_ref(routes)` 在场（引用平衡，唯操作非原子）。
- **修复**：runtime 新增 `tphp_atomic_add32`（返回旧值）——tcc x86 走
  `lock xaddl` 内联汇编、gcc/clang 走 `__atomic_fetch_add`（排除 `__TINYC__`，
  macOS tcc 定义 `__GNUC__` 但无内建）、其余 tcc（arm64 等）走 pthread 互斥、
  exotic 编译器非原子兜底。`tphp_str_ref/unref`、`tphp_arr_ref/unref`、
  `tphp_object_ref/unref`、`tphp_weak_hold/drop/upgrade` **八处全部原子化**
  （unref 判定：旧值==1 → 减完归零 → 本线程独占释放）。
- **验证**：修复前 1 轮负载（4 路并行 curl × 1250）即 SIGSEGV；修复后
  **9 轮 × ~4700 请求全部 EXIT=0**（gdb 复现脚本 `build/probe-http/`）；
  Windows 全量 154 / cross 5 / dot 7、Linux 容器（Debian trixie + tcc 0.9.27
  同崩溃环境）全量 154 全绿。
- **顺带修复**：CI macos-aarch64 编译失败——macOS tcc 定义 `__GNUC__`
  （Darwin 目标兼容 Apple 头文件）但无 `__atomic` 内建，`prelude.h`/
  `tphp_callable.h` 的 GNUC 分支显式排除 `__TINYC__`，回落非原子/汇编路径。

## ✅ P2：Linux 单连接吞吐落后 webman 3.5 倍（已定位结案：测量方法 + 历史环境状态，非代码问题）

- **复测（2026-12-10，P1 修复后，WSL2 Docker/trixie，同方法 curl -K 单连接
  5000 req × 5 中位，payload 对齐 /t → OKMETA）**：

  | 服务 | Linux 单连接 | Windows 单连接 | Linux 4路并行(20000) | 每请求 syscall |
  | ---- | ---- | ---- | ---- | ---- |
  | 纯 C civetweb（基线） | 7309 | 7342 | 24721 | 4（recvfrom+sendto+poll+1 次必失败 stat） |
  | **TinyPHP** | **7153（97.9%）** | **6935（94.5%）** | **23724（96%）** | 4（同基线） |
  | webman | 7122 | — | 22346（**90%，并行最慢**） | ~180+（PHP 框架文件系统：openat/getdents/autoload，含启动污染） |

- **三个归因候选全部排除**：
  - ③ TPHP 每请求分配/复制成本：处理器层开销仅 **2%**（7309→7153）；
  - ① civetweb 线程池 vs Workerman 事件循环：单连接三者持平，**4 路并行
    webman 反而最慢**——同机同方法下网络栈差异不成立；
  - ② 平台差异：Linux ≈ Windows 同速，旧「Linux 慢 40%」不复现。
- **单连接 7300 rps（137µs/req）= 客户端一问一答串发的往返延迟上限**——
  4 路并行 3.4×（24k rps）证明服务端吞吐余力充足；瓶颈在测量方法本身，
  不在服务端。
- **旧数据（3720 vs 13021）不可复现**：测量于 P1 崩溃环境（并发段错误 +
  宿主负载干扰）；P1 修复后环境干净，三者同速。旧单连接/并行数字方向互相
  矛盾（单连接 webman 快 3.5×、并行 TinyPHP 快 3×），本身即失真信号。
- **顺带发现（已提供 opt-in 修复）**：civetweb 对每请求做 1 次必失败的文件存在性
  stat（`open_auth_file` 搜 `目录/.htpasswd`，civetweb.c:8791）；实测**不依赖
  document_root**（去掉仅 +1.5%，strace 下 stat 仍 200/200）。已加编译期宏
  `MG_SKIP_AUTH_PROBE`（默认不定义，行为完全不变）——带宏 strace 实测
  newfstatat **50/50 → 0**；纯 API 服务器可按 `doc/modules/Http.md` 文档
  `#flag` 启用（省 ~1.5%），依赖目录 `.htpasswd` 静态保护时勿开。
- **基准方法教训**：单连接串发测的是往返延迟而非服务端吞吐——后续基准
  应以多路并行为主指标；strace -f 下 8 线程被串行拖慢，样本用 200 req
  即可（每请求 syscall 数与样本量无关）；容器 seccomp 禁 PTRACE_SEIZE
  attach，strace 须包裹启动（杀 tracee 才能让 strace 退出并写 summary）。
- 复现材料：`build/probe-http/{cbench.c,bench.sh,bench_win.ps1,run_bench.sh,
  bench2.sh,st3.sh,st_c.sh,st_doc.sh}`（build/ 忽略，本地留存）。

## P3：低优先级待办

- ~~clang 构建的 `-Wparentheses-equality` 警告~~ **已修复**：Gen 的 equality
  （`==`/`!=`/接口比较/match 模式/内置 equals 等 11 处拼接点）不再加整体外层
  括号（操作数括号与 unary/cast/链式父上下文括号全保留，语义安全）——
  生成 C 实测 **27 → 0**，全量 154 全绿。
- ~~`max_request_size` 超限未见 413~~ **已核对属实**：civetweb 1.17 的
  `max_request_size` 仅作连接读缓冲分配尺寸（civetweb.c:20313/20321，配置解析
  21406），全源无按其拒绝请求的逻辑——框架层 411/413 防线（`Web::dispatch`）
  即为正确设计，`http_edge.tp` 已回归覆盖（413-ok/411-ok）。无需改 vendored 上游。
- **工作线程共享状态无锁**：处理器修改静态成员/引用捕获变量为数据竞争
  （TPHP 无原子原语）——语言级课题，如需并发原语可立项 `os/atomic` 库。
  附：`weak<T>::upgrade` 的 live 检查与递增间存在 TOCTOU 复活窗口（`++` 已
  原子化防丢更新，完整语义需 CAS），同属本条课题。
- ~~clang `-Wunused-value`（表达式语句的语句表达式结果未用）~~ **已修复**：
  丢弃结果的位置统一加 `(void)(...)` 前缀——ExprStmt 丢弃分支、复合赋值语句位、
  for 的 init/post 位（incdec 语句表达式 `(({ ...; __old; }))` 结果未用触发；
  对函数调用无害，`genPrintf` 返回值顺带去掉自带的 `;`）。全部 76 个测试
  生成 C + 5 个 examples `clang -fsyntax-only -Wunused-value` **0 警告**，
  全量 154 / cross 5 / dot 7 全绿。附带修复：`tmp('fp')` 前缀改为 `farr`
  （序号 16 时生成 `__fp16`，与 clang ARM 半精度浮点类型关键字冲突）。
- **clang 编译 18_cinterop_qsort 报 `-Wincompatible-function-pointer-types`
  （error）**：用例回调 `cfun(voidptr, voidptr)` 生成 `int (*)(void*, void*)`，
  与 glibc qsort 的 `int (*)(const void*, const void*)` 不匹配——tcc 仅 warning
  故 CI/全量不受影响；修法需语言层支持 const 指针参数或生成侧按 extern 原型
  强转，暂记录。

## 基准数据快照（2026-12-09，本机 Windows 10 + WSL2 Docker/Ubuntu 24.04）

> **历史数据，已被 P2 结案复测取代**（2026-12-10 三服务同速，见上表）——
> 本表为 P1 崩溃环境下的失真测量，留档对照。

| 环境 | 服务器 | 单连接（5000 req × 5 中位） | 4 路并行（5000 req） |
| ---- | ---- | ---- | ---- |
| Windows | TinyPHP（tcc-win 0.9.28rc） | 6250 rps | 13561/13987 rps |
| Windows | webman（PHP 8.5.6 select） | 7222 rps | 13897 rps |
| Linux | TinyPHP（tcc-linux 0.9.27） | 3720 rps | 28345 rps（伴随 P1 段错误） |
| Linux | webman（PHP 8.5.9 select，48 进程） | 13021 rps | 9034 rps |

- 负载形状：纯文本 OKMETA、curl keep-alive 串发、无业务逻辑——测的是
  civetweb（C 线程池）vs Workerman（PHP 事件循环）的网络栈比拼。
- Linux 并行数字伴随 P1 段错误（已修复，未复测），量级参考。
- webman 侧基准路由为临时添加（已恢复原状）。

## 复现工具与证据

- 容器：`docker run -d --name tphp-p1 -v <项目>:/tphp -w /tphp php:latest sleep infinity`
  + `apt install gdb tcc`（tcc 包提供 `/usr/lib/x86_64-linux-gnu/tcc/include` 头，
  仓库自带 Debian tcc 二进制 `tcc/tcc` 依赖它）+ `libc6-dev`。
- 脚本（build/ 为忽略目录，本地留存）：`build/probe-http/srv-gdb.tp`（10s 窗口
  gdb 用）、`load.sh`（4 路并行 curl）、`gdbcmd`（崩溃后 dump 路由表与堆特征）、
  `run_repro.sh`/`verify_fix.sh`（复现/修复验证轮跑）。
- 证据：`build/probe-http/crash-gdb-evidence.txt`（原始崩溃栈）+ 修复验证轮次
  输出（9 轮 EXIT=0）。
