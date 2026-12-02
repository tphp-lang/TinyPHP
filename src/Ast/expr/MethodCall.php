<?php

declare(strict_types=1);

namespace Tphp\Ast\expr;

use Tphp\Ast\Expr;

/** 方法调用：$obj->method(args)；nullSafe=true 为可空链 $obj?->method(args)（规范 14 章）。 */
final class MethodCall extends Expr
{
    /** nullSafe 时的非空返回类型（Checker 回填；Gen 合成内部节点用） */
    public int $nullSafeInnerType = \Tphp\Type\Type::NONE;

    /** @param list<Expr> $args */
    public function __construct(
        public readonly Expr $obj,
        public readonly string $name,
        public readonly array $args,
        public readonly bool $nullSafe = false,
    ) {
        parent::__construct();
    }
}
