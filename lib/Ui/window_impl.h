/*
 * Ui 平台窗口桥（lib/Ui/c.tp #include 进生成代码；static 免符号冲突）。
 * 四分支编译：_WIN32 → __ANDROID__ → __linux__ → fallback。
 *
 * 注意：__ANDROID__ 必须在 __linux__ 之前检查——Android 同时定义两者，
 * 如果 __linux__ 排在前面，Android 分支永远走不到（真机崩溃实测教训）。
 *
 * 职责：窗口创建 / 帧缓冲推屏（全帧+脏区）/ 事件轮询。无业务逻辑。
 */
#ifndef UI_WINDOW_IMPL_H
#define UI_WINDOW_IMPL_H

#include <stdint.h>

/* ---- 事件 ---- */
typedef enum {
    GUI_EVENT_NONE = 0,
    GUI_EVENT_QUIT,
    GUI_EVENT_MOUSE_MOVE,
    GUI_EVENT_MOUSE_DOWN,
    GUI_EVENT_MOUSE_UP,
    GUI_EVENT_KEY_DOWN,
    GUI_EVENT_KEY_UP,
    GUI_EVENT_CHAR,
    GUI_EVENT_RESIZE,
} GuiEventType;

typedef struct {
    GuiEventType type;
    int x, y;
    int key;
    int width, height;
} GuiEvent;

static GuiEvent gui_last_event;

/* 统一事件字段访问（避免 struct 指针过桥） */
static int gui_poll_type(void) { return (int)gui_last_event.type; }
static int gui_poll_x(void) { return gui_last_event.x; }
static int gui_poll_y(void) { return gui_last_event.y; }
static int gui_poll_key(void) { return gui_last_event.key; }

/* ============================================================
 * Windows（Win32 GDI + StretchDIBits）
 * ============================================================ */
#if defined(_WIN32)

#include <windows.h>

static HWND gui_hwnd;
static BITMAPINFO gui_bmi;
static int gui_w, gui_h;
static int gui_closed;
static GuiEvent gui_pending[64];
static int gui_pending_head, gui_pending_tail;

static LRESULT CALLBACK gui_wndproc(HWND hwnd, UINT msg, WPARAM wp, LPARAM lp)
{
    GuiEvent e = {GUI_EVENT_NONE, 0, 0, 0, 0, 0};
    switch (msg) {
        case WM_CLOSE:
            e.type = GUI_EVENT_QUIT;
            gui_pending[gui_pending_tail] = e;
            gui_pending_tail = (gui_pending_tail + 1) % 64;
            gui_closed = 1;
            return 0;
        case WM_PAINT: {
            PAINTSTRUCT ps;
            HDC hdc = BeginPaint(hwnd, &ps);
            StretchDIBits(hdc, 0, 0, gui_w, gui_h, 0, 0, gui_w, gui_h,
                gui_bmi.bmiColors, &gui_bmi, DIB_RGB_COLORS, SRCCOPY);
            EndPaint(hwnd, &ps);
            return 0;
        }
        case WM_MOUSEMOVE:
            e.type = GUI_EVENT_MOUSE_MOVE;
            e.x = LOWORD(lp);
            e.y = HIWORD(lp);
            break;
        case WM_LBUTTONDOWN:
            e.type = GUI_EVENT_MOUSE_DOWN;
            e.x = LOWORD(lp);
            e.y = HIWORD(lp);
            break;
        case WM_LBUTTONUP:
            e.type = GUI_EVENT_MOUSE_UP;
            e.x = LOWORD(lp);
            e.y = HIWORD(lp);
            break;
        case WM_KEYDOWN:
            e.type = GUI_EVENT_KEY_DOWN;
            e.key = (int)wp;
            break;
        case WM_KEYUP:
            e.type = GUI_EVENT_KEY_UP;
            e.key = (int)wp;
            break;
        case WM_CHAR:
            e.type = GUI_EVENT_CHAR;
            e.key = (int)wp;
            break;
        case WM_SIZE:
            e.type = GUI_EVENT_RESIZE;
            e.width = LOWORD(lp);
            e.height = HIWORD(lp);
            break;
        default:
            return DefWindowProc(hwnd, msg, wp, lp);
    }
    if (e.type != GUI_EVENT_NONE) {
        gui_pending[gui_pending_tail] = e;
        gui_pending_tail = (gui_pending_tail + 1) % 64;
    }
    return 0;
}

