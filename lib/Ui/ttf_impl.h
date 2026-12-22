// TTF 字体光栅化桥（stb_truetype）。
// #define STB_TRUETYPE_IMPLEMENTATION 在本文件中激活实现。
// 内存安全：所有 bitmap 由 malloc/free 管理，FontTtf 持有句柄。

#ifndef UI_TTF_IMPL_H
#define UI_TTF_IMPL_H

#include <stdint.h>
#include <stdlib.h>
#include <string.h>

#define STB_TRUETYPE_IMPLEMENTATION
#include "Ui/stb_truetype.h"

// ---- TTF 字体结构 ----
typedef struct {
    stbtt_fontinfo info;
    unsigned char *data;      // 字体文件数据（malloc，需 free）
    int size;                 // 像素高度
    stbtt_packedchar *chars;  // 打包字符数据（malloc，需 free）
    int firstChar;
    int numChars;
    float scale;
} TtfFont;

// ---- API ----

// 加载 TTF 文件，返回字体句柄（NULL 失败）
static TtfFont *ttf_load(const char *path, int pixelHeight, int firstChar, int numChars)
{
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
    font->firstChar = firstChar;
    font->numChars = numChars;
    font->scale = stbtt_ScaleForPixelHeight(&font->info, (float)pixelHeight);

    if (!stbtt_InitFont(&font->info, data, stbtt_GetFontOffsetForIndex(data, 0))) {
        free(data);
        free(font);
        return NULL;
    }

    // 打包 ASCII + CJK 常用区（firstChar..firstChar+numChars）
    font->chars = (stbtt_packedchar *)calloc((size_t)numChars, sizeof(stbtt_packedchar));
    if (!font->chars) { free(data); free(font); return NULL; }

    // 建烘焙 atlas（512×512）
    int atlasW = 512, atlasH = 512;
    unsigned char *atlas = (unsigned char *)calloc((size_t)(atlasW * atlasH), 1);
    if (!atlas) { free(font->chars); free(data); free(font); return NULL; }

    stbtt_pack_context pc;
    stbtt_PackBegin(&pc, atlas, atlasW, atlasH, 0, 1, NULL);
    stbtt_PackSetOversampling(&pc, 1, 1);
    stbtt_PackFontRange(&pc, data, 0, (float)pixelHeight,
        firstChar, numChars, font->chars);
    stbtt_PackEnd(&pc);
    free(atlas);  // atlas 可释放，烘焙进 chars 数据

    return font;
}

// 释放字体
static void ttf_free(TtfFont *font)
{
    if (!font) return;
    if (font->chars) free(font->chars);
    if (font->data) free(font->data);
    free(font);
}

// 渲染单字符到 ARGB 像素缓冲（返回实际宽高，像素由 caller 分配/释放）
static int ttf_render_char(TtfFont *font, int codepoint,
    unsigned char *outBuf, int bufW, int bufH,
    int *outX, int *outY, int *outW, int *outH)
{
    if (!font || !font->chars || !outBuf) return 0;
    int idx = codepoint - font->firstChar;
    if (idx < 0 || idx >= font->numChars) return 0;

    stbtt_packedchar *pc = &font->chars[idx];
    int w = pc->x1 - pc->x0;
    int h = pc->y1 - pc->y0;
    if (w <= 0 || h <= 0) return 0;
    if (w > bufW || h > bufH) return 0;

    // stbtt_packedchar 里存的是 atlas 坐标，但 atlas 已释放。
    // 需要重新光栅化单个字符（简单方案：直接 stbtt_MakeGlyphBitmap）
    int adv, lsb;
    int x0, y0, x1, y1;
    stbtt_GetCodepointBitmapBox(&font->info, codepoint,
        font->scale, font->scale, &x0, &y0, &x1, &y1);
    w = x1 - x0;
    h = y1 - y0;
    if (w <= 0 || h <= 0 || w > bufW || h > bufH) return 0;
    if (w * h > bufW * bufH) return 0;

    stbtt_MakeGlyphBitmap(&font->info, outBuf, w, h, bufW,
        font->scale, font->scale, stbtt_FindGlyphIndex(&font->info, codepoint));

    stbtt_GetCodepointHMetrics(&font->info, codepoint, &adv, &lsb);
    *outX = lsb;
    *outY = y0;
    *outW = w;
    *outH = h;
    return 1;
}

// 取字符水平步进（像素）
static int ttf_char_advance(TtfFont *font, int codepoint)
{
    if (!font) return 0;
    int adv, lsb;
    stbtt_GetCodepointHMetrics(&font->info, codepoint, &adv, &lsb);
    return (int)((float)adv * font->scale);
}

// 取字体行高（像素）
static int ttf_line_height(TtfFont *font)
{
    if (!font) return 0;
    int a, d, lg;
    stbtt_GetFontVMetrics(&font->info, &a, &d, &lg);
    return (int)((float)(a - d) * font->scale);
}

#endif /* UI_TTF_IMPL_H */
