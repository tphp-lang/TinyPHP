<?php

declare(strict_types=1);

namespace Tphp\Ast\expr;

use Tphp\Ast\Expr;

/**
 * 裸名字：常量引用（MAX_LIMIT / 函数内 const）或 self::/parent:: 的前半段。
 * Checker 解析后回填 isLocal（函数内常量）与 type。
 *
 * 具名函数适配 fn 类型形参（规范 04 章 apply(1, 2, sub)）：Checker 校验签名后
 * 打 fnAdapter 标记（['ret'=>code, 'params'=>list<code>]），Gen 据此生成适配 thunk；
 * 校验失败置 fnAdapterFailed（错误已报，checkName 静默返回 NONE）。
 */
final class NameExpr extends Expr
{
    public bool $isLocal = false;

    /** @var array{ret: int, params: list<int>}|null */
    public ?array $fnAdapter = null;

    public bool $fnAdapterFailed = false;

    /** 具名函数作 cfun 实参（规范 18 章）：Gen 直接取址 &tphp_name（不走 thunk）。 */
    public bool $cfunTarget = false;

    public function __construct(public string $name)
    {
        parent::__construct();
    }
}
