# Ui 即时模式绘图库

TinyPHP 的原生图形 UI 层（`lib/Ui/`，安装库——`use Ui\Window;`）。**跨平台**：
Windows / Linux / Android / macOS 一套代码，已真机验证（MuMu/Android 15：
满屏渲染、触摸、中文 TTF）；macOS 窗口分支已实现（编译由 CI macos 验证，
真机窗口手验见 `tests/manual/ui_window.tp`）。

**即时模式**：每帧声明画面，无保留控件树——不做预制控件，用户用绘图原语自己画
一切。代价：控件状态由调用方自己存（点击计数、输入缓冲等）、每帧重绘。
`examples/06_ui/01_window.tp` 提供 DIY Button/Slider/Checkbox/Input 全套示例。

渲染为**软件帧缓冲**（零外部依赖，不依赖 raylib）；平台差异全部收敛在
`window_impl.h`，Ui 层代码 100% 平台无关——同一份代码各平台像素一致。

## 帧循环（Window）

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
| `Window::init(w, h, title): !void` | 建帧缓冲、开窗；失败走 `!void` 显式报错。`w`/`h` 传 `0` = 平台屏幕实际尺寸（Android 取全屏；桌面回退 800×600） |
| `Window::shouldClose(): bool` | 关闭请求（Quit 事件/平台关闭） |
| `Window::beginFrame(): void` | 泵事件到 `Input` 快照；清帧——有脏区只清脏矩形。**Android 上每次 poll 顺带泵 ALooper**（触摸/生命周期事件由此进队列） |
| `Window::endFrame(): void` | 脏区裁剪后推屏，清空脏区 |
| `Window::fb(): ?Framebuffer` | 取帧缓冲（直接操作像素） |

Android 走 NativeActivity（`-os android` 打包 APK），编译与真机验收见
[doc/ops/android-target.md](../ops/android-target.md)。

## 输入快照（Input）

`beginFrame()` 把平台事件泵进静态快照，帧内直接读：

| 字段 | 说明 |
| --- | --- |
| `Input::$mouseX / $mouseY` | 鼠标/触摸位置 |
| `Input::$mouseDown / $mouseClicked / $mouseReleased` | 按下状态（单击沿触发） |
| `Input::$keyPressed` | 本帧按键 |
| `Input::$textInput` | 本帧累积文本输入 |

## 主题（Theme 设计令牌）

静态设计令牌，绘画时只引用语义色，不写死 RGB：

```php
Theme::dark();    // 或 Theme::light()
drawRectangle(20, 200, 40, 30, Theme::$accent);
```

令牌集：`background / foreground / surface / muted / mutedForeground /
border / borderStrong / accent / accentHover / accentForeground /
danger / ring`。新增主题 = 改一组静态字段。

## 绘画原语（`Ui` 命名空间自由函数）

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

## Framebuffer

u32 像素数组（RGBA8888，行优先）+ 绘制原语 + 脏区跟踪——`endFrame()` 只把
变化的矩形推到窗口，软件渲染的推屏成本压到画面变化的部分。

| API | 说明 |
| --- | --- |
| `clear(color)` | 清全帧 |
| `fill(x, y, w, h, color)` / `stroke(...)` | 矩形填充/描边 |
| `fillRound(...)` | 圆角矩形 |
| `drawHLine / drawVLine` | 直线 |
| `setPixel / getPixel` | 像素读写 |
| `blendPixel(x, y, color, alpha)` | Alpha 混合 |
| `clipRect(x, y, w, h)` / `clearClip()` | 裁剪矩形 |

## 字体

两层字体系统：

1. **点阵 Font**：8×8 字形（内置 + `Font` 类自定义），`drawLabel`
   直接可用，零外部依赖——默认。
2. **TTF**：支持中文/任意 Unicode，按需光栅化（用到哪个码点才烘焙哪个字形）：

```php
use function Ui\loadTtf;
use function Ui\drawTextTtf;

// 系统字体回退链（跨平台顺序探测，见 examples/06_ui/02_chinese.tp）：
// Android APK assets（fonts/NotoSansSC-Regular.ttf，随包分发）
// → Android /system/fonts → Windows（雅黑 → 宋体 → 黑体）→ Linux（Noto CJK）
$loaded = loadTtf("fonts/NotoSansSC-Regular.ttf", 24, 32, 65536);
if (!$loaded) {
    $loaded = loadTtf("C:/Windows/Fonts/msyh.ttc", 24, 32, 65536);
}
drawTextTtf("你好，TinyPHP", 20, 60, rgb(255, 255, 255));
```

**Android 字体注意**：主流 ROM 的 CJK 字体是 CFF2 可变字体，stb_truetype
只认 `glyf`/`CFF ` 表**无法加载**——Android 靠 APK 内置字体：入口 `.tp`
同目录放 `assets/fonts/<name>.ttf`（glyf 轮廓静态字体），ApkBuilder 自动
打进 APK（`examples/06_ui/assets/fonts/` 已备，.ttf 不入库，获取方式见该目录）。

完整回退链示例见 `examples/06_ui/02_chinese.tp`（含 init(0,0) 全屏自适应 +
内容垂直居中）。

## 示例

| 示例 | 覆盖 |
| --- | --- |
| `examples/06_ui/01_window.tp` | 帧循环 + 全部绘画原语 + DIY Button/Slider/Checkbox/Input（纯绘画造控件），init(0,0) 全屏自适应 |
| `examples/06_ui/02_chinese.tp` | TTF 中文字体（Android/Windows/Linux 系统字体回退链）+ 中文渲染 + 点击计数 |
