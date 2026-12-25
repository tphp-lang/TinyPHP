# Android 目标（`-os android`）

> 状态：**P0 + P1 关键项已实现**（2026-12-22，MuMu/Android 15 真机验证：满屏渲染、触摸计数、TTF 中文/APK 内置字体）。
> 产物形态：**完整 APK（自绘 UI）**（用户选定）——TinyPHP 直接控制屏幕，
> ANativeWindow + 软件帧缓冲，不走 JNI/WebView 混合。
> CLI：`-os android`（与 `windows`/`linux`/`darwin`/`freestanding` 同族）。
>
> 实现差异：UI 层复用 `Ui` 库——ANativeWindow 桥与 NativeActivity 入口都在
> `lib/Ui/window_impl.h` 的 `__ANDROID__` 分支（含 `android_main()`，无独立入口头文件）；
> APK 打包器为 `src/Android/ApkBuilder.php`。不建独立 `lib/Android/` 库，
> TP 侧无 `Android\Screen` API（用户代码与桌面 Ui 代码完全一致）。
> 打包期已修：`.so`/`resources.arsc` STORE 模式、图标资源 aapt2 compile、
> 颜色字节序 BGRA→RGBA。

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
| `--config` | `android.json` 路径 | 打包配置（见 §3.5）；缺省自动探测入口 `.tp` 同目录的 `android.json` |

### 3.5 配置文件 android.json

APK 的包名/应用名/版本/图标/签名/权限由用户配置，不用内置占位值。
`--config` **可选**：不传且无配置文件 = 全默认值（原 `com.tphp.app` 行为，
零配置可打包）；所有字段可选，校验失败显式报错不静默降级
（对齐 `Pkg\Manifest` 风格）。

```json
{
  "package": "com.example.myapp",
  "label": "My App",
  "versionName": "1.2.0",
  "versionCode": 12,
  "icon": "assets/icon.png",
  "orientation": "portrait",
  "permissions": ["INTERNET"],
  "minSdk": 21,
  "targetSdk": 35,
  "signing": {
    "keystore": "release.keystore",
    "alias": "upload",
    "storePassEnv": "ANDROID_STORE_PASS",
    "keyPassEnv": "ANDROID_KEY_PASS"
  }
}
```

| 字段 | 默认 | 说明 |
| --- | --- | --- |
| `package` | `com.tphp.app` | Android 应用 id，至少两段小写（`com.xxx.app`） |
| `label` | `TinyPHP App` | 启动器应用名（写入清单前 XML 转义） |
| `versionName` / `versionCode` | `1.0` / `1` | 版本名/号；`versionCode` 必须 ≥ 1 且升级时单调递增 |
| `icon` | 内置 TinyPHP 图标 | png 路径（相对配置文件目录）；单张自动铺满各密度，Android 自动缩放 |
| `orientation` | `portrait` | `portrait` / `landscape` / `sensor` / `unspecified` |
| `permissions` | `[]` | 权限短名自动补 `android.permission.` 前缀（如 `INTERNET`；Http/MySQL 上 Android 需要） |
| `minSdk` / `targetSdk` | `21` / `35` | `minSdk ≥ 21`（native_app_glue 基线）；`targetSdk ≥ minSdk` |
| `signing` | debug keystore | 见下；密码推荐 env 引用避免明文入库 |

**签名**：未配置 = `~/.android/debug.keystore`（自动生成，同机覆盖安装稳定）。
配置 `signing` 段则用 release keystore：`keystore` + `alias` 必填，密码取
`storePassEnv`/`keyPassEnv`（apksigner `env:VAR`）优先，`storePass`/`keyPass`
明文次之；`keyPass` 缺省跟随 store 侧。

**稳定性三规则**（升级安装的前提）：同一应用跨版本必须保持 `package` 与
签名密钥不变、`versionCode` 单调递增——任一变化系统视为新应用或拒绝覆盖
（`INSTALL_FAILED_UPDATE_INCOMPATIBLE`）。

加载顺序（定案 2026-12-23，保留自动探测）：

| 用户行为 | 结果 |
| --- | --- |
| 不传 `--config`，目录无 android.json | 全默认值打包（实测 badging：`com.tphp.app` / v1.0） |
| 不传 `--config`，入口 `.tp` 同目录有 android.json | 自动应用（约定优于配置，Cargo.toml 同款） |
| 显式 `--config <path>` | 用指定文件；缺失/非法显式报错 |

相对路径（icon/keystore）以配置文件所在目录为基准；想纯默认打包时
临时移开 android.json 即可。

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

### 4.2 帧缓冲绘制

桥接函数（`window_impl.h` 的 `__ANDROID__` 分支）：

```c
android_set_window(ANativeWindow *win);   // APP_CMD_INIT_WINDOW 挂接
android_handle_touch(action, x, y);       // 触摸 → Ui\Input 快照
// 推屏：ANativeWindow_lock + 写像素（BGRA→RGBA 字节序已适配）+ unlock
```

TP 侧与桌面完全一致——用 `Ui` 库帧循环（见 [doc/modules/Ui.md](../modules/Ui.md)），
`init(0, 0)` 取 ANativeWindow 实际尺寸全屏建帧缓冲：

```php
use Ui\Window;
use function Ui\drawRectangle;
use function Ui\drawTextTtf;

Window::init(0, 0, "app");               // 0 = ANativeWindow 实际尺寸（全屏）
for (!Window::shouldClose()) {
    Window::beginFrame();                // 泵触摸事件 → Ui\Input
    // ... 同桌面代码 ...
    Window::endFrame();                  // 脏区推屏 → ANativeWindow
}
Window::shutdown();
```

