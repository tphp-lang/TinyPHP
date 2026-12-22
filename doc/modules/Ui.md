# Ui 即时模式绘图库

> 状态：**P0 + Android 桥 + TTF 中文全落地**（2026-12-22，Win/Linux 桌面 + MuMu/Android 15 真机验证：满屏渲染、触摸计数、中文 TTF）。
> 范式：**即时模式**（每帧声明画面，无保留控件树），**raylib 风格纯绘画 API**——
> 不做预制控件，用户用绘图原语自己画一切。
> 渲染：**软件帧缓冲**（零外部依赖），平台窗口桥自建——**不依赖 raylib**。

> 设计沿革：初稿（2026-12-21）为控件式 GUI（Button/Label/Input + Flex/Grid 布局）。
> 实现期定案转向**纯绘画 API**（raylib 同款）——控件由用户按需自画，
> `examples/06_ui/01_window.tp` 提供 DIY Button/Slider/Checkbox/Input 全套示例。
> 命名空间同步定案 `Gui` → `Ui`，主类 `Window`。

## 1. 定位

TinyPHP 的原生图形 UI 层。**跨平台**：Windows / Linux / **Android** 一套代码
（macOS Cocoa 桥待 P2）。Ui 层 100% 平台无关（纯 TP）——平台差异全部收敛在
`window_impl.h` 的预处理分支里。

**即时模式**哲学：每帧重绘、无状态管理、无布局缓存失效、天然帧同步。
代价：控件状态由调用方自己存（如点击计数、输入缓冲）、每帧重绘。

**非目标**：XML 布局、拖拽设计器、复杂动画、Web 组件复用、GPU 加速（P2）。

## 2. 架构分层

```
┌──────────────────────────────────────────────────┐
│  应用层（用户代码，平台无关）                        │
│    Window::beginFrame() → 绘画原语/读 Input → endFrame()
├──────────────────────────────────────────────────┤
│  Ui 绘画 API（纯 TP，平台无关）                      │
│    Window / Input / Theme + 20+ 绘图原语 + 颜色     │
├──────────────────────────────────────────────────┤
│  Framebuffer（纯 TP，平台无关）                      │
│    u32 像素数组 + fill/stroke/clipRect/blendPixel  │
│    + Region 脏区（endFrame 只推脏矩形）              │
├──────────────────────────────────────────────────┤
│  平台桥（C，window_impl.h 分支）← 唯一平台相关层      │
│    ┌─────────┬──────────────┬─────────────┐       │
│    │ Win32   │ Linux X11    │ Android     │       │
│    │ Stretch │ XPutImage    │ ANativeWin  │       │
│    │ DIBits  │ __has_include│ lock/unlock │       │
│    └─────────┴──────────────┴─────────────┘       │
├──────────────────────────────────────────────────┤
│  字体引擎（C，stb_truetype 单头，平台无关）           │
│    TTF 按需光栅化 → drawTextTtf（中文/Unicode）      │
└──────────────────────────────────────────────────┘
```

**Ui 层代码 100% 平台无关**——同一份 `Ui.tp`/`Framebuffer.tp` 在各平台跑出
像素一致的结果。平台差异只存在于 `window_impl.h` 的三个分支
（`#if defined(_WIN32) / __ANDROID__ / __linux__`）。

## 3. 帧循环（Window）

```php
use Ui\Window;
use Ui\Theme;

function main(): void
{
    Window::init(0, 0, "My App");      // 0 = 尺寸自适应：Android 全屏 / 桌面 800×600；也可指定如 (900, 600)
    Theme::dark();                      // 或 Theme::light()

    for (!Window::shouldClose()) {
        Window::beginFrame();           // 泵事件 → Input 快照；清帧（脏区优先）

        // ... 绘画原语 + 读 Input ...

        Window::endFrame();             // 脏区推屏（只 present 脏矩形）
    }
    Window::shutdown();
}
```

| API | 说明 |
| --- | --- |
| `Window::init(w, h, title): !void` | 建帧缓冲、开窗；失败走 `!void` 显式报错。`w`/`h` 传 `0` = 平台屏幕实际尺寸（Android 取 ANativeWindow 全屏，`APP_CMD_INIT_WINDOW` 后有效）；桌面无实际值可用，回退默认 800×600 |
| `Window::shouldClose(): bool` | 关闭请求（Quit 事件/平台关闭） |
| `Window::beginFrame(): void` | 泵事件到 `Input` 快照；清帧——有脏区只清脏矩形。**Android 上每次 poll 顺带泵 ALooper**（触摸/生命周期事件由此进队列——TP 主循环内 android_main 外层不再泵） |
| `Window::endFrame(): void` | 脏区裁剪后 `present_rect` 推屏，清空脏区 |
| `Window::fb(): ?Framebuffer` | 取帧缓冲（直接操作像素） |

