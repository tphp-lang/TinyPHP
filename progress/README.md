# TPHP 语法重构 — 进度与交接

本目录记录重构的**进度、日志、任务**，供下次接手的开发者或 AI 快速恢复上下文。

## 接手须知（按顺序读）

1. **[../doc/refactor-plan.md](../doc/refactor-plan.md)** — 完整执行计划：范围（纳入/移除/保留清单）、
   11 个阶段的任务分解、验证策略、规范未定义项的实现决策表、风险与验收清单。
   **这是唯一事实来源**，动手前必须通读第二、四、六节。
2. **[progress.md](progress.md)** — 当前进度总览与关键提交。
3. **[tasks.md](tasks.md)** — 当前阶段的详细任务与未决事项。
4. **[issues.md](issues.md)** — 问题台账：全部已知问题按 P1/P2/P3 分级（解决后移入留痕区）。
5. **[log.md](log.md)** — 按日期的工作日志（只追加，不删改历史）。
6. `git log --oneline -10` — 实际提交历史。

## 硬性规则

- **语法严格按 `c:\project\tphp\TinyPHPGrammar` 17 章 + 管道 `|>`（占位符 `##`）**，
  规范没写的一律不加；规范未定义处按计划第六节决策表处理，不擅自新增决策。
- **MinPHP 仓库（c:\project\tphp\MinPHP）保持原样**，只作架构参考，不得在其中改动或提交。
- 提交只在本仓库本地执行，**push 由用户自行操作**。
- 每个阶段结束：跑全部测试（下方命令）→ 全绿 → 本地提交 → 更新本目录 progress.md 与 log.md。

## 测试与环境

```powershell
# 要求 PHP >= 8.4；路径因机器而异，用本机 php.exe 的完整路径替换 $php
# （Git Bash 下同样以完整路径调用，如 /c/env/.../php.exe）
$php tests/run.php      # 主用例（tests/cases/*.tp，expect 注释格式）
$php tests/cross.php    # 交叉编译
$php tests/dot.php      # `.` 指令
```

- 阶段 2~8 期间旧用例在 `tests/legacy/`（不参与运行，阶段 9 重建时参考）；
  运行中的用例是 `tests/cases/` 下的**累积冒烟用例**。
- 提交信息用中文「阶段N：…」格式，与既有历史一致。
