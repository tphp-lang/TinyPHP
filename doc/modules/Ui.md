# Ui 即时模式绘图库

TinyPHP 的原生 GUI 库（`lib/Ui/`，安装库）：用一套代码在 Windows / Linux / macOS / Android
上画出像素一致的界面。

- **即时模式**：没有保留控件树。每一帧都从空画面开始，调用绘图函数把界面重新声明一遍；
  按钮、滑块、输入框等由你用矩形、圆、文字和 `Input` 状态自行组合。
- **软件帧缓冲**：所有绘制落在 `Framebuffer` 的 `u32` 像素数组上，平台差异全部封装在
  `window_impl.h`，Ui 层代码不依赖平台。
- **坐标系**：左上角为 `(0, 0)`，`x` 向右、`y` 向下，单位是像素。
- **颜色**：`u32`，格式为 `0xAARRGGBB`，用 `rgb()` / `rgba()` 创建。

## 最小可运行示例

```php
use Ui\Window;
use Ui\Input;
use Ui\Theme;
use function Ui\drawRectangle;
use function Ui\drawLabel;

function main(): void
{
    Window::init(0, 0, "Hello TinyPHP Ui"); // 0,0 = 平台自适应尺寸（桌面 800×600，Android 全屏）
    Theme::dark();                          // 窗口初始化默认深色，可切 Theme::light()

    $clicks = 0;

    for (!Window::shouldClose()) {
        Window::beginFrame();               // 处理输入事件 + 清理本帧画面

        if (Input::$mouseClicked) {
            $clicks = $clicks + 1;
        }

        drawRectangle(0, 0, Window::$windowW, Window::$windowH, Theme::$background);

        drawRectangle(40, 40, 160, 44, Theme::$accent);
        drawLabel(56, 56, "Click anywhere", Theme::$accentForeground);
        drawLabel(40, 100, "Clicks: " + strval($clicks), Theme::$foreground);

        Window::endFrame();                 // 只把脏区推到屏幕
        sleep(1);                           // 让出一拍 CPU，避免空转占满核心
    }

    Window::shutdown();
}
```

帧循环的顺序固定为：

```text
Window::init()
  └─ for (!Window::shouldClose())
       ├─ Window::beginFrame()  // 泵事件 → 更新 Input → 清帧（有脏区时只清脏区）
       ├─ 读取 Input + 调用绘图函数
       └─ Window::endFrame()    // 裁剪脏区并推屏
  └─ Window::shutdown()
```

## Window：窗口与帧循环

```php
use Ui\Window;
```

| 方法 | 说明 |
| --- | --- |
| `Window::init($w: int, $h: int, $title: string): !void` | 创建窗口和帧缓冲。`$w`/`$h` 传 `0` 时自动取平台尺寸（Android 取实际全屏，桌面回退 `800×600`）；窗口创建失败会通过 `!void` 显式报错。标题按 UTF-8 传入，Windows 下中文标题正常显示。 |
| `Window::shutdown(): void` | 关闭窗口并释放帧缓冲。退出帧循环后调用一次。 |
| `Window::shouldClose(): bool` | 是否收到关闭请求（标题栏关闭、系统 Quit 等）。用作 `for` 循环条件。 |
| `Window::beginFrame(): void` | 开始一帧：清空一次性输入标记、泵事件到 `Input`、更新尺寸、清空背景。 |
| `Window::endFrame(): void` | 结束一帧：把脏区裁剪到窗口范围后推送到屏幕，并清空脏区。 |
| `Window::fb(): ?Framebuffer` | 取当前帧缓冲；等价于直接读 `Window::$fb`。 |

| 字段 | 说明 |
| --- | --- |
| `Window::$windowW` / `Window::$windowH` | 当前客户区宽高（像素）。桌面窗口拉伸/最大化后会更新；布局请每帧使用这两个字段计算。 |
| `Window::$fb` | 当前 `Framebuffer`（初始化前为 `null`）。一般通过绘图函数操作，需要逐像素处理时再取它。 |
| `Window::$shouldClose` | 内部关闭标记；业务代码用 `Window::shouldClose()` 判断即可。 |

