<?php

declare(strict_types=1);

namespace Tphp\Ast\expr;

use Tphp\Ast\Stmt;
use Tphp\Ast\Node;

/**
 * match 分支（规范 09 章）：patterns => body。
 * 多模式逗号分隔共享同一分支体；body 为语句列表（表达式形式脱糖为单条 ExprStmt）。
 *
 * @param list<MatchPattern> $patterns
 * @param list<Stmt> $body
 */
final class MatchArm extends Node
{
    public function __construct(
        public readonly array $patterns,
        public readonly array $body,
    ) {
        parent::__construct();
    }
}
