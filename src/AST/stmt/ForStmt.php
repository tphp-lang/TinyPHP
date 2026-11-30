<?php

declare(strict_types=1);

namespace Tphp\Ast\stmt;

use Tphp\Ast\Expr;
use Tphp\Ast\Stmt;

/**
 * for 循环（规范 09 章六式）。
 *
 * C 式三段：init/cond/post（均可 null）；`for (cond)` = init/post 为 null。
 * 迭代式：subject 非 null —— 数组（for ($arr as [$k =>] $v)）或区间
 * （for (low..high as $i)，subject 为 BinaryExpr(DotDot)）。
 *
 * @param list<Stmt> $body
 */
final class ForStmt extends Stmt
{
    public function __construct(
        public readonly ?Stmt $init,
        public readonly ?Expr $cond,
        public readonly ?Expr $post,
        public readonly array $body,
        public readonly ?Expr $subject = null,
        public readonly ?string $valName = null,
        public readonly ?string $keyName = null,
    ) {
        parent::__construct();
    }
}