## 4. 输入快照（Input）

`beginFrame()` 把平台事件泵进静态快照，帧内直接读：

| 字段 | 说明 |
| --- | --- |
| `Input::$mouseX / $mouseY` | 鼠标/触摸位置 |
| `Input::$mouseDown / $mouseClicked / $mouseReleased` | 按下状态（单击沿触发） |
| `Input::$keyPressed` | 本帧按键 |
| `Input::$textInput` | 本帧累积文本输入 |

事件源（`processEvent`）：`Quit / MouseMove / MouseDown / MouseUp / KeyDown / Char`。

## 5. 主题（Theme 设计令牌）

静态设计令牌，绘画时只引用语义色，不写死 RGB：

```php
Theme::dark();    // 或 Theme::light()
drawRectangle(20, 200, 40, 30, Theme::$accent);
```

令牌集：`background / foreground / surface / muted / mutedForeground /
border / borderStrong / accent / accentHover / accentForeground /
danger / ring`。新增主题 = 改一组静态字段。

## 6. 绘画原语（`Ui` 命名空间自由函数）

| 类别 | 原语 |
| --- | --- |
| 矩形 | `drawRectangle` `drawRectangleLines` `drawRectangleRounded` |
| 圆/椭圆 | `drawCircle` `drawCircleLines` `drawEllipse` `drawEllipseLines` |
| 线/点 | `drawLine` `drawLineH` `drawLineV` `drawPixel` |
| 三角 | `drawTriangle` `drawTriangleLines` |
| 文本 | `drawLabel`（点阵）`drawTextTtf`（TTF）`measureText` `labelWidth` `measureTtf` `ttfLineHeight` |
| 裁剪 | `setClipRect` `clearClipRect` `clearBackground` |
| 调试 | `drawFPS` |
| 颜色 | `rgb` `rgba` `colorR/G/B/A` `colorFromHex` `fade` |
| 常量色 | `colorBlack/White/Red/Green/Blue/Yellow/Orange/Purple/Pink/Skyblue/Gold/Beige/Brown/Lime`（raylib 风格） |

## 7. Framebuffer 与脏区（Region）

`Framebuffer` 是 u32 像素数组（RGBA8888，行优先）+ 绘制原语 +
`Region` 脏区跟踪。`endFrame()` 只把脏矩形推到窗口——全量重绘的软件渲染
靠脏区把推屏成本压到画面变化的部分。

| Framebuffer API | 说明 |
| --- | --- |
| `clear(color)` | 清全帧 |
| `fill(x, y, w, h, color)` / `stroke(...)` | 矩形填充/描边 |
| `fillRound(...)` | 圆角矩形 |
| `drawHLine / drawVLine` | 直线 |
| `setPixel / getPixel` | 像素读写 |
| `blendPixel(x, y, color, alpha)` | Alpha 混合 |
| `clipRect(x, y, w, h)` / `clearClip()` | 裁剪矩形 |

## 8. 字体

**两层字体系统**：

1. **点阵 Font（纯 TP）**：8×8 字形（内置 + `Font` 类自定义），`drawLabel`
   直接可用，零外部依赖——P0 默认。
2. **TTF（stb_truetype，C 单头）**：支持中文/任意 Unicode，**按需光栅化**
   （用到哪个码点才烘焙哪个字形，不需预烘焙 atlas）：

```php
use function Ui\loadTtf;
use function Ui\drawTextTtf;
use function Ui\measureTtf;

// 系统字体回退链（跨平台顺序探测）：
// Android APK assets（fonts/NotoSansSC-Regular.ttf，随包分发）
// → Android /system/fonts（部分 ROM 存 glyf 轮廓时命中）
// → Windows（雅黑 → 宋体 → 黑体）→ Linux（Noto CJK 常见安装位）
$loaded = loadTtf("fonts/NotoSansSC-Regular.ttf", 24, 32, 65536);
if (!$loaded) {
    $loaded = loadTtf("C:/Windows/Fonts/msyh.ttc", 24, 32, 65536);
}
drawTextTtf("你好，TinyPHP", 20, 60, rgb(255, 255, 255));
```

**Android 字体源**：主流 ROM 的 CJK 字体（`NotoSansCJK-Regular.ttc` 等）是
**CFF2 轮廓的可变字体**（表清单 `CFF2`/`fvar`/`STAT`），stb_truetype 只认
`glyf`/`CFF `表，**无法加载**——所以 Android 靠 APK 内置字体：入口 `.tp`
同目录放 `assets/fonts/<name>.ttf`（glyf 轮廓静态字体，如 Google Fonts 的
NotoSansSC instancer 静态化产物），ApkBuilder 自动打进 APK，
`ttf_load` fopen 失败时经 AAssetManager 回退读取（正斜杠条目名）。
`examples/06_ui/assets/fonts/` 已备（.ttf 不入库，10MB；获取方式见该目录）。

