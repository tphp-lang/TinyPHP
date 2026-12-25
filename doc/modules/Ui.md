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
| `Window::init(w, h, title): !void` | 建帧缓冲、开窗；失败走 `!void` 显式报错。`w`/`h` 传 `0` = 平台屏幕实际尺寸（Android 取全屏；桌面回退 800×600）。标题按 UTF-8 传入，Windows 走宽字符窗口 API（中文标题正常显示） |
| `Window::shouldClose(): bool` | 关闭请求（Quit 事件/平台关闭） |
| `Window::beginFrame(): void` | 泵事件到 `Input` 快照；清帧——有脏区只清脏矩形。**Android 上每次 poll 顺带泵 ALooper**（触摸/生命周期事件由此进队列） |
| `Window::endFrame(): void` | 脏区裁剪后推屏，清空脏区 |
| `Window::fb(): ?Framebuffer` | 取帧缓冲（直接操作像素） |

**窗口缩放**：桌面窗口可自由拉伸/最大化。收到尺寸变化后 `Window::$windowW/$windowH`
更新为新的客户区尺寸，并在下一帧开头重建同尺寸帧缓冲、以 `Theme::$background`
清底（一帧内堆积的多个 WM_SIZE 只重建一次）；绘制代码用 `Window::$windowW/H`
布局即可自适应。帧率高时示例循环里 `sleep(1)` 让出一拍 CPU（全速空转约占满一个核）。

```text
Android 走 NativeActivity（`-os android` 打包 APK），编译与真机验收见
[doc/ops/android-target.md](../ops/android-target.md)。
```

## 输入快照（Input）

`beginFrame()` 把平台事件泵进静态快照，帧内直接读：

| 字段 | 说明 |
| --- | --- |
| `Input::$mouseX / $mouseY` | 鼠标/触摸位置（窗口外拖出时为负值或超出窗口，不会再回绕成 65535） |
| `Input::$mouseDown / $mouseClicked / $mouseReleased` | 左键按下状态 / 本帧按下沿 / 本帧抬起沿 |
| `Input::$mouseRightDown / $mouseRightClicked` | 右键按下中 / 本帧右键按下沿 |
| `Input::$mouseMiddleDown` | 中键按下中 |
| `Input::$mouseDoubleClicked` | 本帧左键双击（Windows 需 `CS_DBLCLKS`，已启用） |
| `Input::$wheel` | 本帧滚轮增量：一格 ±120，同帧多格累加，每帧开头清零 |
| `Input::$keyPressed / $keyReleased` | 本帧按下沿 / 抬起沿的虚拟键码（Windows 为 VK_*；修饰键 16=Shift 17=Ctrl 18=Alt 同步更新下面三个布尔） |
| `Input::$shiftDown / $ctrlDown / $altDown` | 修饰键当前是否按住（按下/抬起时更新，跨帧保持） |
| `Input::$textInput` | 本帧累积文本输入：放行全部可打印 ASCII（32..126：空格、数字、字母及 `` !"#$%&'()*+,-./:;<=>?@[\]^_`{|}~ `` 等标点，越界字节忽略）；数字键（含小键盘）统一由字符事件进入，不会重复追加 |

## 主题（Theme 设计令牌）

静态设计令牌，绘画时只引用语义色，不写死 RGB：

```php
Theme::dark();    // 或 Theme::light()
drawRectangle(20, 200, 40, 30, Theme::$accent);
```

令牌集：`background / foreground / surface / muted / mutedForeground /
border / borderStrong / accent / accentHover / accentForeground /
danger / ring`。新增主题 = 改一组静态字段。

两套默认主题的色值按 WCAG 2.x 对比度校准过（深色主题的 `accentForeground`
是深蓝字配亮蓝 accent，浅色主题的 `accent` 是深蓝底配白字）：
正文组合（`foreground`、`mutedForeground`、`danger`、`accentForeground` 落在
`background`/`surface`/`accent` 上）≥ 4.5:1；结构边界（`border`/`borderStrong`/
`ring` 对背景）≥ 3:1。自定主题可沿用同一约束复核。

## 绘画原语（`Ui` 命名空间自由函数）

