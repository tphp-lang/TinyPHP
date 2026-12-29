# RFC：struct 字面量借用字段缺 incref（堆损坏双释放）修复

> 状态：**已落地（2026-12-23）**——根因定位 + 修复 + 全量回归一日完成，见 §5。
> 起因：**立项排查**——`tests/cases/lib_os_dir` 约 50% 概率以 `0xC0000374`
> （STATUS_HEAP_CORRUPTION）崩溃（run.php 报「内存泄漏：无统计」，崩溃期 stdout
> 全缓冲未刷故无输出）；stash 对照证明与当期 Threads P3 改动无关，属既有缺陷。
> 性质：**编译器 RC 插桩缺陷**——Gen 对 struct 字面量「借用源字段」漏插 incref，
> 位拷贝 + 局部释放 = rc 少计 1 → 字段悬垂 → 调用方 unref = **二次 free**。
> 影响面：**所有** `Struct{字段: 局部/借用变量}` 且字段为堆类型（String/Array/
> 对象/含堆字段 struct）的代码路径；`Os\execute` / `Process::run` 的
> `ProcessResult{out, err}` 是最常触发的实例。
> 实测证据：本 RFC §2 排查链；修复后 lib_os_dir 10/10 零崩溃（修复前 5/10）。
> 关联：[doc/guide/closure.md](../guide/closure.md) RC 模型、规范 17 章（struct）、
> GenRcTrait `rcAssignText`（赋值路径同规则的蓝本）。

---

## 1. 问题陈述

### 1.1 现象

- `php tests/run.php lib_os_dir` 大约一半概率失败：
  `FAIL lib_os_dir（内存泄漏：无统计）`——实际是 exe 崩溃退出，
  `leaks=` 统计行没打出来（统计在退出期打印，崩在那之前）。
- 退出码 `0xC0000374` = Windows 堆完整性检查失败；崩溃时 stdout 无输出
  （全缓冲 < 4KB 未 flush），**崩溃点远晚于损坏点**。
- 崩率与环境强相关：**tcc ≈ 50%、clang ≈ 50%、gcc 0%**（gcc 堆布局恰好不触发
  检查）；clean/dirty 目录状态、加不加日志调用都影响崩否——典型的
  **堆布局敏感双释放**特征（损坏发生即刻、检测时机取决于后续堆操作）。

### 1.2 为什么既有测试没拦住

双释放的两个自由度：

1. **SSO 旁路**：String ≤23 字节内联、字面量 `is_lit`——`unref` 对其 no-op。
   输出短/为空的用例（大量 echo 类）根本走不到堆 slot，账目错误不可见；
2. **检测延迟**：普通 CRT 堆下二次 free 只是写坏空闲块元数据，**何时**被
   `RtlHeap` 检查抓到取决于堆状态——多数进程安静退出（`leaks=0` 照过），
   少数在退出期炸。CI 各轨道布局不同，全绿纯属概率。

## 2. 排查过程（可复用的方法链）

1. **排除法**：`git stash` 移除当期改动后同样 5/10 崩 → 与工作区改动无关；
   `git log` 确认本地领先提交全是 Threads/Gen、未动 Os → 既有缺陷；
2. **状态机观察**：10 连跑呈现完美交替（0, crash, 0, crash…），14/14 吻合
   「tmp 目录 clean → 崩、dirty → 过」——后来证实是**堆布局敏感**的表象，
   clean/dirty 只是改变了堆操作序列；
3. **逐步插桩**：诊断脚本复制用例、用 `Os\write` 落盘日志（stdout 全缓冲
   会吞掉崩溃前输出，`write` 落盘不受影响）——二分锁定崩点段
   （`makeDirLink`/`execute` 一带，损坏检测点）；
4. **page heap + cdb 抓现行**（决定性一步）：
   ```
            gflags /p /full /enable lib_os_dir.exe
            cdb -o -G -logo out.txt -c ".childdbg 0; g; ? @ip; kv 40; q" lib_os_dir.exe
   ```
   guard page 让**越界写当场 AV**（而非退出期才炸），栈即真凶；
   `.childdbg 0` 必须加——`Os\execute` 的 `popen` 会拉起 cmd 子进程，
   不隔离则 kv 抓到子进程初始化栈；