**窗口缩放**：桌面端收到尺寸变化时，`Window::$windowW/$windowH` 更新为新客户区尺寸；
下一次 `beginFrame()` 会按新尺寸重建帧缓冲，并用 `Theme::$background` 清底。
一帧内连续收到多个尺寸事件也只会重建一次。

**Android**：`Window::init(0, 0, ...)` 自动使用 `ANativeWindow` 的全屏尺寸；打包与运行说明见
[doc/ops/android-target.md](../ops/android-target.md)。

## Input：输入快照

`Window::beginFrame()` 把平台事件泵进静态快照。**只在 `beginFrame()` 与 `endFrame()` 之间读**；
带「本帧」字样的字段每帧开头清零，只在对应事件发生的这一帧为真。

```php
use Ui\Input;

if (Input::$mouseClicked && Input::$mouseX >= 40 && Input::$mouseX < 200) {
    // 处理点击
}
```

| 字段 | 说明 |
| --- | --- |
| `Input::$mouseX` / `Input::$mouseY` | 鼠标/触摸位置（`float`，像素）。指针移出窗口后可能是负值或大于窗口尺寸，不要假设一定在窗口内。 |
| `Input::$mouseDown` | 左键当前是否按住（跨帧保持）。 |
| `Input::$mouseClicked` | 本帧是否发生左键按下沿；一次点击只在一帧为 `true`。 |
| `Input::$mouseReleased` | 本帧是否发生左键抬起沿。 |
| `Input::$mouseRightDown` | 右键当前是否按住。 |
| `Input::$mouseRightClicked` | 本帧是否发生右键按下沿。 |
| `Input::$mouseMiddleDown` | 中键当前是否按住。 |
| `Input::$mouseDoubleClicked` | 本帧是否发生左键双击（Windows 已启用 `CS_DBLCLKS`）。 |
| `Input::$wheel` | 本帧滚轮增量：滚一格 `±120`，同帧多格累加，帧开头清零。 |
| `Input::$keyPressed` | 本帧按键按下沿的虚拟键码；同帧多个按键只保留最后一个。 |
| `Input::$keyReleased` | 本帧按键抬起沿的虚拟键码；同帧多个按键只保留最后一个。 |
| `Input::$shiftDown` / `Input::$ctrlDown` / `Input::$altDown` | Shift / Ctrl / Alt 当前是否按住（跨帧保持，按下/抬起时同步更新）。 |
| `Input::$textInput` | 本帧累积的文本输入，只放行可打印 ASCII（32..126），帧开头清零。退格、回车、方向键等控制键不会进入这里，请用 `Input::$keyPressed` 判断。 |

常见键码示例：`Enter = 13`、`Backspace = 8`、`Esc = 27`、`Tab = 9`、字母 `A..Z = 65..90`。
Windows 使用 `VK_*` 虚拟键码（如 Shift 16、Ctrl 17、Alt 18）。

## Theme：主题设计令牌

Theme 是一组静态颜色令牌。绘制时引用语义色，不写死 RGB，切换深浅主题只需换一组令牌。

| 方法 | 说明 |
| --- | --- |
| `Theme::dark(): void` | 切换到深色主题。`Window::init()` 会自动先调用一次。 |
| `Theme::light(): void` | 切换到浅色主题。 |

| 字段 | 建议用途 |
| --- | --- |
| `Theme::$background` | 窗口/页面底色；`beginFrame()` 自动用它清帧。 |
| `Theme::$foreground` | 主要文字、主要图标。 |
| `Theme::$surface` | 卡片、面板、输入框底色。 |
| `Theme::$muted` | 次要区域/禁用区域底色。 |
| `Theme::$mutedForeground` | 次要说明文字、占位文字。 |
| `Theme::$border` | 普通边框、分隔线。 |
| `Theme::$borderStrong` | 强调边框，或按钮按下态。 |
| `Theme::$accent` | 主操作、选中态、品牌强调色。 |
| `Theme::$accentHover` | 主操作悬停态。 |
| `Theme::$accentForeground` | 放在 `accent` 上的文字/图标颜色。 |
| `Theme::$danger` | 错误、危险操作、删除按钮。 |
| `Theme::$ring` | 焦点环、键盘聚焦外框。 |

