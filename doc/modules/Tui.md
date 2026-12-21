# TUI 终端界面库

> 状态：设计定稿，未实现（2026-12-21）。
> 范式：**TUI 终端界面**（用户选定），纯 TP 为主、极薄 C 桥接终端原始模式。
> 参考 Go `bubbletea`/`tview`、V `term`、Python `Textual` 的克制形态。

## 1. 定位

TinyPHP 缺一个**自成一体**的 UI 层——不绑 Web 栈（那是 BunnyUI/HTMX 的事），
不绑桌面 webview（那是 PebView 的事）。TUI 是 TP 生态里**立即可用**的交互面：

- CLI 工具的交互式配置/向导
- 数据展示（表格/日志面板）
- 进度/状态面板（部署工具、数据管道）
- 游戏/原型（贪吃蛇级）

**非目标**：鼠标复杂交互、GPU 渲染、Web 组件复用。

## 2. 架构分层

```
┌──────────────────────────────────────────┐
│  组件层（纯 TP）                           │
│    Table / Form / Menu / Progress / Log  │
│    Input / Select / Spinner / Tree       │
├──────────────────────────────────────────┤
│  布局引擎（纯 TP）                         │
│    Flex 行列 + 盒模型（padding/border）    │
├──────────────────────────────────────────┤
│  渲染引擎（纯 TP）                         │
│    双缓冲屏幕（char cell 网格）             │
│    ANSI 转义序列生成（字符串拼接）          │
├──────────────────────────────────────────┤
│  终端桥（C，极薄）                          │
│    原始模式开关 / 键盘读取 / 窗口尺寸       │
│    termios ↔ Win32 Console API            │
└──────────────────────────────────────────┘
```

**C 只在一层**：终端桥（~80 行，termios/Win32 双分支）。
其余全是 TP——渲染引擎用字符串拼 ANSI 转义（无位运算依赖）。

## 3. 目录格式

```
lib/Tui/
  c.tp              # extern 面 + #include "Tui/term_impl.h"
  term_impl.h       # 终端桥（termios/Win32，~80 行）
  Screen.tp         # 双缓冲屏幕 + ANSI 渲染
  Layout.tp         # Flex 盒模型
  event.tp          # 键盘事件解析
  Table.tp          # 表格组件
  Form.tp           # 表单组件（输入框/选择框/复选）
  Menu.tp           # 菜单/导航
  Progress.tp       # 进度条/Spinner
  LogPanel.tp       # 滚动日志面板
```

## 4. 核心 API

### 4.1 Screen（屏幕缓冲）

```php
use Tui\Screen;
use Tui\Term;

Term::enterRaw();          // 进入原始模式 + 清屏 + 隐藏光标
$s = new Screen(80, 24);   // 按终端尺寸建缓冲

$s->clear();
$s->write(2, 1, "Hello", Term::STYLE_BOLD);
$s->write(2, 2, "World", Term::STYLE_GREEN);
$s->flush();               // 差量刷新（只写变化 cell）

Term::leaveRaw();          // 恢复终端
```

| 成员 | 说明 |
| --- | --- |
| `Screen(cols, rows)` | 建缓冲（自动检测终端尺寸重载） |
| `write(x, y, str, style)` | 写字符串（自动截断到右边界） |
| `fill(x, y, w, h, ch, style)` | 填充区域 |
| `flush()` | 双缓冲差量 → ANSI 输出（单次 write 减闪烁） |
| `resize(cols, rows)` | 终端窗口变化时重建缓冲 |

### 4.2 Term（终端桥）

| 成员 | 说明 |
| --- | --- |
| `enterRaw()` | 原始模式 + 隐藏光标 + 清屏 |
| `leaveRaw()` | 恢复（atexit 注册，Ctrl+C 也恢复） |
| `size(): (int, int)` | 终端列×行 |
| `pollEvent(): ?Event` | 非阻塞读键盘事件 |
| `readEvent(): Event` | 阻塞读 |
| `sleep(i64 $ms)` | 复用 `Sleep\sleep` |

**样式常量**：`STYLE_NONE/RED/GREEN/YELLOW/BLUE/MAGENTA/CYAN/WHITE`、
`STYLE_BOLD/REVERSE/UNDERLINE`。

### 4.3 Event（键盘事件）

```php
struct Event {
    public int $type;      // EVENT_KEY / EVENT_RESIZE / EVENT_QUIT
    public int $key;       // KEY_UP/DOWN/LEFT/RIGHT/ENTER/ESC/CHAR
    public string $ch;     // 当 type=KEY 且 key=CHAR 时的字符
    public int $cols;      // EVENT_RESIZE 时的新尺寸
    public int $rows;
}
```

特殊键：`KEY_ENTER` `KEY_ESC` `KEY_BACKSPACE` `KEY_TAB` `KEY_CTRL_C`。

