<?php

declare(strict_types=1);

namespace Tphp\Ast\expr;

use Tphp\Ast\Expr;

/** 属性读取：$obj->field；nullSafe=true 为可空链 $obj?->field（规范 14 章）。 */
final class PropFetch extends Expr
{
    /** nullSafe 时的非空成员类型（Checker 回填；Gen 合成内部节点用） */
    public int $nullSafeInnerType = \Tphp\Type\Type::NONE;

    public function __construct(
        public readonly Expr $obj,
        public readonly string $name,
        public readonly bool $nullSafe = false,
    ) {
        parent::__construct();
    }
}
