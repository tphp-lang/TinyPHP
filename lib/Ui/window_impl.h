/*
 * Gui 平台窗口桥（lib/Gui/c.tp #include 进生成代码；static 免符号冲突）。
 * 同一文件四分支编译（_WIN32 / __linux__ / __APPLE__ / __ANDROID__），
 * 对外统一接口。每平台 ~100 行，GUI 层代码平台无关。
 *
 * 职责：窗口创建 / 帧缓冲推屏 / 事件轮询。无业务逻辑。
 */
#ifndef GUI_WINDOW_IMPL_H
#define GUI_WINDOW_IMPL_H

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
    int x, y;           // 鼠标坐标
    int key;            // 键码（ASCII 或特殊键）
    int width, height;  // RESIZE 事件
} GuiEvent;

static GuiEvent gui_last_event;

/* ---- 平台实现 ---- */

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
            e.key = 0;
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
    wc.lpszClassName = "TphpGuiWindow";
    RegisterClassA(&wc);

    DWORD style = WS_OVERLAPPEDWINDOW;
    RECT r = {0, 0, w, h};
    AdjustWindowRect(&r, style, 0);
    gui_hwnd = CreateWindowA("TphpGuiWindow", title, style,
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
    gui_bmi.bmiHeader.biHeight = -h;  // top-down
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

#else /* __linux__ 无 X11 头：降级 stub（纯 TP 测试可用） */
static int gui_w, gui_h;
static int gui_win_open(int w, int h, const char *title) { (void)title; gui_w = w; gui_h = h; return 0; }
static void gui_win_close(void) {}
static void gui_win_present(const uint32_t *pixels, int w, int h) { (void)pixels; (void)w; (void)h; }
static int gui_win_poll_event(void) { gui_last_event.type = GUI_EVENT_NONE; return 0; }
static void gui_win_size(int *w, int *h) { *w = gui_w; *h = gui_h; }
static int gui_win_should_close(void) { return 1; }
#endif /* __has_include(<X11/Xlib.h>) */

#elif defined(__ANDROID__)

#include <android/native_window.h>
#include <android/native_activity.h>
#include <android/input.h>
#include <android/looper.h>
#include <pthread.h>
#include <stdlib.h>
#include <string.h>

static ANativeWindow *gui_win;
static int gui_w, gui_h;
static int gui_android_closed = 0;

// 事件队列（触摸/按键/生命周期）
static GuiEvent android_pending[64];
static int android_pending_head, android_pending_tail;

static void android_push_event(GuiEventType type, int x, int y, int key)
{
    GuiEvent e = { type, x, y, key, 0, 0 };
    android_pending[android_pending_tail] = e;
    android_pending_tail = (android_pending_tail + 1) % 64;
}

// ---- 窗口 ----

static int gui_win_open(int w, int h, const char *title)
{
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

// ---- 推屏（全帧 + 脏区） ----

static void gui_win_present(const uint32_t *pixels, int w, int h)
{
    if (!gui_win) return;
    ANativeWindow_Buffer buf;
    if (ANativeWindow_lock(gui_win, &buf, NULL) == 0) {
        int stride = buf.stride;
        int y;
        for (y = 0; y < h && y < buf.height; y++) {
            memcpy((char *)buf.bits + (size_t)(y * stride * 4),
                pixels + (size_t)(y * w), (size_t)(w * 4));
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
        int iy;
        for (iy = 0; iy < h && (y + iy) < buf.height; iy++) {
            memcpy((char *)buf.bits + (size_t)((y + iy) * stride * 4) + (size_t)(x * 4),
                pixels + (size_t)((y + iy) * w + x), (size_t)(w * 4));
        }
        ANativeWindow_unlockAndPost(gui_win);
    }
}

// ---- 事件 ----

static int gui_win_poll_event(void)
{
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

// ---- NativeActivity 入口（native_app_glue） ----
#include "Ui/android_main.h"

// 设置窗口（由 NativeActivity 生命周期调用）
static void android_set_window(ANativeWindow *win)
{
    gui_win = win;
    if (win) {
        gui_w = ANativeWindow_getWidth(win);
        gui_h = ANativeWindow_getHeight(win);
    }
}

// 处理触摸事件（由 native_app_glue 输入回调调用）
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

#else  /* macOS / fallback */

static int gui_w, gui_h;

static int gui_win_open(int w, int h, const char *title)
{
    gui_w = w;
    gui_h = h;
    return 0;
}

static void gui_win_close(void) {}
static void gui_win_present(const uint32_t *pixels, int w, int h)
{
    (void)pixels; (void)w; (void)h;
}
static int gui_win_poll_event(void)
{
    gui_last_event.type = GUI_EVENT_NONE;
    return 0;
}
static void gui_win_size(int *w, int *h) { *w = gui_w; *h = gui_h; }
static int gui_win_should_close(void) { return 1; }

#endif

/* ---- 统一事件字段访问（避免 struct 指针过桥） ---- */
static int gui_poll_type(void) { return (int)gui_last_event.type; }
static int gui_poll_x(void) { return gui_last_event.x; }
static int gui_poll_y(void) { return gui_last_event.y; }
static int gui_poll_key(void) { return gui_last_event.key; }

#endif /* GUI_WINDOW_IMPL_H */

// ---- 脏区推屏（只推矩形区域，CPUI 脏区优化） ----

#if defined(_WIN32)
static void gui_win_present_rect(const unsigned int *pixels, int x, int y, int w, int h)
{
    if (!gui_hwnd) return;
    HDC hdc = GetDC(gui_hwnd);
    // 脏区：源偏移 (x,y)，目标 (x,y)，尺寸 w×h
    StretchDIBits(hdc, x, y, w, h, x, y, w, h, pixels, &gui_bmi, DIB_RGB_COLORS, SRCCOPY);
    ReleaseDC(gui_hwnd, hdc);
}
#elif defined(__linux__) && defined(__has_include) && __has_include(<X11/Xlib.h>)
static void gui_win_present_rect(const unsigned int *pixels, int x, int y, int w, int h)
{
    if (!gui_dpy || !gui_img) return;
    // 拷贝脏区到 XImage，只推脏区
    int iy;
    for (iy = 0; iy < h; iy++) {
        memcpy(gui_img->data + (size_t)((y + iy) * gui_w * 4) + (size_t)(x * 4),
            pixels + (size_t)((y + iy) * gui_w + x), (size_t)(w * 4));
    }
    XPutImage(gui_dpy, gui_win, gui_gc, gui_img, x, y, x, y, w, h);
    XFlush(gui_dpy);
}
#else
static void gui_win_present_rect(const unsigned int *pixels, int x, int y, int w, int h)
{
    (void)pixels; (void)x; (void)y; (void)w; (void)h;
}
#endif
