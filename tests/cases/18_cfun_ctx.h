/* 18_cfun_ctx 测试的 C 原型（spec 18 §4：extern 调用的原型由 #include 的
 * 头文件提供，编译器不为 extern 重复生成原型）。 */
#ifndef TPHP_TEST_18_CFUN_CTX_H
#define TPHP_TEST_18_CFUN_CTX_H

void ctx_set(void (*fn)(int, void *), void *ctx);
void ctx_fire(int v);

#endif
