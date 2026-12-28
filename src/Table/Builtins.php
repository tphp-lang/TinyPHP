<?php

declare(strict_types=1);

namespace Tphp\Table;

/**
 * 内置函数名单的单一事实来源（规范 04 章内置函数 + 18 章 cAlloc/cFree）。
 *
 * 消费方：
 *   Parser::resolveFunctionName —— 裸名豁免（不加 ns 前缀、不查 use 表）；
 *   Table 构造器               —— 预注册内置符号（error 除外：由 checkCall
 *                                 按名特判为永不返回，无需符号）。
 *
 * 名单与功能以 doc/grammar/04.函数functions.md 与 18 章为唯一准绳；
 * 任何增删必须先改规范（doc/guide/function.md 随动），两处消费方自动跟随。
 */
final class Builtins
{
    /** @var list<string> 规范 04 章 + 18 章定义的全部内置函数名 */
    public const FUNCTIONS = [
        'println', 'print', 'printf', 'error', 'panic',
        'strval', 'intval', 'floatval', 'boolval',
        'cStr', 'strFromC',
        'cAlloc', 'cFree',
    ];
}