static int gui_win_open(int w, int h, const char *title)
{
    HINSTANCE hi = GetModuleHandle(NULL);
    WNDCLASSA wc = {0};
    wc.lpfnWndProc = gui_wndproc;
    wc.hInstance = hi;
    wc.hCursor = LoadCursor(NULL, IDC_ARROW);
    wc.lpszClassName = "TphpUiWindow";
    RegisterClassA(&wc);

    DWORD style = WS_OVERLAPPEDWINDOW;
    RECT r = {0, 0, w, h};
    AdjustWindowRect(&r, style, 0);
    gui_hwnd = CreateWindowA("TphpUiWindow", title, style,
        CW_USEDEFAULT, CW_USEDEFAULT,
        r.right - r.left, r.bottom - r.top, NULL, NULL, hi, NULL);
    if (!gui_hwnd) return -1;

    gui_w = w;
    gui_h = h;
    gui_closed = 0;
    gui_pending_head = gui_pending_tail = 0;

    memset(&gui_bmi, 0, sizeof(gui_bmi));
    gui_bmi.bmiHeader.biSize = sizeof(BITMAPINFOHEADER);
    gui_bmi.bmiHeader.biWidth = w;
    gui_bmi.bmiHeader.biHeight = -h;
    gui_bmi.bmiHeader.biPlanes = 1;
    gui_bmi.bmiHeader.biBitCount = 32;
    gui_bmi.bmiHeader.biCompression = BI_RGB;

    ShowWindow(gui_hwnd, SW_SHOW);
    return 0;
}

static void gui_win_close(void)
{
    if (gui_hwnd) {
        DestroyWindow(gui_hwnd);
        gui_hwnd = NULL;
    }
}

static void gui_win_present(const uint32_t *pixels, int w, int h)
{
    if (!gui_hwnd) return;
    HDC hdc = GetDC(gui_hwnd);
    StretchDIBits(hdc, 0, 0, w, h, 0, 0, w, h, pixels, &gui_bmi, DIB_RGB_COLORS, SRCCOPY);
    ReleaseDC(gui_hwnd, hdc);
}

static void gui_win_present_rect(const uint32_t *pixels, int x, int y, int w, int h)
{
    if (!gui_hwnd) return;
    HDC hdc = GetDC(gui_hwnd);
    StretchDIBits(hdc, x, y, w, h, x, y, w, h, pixels, &gui_bmi, DIB_RGB_COLORS, SRCCOPY);
    ReleaseDC(gui_hwnd, hdc);
}

static int gui_win_poll_event(void)
{
    MSG msg;
    while (PeekMessage(&msg, NULL, 0, 0, PM_REMOVE)) {
        TranslateMessage(&msg);
        DispatchMessage(&msg);
    }
    if (gui_pending_head != gui_pending_tail) {
        gui_last_event = gui_pending[gui_pending_head];
        gui_pending_head = (gui_pending_head + 1) % 64;
        return 1;
    }
    return 0;
}

static void gui_win_size(int *w, int *h)
{
    *w = gui_w;
    *h = gui_h;
}

static int gui_win_should_close(void)
{
    return gui_closed;
}

/* 屏幕实际尺寸：桌面无全屏概念（窗口大小由用户 init 决定），返回 0 = 未知 */
static int gui_screen_width(void) { return 0; }
static int gui_screen_height(void) { return 0; }

/* ============================================================
 * Android（ANativeWindow + NativeActivity + native_app_glue）
 * 必须在 __linux__ 之前：Android 同时定义 __linux__ 和 __ANDROID__
 * ============================================================ */
#elif defined(__ANDROID__)

#include <android/native_window.h>
#include <android/native_activity.h>
#include <android/input.h>
#include <android/looper.h>
#include <android/log.h>
#include <android_native_app_glue.h>
#include <stdlib.h>
#include <string.h>

static ANativeWindow *gui_win;
static struct android_app *gui_app;
/* APK assets 访问器（android_main 设置；ttf_impl.h 的字体加载回退用，非 static 以便跨头文件共享） */
AAssetManager *gui_asset_mgr = NULL;
static int gui_w, gui_h;
static int gui_screen_w, gui_screen_h;   /* ANativeWindow 实际尺寸（分辨率适配用） */
static int gui_android_closed = 0;

static GuiEvent android_pending[64];
static int android_pending_head, android_pending_tail;

static void android_push_event(GuiEventType type, int x, int y, int key)
{
    GuiEvent e = { type, x, y, key, 0, 0 };
    android_pending[android_pending_tail] = e;
    android_pending_tail = (android_pending_tail + 1) % 64;
}

static int gui_win_open(int w, int h, const char *title)
{
    (void)title;
    gui_w = w;
    gui_h = h;
    gui_android_closed = 0;
    android_pending_head = android_pending_tail = 0;
    return 0;
}

