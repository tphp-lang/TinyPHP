<?php

declare(strict_types=1);

namespace Tphp\Ast\decl;

use Tphp\Ast\Expr;
use Tphp\Ast\Node;
use Tphp\Ast\TypeRef;

/**
 * 类/枚举常量（规范 12 章槽位 `[可见性] [static] [const] NAME[:type] [= 值]`）：
 * `const` 前置可省（非 $ 开头即常量）、类型可省（按值推导）、值可省（有类型时取默认值）——
 * 类型与值不能同时省略（由 Parser 拒绝）。
 */
final class ClassConstDecl extends Node
{
    public function __construct(
        public readonly string $vis,
        public readonly ?TypeRef $typeRef,
        public readonly string $name,
        public readonly ?Expr $value,
    ) {
        parent::__construct();
    }
}
