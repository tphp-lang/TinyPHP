# Android 目标（`-os android`）

> 状态：设计定稿，未实现（2026-12-21）。
> 产物形态：**完整 APK（自绘 UI）**（用户选定）——TinyPHP 直接控制屏幕，
> ANativeWindow + 软件帧缓冲，不走 JNI/WebView 混合。
> CLI：`-os android`（与 `windows`/`linux`/`darwin`/`freestanding` 同族）。

## 1. 定位

TP 程序编译成**独立 APK**，TinyPHP 全权控制画面与输入。参考游戏引擎
（raylib/SDL 的 Android 后端）的「native activity + 自绘循环」模型。

**非目标**：JNI 混合（Java/Kotlin 壳）、WebView、Compose/XML 布局、
Google Play 发布流程（签名工具链已覆盖，发布自理）。

## 2. 技术栈

| 层 | 选型 | 说明 |
| --- | --- | --- |
| 内核 | Android（Linux） | `TPHP_OS` = `android` |
| libc | **bionic**（NDK 自带） | 无 glibc——`os_impl.h` 需补分支 |
| 工具链 | **NDK clang**（外部依赖） | 缺了显式报错（Db\MySQL 策略） |
| 画面 | **ANativeWindow** + 软件帧缓冲 | CPU 绘制，零 EGL/GLES 依赖 |
| 入口 | `android_native_app_glue` | NDK 标准 NativeActivity 底座 |
| 打包 | aapt2 + apksigner（SDK build-tools） | 签名/对齐/生成 APK |

## 3. 编译链路

### 3.1 CLI

```bash
tphp build app.tp -os android -arch arm64 -o app
# 产出：app.apk（签名就绪）或 app.so（仅 .so，供外部打包）
```

| 参数 | 值 | 说明 |
| --- | --- | --- |
| `-os android` | | 新目标平台 |
| `-arch` | `arm64`（默认）/ `arm` | 对应 arm64-v8a / armeabi-v7a |
| `--cc` | `clang`（NDK） | 需设 `ANDROID_NDK` 环境变量 |
| `-o` | | 输出 APK（默认）或 `.so`（`--shared`） |

### 3.2 目标注册（Pref.php）

```php
'android' => ['arm64', 'arm'],
```

### 3.3 工具链选择（Cc.php）

```
NDK clang:
  $ANDROID_NDK/toolchains/llvm/prebuilt/<host>/bin/
    aarch64-linux-android<api>-clang     (arm64)
    armv7a-linux-androideabi<api>-clang  (arm)

最小 API 等级：android-24（Android 7.0，ANativeWindow 稳定）
```

**依赖检测**：`ANDROID_NDK` 未设 / 目录不存在 → 显式报错（不静默降级）。
`--cc gcc`/`tcc` 不支持 android 目标 → 报错。

### 3.4 链接标志

```bash
<ndk-clang> -shared -fPIC \
  -I$ANDROID_NDK/sources/android/native_app_glue \
  -landroid -llog -lEGL -lGLESv2 \
  native_app_glue.c app.c -o libapp.so
```

`-lEGL -lGLESv2` 预留（P1 GPU 后端），P0 软件帧缓冲不用。

## 4. 运行时架构

### 4.1 入口（NativeActivity）

AndroidManifest 声明 `android.app.lib_name` → 系统加载 `libapp.so` →
`android_main()`（native_app_glue）→ TP `function main()`。

```
Java Activity
  └─ System.loadLibrary("app")
       └─ ANativeActivity_onCreate (glue)
            └─ android_main(struct android_app*)
                 └─ tphp_main()   ← 生成的 TP 入口
```

### 4.2 帧缓冲绘制（P0）

```c
// android_impl.h
static void tphp_draw_init(void);              // 获取 ANativeWindow
static void tphp_draw_frame(u32 *pixels, int w, int h); // 锁/写/解锁
static int  tphp_poll_event(TphpEvent *e);     // 触摸/按键/生命周期
```

TP 侧：

