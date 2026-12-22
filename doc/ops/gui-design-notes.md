# Gui 组件设计对照（CPUI 0.4.3 参考）

> 注（2026-12-22）：实现期定案转向**纯绘画 API**（raylib 风格，命名空间 `Gui` → `Ui`），
> 本笔记的组件式 P1/P2 方向搁置；现状见 `doc/modules/Ui.md`。以下保留原始设计参考。
>
> 参考项目：`cpui-0.4.3`（Rust，CPU 渲染，即时模式）——与 Gui 同范式。
> 提炼要吸收的模式，指导 Gui P1/P2。

## 1. 核心模式对照

| 维度 | CPUI | Gui 现状 | 要吸收 |
| --- | --- | --- | --- |
| **交互返回** | `Response` 结构（clicked/hovered/focused/pressed/changed/submitted） | `button()` 返回 `bool` | ✅ Response 模式 |
| **样式链** | `.primary().w_fill().small().gap(8)` 链式 | 构造函数参数 | ✅ 链式 builder |
| **Theme** | 20+ 设计令牌（surface/muted/border/accent/danger/ring/selection） | 8 个颜色 | ✅ 设计令牌体系 |
| **布局** | `Sizing`（Auto/Fill/Exact）+ Flex | Flex 行列 + 固定/百分比 | 补 Sizing |
| **脏区优化** | 3 矩形合并（Region），只重绘变化区 | 全帧重绘 | ✅ 脏区优化 |
| **组件** | 40+（Button/Table/Tree/Select/Date/Dialog/Menu/Toast...） | 5 个 | 逐步补 |
| **渲染** | `Frame` → PathList → CPU 光栅化 | Framebuffer 像素直写 | 已够 |
| **输入** | KeySet/Shortcut/拖拽/IME | 鼠标+键盘基础 | 补快捷键/拖拽 |

## 2. Response 模式（最高优先级）

**CPUI 的做法**：

```rust
if ui.button("Save").clicked() { ... }
let r = ui.button("A");
if r.hovered() { ... }
if r.double_clicked() { ... }
```

每个组件返回 `Response`（含 `id/rect/hovered/pressed/clicked/focused/changed` 等），
链式调用 `.clicked()` / `.hovered()` 取交互态。

**Gui 现状**：`button()` 返回 `bool`（只返回点击）。

**改法**：

```php
// 返回 Response 对象（含交互态），支持链式查询
$r = Gui::button($x, $y, $w, $h, "Save");
if ($r->clicked()) { ... }
if ($r->hovered()) { ... }
if ($r->doubleClicked()) { ... }
```

```php
struct Response {
    public int $id;
    public float $x, $y, $w, $h;
    public bool $hovered;
    public bool $pressed;
    public bool $clicked;
    public bool $doubleClicked;
    public bool $focused;
    public bool $changed;
    public bool $submitted;
}
```

## 3. 设计令牌 Theme（高优先级）

**CPUI 的 Theme**：20+ 语义化命名（不是"按钮背景"而是"surface/accent"）：

| 令牌 | 用途 |
| --- | --- |
| `background` | 窗口背景 |
| `foreground` | 正文文字 |
| `surface` | 卡片/输入框等浮起面 |
| `muted` | 次要填充（hover/分组/面板） |
| `muted_foreground` | 次要文字/占位符 |
| `border` | 分割线/边框 |
| `border_strong` | hover 边框 |
| `accent` | 主按钮/选中/光标 |
| `accent_hover` / `accent_active` | accent 交互态 |
| `accent_foreground` | accent 上的文字 |
| `danger` / `danger_hover` | 删除/危险操作 |
| `ring` | 焦点环 |
| `selection` | 文本选中背景 |
| `radius_sm` / `radius` / `radius_lg` | 圆角 |
| `spacing` | 间距基准 |

**Gui 现状**：`bgColor/textColor/accentColor/buttonBg/...`（8 个）。

**改法**：Theme 换成语义令牌，控件按语义取色（不是硬编码"按钮背景"）。

## 4. 脏区优化（性能关键）

**CPUI**：`Region { rects: [IRect; 3] }`——最多 3 矩形，重叠合并，只重绘变化区。

**Gui 现状**：每帧全量 `clear()` + 重绘。

**改法**：

```php
class Region {
    public int $x, $y, $w, $h;   // 脏矩形（P0 简化：单矩形）
    public function add(x, y, w, h): void;
    public function clear(): void;
}
```

- 帧前 `dirtyRegion.clear()`
- 控件写像素时标记脏区
- `endFrame()` 只推脏区到窗口（而非全帧）

## 5. 链式样式（中优先级）

**CPUI**：`Element` 泛型 builder，`.primary().w_fill().small()`。

**Gui 现状**：`button(x, y, w, h, text)` 直接给坐标。

**改法**（渐进）：

```php
// P0 保留函数式 API（简单场景）
Gui::button(20, 50, 120, 32, "OK");

// P1 加链式（复杂场景）
Gui::button(20, 50, "OK")->w(120)->h(32)->primary();
```

TP 无泛型，链式用 Fluent Builder 类模拟（返回 self）。

## 6. 组件清单（P1/P2 路线）

| 优先级 | 组件 | 参考 |
| --- | --- | --- |
| **P1** | Checkbox / Radio / Dropdown（可搜索）/ Slider / ProgressBar | CPUI checkbox/radio/select |
| **P1** | Dialog / Toast / Tooltip | CPUI feedback/ |
| **P1** | Table（排序/多选）/ Tree / 虚拟列表 | CPUI list/ |
| **P2** | Date Picker / Color Picker / File Dialog | CPUI calendar/color_picker |
| **P2** | Menu / MenuBar / Sidebar / Tabs | CPUI menu/sidebar |
| **P2** | 拖拽 / 动画 / 快捷键 | CPUI drag/inertia/input |

## 7. 立刻要改的（P0 补齐）

1. **Response 模式**——`button()` 返回 `Response` 而非 `bool`
2. **Theme 设计令牌**——8 色 → 20+ 语义令牌
3. **脏区优化**——单矩形脏区（P0），只推变化区
