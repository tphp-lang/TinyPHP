# Gui 即时模式 GUI 库

> 状态：设计定稿，未实现（2026-12-21）。替换原 TUI 方案。
> 范式：**即时模式 GUI**（Immediate Mode GUI，ImGui/egui 同款）——
> 每帧声明 UI，无保留控件树。参考 Rust `egui`/`raylib`、V `gg`/`sokol`、
> Zig `mach`、Dear ImGui 的克制形态。

## 1. 定位

TinyPHP 的**原生图形 UI 层**——不绑 Web（BunnyUI/HTMX）、不绑终端（TUI 已弃）。
面向桌面（Windows/Linux/macOS）+ 移动（Android，`-os android` 同用）。

**即时模式**的核心优势：无状态管理、无布局缓存失效、天然帧同步、调试简单。
代价：不自动持久化控件状态（调用方自己存）、每帧重绘（GPU 可接受）。

**非目标**：XML/JSON 布局描述、拖拽设计器、复杂动画时间线、Web 组件复用。

## 2. 架构

```
┌──────────────────────────────────────────────┐
│  应用层（用户代码）                              │
│    每帧：Gui\begin() → 控件 → Gui\end()         │
├──────────────────────────────────────────────┤
│  控件层（纯 TP）                                │
│    Button / Label / Input / Slider / Checkbox │
│    Dropdown / Tab / ProgressBar / Plot / Tree │
├──────────────────────────────────────────────┤
│  布局引擎（纯 TP）                               │
│    Flex 行列 / Grid / 绝对定位                   │
│    盒模型（padding/border/spacing）             │
├──────────────────────────────────────────────┤
│  绘制抽象（纯 TP → Renderer）                    │
│    drawRect / drawText / drawLine / clipRect   │
├──────────────────────────────────────────────┤
│  Renderer 后端（C）                             │
│    raylib（默认）/ 软件帧缓冲（Android）         │
│    / SDL2（P2）                                │
├──────────────────────────────────────────────┤
│  平台层                                         │
│    raylib 内置窗口管理 / ANativeWindow           │
└──────────────────────────────────────────────┘
```

**C 边界**：raylib 绑定（已有 type-raylib 经验）+ 平台桥。
控件/布局/绘制调度全在 TP。

## 3. 目录格式

```
lib/Gui/
  c.tp                # extern 面 + #include raylib.h / platform bridge
  renderer.tp         # Renderer 抽象（drawRect/drawText/clipRect...）
  raylib_backend.tp   # raylib 后端（默认）
  frame.tp            # 帧循环 + 输入状态 + 热键
  layout.tp           # Flex / Grid / 盒模型
  theme.tp            # 颜色/字体/间距主题
  widgets/
    Button.tp
    Label.tp
    Input.tp          # 文本输入
    Slider.tp         # 滑块（float/int）
    Checkbox.tp
    Dropdown.tp
    Tab.tp
    ProgressBar.tp
    Plot.tp           # 折线/柱状图
    Tree.tp
```

## 4. 核心 API

### 4.1 帧循环

```php
use Gui\Gui;
use Gui\Button;
use Gui\Label;

Gui::init(800, 600, "My App");          // 创建窗口

$count = 0;
for (!Gui::shouldClose()) {
    Gui::beginFrame();                   // 处理输入、清帧

    // 即时模式声明 UI
    Gui::label(20, 20, "Count: " + strval($count));
    if (Gui::button(20, 50, 120, 32, "Click me")) {
        $count = $count + 1;
    }

    Gui::endFrame();                     // 提交绘制 + 交换缓冲
}
Gui::shutdown();
```

**关键语义**：`Button()` 返回 `true` = 本帧被点击。无事件监听/回调——
即时模式的全部哲学。

### 4.2 控件 API（即时模式）

```php
// 文本
Gui::label(x, y, text);
Gui::labelStyled(x, y, text, theme->textColor);

// 按钮：返回 true = 本帧被点击
if (Gui::button(x, y, w, h, "OK")) { submit(); }

// 文本输入：返回当前值（用户本帧修改后）
$name = Gui::input(x, y, w, h, "name", $name);

// 滑块
$vol = Gui::slider(x, y, w, h, "Volume", 0.0, 1.0, $vol);

// 复选框
$on = Gui::checkbox(x, y, "Enable", $on);

// 下拉
$idx = Gui::dropdown(x, y, w, "Language", ["PHP", "Go", "Rust"], $idx);

// 进度条
Gui::progressBar(x, y, w, h, 0.75, "75%");

// Tab 页
if (Gui::tabBar(x, y, w, ["General", "Network", "About"], $tab)) { ... }

// 折线图
Gui::plot(x, y, w, h, $data, "CPU Usage");
```

### 4.3 布局（Flex/Grid）

```php
use Gui\Flex;

// Flex 行
$row = Flex::row(20, 20, 760, 40);
$row->begin();
Gui::button(0, 0, 100, 32, "OK");        // 相对 Flex 位置
Gui::button(0, 0, 100, 32, "Cancel");
$row->end();

// Grid
$grid = Grid::new(3, 2);                  // 3 列 2 行
$grid->begin(20, 80, 760, 400);
Gui::label(0, 0, "Cell 1");
Gui::label(0, 0, "Cell 2");
$grid->end();

// 盒模型
$panel = Panel::new(20, 20, 400, 300);
$panel->setTitle("Settings");
$panel->setPadding(8);
$panel->setBorder(true);
$panel->begin();
// ... 内容相对 panel 位置
$panel->end();
```