完整回退链示例见 `examples/06_ui/02_chinese.tp`（含 init(0,0) 全屏自适应 +
内容垂直居中）。TTF 中文渲染已在真机验证通过（MuMu/Android 15，含触摸计数）。

## 9. 平台桥（`window_impl.h`）

| 平台 | 窗口 | 帧缓冲推屏 | 事件 | 预处理宏 |
| --- | --- | --- | --- | --- |
| **Win32** | `CreateWindow` | `StretchDIBits`（DIB → HDC） | `WM_MOUSEMOVE`/`WM_KEYDOWN`/`WM_CLOSE` | `_WIN32` |
| **Linux** | X11 `XCreateWindow`（`__has_include(<X11/Xlib.h>)` 探测） | `XPutImage` | `XNextEvent` | `__linux__` |
| **Android** | `ANativeWindow` | `ANativeWindow_lock/unlock`（脏区） | 触摸事件 | `__ANDROID__` |
| macOS | Cocoa ObjC 桥（待 P2） | — | — | `__APPLE__` |

对外统一接口（`C_gui_win_*` extern 面，`lib/Ui/c.tp`）：`win_open / win_close /
win_present / win_present_rect / win_should_close / win_poll_event` + 逐值
getter（`poll_type/x/y/key`，事件不用 struct 指针过桥）+ 屏幕尺寸
（`C_gui_screen_width/height`：Android 返回 ANativeWindow 实际尺寸，桌面返回 0）。

Android 走 NativeActivity：入口 `android_main()`（`window_impl.h` 的
`__ANDROID__` 分支自带，native_app_glue），生命周期 `APP_CMD_INIT_WINDOW/
TERM_WINDOW` 驱动窗口挂接；编译、APK 打包与真机验收见
[doc/ops/android-target.md](../ops/android-target.md)。

## 10. 目录格式（实际）

```
lib/Ui/
  c.tp                # extern 面 + #flag（user32/gdi32/X11）+ #include 桥头文件
  Ui.tp               # Window 类 + Input/Theme + 绘画原语 + 常量色
  Framebuffer.tp      # 像素数组 + fill/stroke/clip/blend + Region 脏区 + rgb/rgba
  font.tp             # Font 类（8×8 点阵，内置 + 自定义）
  ttf.tp              # loadTtf/drawTextTtf/measureTtf（utf8Decode）
  window_impl.h       # 平台窗口桥（Win32/X11/Android 分支）+ android_main 入口
  ttf_impl.h          # stb_truetype 装载/光栅化（按需，无 atlas）
  stb_truetype.h      # 第三方单头字体库
```

## 11. 分期与状态

| 期 | 交付 | 状态 |
| --- | --- | --- |
| **P0** | Win32/Linux 窗口桥 + Framebuffer/脏区 + Input/Theme + 点阵字体 + 20+ 绘画原语 | ✅ 已落地 |
| **Android 桥** | `__ANDROID__` 分支 + NativeActivity 入口 + `-os android` APK 打包 | ✅ 已落地（MuMu/Android 15 真机验证） |
| **Android P1** | init(0,0) 全屏适配 + 触摸事件泵（TP 帧循环内泵 ALooper） | ✅ 已落地（真机验证：满屏渲染 + 触摸计数） |
| **TTF 中文** | stb_truetype 按需光栅化 + 跨平台字体回退链（Android 走 APK assets 内置 glyf 字体，ROM CJK 为 CFF2 不可用） | ✅ 已落地（MuMu/Android 15 真机验证：中文渲染 + 宽度测量 + 触摸计数） |
| **P2** | macOS Cocoa 桥、控件库（如有需要）、GPU 后端（OpenGL/EGL） | ⬜ 未启动 |

## 12. 示例

| 示例 | 覆盖 |
| --- | --- |
| `examples/06_ui/01_window.tp` | 帧循环 + 全部绘画原语 + DIY Button/Slider/Checkbox/Input（纯绘画造控件），init(0,0) 全屏自适应 |
| `examples/06_ui/02_chinese.tp` | TTF 中文字体（Android/Windows/Linux 系统字体回退链）+ 中文渲染 + 点击计数 |

## 13. 与生态的关系

| 项 | 关系 |
| --- | --- |
| **Android（-os android）** | `window_impl.h` 的 `__ANDROID__` 分支（含 android_main 入口）；Ui 代码零改动跑在 APK 里，`init(0,0)` 全屏适配 |
| **Threads** | 单线程帧循环，不依赖 |
| **BunnyUI（HTMX）** | Web 层，不同范式（即时模式 vs DOM） |
| **PebView** | 桌面 webview，不同范式 |
