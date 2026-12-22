// Android NativeActivity 入口（native_app_glue）。
// 编译时链接 android_native_app_glue.c + -landroid -llog。
//
// 生命周期：
//   android_main(app) → 初始化窗口 → 事件循环 → 清理
//
// 事件分发：
//   APP_CMD_INIT_WINDOW → android_set_window()
//   触摸事件 → android_handle_touch()
//   APP_CMD_DESTROY → gui_android_closed = 1

#ifndef UI_ANDROID_MAIN_H
#define UI_ANDROID_MAIN_H

#include <android_native_app_glue.h>
#include <android/input.h>
#include <android/log.h>

// 由 window_impl.h 提供
extern void android_set_window(ANativeWindow *win);
extern void android_handle_touch(int action, float x, float y);
// TP 生成的 main()（Android 目标不生成标准 main）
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
    app->onAppCmd = android_handle_cmd;
    app->onInputEvent = android_handle_input;

    // 等待窗口就绪
    while (!gui_win_should_close()) {
        // 处理 Android 事件
        int events;
        struct android_poll_source *source;
        while (ALooper_pollAll(0, NULL, &events, (void **)&source) >= 0) {
            if (source != NULL) {
                source->process(app, source);
            }
            if (app->destroyRequested) {
                break;
            }
        }
        // 调用 TP main（每帧一次）
        tphp_android_main();
    }
}

#endif /* UI_ANDROID_MAIN_H */
