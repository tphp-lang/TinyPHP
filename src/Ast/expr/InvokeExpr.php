<?php

declare(strict_types=1);

namespace Tphp\Ast\expr;

use Tphp\Ast\Expr;

/** fn/cfun 类型变量调用：$f(args)。sig 由 Checker 按类型回填；isCfn = 单字 C 函数指针直调。 */
final class InvokeExpr extends Expr
{
    /** @var array{ret: int, params: list<int>}|null */
    public ?array $sig = null;

    public bool $isCfn = false;

    /** @param list<Expr> $args */
    public function __construct(
        public readonly Expr $callee,
        public readonly array $args,
    ) {
        parent::__construct();
    }
}
