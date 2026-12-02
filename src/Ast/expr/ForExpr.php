<?php

declare(strict_types=1);

namespace Tphp\Ast\expr;

use Tphp\Ast\Expr;
use Tphp\Ast\stmt\ForStmt;

/**
 * for 表达式（规范 09 章）：$sum = for (...) { ...; 末表达式; };
 * 值 = 循环体末表达式的最后一次求值结果（循环未执行时为零值）。
 */
final class ForExpr extends Expr
{
    public function __construct(public readonly ForStmt $loop)
    {
        parent::__construct();
    }
}