static void gui_win_close(void)
{
    gui_win = NULL;
    gui_android_closed = 1;
}

static void gui_win_present(const uint32_t *pixels, int w, int h)
{
    if (!gui_win) return;
    ANativeWindow_Buffer buf;
    if (ANativeWindow_lock(gui_win, &buf, NULL) == 0) {
        int stride = buf.stride;
        for (int y = 0; y < h && y < buf.height; y++) {
            const uint32_t *src = pixels + (size_t)(y * w);
            uint32_t *dst = (uint32_t *)((char *)buf.bits + (size_t)(y * stride * 4));
            for (int x = 0; x < w && x < buf.stride; x++) {
                uint32_t px = src[x];
                // BGRA → RGBA（字节 0=B ↔ 字节 2=R）
                dst[x] = (px & 0xFF00FF00u) | ((px & 0x00FF0000u) >> 16) | ((px & 0x000000FFu) << 16);
            }
        }
        ANativeWindow_unlockAndPost(gui_win);
    }
}

static void gui_win_present_rect(const uint32_t *pixels, int x, int y, int w, int h)
{
    if (!gui_win) return;
    ANativeWindow_Buffer buf;
    if (ANativeWindow_lock(gui_win, &buf, NULL) == 0) {
        int stride = buf.stride;
        for (int iy = 0; iy < h && (y + iy) < buf.height; iy++) {
            const uint32_t *src = pixels + (size_t)((y + iy) * w + x);
            uint32_t *dst = (uint32_t *)((char *)buf.bits + (size_t)((y + iy) * stride * 4) + (size_t)(x * 4));
            for (int ix = 0; ix < w && (x + ix) < buf.stride; ix++) {
                uint32_t px = src[ix];
                dst[ix] = (px & 0xFF00FF00u) | ((px & 0x00FF0000u) >> 16) | ((px & 0x000000FFu) << 16);
            }
        }
        ANativeWindow_unlockAndPost(gui_win);
    }
}

static int gui_win_poll_event(void)
{
    // TP 帧循环内泵 ALooper：触摸/生命周期事件由此进入队列。
    // （tphp_android_main 一旦进入 TP 主循环便不再返回，android_main 外层不再泵）
    if (gui_app != NULL) {
        int events;
        struct android_poll_source *source;
        while (ALooper_pollOnce(0, NULL, &events, (void **)&source) >= 0) {
            if (source != NULL) {
                source->process(gui_app, source);
            }
            if (gui_app->destroyRequested) {
                gui_android_closed = 1;
                break;
            }
        }
    }
    if (android_pending_head != android_pending_tail) {
        gui_last_event = android_pending[android_pending_head];
        android_pending_head = (android_pending_head + 1) % 64;
        return 1;
    }
    gui_last_event.type = GUI_EVENT_NONE;
    return 0;
}

static void gui_win_size(int *w, int *h)
{
    *w = gui_w;
    *h = gui_h;
}

static int gui_win_should_close(void)
{
    return gui_android_closed;
}

/* ---- NativeActivity 生命周期（由 android_main 驱动） ---- */

static void android_set_window(ANativeWindow *win)
{
    gui_win = win;
    if (win) {
        gui_w = ANativeWindow_getWidth(win);
        gui_h = ANativeWindow_getHeight(win);
        gui_screen_w = gui_w;
        gui_screen_h = gui_h;
        // 设置像素格式为 RGBA_8888（默认可能是 RGB_565）
        ANativeWindow_setBuffersGeometry(win, gui_w, gui_h, AHARDWAREBUFFER_FORMAT_R8G8B8A8_UNORM);
    }
}

/* 屏幕实际尺寸（APP_CMD_INIT_WINDOW 后有效）：Window::init(0, 0) 全屏适配用 */
static int gui_screen_width(void) { return gui_screen_w; }
static int gui_screen_height(void) { return gui_screen_h; }

static void android_handle_touch(int action, float x, float y)
{
    int ix = (int)x;
    int iy = (int)y;
    if (action == AMOTION_EVENT_ACTION_DOWN) {
        android_push_event(GUI_EVENT_MOUSE_DOWN, ix, iy, 0);
    } else if (action == AMOTION_EVENT_ACTION_UP) {
        android_push_event(GUI_EVENT_MOUSE_UP, ix, iy, 0);
    } else if (action == AMOTION_EVENT_ACTION_MOVE) {
        android_push_event(GUI_EVENT_MOUSE_MOVE, ix, iy, 0);
    }
}