```php
use Android\Screen;

Screen::open();                          // 获取窗口
$s = new Screen(720, 1280);              // 按屏幕尺寸建缓冲

for (true) {
    $ev = Screen::pollEvent();           // 触摸/退出
    if ($ev->type == Android\EVENT_QUIT) {
        break;
    }
    $s->clear();
    $s->drawRect(100, 200, 200, 200, Android\rgb(255, 0, 0));
    $s->drawText(50, 50, "Hello Android", Android\rgb(255, 255, 255));
    Screen::present($s);                 // 帧缓冲 → ANativeWindow
}
Screen::close();
```

### 4.3 生命周期

| 事件 | 行为 |
| --- | --- |
| `APP_CMD_INIT_WINDOW` | 获取 ANativeWindow，开始绘制 |
| `APP_CMD_TERM_WINDOW` | 窗口销毁，暂停绘制 |
| `APP_CMD_GAINED_FOCUS` / `LOST_FOCUS` | 可见性变化 |
| `APP_CMD_DESTROY` | 退出，清理资源 |

TP 侧回调（零捕获闭包）：

```php
Android\onResume(fn () => { ... });
Android\onPause(fn () => { ... });
Android\onDestroy(fn () => { ... });
```

### 4.4 输入事件

| TP 结构 | 说明 |
| --- | --- |
| `TouchEvent { x, y, action }` | ACTION_DOWN/MOVE/UP |
| `KeyEvent { keyCode, action }` | 物理/虚拟按键 |
| `QuitEvent` | 返回键/系统销毁 |

```php
$ev = Android\pollEvent();
if ($ev->type == Android\EVENT_TOUCH) {
    $tx = $ev->x;
    $ty = $ev->y;
}
```

## 5. 屏幕绘制 API（Android\Screen）

```php
$s = new Screen(width, height);    // 像素尺寸（自动从窗口获取）
$s->clear(rgb(0, 0, 0));
$s->fill(x, y, w, h, rgb(r, g, b));
$s->drawText(x, y, str, color);    // 内置 8x16 点阵字体（P0）
$s->present();                     // 推到 ANativeWindow
```

| 说明 | 详情 |
| --- | --- |
| 像素格式 | RGBA8888（`u32`/像素，行优先） |
| 字体 | 内置 8×16 ASCII 点阵（~2KB TP 常量表）；TTF P2 |
| 帧率 | `pollEvent` + `present` 构成主循环，不强制 60fps |
| 旋转 | P0 竖屏锁定（Manifest `screenOrientation`）；P1 处理旋转 |

## 6. APK 打包链路

```
app.tp → [tphp 编译] → app.c → [NDK clang] → libapp.so
       → [aapt2]     → resources.arsc + AndroidManifest.xml
       → [zipalign]  → app-unsigned.apk
       → [apksigner] → app.apk
```

| 步骤 | 工具 | 依赖 |
| --- | --- | --- |
| 编译 .tp → .c → .so | tphp + NDK clang | `ANDROID_NDK` |
| 资源/清单 | aapt2（SDK build-tools） | `ANDROID_SDK` |
| 对齐 | zipalign | `ANDROID_SDK` |
| 签名 | apksigner | `ANDROID_SDK`；debug keystore 自动创建 |

**依赖策略**：`ANDROID_NDK` + `ANDROID_SDK` 任一缺失 → 显式报错 + 指引安装。
不静默跳过打包步骤。

### 6.1 AndroidManifest.xml 模板

```xml
<manifest package="com.tphp.app" android:versionCode="1">
  <uses-sdk android:minSdkVersion="24" android:targetSdkVersion="34"/>
  <application android:hasCode="false">
    <activity android:name="android.app.NativeActivity"
              android:screenOrientation="portrait">
      <meta-data android:name="android.app.lib_name" android:value="app"/>
    </activity>
  </application>
</manifest>
```

`android:hasCode="false"` = 纯 native APK（无 Java 类）。

## 6.2 用户环境准备（开发者指南）

`-os android` 需要 **Android 开发环境**——TinyPHP 不替用户安装 NDK/SDK。
这是外部依赖，与 `Db\Mysql` 缺 libmysqlclient 同策略：**显式报错 + 指引安装**。

