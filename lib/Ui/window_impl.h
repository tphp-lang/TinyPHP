/*
 * Ui 平台窗口桥（lib/Ui/c.tp #include 进生成代码；static 免符号冲突）。
 * 五分支编译：_WIN32 → __ANDROID__ → __linux__ → __APPLE__ → fallback。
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
    GUI_EVENT_MOUSE_WHEEL,
    GUI_EVENT_DOUBLE_CLICK,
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
static int gui_poll_width(void) { return gui_last_event.width; }
static int gui_poll_height(void) { return gui_last_event.height; }

/* ============================================================
 * Windows（Win32 GDI + StretchDIBits）
 * ============================================================ */
#if defined(_WIN32)

#include <windows.h>

static HWND gui_hwnd;
static BITMAPINFO gui_bmi;
static int gui_w, gui_h;
static int gui_closed;
static uint32_t *gui_pixels;      /* 最近一次推屏的像素指针：WM_PAINT 重绘用它（不再读全 0 的 bmiColors） */
static int gui_fb_w, gui_fb_h;    /* 最近一次推屏的帧缓冲尺寸 */
static GuiEvent gui_pending[64];
static int gui_pending_head, gui_pending_tail;

static void gui_enqueue(GuiEvent e)
{
    int next = (gui_pending_tail + 1) % 64;
    if (next == gui_pending_head) {
        return; /* 队列满：丢弃新事件，不覆盖未读事件 */
    }
    gui_pending[gui_pending_tail] = e;
    gui_pending_tail = next;
}

static LRESULT CALLBACK gui_wndproc(HWND hwnd, UINT msg, WPARAM wp, LPARAM lp)
{
    GuiEvent e = {GUI_EVENT_NONE, 0, 0, 0, 0, 0};
    switch (msg) {
        case WM_CLOSE:
            e.type = GUI_EVENT_QUIT;
            gui_enqueue(e);
            gui_closed = 1;
            return 0;
        case WM_PAINT: {
            PAINTSTRUCT ps;
            HDC hdc = BeginPaint(hwnd, &ps);
            if (gui_pixels != NULL && gui_fb_w > 0 && gui_fb_h > 0) {
                RECT rc;
                GetClientRect(hwnd, &rc);
                int cw = rc.right - rc.left;
                int ch = rc.bottom - rc.top;
                int pw = gui_fb_w < cw ? gui_fb_w : cw;
                int ph = gui_fb_h < ch ? gui_fb_h : ch;
                if (pw > 0 && ph > 0) {
                    StretchDIBits(hdc, 0, 0, pw, ph, 0, 0, pw, ph,
                        gui_pixels, &gui_bmi, DIB_RGB_COLORS, SRCCOPY);
                }
            }
            EndPaint(hwnd, &ps);
            return 0;
        }
        case WM_MOUSEMOVE:
            e.type = GUI_EVENT_MOUSE_MOVE;
            e.x = (int)(short)LOWORD(lp);
            e.y = (int)(short)HIWORD(lp);
            break;
        case WM_LBUTTONDOWN:
        case WM_RBUTTONDOWN:
        case WM_MBUTTONDOWN:
            e.type = GUI_EVENT_MOUSE_DOWN;
            e.key = (msg == WM_RBUTTONDOWN) ? 2 : ((msg == WM_MBUTTONDOWN) ? 3 : 1);
            e.x = (int)(short)LOWORD(lp);
            e.y = (int)(short)HIWORD(lp);
            break;
        case WM_LBUTTONUP:
        case WM_RBUTTONUP:
        case WM_MBUTTONUP:
            e.type = GUI_EVENT_MOUSE_UP;
            e.key = (msg == WM_RBUTTONUP) ? 2 : ((msg == WM_MBUTTONUP) ? 3 : 1);
            e.x = (int)(short)LOWORD(lp);
            e.y = (int)(short)HIWORD(lp);
            break;
        case WM_LBUTTONDBLCLK:
            e.type = GUI_EVENT_DOUBLE_CLICK;
            e.key = 1;
            e.x = (int)(short)LOWORD(lp);
            e.y = (int)(short)HIWORD(lp);
            break;
        case WM_MOUSEWHEEL:
            e.type = GUI_EVENT_MOUSE_WHEEL;
            e.key = (int)(short)HIWORD(wp);
            break;
        case WM_KEYDOWN:
            e.type = GUI_EVENT_KEY_DOWN;
            e.key = (int)wp;
            break;
        case WM_KEYUP:
            e.type = GUI_EVENT_KEY_UP;
            e.key = (int)wp;
            break;
        case WM_SYSKEYDOWN:
            /* Alt 按下/抬起走 WM_SYSKEYDOWN/UP（其它系统键如 Alt+F4、F10 仍交回默认处理） */
            if ((int)wp == 18) { e.type = GUI_EVENT_KEY_DOWN; e.key = 18; break; }
            return DefWindowProcW(hwnd, msg, wp, lp);
        case WM_SYSKEYUP:
            if ((int)wp == 18) { e.type = GUI_EVENT_KEY_UP; e.key = 18; break; }
            return DefWindowProcW(hwnd, msg, wp, lp);
        case WM_CHAR:
            e.type = GUI_EVENT_CHAR;
            e.key = (int)wp;
            break;
        case WM_SIZE:
            gui_w = LOWORD(lp);
            gui_h = HIWORD(lp);
            e.type = GUI_EVENT_RESIZE;
            e.width = gui_w;
            e.height = gui_h;
            break;
        default:
            /* 明确走 W 版：若走默认宏（A 版）DefWindowProcA 会把宽字符标题按 ANSI 截断成首字符 */
            return DefWindowProcW(hwnd, msg, wp, lp);
    }
    if (e.type != GUI_EVENT_NONE) {
        gui_enqueue(e);
    }
    return 0;
}