原设计稿的 `Android\Screen` 独立 API 未采用——Ui 层跨平台统一是既定目标。

### 4.3 生命周期

| 事件 | 行为 |
| --- | --- |
| `APP_CMD_INIT_WINDOW` | `android_set_window()` 挂接 ANativeWindow，开始绘制 |
| `APP_CMD_TERM_WINDOW` | `android_set_window(NULL)`，暂停绘制 |
| `APP_CMD_DESTROY` | 置关闭标志，退出主循环 |

生命周期处理在 `window_impl.h` 的 C 层完成（`android_handle_cmd`）；
TP 侧回调（`onResume/onPause/onDestroy` 零捕获闭包）待 P1。

**事件泵**：TP 帧循环（`tphp_android_main` 一旦进入便不再返回，android_main
外层不再泵 looper）——`gui_win_poll_event` 在队列空时泵 `ALooper_pollOnce`，
触摸与生命周期事件由此进入队列（`destroyRequested` 置关闭标志）。

### 4.4 输入事件

触摸事件由 `android_handle_input` 解析（ACTION_DOWN/MOVE/UP），经
`android_handle_touch` 写入 `Ui\Input` 快照——帧内读 `Input::$mouseX/
$mouseY/$mouseDown/$mouseClicked`，与桌面鼠标同构。

物理/虚拟按键、返回键事件分发待 P1（现阶段返回键触发退出）。

## 5. 绘制规格

| 说明 | 详情 |
| --- | --- |
| 像素格式 | RGBA8888（`u32`/像素，行优先）；ANativeWindow 侧 BGRA 字节序已适配 |
| 字体 | 点阵 `drawLabel` + TTF `drawTextTtf`（随 Ui 落地，真机中文验证通过） |
| 帧率 | `beginFrame` + `endFrame` 主循环，不强制 60fps；脏区推屏 |
| 旋转 | 竖屏锁定（Manifest `screenOrientation`）；旋转处理待 P1 |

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
| assets 注入 | PHP ZipArchive（入口 .tp 同目录 `assets/` 递归，条目名统一正斜杠；**不用 aapt2 -A**——Windows 版把反斜杠写进 zip 条目名，AAssetManager 找不到） | — |
| 对齐 | zipalign | `ANDROID_SDK` |
| 签名 | apksigner | `ANDROID_SDK`；keystore 来自 android.json `signing` 段（release）或 `~/.android/debug.keystore`（debug，自动生成） |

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

### 6.2 用户环境准备（开发者指南）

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
| `ANDROID_SDK` 未设（打包时） | `APK packaging requires ANDROID_SDK`（退出码 1） | 提供下载链接 + `ANDROID_SDK=` 示例 |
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

## 8. 目录格式（实际）

```
lib/Ui/               # Android 桥并入 Ui 库（与 Win32/X11 同文件）
  window_impl.h       # __ANDROID__ 分支：ANativeWindow lock/unlock + 触摸
  android_main.h      # native_app_glue 入口：android_main → 事件循环
```

同时 `src/` 侧：
- `Pref/Pref.php`：注册 `android` 目标（arm64/arm）
- `Cc.php`：NDK clang 工具链选择
- `Gen.php`：`TPHP_OS = "android"` 预定义
- `Android/ApkBuilder.php`：aapt2/zipalign/apksigner 编排（debug keystore 自动生成）

## 9. 分期

| 期 | 交付 | 状态 |
| --- | --- | --- |
| **P0** | `-os android` 编译 → libapp.so + APK 打包；ANativeWindow 帧缓冲 + 触摸事件；debug 签名 | ✅ 已落地（MuMu 真机验证） |
| **P1** | TTF 字体（APK assets 内置 NotoSansSC + AAssetManager 回退）；**init(0,0) 全屏适配 + 触摸事件泵**；键盘/返回键、生命周期回调、旋转处理、GPU 后端（EGL/GLES） | ⬜ 部分（TTF+assets ✅、全屏适配+事件泵 ✅，均真机验证；键盘/生命周期/旋转/GPU 未启动） |
| **P2** | 传感器/相机/网络、JNI 桥（调 Java API）、`--shared` .so 输出（外部打包）、音频 | ⬜ 未启动 |

## 10. 测试计划

| 用例 | 覆盖 |
| --- | --- |
| `android_compile.tp` | 编译产出 .so（CI 有 NDK 时跑，无则 SKIP） |
| `android_screen.tp` | 帧缓冲写入/绘制原语（单元级，mock ANativeWindow） |
| `android_event.tp` | 触摸事件解析（mock 输入流） |
| 真机/模拟器 | adb install + am start 验收——2026-12-22 MuMu/Android 15 已通过：满屏渲染（01_window）、触摸计数（input tap ×2）、TTF 中文（02_chinese，assets 字体） |
| android.json 配置链路 | 2026-12-23 双路实测：默认路径（无 --config）badging `com.tphp.app`/v1.0 ✓；配置路径 `com.kingbes.demo`/versionCode=12/`INTERNET` 权限/自定义图标/证书 `CN=KingBes Demo`（env 密码 release keystore）✓；MuMu 装机 dumpsys `versionCode=12` ✓ |

CI 矩阵：有 `ANDROID_NDK` 的 runner 跑编译冒烟；无则 SKIP（对齐 C++ 工具链策略）。

## 11. 与其他库的关系

| 库 | 关系 |
| --- | --- |
| **Ui** | Android 桥是 `window_impl.h` 的一个分支——APK 里跑的与桌面同一份 Ui 代码 |
| **Os** | `android` 是新 `TPHP_OS` 值；文件 IO 受 sandbox 约束 |
| **Threads** | pthread 可用，无需改动 |
| **Time / Math / Rand** | 完全兼容 |
