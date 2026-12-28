/* cfun+ctx 自动配对测试（spec 18 §3 方向 A'）：模拟 webview_bind 的
 * fn + user_data 形态——绑定时 ctx 与回调时 ctx 是同一位。
 * TP 侧 extern fn C_ctx_set → C 符号 ctx_set（去 C_ 前缀，spec 18 §1）。 */
static void (*g_fn)(int, void *);
static void *g_ctx;

void ctx_set(void (*fn)(int, void *), void *ctx)
{
    g_fn = fn;
    g_ctx = ctx;
}

void ctx_fire(int v)
{
    if (g_fn) {
        g_fn(v, g_ctx);
    }
}
