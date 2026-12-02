<?php

declare(strict_types=1);

namespace Tphp\Ast\expr;

use Tphp\Ast\Expr;
use Tphp\Ast\Stmt;

/**
 * if 表达式（规范 09 章）：$x = if (c) { ...末表达式 } else { ...末表达式 };
 * 每个分支可为多语句，最后一个表达式语句作为分支值（值上下文必须有 else）。
 *
 * @param list<Stmt> $then
 * @param list<Stmt>|null $else
 */
final class IfExpr extends Expr
{
    public function __construct(
        public readonly Expr $cond,
        public readonly array $then,
        public readonly ?array $else,
    ) {
        parent::__construct();
    }
}