static int gui_win_open(int w, int h, const char *title)
{
    HINSTANCE hi = GetModuleHandle(NULL);
    WNDCLASSW wc = {0};
    wc.style = CS_DBLCLKS;
    wc.lpfnWndProc = gui_wndproc;
    wc.hInstance = hi;
    wc.hCursor = LoadCursor(NULL, IDC_ARROW);
    wc.lpszClassName = L"TphpUiWindow";
    RegisterClassW(&wc);

    /* 标题按 UTF-8 进来，转 UTF-16 走宽字符 API（CreateWindowA 会把 UTF-8 当 GBK 出乱码） */
    wchar_t wtitle[512];
    wtitle[0] = 0;
    if (title != NULL) {
        MultiByteToWideChar(CP_UTF8, 0, title, -1, wtitle, 512);
        wtitle[511] = 0;
    }

    DWORD style = WS_OVERLAPPEDWINDOW;
    RECT r = {0, 0, w, h};
    AdjustWindowRect(&r, style, 0);
    gui_hwnd = CreateWindowW(L"TphpUiWindow", wtitle, style,
        CW_USEDEFAULT, CW_USEDEFAULT,
        r.right - r.left, r.bottom - r.top, NULL, NULL, hi, NULL);
    if (!gui_hwnd) return -1;

    gui_w = w;
    gui_h = h;
    gui_closed = 0;
    gui_pixels = NULL;
    gui_fb_w = w;
    gui_fb_h = h;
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
    gui_pixels = NULL;
}

static void gui_win_present(const uint32_t *pixels, int w, int h)
{
    if (!gui_hwnd) return;
    gui_pixels = (uint32_t *)pixels;
    gui_fb_w = w;
    gui_fb_h = h;
    gui_bmi.bmiHeader.biWidth = w;
    gui_bmi.bmiHeader.biHeight = -h;
    HDC hdc = GetDC(gui_hwnd);
    StretchDIBits(hdc, 0, 0, w, h, 0, 0, w, h, pixels, &gui_bmi, DIB_RGB_COLORS, SRCCOPY);
    ReleaseDC(gui_hwnd, hdc);
}

static void gui_win_present_rect(const uint32_t *pixels, int x, int y, int w, int h)
{
    if (!gui_hwnd) return;
    gui_pixels = (uint32_t *)pixels;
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
static int gui_img_w, gui_img_h; /* gui_img 缓冲实际尺寸（与 poll 更新的 gui_w/h 分开跟踪） */
static int gui_w, gui_h;
static int gui_closed;
static Atom gui_wm_delete;

static void gui_win_close(void);

/* 保证 gui_img 缓冲尺寸为 w×h；尺寸变化时释放旧图（XDestroyImage 同时释放 data）重建 */
static int gui_img_ensure(int w, int h)
{
    if (w <= 0 || h <= 0) return -1;
    if (gui_img && gui_img_w == w && gui_img_h == h) return 0;
    if (gui_img) {
        XDestroyImage(gui_img); /* 会释放 image->data 及结构本身，不可再单独 free data */
        gui_img = NULL;
    }
    char *data = (char *)malloc((size_t)w * (size_t)h * 4u);
    if (!data) return -1;
    gui_img = XCreateImage(gui_dpy, DefaultVisual(gui_dpy, DefaultScreen(gui_dpy)),
        24, ZPixmap, 0, data, w, h, 32, w * 4);
    if (!gui_img) {
        free(data);
        return -1;
    }
    gui_img_w = w;
    gui_img_h = h;
    return 0;
}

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
    gui_img = NULL;
    gui_img_w = gui_img_h = 0;

    if (!gui_gc || gui_img_ensure(w, h) != 0) {
        if (gui_gc) { XFreeGC(gui_dpy, gui_gc); gui_gc = NULL; }
        XDestroyWindow(gui_dpy, gui_win);
        gui_win_close();
        return -1;
    }
    return 0;
}