### 4.4 Renderer 抽象

```php
interface Renderer {
    function init(int $width, int $height, string $title): !void;
    function beginFrame(): void;
    function endFrame(): void;
    function shouldClose(): bool;
    function drawRect(float $x, float $y, float $w, float $h, int $color): void;
    function drawRectOutline(float $x, float $y, float $w, float $h, int $color): void;
    function drawText(float $x, float $y, string $text, int $color, int $fontSize): void;
    function drawLine(float $x1, float $y1, float $x2, float $y2, int $color): void;
    function clipRect(float $x, float $y, float $w, float $h): void;
    function clearClip(): void;
    function measureText(string $text, int $fontSize): (int, int);
    function windowSize(): (int, int);
    function pollEvent(): ?Event;
}
```

**raylib 后端**（默认）：直接映射 `DrawRectangle`/`DrawText`/`BeginScissorMode`。
**软件后端**（Android）：帧缓冲像素写入，复用 `android-target.md` 的 ANativeWindow。

### 4.5 Theme

```php
struct Theme {
    public int $bgColor;
    public int $textColor;
    public int $accentColor;
    public int $buttonBg;
    public int $buttonHover;
    public int $buttonActive;
    public int $inputBg;
    public int $borderColor;
    public int $fontSize;
    public int $padding;
    public int $spacing;
}

Gui::setTheme(Theme::dark());
Gui::setTheme(Theme::light());
```

## 5. 输入状态（帧内）

即时模式需要**帧内输入快照**：

```php
struct InputState {
    public float $mouseX;
    public float $mouseY;
    public bool $mouseDown;      // 本帧按下
    public bool $mouseClicked;   // 本帧单击（按下+抬起）
    public bool $mouseReleased;
    public float $wheel;         // 滚轮增量
    public string $textInput;    // 本帧键盘输入
    public int $keyPressed;      // 特殊键
}
```

`Gui::beginFrame()` 从 Renderer 读取并更新 InputState。
控件在 `beginFrame()` → `endFrame()` 之间读取 InputState 判断交互。

## 6. 帧内 ID 系统（ImGui 同款）

即时模式控件需要**帧内唯一 ID** 来匹配状态（焦点/悬停）：

```php
Gui::button(20, 50, 120, 32, "OK");     // ID = hash(行号 + 位置)
Gui::button(20, 50, 120, 32, "OK");     // 同位置同标签 = 同 ID（状态匹配）
```

ID 由调用位置 + 标签自动推导。同帧出现同 ID → 第二个控件 ID 自动加后缀（ImGui `###` 机制）。

## 7. 渲染器后端

### 7.1 raylib（默认，P0）

| 优势 | 说明 |
| --- | --- |
| 跨平台 | Windows/Linux/macOS/Android/iOS 一把抓 |
| C API | TinyPHP AOT 直接绑，零运行时 |
| 窗口管理 | 内置（不用手写 Win32/X11） |
| 用户已有经验 | type-raylib 项目 |

绑定面（~30 个函数）：`InitWindow`/`CloseWindow`/`BeginDrawing`/`EndDrawing`/`DrawRectangle*`/`DrawText`/`DrawLine`/`BeginScissorMode`/`EndScissorMode`/`MeasureText`/`GetMouseX/Y`/`IsMouseButtonPressed`/`GetCharPressed`/`WindowShouldClose`。

### 7.2 软件帧缓冲（Android，P1）

复用 `android-target.md` 的 ANativeWindow 桥。Gui 的 Renderer 接口不变。

### 7.3 SDL2（P2）

可选后端（SDL2 比 raylib 更底层、更通用）。

## 8. 限制与非目标

| 非目标 | 原因 |
| --- | --- |
| 保留式控件树 | 即时模式哲学相反 |
| XML/JSON 布局描述 | TP 代码即布局（可读性不差） |
| 复杂动画/缓动 | 帧率控制够用；CSS 级动画属 Web |
| 双向数据绑定 | 每帧显式传值（简单） |
| 多线程渲染 | 单线程帧循环（raylib 约定） |

## 9. 分期

| 期 | 交付 |
| --- | --- |
| **P0** | raylib 后端 + 帧循环 + Button/Label/Input/Slider/Checkbox + Flex/Panel + Theme → **立刻可用** |
| **P1** | Dropdown/Tab/Plot/Tree + Grid + Android 软件后端 + 自定义字体 |
| **P2** | SDL2 后端 + 多窗口 + 动画 + 可拖拽布局 |

## 10. 测试计划

| 用例 | 覆盖 |
| --- | --- |
| `lib_gui_button.tp` | 点击检测/悬停/禁用（mock 输入状态） |
| `lib_gui_layout.tp` | Flex/Grid/Panel 计算（纯 TP，无需 GPU） |
| `lib_gui_render.tp` | 绘制调用序列（mock Renderer） |
| 真实窗口 | raylib 窗口冒烟（CI headless 跳过，真机/桌面跑） |

CI：mock Renderer（记录绘制调用序列）→ 断言控件生成的 rect/text 数量与顺序。
真实渲染用真机验收。

## 11. 与生态的关系

| 现有项 | 关系 |
| --- | --- |
| **type-raylib** | Gui 的默认 Renderer 后端直接用 raylib 绑定 |
| **Android（-os android）** | Android 自绘 UI 走 Gui 软件后端 |
| **BunnyUI（HTMX）** | Web 层，与 Gui 不同范式（即时模式 vs DOM） |
| **PebView** | 桌面 webview，与 Gui 不同范式 |