| 依赖 | 用途 | 获取 | 环境变量 |
| --- | --- | --- | --- |
| **Android NDK** | C → `libapp.so`（arm64/armv7） | [developer.android.com/ndk](https://developer.android.com/ndk) | `ANDROID_NDK=/path/to/ndk` |
| **Android SDK build-tools** | aapt2 / zipalign / apksigner（打包 APK） | [developer.android.com/studio](https://developer.android.com/studio)（选 build-tools） | `ANDROID_SDK=/path/to/sdk` |

最小安装（Linux/macOS）：

```bash
# NDK（命令行工具）
sdkmanager --install="ndk;27.0.12077973"    # 或直接下载 NDK zip
export ANDROID_NDK=$HOME/Android/Sdk/ndk/27.0.12077973

# build-tools（打包 APK 用）
sdkmanager --install="build-tools;34.0.0"
export ANDROID_SDK=$HOME/Android/Sdk
```

**编译只出 .so 不打包 APK** → 只需 NDK（不需要 SDK）。

### 报错行为

| 缺什么 | 报错 | 指引 |
| --- | --- | --- |
| `ANDROID_NDK` 未设 | `-os android requires ANDROID_NDK environment variable` | 提供下载链接 + `export ANDROID_NDK=` 示例 |
| NDK 目录不存在 | `ANDROID_NDK path not found: <path>` | 检查路径 |
| `ANDROID_SDK` 未设（打包时） | `APK packaging requires ANDROID_SDK` | 提供下载链接 |
| `--cc gcc`/`tcc` + `-os android` | `android target requires NDK clang (use --cc clang)` | 引导切 NDK clang |

**CI**：有 `ANDROID_NDK` 的 runner 跑编译冒烟；无则 SKIP（对齐 C++ 工具链策略）。

## 7. bionic 兼容

| 影响面 | 处理 |
| --- | --- |
| `os_impl.h` | 补 `__ANDROID__` 分支（POSIX 路径大部分可用） |
| 线程（Threads 库） | pthread 可用——无需改动 |
| 时间（Time 库） | `time()`/`clock()` 可用 |
| 文件 IO | 受 Android 权限/sandbox 限制——文档明示 |
| 信号 | 部分信号被 Android 运行时拦截 |

## 8. 目录格式

```
lib/Android/          # 目标平台库（安装库）
  c.tp                # extern 面 + #include "Android/android_impl.h"
  android_impl.h      # NativeActivity 桥 + 帧缓冲 + 事件循环
  Screen.tp           # 像素绘制（clear/fill/drawText/present）
  Event.tp            # 触摸/按键/生命周期事件
  main_entry.tp       # android_main → tphp_main 桥（--no-main 场景）
```

同时 `src/` 侧：
- `Pref.php`：注册 `android` 目标
- `Cc.php`：NDK clang 工具链选择
- `Gen.php`：`TPHP_OS = "android"` 预定义
- `apk-builder`：aapt2/zipalign/apksigner 编排（`src/Android/ApkBuilder.php`）

## 9. 分期

| 期 | 交付 |
| --- | --- |
| **P0** | `-os android` 编译 → libapp.so + APK 打包；ANativeWindow 帧缓冲 + 触摸事件；`Screen` 绘制 API；debug 签名 |
| **P1** | 键盘/返回键、生命周期回调、旋转处理、256 色/渐变、TTF 字体、GPU 后端（EGL/GLES） |
| **P2** | 传感器/相机/网络、JNI 桥（调 Java API）、`--shared` .so 输出（外部打包）、音频 |

## 10. 测试计划

| 用例 | 覆盖 |
| --- | --- |
| `android_compile.tp` | 编译产出 .so（CI 有 NDK 时跑，无则 SKIP） |
| `android_screen.tp` | 帧缓冲写入/绘制原语（单元级，mock ANativeWindow） |
| `android_event.tp` | 触摸事件解析（mock 输入流） |
| 真机/模拟器 | adb install + am start 手动验收 |

CI 矩阵：有 `ANDROID_NDK` 的 runner 跑编译冒烟；无则 SKIP（对齐 C++ 工具链策略）。

## 11. 与其他库的关系

| 库 | 关系 |
| --- | --- |
| **TUI** | 同期设计——TUI 管终端、Android 管移动，两套 UI 范式 |
| **Os** | `android` 是新 `TPHP_OS` 值；文件 IO 受 sandbox 约束 |
| **Threads** | pthread 可用，无需改动 |
| **Time / Math / Rand** | 完全兼容 |
