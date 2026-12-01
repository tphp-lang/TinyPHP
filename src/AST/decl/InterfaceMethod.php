<?php

declare(strict_types=1);

namespace Tphp\Ast\decl;

use Tphp\Ast\TypeRef;

/** 接口方法签名（无方法体）。 */
final class InterfaceMethod
{
    /** @param list<Param> $params */
    public function __construct(
        public readonly string $name,
        public readonly array $params,
        public readonly ?TypeRef $ret,
        public readonly bool $isStatic = false, // 接口可声明静态方法（规范 13 章），不进 itab
    ) {}
}
