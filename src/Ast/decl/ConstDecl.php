<?php

declare(strict_types=1);

namespace Tphp\Ast\decl;

use Tphp\Ast\Expr;
use Tphp\Ast\Node;
use Tphp\Ast\TypeRef;

/** 顶层常量（规范 07 章）：[const] NAME [: Type] [= 字面量];（const 与值均可省略，无值取类型默认值）。 */
final class ConstDecl extends Node
{
    public function __construct(
        public readonly string $name,
        public readonly ?TypeRef $typeRef,
        public readonly ?Expr $value,
    ) {
        parent::__construct();
    }
}