```php
use Ui\Theme;
use function Ui\drawRectangleRounded;
use function Ui\drawLabel;

Theme::dark();
drawRectangleRounded(20, 20, 140, 40, 8, Theme::$accent);

// 自定义主题：直接覆盖静态字段即可
Theme::$accent = rgb(0, 122, 204);
drawLabel(36, 32, "Save", Theme::$accentForeground);
```

两套默认主题按 WCAG 2.x 对比度校准：正文组合（`foreground` / `mutedForeground` / `danger` /
`accentForeground` 落在 `background` / `surface` / `accent` 上）≥ 4.5:1；结构边界
（`border` / `borderStrong` / `ring` 对背景）≥ 3:1。

## 绘图函数

所有绘图函数都绘制到 `Window::$fb`。坐标和尺寸单位为像素；越界内容由帧缓冲自动裁剪。
`drawLine`、`drawLineH`、`drawLineV`、`drawCircleLines` 等描边/线条函数受 `setClipRect()` 裁剪。

### 矩形、圆、椭圆、线与多边形

| 函数 | 说明 |
| --- | --- |
| `drawRectangle($x: int, $y: int, $w: int, $h: int, $color: u32): void` | 填充矩形，左上角 `(x, y)`，尺寸 `w×h`。 |
| `drawRectangleLines($x: int, $y: int, $w: int, $h: int, $color: u32): void` | 矩形描边（1 像素）。 |
| `drawRectangleRounded($x: int, $y: int, $w: int, $h: int, $radius: int, $color: u32): void` | 真圆角矩形。半径自动钳位到 `min(radius, w/2, h/2)`；`radius <= 0` 等价于普通矩形。 |
| `drawCircle($cx: int, $cy: int, $radius: int, $color: u32): void` | 实心圆，圆心 `(cx, cy)`，半径 `radius`。 |
| `drawCircleLines($cx: int, $cy: int, $radius: int, $color: u32): void` | 圆描边（逐像素轮廓）。 |
| `drawEllipse($cx: int, $cy: int, $rh: int, $rv: int, $color: u32): void` | 实心椭圆；`rh` 为水平半径，`rv` 为垂直半径。 |
| `drawEllipseLines($cx: int, $cy: int, $rh: int, $rv: int, $color: u32): void` | 椭圆描边。 |
| `drawLine($x1: int, $y1: int, $x2: int, $y2: int, $color: u32): void` | 任意方向直线（Bresenham 算法）。 |
| `drawLineH($x1: int, $x2: int, $y: int, $color: u32): void` | 水平线，`x` 从 `x1` 到 `x2`（含端点）。 |
| `drawLineV($x: int, $y1: int, $y2: int, $color: u32): void` | 垂直线，`y` 从 `y1` 到 `y2`（含端点）。 |
| `drawTriangle($x1: int, $y1: int, $x2: int, $y2: int, $x3: int, $y3: int, $color: u32): void` | 实心三角形（扫描线填充）。 |
| `drawTriangleLines($x1: int, $y1: int, $x2: int, $y2: int, $x3: int, $y3: int, $color: u32): void` | 三角形描边。 |
| `drawPixel($x: int, $y: int, $color: u32): void` | 画单个像素。 |

### 文本、裁剪、背景与调试

