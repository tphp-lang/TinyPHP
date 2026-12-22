// TTF 字体光栅化桥（stb_truetype）——按需光栅化，无 atlas。
// 每次 drawText 调用 stbtt_MakeGlyphBitmap 渲染单字形。
// 内存安全：font data 由 malloc/free 管理。

#ifndef UI_TTF_IMPL_H
#define UI_TTF_IMPL_H

#include <stdint.h>
#include <stdlib.h>
#include <string.h>

#define STB_TRUETYPE_IMPLEMENTATION
#include "Ui/stb_truetype.h"

typedef struct {
    stbtt_fontinfo info;
    unsigned char *data;
    int size;
    float scale;
} TtfFont;

// 加载 TTF 文件（NULL 失败）
static TtfFont *ttf_load(const char *path, int pixelHeight, int firstChar, int numChars)
{
    (void)firstChar; (void)numChars;  // 按需光栅化，不需要范围
    FILE *f = fopen(path, "rb");
    if (!f) return NULL;
    fseek(f, 0, SEEK_END);
    long sz = ftell(f);
    fseek(f, 0, SEEK_SET);
    if (sz <= 0 || sz > 50 * 1024 * 1024) { fclose(f); return NULL; }

    unsigned char *data = (unsigned char *)malloc((size_t)sz);
    if (!data) { fclose(f); return NULL; }
    fread(data, 1, (size_t)sz, f);
    fclose(f);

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
