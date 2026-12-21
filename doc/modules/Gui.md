# Gui 即时模式 GUI 库

> 状态：设计定稿，未实现（2026-12-21）。替换原 TUI 方案。
> 范式：**即时模式 GUI**（ImGui/egui 同款）——每帧声明 UI，无保留控件树。
> 渲染：**软件帧缓冲**（零外部依赖），平台窗口桥自建——**不依赖 raylib**。

## 1. 定位

TinyPHP 的原生图形 UI 层。**跨平台**：Windows / Linux / macOS / **Android** 一套代码。
Gui 层 100% 平台无关（纯 TP）——平台差异全部收敛在窗口桥的 ~100 行 C。

**即时模式**哲学：每帧重绘、无状态管理、无布局缓存失效、天然帧同步。
代价：控件状态由调用方自己存（`$name = Gui::input(..., $name)`）、每帧重绘。

**非目标**：XML 布局、拖拽设计器、复杂动画、Web 组件复用、GPU 加速（P2）。

## 2. 渲染策略：软件帧缓冲（全平台统一）

**不绑 GPU、不绑 raylib**——CPU 逐像素写帧缓冲，平台桥推到窗口。
Handmade Hero 级经典路径：**零外部依赖、全平台一致、代码完全可移植**。

```
┌──────────────────────────────────────────────────┐
│  应用层（用户代码，平台无关）                        │
│    Gui::begin() → 控件 → Gui::end()                 │
├──────────────────────────────────────────────────┤
│  控件层（纯 TP，平台无关）                           │
│    Button / Label / Input / Slider / ...           │
├──────────────────────────────────────────────────┤
│  布局引擎（纯 TP，平台无关）                         │
│    Flex / Grid / Panel（盒模型）                     │
├──────────────────────────────────────────────────┤
│  绘制调度（纯 TP，平台无关）                         │
│    Framebuffer：u32 像素数组 + 绘制原语               │
│    clipRect / drawRect / drawText / drawLine       │
├──────────────────────────────────────────────────┤
│  平台桥（C，每平台 ~100 行）← 唯一平台相关层          │
│    ┌─────────┬────────┬────────┬─────────────┐    │
│    │ Win32   │ X11    │ Cocoa  │ Android     │    │
│    │ GDI     │ XPut   │ NSBmp  │ ANativeWin  │    │
│    │ Stretch │ Image  │ Rep    │ lock/unlock │    │
│    │ DIBits  │        │        │             │    │
│    └─────────┴────────┴────────┴─────────────┘    │
├──────────────────────────────────────────────────┤
│  字体引擎（C，stb_truetype 单头，平台无关）           │
│    TTF 光栅化 → 位图 atlas → drawText               │
└──────────────────────────────────────────────────┘
```

**Gui 层代码 100% 平台无关**——同一份 `Button.tp`/`Framebuffer.tp`/`Flex.tp`
在四个平台跑出像素完全一致的结果。平台差异只存在于 `window_impl.h` 的
四个分支（`#if defined(_WIN32) / __linux__ / __APPLE__ / __ANDROID__`）。

### 2.1 帧缓冲

```php
struct Framebuffer {
    public int $width;
    public int $height;
    public u32[] $pixels;     // RGBA8888，行优先
}
```

| 原语（纯 TP） | 说明 |
| --- | --- |
| `clear(color)` | 清全帧 |
| `fill(x, y, w, h, color)` | 矩形填充 |
| `stroke(x, y, w, h, color, thickness)` | 矩形描边 |
| `line(x1, y1, x2, y2, color)` | Bresenham 直线 |
| `drawText(x, y, text, color, size)` | 位图 atlas 渲染 |
| `clipRect(x, y, w, h)` | 裁剪矩形 |
| `blendPixel(x, y, color, alpha)` | Alpha 混合 |

**性能**：软件渲染 ~30fps @ 1080p（纯 TP 循环）。控件 UI 密度低、帧重绘量小，够用。

