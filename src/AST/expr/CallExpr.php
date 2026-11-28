<?php

declare(strict_types=1);

namespace Tphp\Ast\expr;

use Tphp\Ast\Expr;

/**
 * 具名函数调用（含内置 len/dump）。
 * isCtorCall：Point(...) ≡ new Point(...)（规范 17 章，Checker 回填 class 名）。
 */
final class CallExpr extends Expr
{
    /** 构造调用形式（Checker 回填目标类名到 $class） */
    public bool $isCtorCall = false;

    public ?string $class = null;

    /** @param list<Expr> $args */
    public function __construct(
        public string $name,
        public readonly array $args,
    ) {
        parent::__construct();
    }
}