/* TP 生成的入口（Android 目标不生成标准 main） */
extern int tphp_android_main(void);

static void android_handle_cmd(struct android_app *app, int32_t cmd)
{
    switch (cmd) {
        case APP_CMD_INIT_WINDOW:
            if (app->window != NULL) {
                android_set_window(app->window);
            }
            break;
        case APP_CMD_TERM_WINDOW:
            android_set_window(NULL);
            break;
        case APP_CMD_DESTROY:
            break;
    }
}

static int32_t android_handle_input(struct android_app *app, AInputEvent *event)
{
    if (AInputEvent_getType(event) == AINPUT_EVENT_TYPE_MOTION) {
        int action = AMotionEvent_getAction(event);
        float x = AMotionEvent_getX(event, 0);
        float y = AMotionEvent_getY(event, 0);
        android_handle_touch(action & AMOTION_EVENT_ACTION_MASK, x, y);
        return 1;
    }
    return 0;
}

void android_main(struct android_app *app)
{
    gui_app = app;
    gui_asset_mgr = app->activity->assetManager;
    app->onAppCmd = android_handle_cmd;
    app->onInputEvent = android_handle_input;

    while (!gui_android_closed) {
        int events;
        struct android_poll_source *source;
        while (ALooper_pollOnce(0, NULL, &events, (void **)&source) >= 0) {
            if (source != NULL) {
                source->process(app, source);
            }
            if (app->destroyRequested) {
                gui_android_closed = 1;
                break;
            }
        }
        if (gui_android_closed) break;
        if (gui_win != NULL) {
            tphp_android_main();
        }
    }
}

/* ============================================================
 * Linux（X11 + XPutImage，需要 libx11-dev）
 * ============================================================ */
#elif defined(__linux__)
#if defined(__has_include) && __has_include(<X11/Xlib.h>)

#include <X11/Xlib.h>
#include <X11/Xutil.h>
#include <stdlib.h>
#include <string.h>

static Display *gui_dpy;
static Window gui_win;
static GC gui_gc;
static XImage *gui_img;
static int gui_w, gui_h;
static int gui_closed;
static Atom gui_wm_delete;

static int gui_win_open(int w, int h, const char *title)
{
    gui_dpy = XOpenDisplay(NULL);
    if (!gui_dpy) return -1;
    int scr = DefaultScreen(gui_dpy);
    gui_win = XCreateSimpleWindow(gui_dpy, RootWindow(gui_dpy, scr),
        0, 0, w, h, 1, BlackPixel(gui_dpy, scr), WhitePixel(gui_dpy, scr));
    XStoreName(gui_dpy, gui_win, title);
    XSelectInput(gui_dpy, gui_win,
        ExposureMask | ButtonPressMask | ButtonReleaseMask |
        PointerMotionMask | KeyPressMask | KeyReleaseMask | StructureNotifyMask);
    gui_wm_delete = XInternAtom(gui_dpy, "WM_DELETE_WINDOW", 0);
    XSetWMProtocols(gui_dpy, gui_win, &gui_wm_delete, 1);
    XMapWindow(gui_dpy, gui_win);
    gui_gc = XCreateGC(gui_dpy, gui_win, 0, NULL);
    gui_w = w;
    gui_h = h;
    gui_closed = 0;

    char *data = (char *)malloc((size_t)(w * h * 4));
    gui_img = XCreateImage(gui_dpy, DefaultVisual(gui_dpy, scr),
        24, ZPixmap, 0, data, w, h, 32, w * 4);
    return 0;
}

static void gui_win_close(void)
{
    if (gui_img) {
        free(gui_img->data);
        XDestroyImage(gui_img);
        gui_img = NULL;
    }
    if (gui_dpy) {
        XCloseDisplay(gui_dpy);
        gui_dpy = NULL;
    }
}

static void gui_win_present(const uint32_t *pixels, int w, int h)
{
    if (!gui_dpy || !gui_img) return;
    memcpy(gui_img->data, pixels, (size_t)(w * h * 4));
    XPutImage(gui_dpy, gui_win, gui_gc, gui_img, 0, 0, 0, 0, w, h);
    XFlush(gui_dpy);
}

static void gui_win_present_rect(const uint32_t *pixels, int x, int y, int w, int h)
{
    if (!gui_dpy || !gui_img) return;
    for (int iy = 0; iy < h; iy++) {
        memcpy(gui_img->data + (size_t)((y + iy) * gui_w * 4) + (size_t)(x * 4),
            pixels + (size_t)((y + iy) * w + x), (size_t)(w * 4));
    }
    XPutImage(gui_dpy, gui_win, gui_gc, gui_img, x, y, x, y, w, h);
    XFlush(gui_dpy);
}