### 2.2 字体（stb_truetype）

stb_truetype 是单头 C（~5000 行），**事实标准**（Dear ImGui/无数游戏用它）：

```c
// font_impl.h：TTF 加载 + 光栅化 atlas
static int font_load(const unsigned char *ttf_data, int ttf_len);
static void font_bake_atlas(int size);          // 烘焙 ASCII 32-126 位图
static const unsigned char *font_glyph(int ch); // 取字符位图
static int font_glyph_w(int ch), font_glyph_h(int ch);
```

TP 侧：`drawText` 查 atlas → 逐像素写帧缓冲（含 Alpha 混合）。

**备选**：内置 8×16 ASCII 点阵（纯 TP，~2KB 常量表）——零 C、低质量、P0 可选。

## 3. 平台窗口桥（每平台 ~100 行）

**跨平台是架构承诺，不是 P1 追加**——P0 四平台全铺。
同一份 `window_impl.h` 四分支编译，对外统一接口。

| 平台 | 窗口 | 帧缓冲推屏 | 事件 | 预处理宏 |
| --- | --- | --- | --- | --- |
| **Win32** | `CreateWindow` + `WM_PAINT` | `StretchDIBits`（DIB → HDC） | `WM_MOUSEMOVE`/`WM_KEYDOWN`/`WM_CLOSE` | `_WIN32` |
| **Linux** | X11 `XCreateWindow` | `XPutImage`（XImage → 窗口） | `XNextEvent` | `__linux__` |
| **macOS** | Cocoa（ObjC 桥 ~50 行） | `NSBitmapImageRep` → `NSImageView` | `NSEvent` | `__APPLE__` |
| **Android** | `ANativeWindow` | `ANativeWindow_lock/unlock` | 触摸事件 | `__ANDROID__` |

```c
// window_impl.h
static int  win_open(int w, int h, const char *title);
static void win_close(void);
static void win_present(const unsigned int *pixels, int w, int h);
static int  win_poll_event(GuiEvent *e);     // 鼠标/键盘/退出/resize
static void win_size(int *w, int *h);
```

**帧循环**（TP 主导）：

```php
while (Gui::pollEvent()) {
    Gui::beginFrame();
    // 控件声明...
    Gui::endFrame();     // 内部：win_present(framebuffer)
}
Gui::shutdown();
```

## 4. 目录格式

```
lib/Gui/
  c.tp                # extern 面 + #include window_impl.h / font_impl.h
  window_impl.h       # 平台窗口桥（Win32/X11/Cocoa/Android 分支）
  font_impl.h         # stb_truetype 烘焙 + 字形位图
  Framebuffer.tp      # 像素数组 + 绘制原语
  Renderer.tp         # 绘制调度（clipRect/drawRect/drawText）
  Theme.tp            # 颜色/字体/间距主题
  Event.tp            # 鼠标/键盘/触摸事件
  layout/
    Flex.tp           # Flex 行列
    Grid.tp           # 网格
    Panel.tp          # 盒模型容器
  widgets/
    Button.tp         # 按钮（hover/click/禁用）
    Label.tp          # 文本
    Input.tp          # 文本输入（光标/选区）
    Slider.tp         # 滑块
    Checkbox.tp       # 复选框
    Dropdown.tp       # 下拉
    Tab.tp            # Tab 页
    ProgressBar.tp    # 进度条
    Plot.tp           # 折线图
```

## 5. 核心 API

### 5.1 帧循环

```php
use Gui\Gui;

Gui::init(800, 600, "My App");
$count = 0;

for (!Gui::shouldClose()) {
    Gui::beginFrame();                  // 读事件 + 清帧

    Gui::label(20, 20, "Count: " + strval($count));
    if (Gui::button(20, 50, 120, 32, "Click me")) {
        $count = $count + 1;
    }

    Gui::endFrame();                    // 提交帧缓冲 → 窗口
}
Gui::shutdown();
```

### 5.2 控件（即时模式）