static void gui_win_close(void)
{
    if (gui_img) {
        XDestroyImage(gui_img); /* XDestroyImage 内部释放 data，再 free 一次会 double free */
        gui_img = NULL;
    }
    if (gui_gc && gui_dpy) {
        XFreeGC(gui_dpy, gui_gc);
        gui_gc = NULL;
    }
    if (gui_dpy) {
        XCloseDisplay(gui_dpy);
        gui_dpy = NULL;
    }
}

static void gui_win_present(const uint32_t *pixels, int w, int h)
{
    if (!gui_dpy || !gui_win) return;
    if (gui_img_ensure(w, h) != 0 || !gui_img) return;
    memcpy(gui_img->data, pixels, (size_t)w * (size_t)h * 4u);
    XPutImage(gui_dpy, gui_win, gui_gc, gui_img, 0, 0, 0, 0, w, h);
    XFlush(gui_dpy);
}

static void gui_win_present_rect(const uint32_t *pixels, int x, int y, int w, int h)
{
    if (!gui_dpy || !gui_img) return;
    if (w <= 0 || h <= 0 || x < 0 || y < 0 || x + w > gui_img_w || y + h > gui_img_h) return;
    int stride = (int)(gui_img->bytes_per_line);
    for (int iy = 0; iy < h; iy++) {
        memcpy(gui_img->data + (size_t)(y + iy) * (size_t)stride + (size_t)(x * 4),
            pixels + (size_t)((y + iy) * gui_img_w + x), (size_t)(w * 4));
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
            return gui_win_poll_event(); /* 跳过未知事件继续读队列，避免 Map/Expose 提前中断轮询 */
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
 * macOS（Cocoa：ObjC runtime 纯 C 调用 + CALayer 呈现）。
 * AppKit 头是 ObjC（@interface）不可入 .c——NSApplication/NSWindow/NSView/
 * NSEvent 全部经 objc_msgSend 运行时查找，仅 CoreGraphics 为 C 符号直连。
 * NSRect/NSPoint 按值传参/返回遵循 Apple arm64 HFA 规则：拆成等量 double
 * 传参、以同布局 struct 接返回值。风格对照 GLFW 的手动泵（无 [NSApp run]）。
 * ============================================================ */
#elif defined(__APPLE__)

#include <string.h>
#include <stdlib.h>
#include <objc/runtime.h>
#include <objc/message.h>
#if defined(__TINYC__)
/* TCC 不支持 -F / framework 头搜索路径，找不到
 * <CoreGraphics/CoreGraphics.h>（头在 SDK 的 CoreGraphics.framework/Headers 内）。
 * 这里只直连 5 个 C 函数，按 CoreGraphics 头 ABI 手写最小声明（AppKit 本就
 * 走 objc_msgSend 运行时查找）。 */
#include <stdbool.h>
typedef struct CGColorSpace *CGColorSpaceRef;
typedef struct CGDataProvider *CGDataProviderRef;
typedef struct CGImage *CGImageRef;
typedef uint32_t CGBitmapInfo;
typedef void (*CGDataProviderReleaseDataCallback)(void *info, const void *data, size_t size);
#define kCGBitmapByteOrder32Little (2u << 12)
#define kCGImageAlphaNoneSkipFirst 6u
#define kCGRenderingIntentDefault 0
extern CGColorSpaceRef CGColorSpaceCreateDeviceRGB(void);
extern CGDataProviderRef CGDataProviderCreateWithData(void *info, const void *data, size_t size,
                                                     CGDataProviderReleaseDataCallback releaseData);
extern CGImageRef CGImageCreate(size_t width, size_t height,
                                size_t bitsPerComponent, size_t bitsPerPixel, size_t bytesPerRow,
                                CGColorSpaceRef space, CGBitmapInfo bitmapInfo,
                                CGDataProviderRef provider, const double *decode,
                                bool shouldInterpolate, int intent);
extern void CGDataProviderRelease(CGDataProviderRef provider);
extern void CGImageRelease(CGImageRef image);
#else
#include <CoreGraphics/CoreGraphics.h>
#endif

/* AppKit 枚举值（头不可入 .c，取值自 Carbon Events.h / AppKit，数十年稳定）：
 * styleMask = Titled|Closable|Miniaturizable|Resizable = 15；backing = Buffered = 2；
 * NSEventType: LeftMouseDown=1 LeftMouseUp=2 MouseMoved=3 LeftDragged=4
 *   RightDown=5 RightUp=6 RightDragged=7 KeyDown=10 KeyUp=11
 *   OtherDown=25 OtherUp=26 OtherDragged=27 */
#define GUI_NS_STYLE_MASK   15u
#define GUI_NS_BACKING_BUF  2u

typedef unsigned long gui_nsu;                 /* NSUInteger（LP64） */
typedef struct { double x, y; } gui_ns_point;  /* NSPoint（HFA-2 → v0,v1） */
typedef struct { double x, y, w, h; } gui_ns_rect; /* NSRect（HFA-4 → v0..v3） */

static id gui_nsapp, gui_nswin, gui_nsview, gui_nslayer, gui_delegate;
static int gui_w, gui_h, gui_closed;
static int gui_bnd_w, gui_bnd_h;        /* bounds 跟踪（resize 检测；gui_w/h 恒为
                                           TP 帧缓冲尺寸——Win32 同样不更新，present
                                           与坐标翻转都以帧缓冲空间为准） */
static int gui_px_w, gui_px_h;
static uint32_t *gui_px;                /* 帧副本：CGImage 引用它（层持有 image） */
static GuiEvent gui_pending[64];
static int gui_pending_head, gui_pending_tail;
static int gui_mac_ready = 0;
static CGColorSpaceRef gui_cs = NULL;

/* ---- objc_msgSend 定型（参数按 Apple ABI 走寄存器；BOOL 以 signed char
 *      接返回值，32/64 位都只读低字节） ---- */
typedef id (*gm_id)(id, SEL);
typedef void (*gm_v)(id, SEL);
typedef id (*gm_id_id)(id, SEL, id);
typedef id (*gm_id_cstr)(id, SEL, const char *); /* stringWithUTF8String: */
typedef void (*gm_v_id)(id, SEL, id);
typedef void (*gm_v_int)(id, SEL, int);
typedef void (*gm_v_long)(id, SEL, long);
typedef void (*gm_v_rect)(id, SEL, double, double, double, double);
typedef id (*gm_id_rect)(id, SEL, double, double, double, double);
typedef id (*gm_id_rect_init)(id, SEL, double, double, double, double,
                              gui_nsu, gui_nsu, int); /* contentRect/styleMask/backing/defer */
typedef void (*gm_v_rect_mask)(id, SEL, double, double, double, double,
                               gui_nsu, gui_nsu, int);
typedef id (*gm_id_nextevt)(id, SEL, gui_nsu, id, id, int);
typedef gui_nsu (*gm_u_id)(id, SEL);              /* type / modifierFlags */
typedef unsigned int (*gm_ui_id)(id, SEL);        /* keyCode（读 w0 低 16 位） */
typedef signed char (*gm_b_id)(id, SEL);          /* BOOL 返回（isVisible） */
typedef const char *(*gm_cstr_id)(id, SEL);       /* UTF8String */
typedef gui_ns_point (*gm_pt_id)(id, SEL);        /* locationInWindow */
typedef gui_ns_rect (*gm_rect_id)(id, SEL);       /* bounds */

static void gui_push_event(GuiEvent e)
{
    gui_pending[gui_pending_tail] = e;
    gui_pending_tail = (gui_pending_tail + 1) % 64;
}

/* mac keyCode → Windows VK（Events.h ANSI 布局非连续；TP 侧 96-105 数字键盘
 * 区间依赖此映射——见 Ui.tp processEvent）。未映射返回 0。 */
static int gui_mac_vk(unsigned int k)
{
    /* 字母（非字母序） */
    if (k <= 0x19) {
        static const int letter[26] = {
            65, 83, 68, 70, 72, 71, 90, 88, 67, 86, 0, 66, 81, 87, 69, 82,
            89, 84, 0, 0, 0, 0, 0, 0, 0, 90 /* 占位，Z 已在 6 */
        };
        /* 用显式 switch 避免稀疏表误伤（0x0A/0x19 附近有空洞） */
        switch (k) {
        case 0x00: return 65;  case 0x01: return 83;  case 0x02: return 68;
        case 0x03: return 70;  case 0x04: return 72;  case 0x05: return 71;
        case 0x06: return 90;  case 0x07: return 88;  case 0x08: return 67;
        case 0x09: return 86;  case 0x0B: return 66;  case 0x0C: return 81;
        case 0x0D: return 87;  case 0x0E: return 69;  case 0x0F: return 82;
        case 0x10: return 89;  case 0x11: return 84;
        default: break;
        }
    }
    /* 数字行（乱序） */
    switch (k) {
    case 0x12: return 49;  case 0x13: return 50;  case 0x14: return 51;
    case 0x15: return 52;  case 0x16: return 54;  case 0x17: return 53;
    case 0x19: return 57;  case 0x1A: return 55;  case 0x1C: return 56;
    case 0x1D: return 48;
    /* 标点 → VK_OEM */
    case 0x1B: return 189;  case 0x18: return 187; case 0x1E: return 221;
    case 0x21: return 219;  case 0x27: return 222; case 0x29: return 186;
    case 0x2A: return 220;  case 0x2B: return 188; case 0x2C: return 191;
    case 0x2F: return 190;  case 0x32: return 192;
    /* 功能键 */
    case 0x7A: return 112;  case 0x78: return 113; case 0x63: return 114;
    case 0x76: return 115;  case 0x60: return 116; case 0x61: return 117;
    case 0x62: return 118;  case 0x64: return 119; case 0x65: return 120;
    case 0x6D: return 121;  case 0x67: return 122; case 0x6F: return 123;
    /* 编辑/导航 */
    case 0x24: return 13;   /* return */
    case 0x30: return 9;    /* tab */
    case 0x31: return 32;   /* space */
    case 0x33: return 8;    /* backspace */
    case 0x35: return 27;   /* esc */
    case 0x75: return 46;   /* forward delete */
    case 0x73: return 36;   case 0x77: return 35;  /* home end */
    case 0x74: return 33;   case 0x79: return 34;  /* pgup pgdn */
    case 0x7B: return 37;   case 0x7C: return 39;  /* left right */
    case 0x7D: return 40;   case 0x7E: return 38;  /* down up */
    case 0x39: return 20;   /* caps lock */
    case 0x38: return 16;   case 0x3C: return 16;  /* shift */
    case 0x3B: return 17;   case 0x3E: return 17;  /* ctrl */
    case 0x3A: return 18;   case 0x3D: return 18;  /* alt */
    case 0x37: return 91;   case 0x36: return 92;  /* cmd */
    /* 数字键盘 → VK_NUMPAD0-9（96-105，TP processEvent 依赖该区间） */
    case 0x52: return 96;   case 0x53: return 97;  case 0x54: return 98;
    case 0x55: return 99;   case 0x56: return 100; case 0x57: return 101;
    case 0x58: return 102;  case 0x59: return 103; case 0x5B: return 104;
    case 0x5C: return 105;  case 0x50: return 110; /* keypad . → VK_DECIMAL */
    case 0x43: return 106;  case 0x4B: return 111; /* * / */
    case 0x4E: return 109;  case 0x45: return 107; /* - + */
    case 0x4C: return 13;   case 0x51: return 187; /* enter = */
    default: return 0;
    }
}

/* 首个 UTF-8 码点（Char 事件用；TP asciiChar 只消费 32-126） */
static int gui_mac_first_cp(const char *s)
{
    unsigned char c;
    if (!s || !s[0]) return 0;
    c = (unsigned char)s[0];
    if (c < 0x80) return (int)c;
    if ((c & 0xE0) == 0xC0 && (s[1] & 0xC0) == 0x80)
        return ((c & 0x1F) << 6) | (s[1] & 0x3F);
    if ((c & 0xF0) == 0xE0 && (s[1] & 0xC0) == 0x80 && (s[2] & 0xC0) == 0x80)
        return ((c & 0x0F) << 12) | ((s[1] & 0x3F) << 6) | (s[2] & 0x3F);
    if ((c & 0xF8) == 0xF0 && (s[1] & 0xC0) == 0x80 && (s[2] & 0xC0) == 0x80
        && (s[3] & 0xC0) == 0x80)
        return ((c & 0x07) << 18) | ((s[1] & 0x3F) << 12)
             | ((s[2] & 0x3F) << 6) | (s[3] & 0x3F);
    return (int)c; /* 非法序列按字节交还（asciiChar 对 >126 返回空） */
}

/* Cmd+Q / 菜单退出：applicationShouldTerminate: 取消终止、改推 QUIT——
 * 与 Win32 WM_CLOSE（推事件不杀进程）同语义。经运行时建类（ObjC 头不可入 .c）。 */
static long gui_mac_should_terminate(id self, SEL cmd, id sender)
{
    (void)self; (void)cmd; (void)sender;
    if (!gui_closed) {
        GuiEvent e;
        memset(&e, 0, sizeof e);
        e.type = GUI_EVENT_QUIT;
        gui_push_event(e);
        gui_closed = 1;
    }
    return 0; /* NSTerminateCancel */
}

static void gui_mac_pump(void)
{
    id pool, ev, mode, past;
    gm_id_nextevt nextevt;               /* 6 参定型——勿写成 gm_id_id（2 参）：
                                            860 行调用点会报 too many arguments */
    gui_ns_rect bnds;
    int ch, iter;

    if (!gui_nsapp) return;
    pool = ((gm_id)objc_msgSend)((id)objc_getClass("NSAutoreleasePool"),
        sel_registerName("alloc"));
    pool = ((gm_id)objc_msgSend)(pool, sel_registerName("init"));
    mode = ((gm_id)objc_msgSend)((id)objc_getClass("NSRunLoop"),
        sel_registerName("defaultRunLoopMode"));
    past = ((gm_id)objc_msgSend)((id)objc_getClass("NSDate"),
        sel_registerName("distantPast"));
    nextevt = (gm_id_nextevt)objc_msgSend;
    bnds = ((gm_rect_id)objc_msgSend)(gui_nsview, sel_registerName("bounds"));
    ch = (int)bnds.h;

    for (iter = 0; iter < 256; iter++) {   /* 上限防异常自旋 */
        GuiEvent e;
        gui_nsu ty;
        int converted = 0;

        ev = nextevt(gui_nsapp, sel_registerName("nextEventMatchingMask:untilDate:inMode:dequeue:"),
            (gui_nsu)~0UL, past, mode, 1);
        if (!ev) break;
        ty = ((gm_u_id)objc_msgSend)(ev, sel_registerName("type"));

        memset(&e, 0, sizeof e);
        if (ty == 1 || ty == 25) {              /* Left/Other MouseDown */
            gui_ns_point p = ((gm_pt_id)objc_msgSend)(ev, sel_registerName("locationInWindow"));
            e.type = GUI_EVENT_MOUSE_DOWN;
            e.x = (int)p.x;
            e.y = ch - (int)p.y;                /* 窗口坐标原点在左下 → 顶部起算 */
            converted = 1;
        } else if (ty == 2 || ty == 26) {        /* Left/Other MouseUp */
            gui_ns_point p = ((gm_pt_id)objc_msgSend)(ev, sel_registerName("locationInWindow"));
            e.type = GUI_EVENT_MOUSE_UP;
            e.x = (int)p.x;
            e.y = ch - (int)p.y;
            converted = 1;
        } else if (ty == 3 || ty == 4 || ty == 6 || ty == 7 || ty == 27) {
            gui_ns_point p = ((gm_pt_id)objc_msgSend)(ev, sel_registerName("locationInWindow"));
            e.type = GUI_EVENT_MOUSE_MOVE;      /* move / 拖拽 */
            e.x = (int)p.x;
            e.y = ch - (int)p.y;
            converted = 1;
        } else if (ty == 10 || ty == 11) {       /* KeyDown/KeyUp */
            unsigned int kc = ((gm_ui_id)objc_msgSend)(ev, sel_registerName("keyCode"));
            e.type = (ty == 10) ? GUI_EVENT_KEY_DOWN : GUI_EVENT_KEY_UP;
            e.key = gui_mac_vk(kc);
            converted = 1;
            if (ty == 10) {
                /* Win32 同步收到 WM_CHAR：KeyDown 后补一个 Char 事件 */
                GuiEvent ce;
                id chars = ((gm_id)objc_msgSend)(ev, sel_registerName("characters"));
                int cp = chars ? gui_mac_first_cp(((gm_cstr_id)objc_msgSend)(chars,
                    sel_registerName("UTF8String"))) : 0;
                if (cp != 0) {
                    memset(&ce, 0, sizeof ce);
                    ce.type = GUI_EVENT_CHAR;
                    ce.key = cp;
                    gui_push_event(ce);
                }
            }
        }
        /* 其余类型（滚动/flagsChanged 等）v1 不投递 */

        ((gm_v_id)objc_msgSend)(gui_nsapp, sel_registerName("sendEvent:"), ev);
        if (converted) gui_push_event(e);
    }

    /* 尺寸轮询（无 delegate：bounds 变化 → RESIZE；不改 gui_w/h——present 与
     * 坐标翻转始终以 TP 帧缓冲空间为准，同 Win32 行为） */
    if (ch > 0 && ((int)bnds.w != gui_bnd_w || ch != gui_bnd_h)) {
        GuiEvent e;
        gui_bnd_w = (int)bnds.w;
        gui_bnd_h = ch;
        memset(&e, 0, sizeof e);
        e.type = GUI_EVENT_RESIZE;
        e.width = gui_bnd_w;
        e.height = gui_bnd_h;
        gui_push_event(e);
    }

    /* 红点关闭（releasedWhenClosed=NO，对象不悬空）→ QUIT */
    if (!gui_closed && gui_nswin
        && ((gm_b_id)objc_msgSend)(gui_nswin, sel_registerName("isVisible")) == 0) {
        GuiEvent e;
        memset(&e, 0, sizeof e);
        e.type = GUI_EVENT_QUIT;
        gui_push_event(e);
        gui_closed = 1;
    }

    ((gm_v)objc_msgSend)(pool, sel_registerName("drain"));
}

static int gui_win_open(int w, int h, const char *title)
{
    id app, win, view, layer, ns;
    double rw = (double)w, rh = (double)h;

    if (!gui_mac_ready) {
        app = ((gm_id)objc_msgSend)((id)objc_getClass("NSApplication"),
            sel_registerName("sharedApplication"));
        if (!app) return -1;
        /* NSApplicationActivationPolicyRegular = 0 */
        ((gm_v_long)objc_msgSend)(app, sel_registerName("setActivationPolicy:"), 0L);
        /* delegate：Cmd+Q 取消终止 → QUIT 事件（运行时建类） */
        {
            Class cls = objc_allocateClassPair(objc_getClass("NSObject"),
                "TphpUiAppDelegate", 0);
            if (cls) {
                class_addMethod(cls, sel_registerName("applicationShouldTerminate:"),
                    (IMP)gui_mac_should_terminate, "q@:@");
                objc_registerClassPair(cls);
                gui_delegate = ((gm_id)objc_msgSend)((id)cls,
                    sel_registerName("alloc"));
                gui_delegate = ((gm_id)objc_msgSend)(gui_delegate,
                    sel_registerName("init"));
            }
        }
        if (gui_delegate)
            ((gm_v_id)objc_msgSend)(app, sel_registerName("setDelegate:"), gui_delegate);
        ((gm_v)objc_msgSend)(app, sel_registerName("finishLaunching"));
        gui_nsapp = app;
        gui_cs = CGColorSpaceCreateDeviceRGB();
        gui_mac_ready = 1;
    }

    win = ((gm_id)objc_msgSend)((id)objc_getClass("NSWindow"), sel_registerName("alloc"));
    win = ((gm_id_rect_init)objc_msgSend)(win,
        sel_registerName("initWithContentRect:styleMask:backing:defer:"),
        0.0, 0.0, rw, rh, (gui_nsu)GUI_NS_STYLE_MASK, (gui_nsu)GUI_NS_BACKING_BUF, 0);
    if (!win) return -1;
    ((gm_v_int)objc_msgSend)(win, sel_registerName("setReleasedWhenClosed:"), 0);
    ((gm_v_int)objc_msgSend)(win, sel_registerName("setAcceptsMouseMovedEvents:"), 1);
    ns = ((gm_id_cstr)objc_msgSend)((id)objc_getClass("NSString"),
        sel_registerName("stringWithUTF8String:"), title ? title : "");
    if (ns) ((gm_v_id)objc_msgSend)(win, sel_registerName("setTitle:"), ns);
    ((gm_v)objc_msgSend)(win, sel_registerName("center"));

    view = ((gm_id)objc_msgSend)((id)objc_getClass("NSView"), sel_registerName("alloc"));
    view = ((gm_id_rect)objc_msgSend)(view, sel_registerName("initWithFrame:"),
        0.0, 0.0, rw, rh);
    if (!view) return -1;
    ((gm_v_int)objc_msgSend)(view, sel_registerName("setWantsLayer:"), 1);
    layer = ((gm_id)objc_msgSend)(view, sel_registerName("layer"));
    ((gm_v_id)objc_msgSend)(win, sel_registerName("setContentView:"), view);

    ((gm_v_id)objc_msgSend)(win, sel_registerName("makeKeyAndOrderFront:"), NULL);
    ((gm_v_int)objc_msgSend)(gui_nsapp, sel_registerName("activateIgnoringOtherApps:"), 1);

    gui_nswin = win;
    gui_nsview = view;
    gui_nslayer = layer;
    gui_w = w;
    gui_h = h;
    gui_bnd_w = w;
    gui_bnd_h = h;
    gui_closed = 0;
    gui_pending_head = gui_pending_tail = 0;
    return 0;
}

static void gui_win_close(void)
{
    if (gui_nswin) {
        ((gm_v)objc_msgSend)(gui_nswin, sel_registerName("close"));
    }
    gui_closed = 1;
}

/* 全帧推屏：先作废旧 contents（释放对上一帧/旧尺寸缓冲的引用），拷贝像素，
 * 组 CGImage（BGRA = 0xAARRGGBB 小端，与 rgb()/Win32 DIB 一致）挂到 CALayer。
 * present_rect v1 按全帧处理（contents 是整图，语义等价）。 */
static void gui_mac_present(const uint32_t *pixels, int w, int h)
{
    size_t need;
    CGDataProviderRef prov;
    CGImageRef img;

    if (!gui_nslayer || !pixels || w <= 0 || h <= 0) return;
    need = (size_t)w * (size_t)h * 4;
    ((gm_v_id)objc_msgSend)(gui_nslayer, sel_registerName("setContents:"), NULL);
    if ((size_t)gui_px_w * (size_t)gui_px_h * 4 != need) {
        free(gui_px);
        gui_px = (uint32_t *)malloc(need);
        gui_px_w = w;
        gui_px_h = h;
        if (!gui_px) return;
    }
    memcpy(gui_px, pixels, need);
    if (!gui_cs) gui_cs = CGColorSpaceCreateDeviceRGB();
    prov = CGDataProviderCreateWithData(NULL, gui_px, need, NULL);
    if (!prov) return;
    img = CGImageCreate((size_t)w, (size_t)h, 8, 32, (size_t)w * 4, gui_cs,
        (CGBitmapInfo)(kCGBitmapByteOrder32Little | kCGImageAlphaNoneSkipFirst),
        prov, NULL, 0, kCGRenderingIntentDefault);
    CGDataProviderRelease(prov);
    if (img) {
        ((gm_v_id)objc_msgSend)(gui_nslayer, sel_registerName("setContents:"), (id)img);
        CGImageRelease(img);
    }
}

static void gui_win_present(const uint32_t *pixels, int w, int h)
{
    gui_mac_present(pixels, w, h);
}

static void gui_win_present_rect(const uint32_t *pixels, int x, int y, int w, int h)
{
    /* contents 为整图：脏区参数不参与——按 TP 帧缓冲全帧推（gui_w/h 即帧尺寸） */
    (void)x; (void)y; (void)w; (void)h;
    gui_mac_present(pixels, gui_w, gui_h);
}

static int gui_win_poll_event(void)
{
    GuiEvent e;
    if (gui_pending_head == gui_pending_tail) {
        gui_mac_pump();
    }
    if (gui_pending_head == gui_pending_tail) {
        gui_last_event.type = GUI_EVENT_NONE;
        return 0;
    }
    e = gui_pending[gui_pending_head];
    gui_pending_head = (gui_pending_head + 1) % 64;
    gui_last_event = e;
    return (int)e.type;
}

static void gui_win_size(int *w, int *h)
{
    *w = gui_w;
    *h = gui_h;
}

static int gui_win_should_close(void)
{
    if (!gui_closed) gui_mac_pump(); /* 红点/Cmd+Q 检测在 pump 内 */
    return gui_closed;
}

/* 桌面无全屏概念（窗口大小由 init 决定），返回 0 = 未知（同 Win32） */
static int gui_screen_width(void) { return 0; }
static int gui_screen_height(void) { return 0; }

#else

/* ============================================================
 * 其他平台（fallback stub）
 * ============================================================ */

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