### 4.4 布局（Flex 盒模型）

```php
use Tui\Flex;

$row = Flex::row();              // 水平排列
$row->add($menu, 20);            // 固定宽 20
$row->add($content, Flex::FILL); // 填充剩余
$row->add($side, 0.25);          // 25%

$col = Flex::col();              // 垂直排列
```

盒模型属性：`padding` `margin` `border`（单/双线） `title`。

### 4.5 组件（Widget 协议）

每个组件实现：

```php
interface Widget {
    function render(Screen $s, int $x, int $y, int $w, int $h): void;
    function handle(Event $e): bool;   // true = 事件已消费
    function focus(): void;
    function blur(): void;
}
```

**Table**：

```php
$t = new Table();
$t->setColumns(["Name", "Age", "City"]);   // 3 列
$t->addRow(["Alice", "30", "Beijing"]);
$t->addRow(["Bob", "25", "Shanghai"]);
$t->setSelected(0);
$t->render($s, 0, 0, 80, 20);
// ↑↓ 键选中，Enter 确认
```

**Form**：

```php
$f = new Form();
$f->addInput("name", "用户名", "");
$f->addSelect("lang", "语言", ["PHP", "Go", "Rust"]);
$f->addCheck("agree", "同意协议", false);
$f->onSubmit(fn (string[] $values) => { ... });
```

**Progress / Spinner**：

```php
$p = new Progress(50);   // 宽度 50
$p->setValue(0.75);      // [████████████████░░░░░░░░] 75%
$p->render($s, 0, 23, 80, 1);

$sp = new Spinner("Loading");
$sp->tick();   // Loading ⣾ → ⣽ → ⣻ ...
```

## 5. 渲染引擎

**双缓冲**：`Cell { char, style }` 网格。`flush()` 对比前后两帧，
只对变化 cell 发 ANSI 转义（减少闪烁与输出量）。

**ANSI 生成**（纯 TP 字符串拼接）：

```php
// 移动光标 + 样式 + 字符
$out = "\x1b[" + strval($y + 1) + ";" + strval($x + 1) + "H"
     + "\x1b[" + $style + "m" + $text + "\x1b[0m";
```

**差量刷新算法**：逐 cell 比对 → 聚合连续变化行 → 批量输出。
纯 TP 循环，无 C。

## 6. 终端桥（唯一 C，~80 行）

```c
// term_impl.h
#ifdef _WIN32
  // GetConsoleMode / SetConsoleMode（ENABLE_VIRTUAL_TERMINAL_PROCESSING）
  // ReadConsoleInput / WaitForSingleObject（键盘非阻塞）
  // GetConsoleScreenBufferInfo（尺寸）
#else
  // tcgetattr / tcsetattr（raw mode）
  // read(STDIN_FILENO)（键盘）
  // ioctl(TIOCGWINSZ)（尺寸）
#endif
```

| C 符号 | 说明 |
| --- | --- |
| `term_enter_raw()` / `term_leave_raw()` | 原始模式开关 |
| `term_size(int *cols, int *rows)` | 终端尺寸 |
| `term_poll_key()` | 非阻塞读键（返回键码/字符，无键 0） |
| `term_read_key()` | 阻塞读键 |

`atexit` 注册 `term_leave_raw`（Ctrl+C 也恢复终端）。

## 7. 限制与非目标

| 非目标 | 原因 |
| --- | --- |
| 鼠标 | 终端差异大，P2 |
| Unicode 宽字符 | CJK 双宽先用单宽近似（P1 补 wcwidth） |
| 真彩色（24bit） | 先用 8 色 + 亮度（256 色 P1） |
| 滚动区/分屏 | 组件自绘滚动 |
| 复杂动画 | 帧率 30fps 上限，差量刷新够用 |

## 8. 分期

| 期 | 交付 |
| --- | --- |
| **P0** | Term 桥 + Screen 双缓冲 + Flex + Table/Menu + 键盘事件 → 立刻可用 |
| **P1** | Form（输入框/选择框）/ Progress / Spinner / Unicode 宽字符 / 256 色 |
| **P2** | LogPanel / Tree / 鼠标 / 撤销/重做 |

## 9. 测试计划

| 用例 | 覆盖 |
| --- | --- |
| `lib_tui_screen.tp` | 双缓冲写/flush/差量（对比 ANSI 输出） |
| `lib_tui_layout.tp` | Flex 行列/填充/固定宽/百分比 |
| `lib_tui_table.tp` | 表格渲染/选中/翻页 |
| `lib_tui_term.tp` | 原始模式开关/尺寸读取（CI 中 headless 用 PTY 或 mock） |

CI 注意：终端桥需要 PTY——测试用 `script`/`expect` 或 mock `term_poll_key`。
