# Gui 纯绘画 API 对照（raylib 6.2 参考）

> 注（2026-12-22）：命名空间定案 `Gui` → `Ui`，主类 `Gui` → `Window`；
> 现状见 `doc/modules/Ui.md`。下表 `Gui::init/shutdown/...` 对应 `Ui\Window::*`。
>
> 参考：`raylib-6.2/src/raylib.h`。Gui 定位 = **raylib 的 TP 版**（软件帧缓冲替代 GPU）。

## 1. API 对照表

| raylib | Gui（TP） | 说明 |
| --- | --- | --- |
| `InitWindow(w,h,title)` | `Gui::init(w,h,title)` | 初始化窗口 |
| `CloseWindow()` | `Gui::shutdown()` | 关闭窗口 |
| `WindowShouldClose()` | `Gui::shouldClose()` | 窗口关闭检查 |
| `BeginDrawing()` | `Gui::beginFrame()` | 开始绘制 |
| `EndDrawing()` | `Gui::endFrame()` | 结束绘制 + 推屏 |
| `ClearBackground(color)` | `Gui::clearBackground(color)` | 清背景 |
| `DrawPixel(x,y,color)` | `drawPixel(x,y,color)` | 画像素 |
| `DrawLine(x1,y1,x2,y2,color)` | `drawLine(x1,y1,x2,y2,color)` | 画线 |
| `DrawLineH/V` | `drawLineH/drawLineV` | 水平/垂直线 |
| `DrawRectangle(x,y,w,h,color)` | `drawRectangle(x,y,w,h,color)` | 矩形填充 |
| `DrawRectangleLines(...)` | `drawRectangleLines(...)` | 矩形描边 |
| `DrawRectangleRounded(...)` | `drawRectangleRounded(...)` | 圆角矩形 |
| `DrawCircle(x,y,r,color)` | `drawCircle(x,y,r,color)` | 圆填充 |
| `DrawCircleLines(...)` | `drawCircleLines(...)` | 圆描边 |
| `DrawEllipse(x,y,rh,rv,color)` | `drawEllipse(x,y,rh,rv,color)` | 椭圆 |
| `DrawTriangle(v1,v2,v3,color)` | `drawTriangle(...)` | 三角形 |
| `DrawPoly(center,sides,r,rot,color)` | `drawPoly(...)` | 多边形 |
| `DrawText(text,x,y,size,color)` | `drawText(text,x,y,color)` | 文本（8×8 点阵） |
| `MeasureText(text,size)` | `measureText(text)` | 文本宽度 |
| `DrawFPS(x,y)` | `drawFPS(x,y)` | FPS 显示 |
| `GetMouseX/Y()` | `Input::$mouseX/mouseY` | 鼠标位置 |
| `IsMouseButtonPressed(btn)` | `Input::$mouseClicked` | 鼠标点击 |
| `IsMouseButtonDown(btn)` | `Input::$mouseDown` | 鼠标按下 |
| `IsKeyPressed(key)` | `Input::$keyPressed` | 按键 |
| `GetCharPressed()` | `Input::$textInput` | 字符输入 |
| `SetTargetFPS(fps)` | `Gui::setTargetFPS(fps)` | 目标帧率 |
| `GetFrameTime()` | `Gui::frameTime()` | 帧时间 |
| `Fade(color,alpha)` | `fade(color, alpha)` | 透明度 |
| `GetColor(hex)` | `colorFromHex(hex)` | 十六进制颜色 |
| `ColorFromHSV(h,s,v)` | `colorFromHSV(h,s,v)` | HSV 颜色 |

## 2. 数据类型对照

| raylib | Gui（TP） | 说明 |
| --- | --- | --- |
| `Color { r,g,b,a }` | `u32`（RGBA8888） | 颜色（简化为 u32） |
| `Vector2 { x,y }` | 无（直接传 x,y） | TP 无泛型，省略 Vector2 |
| `Rectangle { x,y,w,h }` | 无（直接传 x,y,w,h) | 同上 |

## 3. 预定义颜色（raylib 风格）

```php
BLACK, WHITE, RED, GREEN, BLUE, YELLOW, ORANGE, PURPLE,
PINK, MAGENTA, SKYBLUE, GOLD, BEIGE, BROWN, LIME, DARKGRAY, ...
```

## 4. 设计要点

1. **命名**：raylib 用 PascalCase（C），Gui 用 camelCase（TP 惯例）
2. **颜色**：raylib 用 `Color` struct，Gui 用 `u32`（更简单）
3. **坐标**：raylib 用 `float`，Gui 用 `int`（软件帧缓冲像素对齐）
4. **文本**：raylib 有 TTF 字体，Gui 用 8×8 点阵（P0）
5. **圆角/渐变/多边形**：raylib 支持，Gui P1/P2 补齐
