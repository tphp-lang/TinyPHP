<?php

declare(strict_types=1);

namespace Tphp\Ast\expr;

use Tphp\Ast\Expr;

/** fn 类型变量调用：$f(args)。sig 由 Checker 按 fn 类型回填。 */
final class InvokeExpr extends Expr
{
    /** @var array{ret: int, params: list<int>}|null */
    public ?array $sig = null;

    /** @param list<Expr> $args */
    public function __construct(
        public readonly Expr $callee,
        public readonly array $args,
    ) {
        parent::__construct();
    }
}