| 类别 | 原语 |
| --- | --- |
| 矩形 | `drawRectangle` `drawRectangleLines` `drawRectangleRounded` |
| 圆/椭圆 | `drawCircle` `drawCircleLines` `drawEllipse` `drawEllipseLines` |
| 线/点 | `drawLine` `drawLineH` `drawLineV` `drawPixel` |
| 三角 | `drawTriangle` `drawTriangleLines` |
| 文本 | `drawLabel`（点阵）`drawTextTtf`（TTF）`measureText` `labelWidth` `measureTtf` `ttfLineHeight` |
| 裁剪 | `setClipRect` `clearClipRect` `clearBackground` |
| 调试 | `drawFPS`（实时："FPS: <n>"，`Time\nowMs` 每满 1 秒结算一次帧率，第一秒内显示 `FPS: 0`） |
| 颜色 | `rgb` `rgba` `colorR/G/B/A` `colorFromHex` `fade` |
| 常量色 | `colorBlack/White/Red/Green/Blue/Yellow/Orange/Purple/Pink/Skyblue/Gold/Beige/Brown/Lime`（raylib 风格） |

## Framebuffer

u32 像素数组（`0xAARRGGBB`，`u32` 内存布局即 BGRA，直接给 Windows DIB 推屏；
行优先）+ 绘制原语 + 脏区跟踪——`endFrame()` 只把变化的矩形推到窗口。

- `drawRectangleRounded(x, y, w, h, radius, color)` 是真圆角：半径钳位到
  `min(radius, w/2, h/2)`，上下各 r 行按圆方程逐行内缩；`radius <= 0` 即普通矩形。
- `fillRound(x, y, w, h, color)` 是固定半径 4 的真圆角逐行内缩版。
- `fill` 先按 clipRect ∩ 帧缓冲裁剪，再对每行像素直接写入（只登记一次脏区），
  800×600 全屏填充约 7 ms（旧的逐像素 setPixel 约 22 ms）。
- 脏区仍记录**请求矩形**（不做裁剪后的紧缩），推屏时由 `endFrame` 统一裁剪。

| API | 说明 |
| --- | --- |
| `clear(color)` | 清全帧 |
| `fill(x, y, w, h, color)` / `stroke(...)` | 矩形填充/描边（fill 自动裁剪，可传越界坐标） |
| `fillRound(...)` | 圆角矩形（固定半径 4，真圆角） |
| `drawHLine / drawVLine` | 直线 |
| `setPixel / getPixel` | 像素读写 |
| `blendPixel(x, y, color, alpha)` | Alpha 混合 |
| `clipRect(x, y, w, h)` / `clearClip()` | 裁剪矩形 |

## 字体

两层字体系统：

1. **点阵 Font**：8×8 字形（内置 + `Font` 类自定义），`drawLabel`
   直接可用，零外部依赖——默认。内置 95 个可打印 ASCII 字形：
   `a–z` 是独立设计的小写字形（x-height 占第 2–6 行，`g j p q y` 有降部到第 7 行），
   不再与 `A–Z` 共用大写形状。
2. **TTF**：支持中文/任意 Unicode，按需光栅化（用到哪个码点才烘焙哪个字形）。
   `drawTextTtf(text, x, y, color)` 的 `(x, y)` 是**首行基线（baseline）左端**，字形
   大多落在 `y-20..y+2` 之间；支持 `\n` 换行（回到 `x`，基线下移 `ttfLineHeight()`），
   返回最后一行宽度；UTF-8 解码含 4 字节码点（emoji 能按单码点解码，但
   stb_truetype 不渲染彩色 emoji，通常落到 .notdef 方框；msyh 等系统字体无 emoji 字形）。
   `measureTtf` 多行时返回最宽一行宽度。字形灰度缓冲为 256×256 静态复用
   （`freeTtf()` 时释放句柄并清空缓冲），不再每次调用重建。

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
| `examples/06_ui/03_shapes.tp` | 图形原语画廊：真圆角矩形（多半径/胶囊）、圆与圆环、椭圆、三角形、星形线、裁剪矩形、`blendPixel` 透明度阶梯、`drawPixel` 棋盘 |
| `examples/06_ui/04_controls.tp` | DIY 控件集：按钮（悬停/按下/点击沿）、复选框、单选组、拖拽+滚轮滑块、进度条、聚焦文本框（ASCII 输入/光标闪烁/Backspace/Enter）、深浅主题切换、实时事件面板与事件日志 |
| `examples/06_ui/05_theme.tp` | Theme 令牌色板 + 深浅主题切换（按钮或 T 键）+ TTF 中文排版：按钮样本、多行 `\n` 文本、`measureTtf`/`ttfLineHeight` 度量、跨平台字体回退 |
| `examples/06_ui/06_events.tp` | 输入事件监视器 + 手绘画布：左键拖拽画线、右键清空、滚轮调笔刷半径、双击/修饰键/KeyDown/KeyUp/文本输入实时面板与事件日志 |
