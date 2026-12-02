<?php

declare(strict_types=1);

namespace Tphp\Ast\stmt;

use Tphp\Ast\Expr;
use Tphp\Ast\Stmt;

final class ExprStmt extends Stmt
{
    /** fn 块体末表达式隐式返回（规范 04 章，Checker 回填；Gen 据此生成 return） */
    public bool $tailReturn = false;

    public function __construct(public readonly Expr $expr)
    {
        parent::__construct();
    }
}