| 函数 | 说明 |
| --- | --- |
| `drawLabel($x: int, $y: int, $text: string, $color: u32): void` | 用内置 8×8 点阵字体画文本；只支持 ASCII，支持 `\n` 换行。 |
| `labelWidth($text: string): int` | 测量点阵文本宽度（像素），等于 `textWidth($text)`。 |
| `measureText($text: string): int` | `textWidth()` 的别名。 |
| `drawText($x: int, $y: int, $text: string, $color: u32): void` | 底层点阵文本绘制（等价于 `drawLabel`）。 |
| `textWidth($text: string): int` | 按字节长度计算点阵文本宽度：`length(text) * 8`。 |
| `textHeight(): int` | 内置点阵字体高度，固定返回 `8`。 |
| `drawTextEx($font: Font, $text: string, $x: int, $y: int, $scale: int, $color: u32): void` | 用自定义 `Font` 按 `scale` 放大绘制点阵文本；支持 `\n`。 |
| `measureTextEx($font: Font, $text: string, $scale: int): int` | 测量自定义点阵字体单行宽度：`length(text) * glyphW * scale`（不按 UTF-8 解码）。 |
| `setClipRect($x: int, $y: int, $w: int, $h: int): void` | 设置裁剪矩形；之后的绘制只保留落在矩形内的部分。 |
| `clearClipRect(): void` | 取消裁剪，恢复整帧范围。 |
| `clearBackground($color: u32): void` | 用指定颜色清空整个帧缓冲（忽略当前裁剪）。 |
| `drawFPS($x: int, $y: int): void` | 在 `(x, y)` 处用点阵字体显示 `FPS: <n>`；每满 1 秒结算一次，第一秒内显示 `FPS: 0`。 |

```php
use function Ui\setClipRect;
use function Ui\clearClipRect;
use function Ui\drawCircle;

setClipRect(20, 20, 100, 80); // 圆超出 100×80 区域的部分不会画出来
drawCircle(70, 60, 60, Theme::$accent);
clearClipRect();
```

## 颜色

颜色统一用 `u32` 表示，内存布局是 `0xAARRGGBB`。支持从 RGB/RGBA 构造、从十六进制整数构造、
拆分量以及调整透明度。

| 函数 | 说明 |
| --- | --- |
| `rgb($r: int, $g: int, $b: int): u32` | 由 0..255 的 `r/g/b` 构造不透明颜色（alpha=255）。 |
| `rgba($r: int, $g: int, $b: int, $a: int): u32` | 由 `r/g/b/a`（0..255）构造颜色；`a=0` 全透明，`a=255` 不透明。 |
| `colorFromHex($hex: int): u32` | 把 `0xAARRGGBB` 格式的整数原样转成颜色值；不会自动补 alpha，不透明颜色请用 `rgb()` 或传入 `0xFF......`。 |
| `fade($color: u32, $alpha: int): u32` | 替换颜色的 alpha 分量；`alpha` 自动钳位到 0..255。 |
| `colorR($c: u32): int` | 取红色分量（0..255）。 |
| `colorG($c: u32): int` | 取绿色分量（0..255）。 |
| `colorB($c: u32): int` | 取蓝色分量（0..255）。 |
| `colorA($c: u32): int` | 取 alpha 分量（0..255）。 |

预定义颜色（raylib 风格，全部是函数，返回 `u32`）：

| 函数 | 颜色 |
| --- | --- |
| `colorBlack(): u32` | 黑 |
| `colorWhite(): u32` | 白 |
| `colorRed(): u32` | 红 |
| `colorGreen(): u32` | 绿 |
| `colorBlue(): u32` | 蓝 |
| `colorYellow(): u32` | 黄 |
| `colorOrange(): u32` | 橙 |
| `colorPurple(): u32` | 紫 |
| `colorPink(): u32` | 粉 |
| `colorSkyblue(): u32` | 天蓝 |
| `colorGold(): u32` | 金 |
| `colorBeige(): u32` | 米色 |
| `colorBrown(): u32` | 棕 |
| `colorLime(): u32` | 青柠绿 |
| `colorDarkgray(): u32` | 深灰 |
| `colorLightgray(): u32` | 浅灰 |
| `colorMagenta(): u32` | 品红 |
| `colorBlank(): u32` | 全透明 |

```php
use function Ui\rgb;
use function Ui\rgba;
use function Ui\colorFromHex;
use function Ui\fade;
use function Ui\drawRectangle;

$blue = rgb(80, 160, 255);
$glass = rgba(0, 0, 0, 120);
$hex = colorFromHex(0x7F3366FF); // 0xAARRGGBB：alpha = 0x7F
drawRectangle(20, 20, 100, 40, fade($blue, 128));
```

## Framebuffer：帧缓冲

通常不需要直接操作 `Framebuffer`：上面的绘图函数已经封装了常用原语。需要逐像素读改写、
混合透明度或实现自己的绘制逻辑时，用 `Window::$fb` 或 `Window::fb()`：

