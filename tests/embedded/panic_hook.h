/* panic 注入测试钩子（M1，doc/ops/embedded.md §2.2 轨道）。
 * 经 -include 前置：TPHP_PANIC_HANDLER 先于 prelude/tphp_string/tphp_builtin
 * 的 #if defined(TPHP_PANIC_HANDLER) 生效，tphp_panic（C 串版）与
 * tphp_panic_str（String 版）均改走本钩子。
 * 钩子打印标记后以 42 退出——测试环境的"复位"替身（不进兜底死循环），
 * 退出码 42 与默认的 1 区分，同时验证 panic 路径的 atexit 统计链仍执行。 */
#ifndef TPHP_PANIC_HOOK_H
#define TPHP_PANIC_HOOK_H

#include <stdio.h>
#include <stdlib.h>

static void tphp_test_panic_hook(const char *msg)
{
    fprintf(stderr, "panic-hooked: %s\n", msg);
    exit(42);
}

#define TPHP_PANIC_HANDLER(m) tphp_test_panic_hook(m)

#endif /* TPHP_PANIC_HOOK_H */
