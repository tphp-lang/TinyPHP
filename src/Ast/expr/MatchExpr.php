<?php

declare(strict_types=1);

namespace Tphp\Ast\expr;

use Tphp\Ast\Expr;

/**
 * match 表达式（规范 09 章）：语句式与表达式式统一为表达式节点，
 * 语句式经 ExprStmt 承载。subject 只求值一次；穷尽性由 Checker 编译期检查。
 *
 * @param list<MatchArm> $arms
 */
final class MatchExpr extends Expr
{
    public function __construct(
        public readonly Expr $subject,
        public readonly array $arms,
    ) {
        parent::__construct();
    }
}