```php
$fb = Window::fb();
if ($fb != null) {
    $fb->blendPixel(100, 80, fade(colorRed(), 128), 128);
    $px = $fb->getPixel(100, 80);
}
```

| 字段 | 说明 |
| --- | --- |
| `Framebuffer::$width` / `Framebuffer::$height` | 帧缓冲宽高（像素）。 |
| `Framebuffer::$pixels` | `u32[]` 像素数组，行优先：`pixels[y * width + x]`，格式 `0xAARRGGBB`。 |
| `Framebuffer::$clipX` / `Framebuffer::$clipY` / `Framebuffer::$clipW` / `Framebuffer::$clipH` | 当前裁剪矩形。 |
| `Framebuffer::$dirty` | 脏区 `Region`；绘制会登记变化区域，`endFrame()` 只推送该区域。 |

| 方法 | 说明 |
| --- | --- |
| `Framebuffer::__construct($w: int, $h: int)` | 创建 `w×h` 帧缓冲；像素初始化为 0，裁剪区为整帧。一般由 `Window::init()` 代劳。 |
| `Framebuffer::clear($color: u32): void` | 把整帧清成 `$color`，并登记全帧脏区。 |
| `Framebuffer::fill($rx: int, $ry: int, $rw: int, $rh: int, $color: u32): void` | 填充矩形；自动裁剪到「帧缓冲 ∩ 当前 clipRect」，可直接传越界坐标。 |
| `Framebuffer::stroke($rx: int, $ry: int, $rw: int, $rh: int, $color: u32): void` | 画 1 像素矩形边框。 |
| `Framebuffer::fillRound($rx: int, $ry: int, $rw: int, $rh: int, $color: u32): void` | 圆角矩形填充，固定半径 4（受宽高限制自动缩小）。 |
| `Framebuffer::setPixel($x: int, $y: int, $color: u32): void` | 写一个像素，带裁剪检查；越界或裁剪外忽略。 |
| `Framebuffer::getPixel($x: int, $y: int): u32` | 读一个像素，无裁剪检查；越界返回 0。 |
| `Framebuffer::blendPixel($x: int, $y: int, $color: u32, $alpha: int): void` | 按 `alpha`（0..255）把 `$color` 与目标像素混合；`alpha >= 255` 等同于直接写像素。 |
| `Framebuffer::drawHLine($x1: int, $x2: int, $y: int, $color: u32): void` | 画水平线（含两端点）。 |
| `Framebuffer::drawVLine($x: int, $y1: int, $y2: int, $color: u32): void` | 画垂直线（含两端点）。 |
| `Framebuffer::clipRect($x: int, $y: int, $w: int, $h: int): void` | 设置裁剪矩形。 |
| `Framebuffer::clearClip(): void` | 清除裁剪，恢复整帧。 |

**脏区机制**：`beginFrame()` 有脏区时只清脏矩形、否则清全帧；`endFrame()` 只把脏区裁剪后
推送到窗口。直接调用 `Framebuffer::fill()` 等底层方法也会自动登记脏区，不需要手动维护。

## 字体

### 点阵字体（默认）

内置 8×8 点阵字体，共 95 个可打印 ASCII 字形（32..126）。小写字母 `a..z` 独立设计，
支持 `drawLabel()` / `drawText()` 直接绘制。需要放大时用 `drawTextEx()` 指定 `scale`。

| 函数 | 说明 |
| --- | --- |
| `defaultFont(): Font` | 返回内置 8×8 点阵字体（95 个 ASCII 字形）。 |
| `drawTextEx($font: Font, $text: string, $x: int, $y: int, $scale: int, $color: u32): void` | 用指定点阵字体绘制文本；每个字形按 `scale` 放大，`\n` 换行。 |
| `measureTextEx($font: Font, $text: string, $scale: int): int` | 按字节长度测量单行宽度（不解析 UTF-8，也不按 `\n` 分行）。 |

