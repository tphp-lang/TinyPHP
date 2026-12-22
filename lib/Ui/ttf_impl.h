// TTF 字体光栅化桥（stb_truetype）——按需光栅化，无 atlas。
// 每次 drawText 调用 stbtt_MakeGlyphBitmap 渲染单字形。
// 内存安全：font data 由 malloc/free 管理。

#ifndef UI_TTF_IMPL_H
#define UI_TTF_IMPL_H

#include <stdint.h>
#include <stdlib.h>
#include <string.h>
#include <stdio.h>
#ifdef __ANDROID__
#include <android/asset_manager.h>
// window_impl.h android 分支定义（android_main 设置）；assets 字体回退用
extern AAssetManager *gui_asset_mgr;
#endif

#define STB_TRUETYPE_IMPLEMENTATION
#include "Ui/stb_truetype.h"

typedef struct {
    stbtt_fontinfo info;
    unsigned char *data;
    int size;
    float scale;
} TtfFont;

// 从内存数据初始化（文件系统与 APK assets 共用）
static TtfFont *ttf_init_from_mem(unsigned char *data, int pixelHeight)
{
    TtfFont *font = (TtfFont *)calloc(1, sizeof(TtfFont));
    if (!font) { free(data); return NULL; }
    font->data = data;
    font->size = pixelHeight;
    if (!stbtt_InitFont(&font->info, data, stbtt_GetFontOffsetForIndex(data, 0))) {
        free(data);
        free(font);
        return NULL;
    }
    font->scale = stbtt_ScaleForPixelHeight(&font->info, (float)pixelHeight);
    return font;
}

// 加载 TTF（NULL 失败）：先文件系统；Android 下 fopen 失败回退 APK assets——
// loadTtf("fonts/xxx.ttf") 自动尝试打包时放进 assets/fonts 的内置字体。
// 注意：系统 ROM 的 CJK 字体（NotoSansCJK-Regular.ttc 等）是 CFF2 轮廓的可变字体，
// stb_truetype 不支持（只认 glyf/CFF 表），需自备 glyf 静态字体（如 NotoSansSC-Regular.ttf）。
static TtfFont *ttf_load(const char *path, int pixelHeight, int firstChar, int numChars)
{
    (void)firstChar; (void)numChars;  // 按需光栅化，不需要范围
    unsigned char *data = NULL;

    FILE *f = fopen(path, "rb");
    if (f) {
        fseek(f, 0, SEEK_END);
        long sz = ftell(f);
        fseek(f, 0, SEEK_SET);
        if (sz <= 0 || sz > 50 * 1024 * 1024) { fclose(f); return NULL; }

        data = (unsigned char *)malloc((size_t)sz);
        if (!data) { fclose(f); return NULL; }
        // 检查读取完整性（GCC 对 fread 有 warn_unused_result，截断视为加载失败）
        if (fread(data, 1, (size_t)sz, f) != (size_t)sz) {
            free(data);
            fclose(f);
            return NULL;
        }
        fclose(f);
    }
#ifdef __ANDROID__
    else if (gui_asset_mgr != NULL) {
        AAsset *a = AAssetManager_open(gui_asset_mgr, path, AASSET_MODE_BUFFER);
        if (a) {
            off_t sz = AAsset_getLength(a);
            if (sz > 0 && sz <= 50 * 1024 * 1024) {
                data = (unsigned char *)malloc((size_t)sz);
                if (data && AAsset_read(a, data, (size_t)sz) != (size_t)sz) {
                    free(data); data = NULL;
                }
            }
            AAsset_close(a);
        }
    }
#endif
    if (!data) return NULL;
    return ttf_init_from_mem(data, pixelHeight);
}

static void ttf_free(TtfFont *font)
{
    if (!font) return;
    if (font->data) free(font->data);
    free(font);
}

// 渲染单字符到灰度缓冲（返回 1=成功，0=失败）
static int ttf_render_char(TtfFont *font, int codepoint,
    unsigned char *outBuf, int bufW, int bufH,
    int *outX, int *outY, int *outW, int *outH)
{
    if (!font || !outBuf) return 0;

    int x0, y0, x1, y1;
    stbtt_GetCodepointBitmapBox(&font->info, codepoint,
        font->scale, font->scale, &x0, &y0, &x1, &y1);
    int w = x1 - x0;
    int h = y1 - y0;
    if (w <= 0 || h <= 0) return 0;
    if (w > bufW || h > bufH) return 0;

    stbtt_MakeGlyphBitmap(&font->info, outBuf, w, h, bufW,
        font->scale, font->scale, stbtt_FindGlyphIndex(&font->info, codepoint));

    int adv, lsb;
    stbtt_GetCodepointHMetrics(&font->info, codepoint, &adv, &lsb);
    *outX = x0;
    *outY = y0;
    *outW = w;
    *outH = h;
    return 1;
}

// 字符水平步进（像素）
static int ttf_char_advance(TtfFont *font, int codepoint)
{
    if (!font) return 0;
    int adv, lsb;
    stbtt_GetCodepointHMetrics(&font->info, codepoint, &adv, &lsb);
    return (int)((float)adv * font->scale);
}

// 行高（像素）
static int ttf_line_height(TtfFont *font)
{
    if (!font) return 0;
    int a, d, lg;
    stbtt_GetFontVMetrics(&font->info, &a, &d, &lg);
    return (int)((float)(a - d) * font->scale);
}

#endif /* UI_TTF_IMPL_H */