| 控件 | API | 返回 |
| --- | --- | --- |
| Label | `Gui::label(x, y, text)` | — |
| Button | `Gui::button(x, y, w, h, label)` | `bool`（本帧被点击） |
| Input | `Gui::input(x, y, w, h, label, value)` | `string`（当前值） |
| Slider | `Gui::slider(x, y, w, h, label, min, max, value)` | `float` |
| Checkbox | `Gui::checkbox(x, y, label, checked)` | `bool` |
| Dropdown | `Gui::dropdown(x, y, w, label, items, selected)` | `int` |
| ProgressBar | `Gui::progressBar(x, y, w, h, pct, label)` | — |

**状态由调用方存**——`$name = Gui::input(..., $name)`，无隐藏状态。

### 5.3 布局

```php
$row = Gui\Flex::row(20, 20, 760, 40);
$row->begin();
Gui::button(0, 0, 100, 32, "OK");
Gui::button(0, 0, 100, 32, "Cancel");
$row->end();

$panel = Gui\Panel::new(20, 80, 400, 300);
$panel->setTitle("Settings");
$panel->begin();
// 相对 panel 位置
$panel->end();
```

### 5.4 Theme

```php
Gui::setTheme(Theme::dark());   // 深色主题
Gui::setTheme(Theme::light());  // 浅色主题
```

| 说明 | 详情 |
| --- | --- |
| 像素格式 | RGBA8888（`u32`/像素） |
| 坐标系 | 左上原点，Y 向下（屏幕坐标） |
| 帧率 | 不强制——`present` 后可 `Sleep(16)` 控 ~60fps |

## 6. 输入状态（帧内快照）

```php
struct InputState {
    public float $mouseX;
    public float $mouseY;
    public bool $mouseDown;
    public bool $mouseClicked;
    public bool $mouseReleased;
    public float $wheel;
    public string $textInput;
    public int $keyPressed;
}
```

`beginFrame()` 从平台桥读取并更新。控件在帧内读取 InputState 判断交互。

## 7. 限制与非目标

| 非目标 | 原因 |
| --- | --- |
| GPU 加速 | P2（OpenGL/Vulkan 后端） |
| 保留式控件树 | 即时模式哲学相反 |
| XML/JSON 布局 | TP 代码即布局 |
| 复杂动画 | 帧率控制够用 |
| 多线程渲染 | 单线程帧循环 |
| CJK 宽字符 | 先 ASCII 位图；CJK atlas P1 |

## 8. 分期

| 期 | 交付 |
| --- | --- |
| **P0** | **四平台桥**（Win32/Linux/macOS/Android）+ Framebuffer + stb_truetype + Button/Label/Input + Flex/Panel + Theme |
| **P1** | Slider/Checkbox/Dropdown/Tab/Plot + CJK atlas + 触摸手势（Android） |
| **P2** | GPU 后端（OpenGL）/ SDL2 后端 / 动画 / 多窗口 |

## 9. 测试计划

| 用例 | 覆盖 |
| --- | --- |
| `lib_gui_framebuffer.tp` | 像素绘制/裁剪/混合（纯 TP，无需窗口） |
| `lib_gui_widget.tp` | 点击/悬停/输入（mock InputState） |
| `lib_gui_layout.tp` | Flex/Grid 计算（纯 TP） |
| 真实窗口 | 平台桥冒烟（CI headless SKIP，桌面跑） |

CI：Framebuffer + 控件逻辑纯 TP 测试（mock 输入）→ 不需要显示器。

## 10. 与生态的关系

| 项 | 关系 |
| --- | --- |
| **Android（-os android）** | Android 桥复用 ANativeWindow，Gui 代码完全一致 |
| **type-raylib** | 不依赖——Gui 自建渲染（raylib 不成熟） |
| **BunnyUI（HTMX）** | Web 层，不同范式（即时模式 vs DOM） |
| **PebView** | 桌面 webview，不同范式 |