| 方法 | 说明 |
| --- | --- |
| `Font::make($name: string, $glyphW: int, $glyphH: int, $glyphs: u8[], $firstChar: int, $lastChar: int): Font` | 创建自定义点阵字体。`glyphs` 按字符码点顺序拼接，每个字形占 `glyphH` 个字节，每字节为一行位图（高位在左）。 |
| `Font::glyph($ch: int): u8[]` | 取指定字符的字形行数据；超出 `firstChar..lastChar` 或字体为空时返回兜底字形。 |

| 字段 | 说明 |
| --- | --- |
| `Font::$name` | 字体名称。 |
| `Font::$glyphW` / `Font::$glyphH` | 单个字形宽高（像素）。 |
| `Font::$glyphs` | `u8[]` 字形位图数据。 |
| `Font::$firstChar` / `Font::$lastChar` | 字体覆盖的起止字符码点。 |

### TTF 字体（中文 / Unicode）

需要中文、日文或任意 Unicode 时使用 TTF。基于 `stb_truetype` **按需光栅化**：用到哪个
码点才生成哪个字形。

| 函数 | 说明 |
| --- | --- |
| `loadTtf($path: string, $pixelHeight: int, $firstChar: int, $numChars: int): bool` | 加载 TTF/TTC 字体文件；成功返回 `true`，失败返回 `false`。`pixelHeight` 为字号像素高度；后两个参数为兼容接口保留（当前按需光栅化，不使用预生成范围）。单个字体文件上限 50MB。 |
| `freeTtf(): void` | 释放当前 TTF 句柄并清空字形灰度缓冲。 |
| `drawTextTtf($text: string, $x: int, $y: int, $color: u32): int` | 绘制 UTF-8 文本。`(x, y)` 是**首行基线左端**；支持 `\n` 换行（回到 `x`，下移 `ttfLineHeight()`）；返回最后一行宽度；未加载字体或没有帧缓冲时返回 0。 |
| `measureTtf($text: string): int` | 测量文本宽度（像素）；多行时返回最宽一行的宽度。 |
| `ttfLineHeight(): int` | 当前已加载 TTF 的行高（像素）；未加载时返回 0。 |

TTF 文本绘制示例：

```php
use function Ui\loadTtf;
use function Ui\freeTtf;
use function Ui\drawTextTtf;
use function Ui\measureTtf;
use function Ui\ttfLineHeight;
use function Ui\rgb;

$loaded = loadTtf("fonts/NotoSansSC-Regular.ttf", 24, 32, 65536);
if (!$loaded) {
    $loaded = loadTtf("C:/Windows/Fonts/msyh.ttc", 24, 32, 65536);
}

if ($loaded) {
    $text = "你好，TinyPHP\n第二行";
    drawTextTtf($text, 20, 60, rgb(255, 255, 255));
    $w = measureTtf($text);
    $lh = ttfLineHeight();
}

freeTtf();
```

**TTF 基线说明**：`drawTextTtf(text, x, y, color)` 的 `y` 对应首行基线，大多数字形落在
`y-20..y+2`（以字号 24 为例）；多行时每行的间距就是 `ttfLineHeight()`。

**Android 字体注意**：主流 Android ROM 的 CJK 字体多为 CFF2 可变字体，`stb_truetype`
只支持 `glyf` / `CFF ` 表，无法直接加载。Android 建议把静态 TTF 放到入口 `.tp` 同目录的
`assets/fonts/<name>.ttf`，`ApkBuilder` 会自动打进 APK；`loadTtf("fonts/NotoSansSC-Regular.ttf", ...)`
即可读取。字体获取方式见 `examples/06_ui/assets/fonts/` 目录说明。

> 彩色 emoji 不在支持范围：4 字节 UTF-8 码点可以解码，但 `stb_truetype` 不渲染彩色 glyph，
> 通常会落到 `.notdef` 方框；`msyh` 等系统字体本身也没有 emoji 字形。

## 常用模式：DIY 控件

由于是即时模式，控件状态需要调用方保存；每帧根据当前状态和 `Input` 重新画一遍即可。
最常用的模式是「命中测试 → 悬停/按下配色 → 点击沿更新状态」：