static int gui_win_poll_event(void)
{
    if (!gui_dpy) return 0;
    XEvent xe;
    if (!XPending(gui_dpy)) return 0;
    XNextEvent(gui_dpy, &xe);
    gui_last_event.x = gui_last_event.y = gui_last_event.key = gui_last_event.width = gui_last_event.height = 0;
    switch (xe.type) {
        case ClientMessage:
            if ((Atom)xe.xclient.data.l[0] == gui_wm_delete) {
                gui_last_event.type = GUI_EVENT_QUIT;
                gui_closed = 1;
            }
            break;
        case MotionNotify:
            gui_last_event.type = GUI_EVENT_MOUSE_MOVE;
            gui_last_event.x = xe.xmotion.x;
            gui_last_event.y = xe.xmotion.y;
            break;
        case ButtonPress:
            gui_last_event.type = GUI_EVENT_MOUSE_DOWN;
            gui_last_event.x = xe.xbutton.x;
            gui_last_event.y = xe.xbutton.y;
            break;
        case ButtonRelease:
            gui_last_event.type = GUI_EVENT_MOUSE_UP;
            gui_last_event.x = xe.xbutton.x;
            gui_last_event.y = xe.xbutton.y;
            break;
        case KeyPress:
            gui_last_event.type = GUI_EVENT_KEY_DOWN;
            gui_last_event.key = XLookupKeysym(&xe.xkey, 0) & 0xFF;
            break;
        case KeyRelease:
            gui_last_event.type = GUI_EVENT_KEY_UP;
            gui_last_event.key = XLookupKeysym(&xe.xkey, 0) & 0xFF;
            break;
        case ConfigureNotify:
            gui_last_event.type = GUI_EVENT_RESIZE;
            gui_last_event.width = xe.xconfigure.width;
            gui_last_event.height = xe.xconfigure.height;
            gui_w = gui_last_event.width;
            gui_h = gui_last_event.height;
            break;
        default:
            return 0;
    }
    return gui_last_event.type != GUI_EVENT_NONE;
}

static void gui_win_size(int *w, int *h)
{
    *w = gui_w;
    *h = gui_h;
}

static int gui_win_should_close(void)
{
    return gui_closed;
}

/* 屏幕实际尺寸：桌面无全屏概念（窗口大小由用户 init 决定），返回 0 = 未知 */
static int gui_screen_width(void) { return 0; }
static int gui_screen_height(void) { return 0; }

#else /* __linux__ 无 X11 头：降级 stub（纯 TP 测试可用） */

static int gui_w, gui_h;

static int gui_win_open(int w, int h, const char *title) { (void)title; gui_w = w; gui_h = h; return 0; }
static void gui_win_close(void) {}
static void gui_win_present(const uint32_t *pixels, int w, int h) { (void)pixels; (void)w; (void)h; }
static void gui_win_present_rect(const uint32_t *pixels, int x, int y, int w, int h) { (void)pixels; (void)x; (void)y; (void)w; (void)h; }
static int gui_win_poll_event(void) { gui_last_event.type = GUI_EVENT_NONE; return 0; }
static void gui_win_size(int *w, int *h) { *w = gui_w; *h = gui_h; }
static int gui_win_should_close(void) { return 1; }
static int gui_screen_width(void) { return 0; }
static int gui_screen_height(void) { return 0; }

#endif /* __has_include(<X11/Xlib.h>) */

/* ============================================================
 * macOS / 其他（fallback stub）
 * ============================================================ */
#else

static int gui_w, gui_h;

static int gui_win_open(int w, int h, const char *title) { (void)title; gui_w = w; gui_h = h; return 0; }
static void gui_win_close(void) {}
static void gui_win_present(const uint32_t *pixels, int w, int h) { (void)pixels; (void)w; (void)h; }
static void gui_win_present_rect(const uint32_t *pixels, int x, int y, int w, int h) { (void)pixels; (void)x; (void)y; (void)w; (void)h; }
static int gui_win_poll_event(void) { gui_last_event.type = GUI_EVENT_NONE; return 0; }
static void gui_win_size(int *w, int *h) { *w = gui_w; *h = gui_h; }
static int gui_win_should_close(void) { return 1; }
static int gui_screen_width(void) { return 0; }
static int gui_screen_height(void) { return 0; }

#endif /* _WIN32 / __ANDROID__ / __linux__ / fallback */

#endif /* UI_WINDOW_IMPL_H */