5. **符号化**：tcc 无 PDB，`objdump -d` 反汇编崩溃偏移 + 对照生成 C 人工识别——
   `lock xaddl`（`tphp_atomic_add32`）→ `String` 结构（`is_local@0x1c`、
   `is_lit@0x1d`、`data@0`）→ 逐帧还原为 `tphp_str_unref` →
   `tphp_rc_unref_Os_ProcessResult` → `tphp_Os_execute` 返回后调用方 unref；
6. **生成 C 定点**：`build/tests/lib_os_dir.c` 中 execute 返回构造处
   （`ProcessResult{.out = outStr, .err = errStr}`）**无 `tphp_str_ref`**，
   随后语句尾却 `tphp_str_unref(outStr/errStr)` → rc 1→0 free →
   返回值字段悬垂 → `makeDirLink` 的 `tphp_rc_unref_Os_ProcessResult(&r)`
   二次 free——账目与反汇编链完全闭合。

## 3. 根因

[GenExprTrait.php](../../src/Gen/GenExprTrait.php) `genStructLit` 字段二分：

| 字段源 | 原生成 | 账目 |
| --- | --- | --- |
| fresh（调用/concat/字面量…） | `rcHoist(..., flushable=false)` = **move** | ✅ 正确（所有权随值转移） |
| **借用（局部变量/属性/下标…）** | `genExpr($arg)` **裸文本直塞** | ❌ 位拷贝新增持有者却 **0 incref** |

赋值路径早有同规则（`rcAssignText`，[GenRcTrait.php:355-357](../../src/Gen/GenRcTrait.php)：
`!$rhsFresh → (rcRefText(rhs), rhs)`），**struct 字面量漏了这一步**——
「字段 move 入值」的注释（GenRcTrait:61）只覆盖了 fresh 半边。

**rc 账目（execute 实例）**：

```
outStr = readFile(...)        rc=1（outStr 持有）
__rv = {.out = outStr}        位拷贝，rc 仍 1（outStr 与 __rv.out 共享这 1 份）
tphp_str_unref(outStr)        rc 1→0 → free(slot)
return __rv                   __rv.out 悬垂
调用方 unref ProcessResult    对悬垂 data-8 二次 xadd
  ├─ page heap：data 页已 guard → 当场 AV（抓到的栈）
  └─ 普通堆：写坏空闲块元数据 → 退出期 RtlHeap 检查 0xC0000374
```

## 4. 修复

`genStructLit` 借用分支补 `rcRefText`（与 `rcAssignText` 同规则）：

```php
$moved = $this->isFreshProducer($arg) && $this->isHeapType($arg->type);
$text = $moved
    ? $this->rcHoist($arg, null, false)   // fresh：move（原样）
    : $this->genExpr($arg);               // 借用：裸文本（原样）
if ($this->table->isNullable($p->type)) {
    $text = $this->nullableWrap($text, $p->type, $arg);  // 先包 tag（wrap 无 ref，不双计）
}
if (!$moved && $this->isHeapType($p->type)) {
    $text = '(' . $this->rcRefText($text, $p->type) . ', ' . $text . ')';  // ← 新增
}
```

要点：

- `rcRefText` 全类型分派现成（`tphp_str_ref` 按值通吃 / `tphp_arr_ref` /
  `tphp_object_ref` / `?string`→`tphp_opt_str_ref` / struct→字段级 helper）；
- fresh 源已 move，**不再** ref（否则反向泄漏）；
- 修一处惠及全部结构体字面量路径：`Os\execute`、`Process::wait/run` 的
  `self->result = ProcessResult{...}` 等（生成 C 836/1037 两处实证）。

## 5. 验证

- `lib_os_dir` 修复后 **10/10 零崩溃**（修复前 5/10）；生成 C 见
  `.out = (tphp_str_ref(outStr), outStr)`；
- 全量：`run` **222/0**（基线恢复）、`cross` 5/0、`dot` 7/0、`pkg` 91/0、
  phpstan **No errors**；
- page heap 验证用完即关（`gflags /p /disable`），未留系统状态。

## 6. 排查资产（供复用）

- **page heap + cdb 配方**（§2-4）：堆损坏类问题的通用抓法——guard page 把
  「退出期才炸」变成「写入点当场 AV」；tcc 无符号时用 `objdump -d` +
  生成 C 对照（`lock xaddl`/`String` 偏移等特征见 §2-5）；
- **`write()` 落盘插桩**：诊断脚本绕开 stdout 全缓冲（崩溃丢输出）；
- 崩率对照表（tcc/clang 50%、gcc 0%）：**gcc 不崩 ≠ 无 bug**——布局差异
  只是没触发检测。