```php
function hit($mx: int, $my: int, $x: int, $y: int, $w: int, $h: int): bool
{
    return $mx >= $x && $mx < $x + $w && $my >= $y && $my < $y + $h;
}

// 放在帧循环内：
$mx = (int)Input::$mouseX;
$my = (int)Input::$mouseY;
$hover = hit($mx, $my, 20, 40, 140, 40);

$btnColor = Theme::$accent;
if ($hover) { $btnColor = Theme::$accentHover; }
if ($hover && Input::$mouseDown) { $btnColor = Theme::$borderStrong; }
if ($hover && Input::$mouseClicked) { $clicks = $clicks + 1; }

drawRectangleRounded(20, 40, 140, 40, 8, $btnColor);
drawLabel(36, 52, "Button", Theme::$accentForeground);
if ($hover && Input::$mouseClicked) {
    drawRectangleLines(18, 38, 144, 44, Theme::$ring);
}
```

其他常用 DIY 控件：

- **复选框**：用 `$checked` 布尔变量保存状态，点击切换；画矩形 + 选中时画勾。
- **滑块**：按下时记录拖动偏移，`Input::$mouseDown` 按住时更新值，松开结束拖动；用 `Input::$wheel` 支持滚轮微调。
- **文本输入**：用 `string` 变量保存内容；每帧把 `Input::$textInput` 追加到末尾，用 `Input::$keyPressed` 处理 Backspace（8）和 Enter（13）。
- **拖拽画布**：用 `Input::$mouseDown` 记录上一个点，`drawLine()` 连接当前点；右键按下沿可清空。

完整实现参考 `examples/06_ui/04_controls.tp`（按钮、复选框、单选组、滑块、进度条、文本输入框）
和 `examples/06_ui/06_events.tp`（拖拽画布、事件日志）。

## 示例

在 `examples/06_ui/` 目录下运行，例如：`php ../../main.php run ./01_window.tp`。

| 示例 | 覆盖内容 |
| --- | --- |
| `examples/06_ui/01_window.tp` | 帧循环 + 全部绘画原语 + DIY Button/Slider/Checkbox/Input；`Window::init(0, 0, ...)` 自适应。 |
| `examples/06_ui/02_chinese.tp` | TTF 中文字体（Android/Windows/Linux 系统字体回退链）+ 中文渲染 + 点击计数。 |
| `examples/06_ui/03_shapes.tp` | 图形原语画廊：真圆角矩形（多半径/胶囊）、圆与圆环、椭圆、三角形、星形线、裁剪矩形、`blendPixel` 透明度阶梯、`drawPixel` 棋盘。 |
| `examples/06_ui/04_controls.tp` | DIY 控件集：按钮（悬停/按下/点击沿）、复选框、单选组、拖拽+滚轮滑块、进度条、聚焦文本框（ASCII 输入/光标闪烁/Backspace/Enter）、深浅主题切换、实时事件面板与事件日志。 |
| `examples/06_ui/05_theme.tp` | Theme 令牌色板 + 深浅主题切换（按钮或 T 键）+ TTF 中文排版：按钮样本、多行 `\n` 文本、`measureTtf`/`ttfLineHeight` 度量、跨平台字体回退。 |
| `examples/06_ui/06_events.tp` | 输入事件监视器 + 手绘画布：左键拖拽画线、右键清空、滚轮调笔刷半径、双击/修饰键/KeyDown/KeyUp/文本输入实时面板与事件日志。 |

## 平台与性能提示

- **桌面端**：`Window::init(0, 0, ...)` 回退到 `800×600`；窗口可自由拉伸/最大化，按
  `Window::$windowW/$windowH` 布局即可自适应。
- **Android**：使用 NativeActivity 打包 APK（`-os android`，见
  [doc/ops/android-target.md](../ops/android-target.md)）；`beginFrame()` 每次轮询会顺带泵
  `ALooper` 处理触摸和生命周期事件。
- **帧率控制**：示例循环中 `sleep(1)` 用于让出 CPU，避免无事件时空转占满一个核心。
- **重绘开销**：全屏 `fill` 约几毫秒量级；静态界面可依赖脏区机制，只有变化的矩形会推送到屏幕。
- **macOS**：窗口分支已实现，CI 编译验证；真机窗口手验见 `tests/manual/ui_window.tp`。