<?php

declare(strict_types=1);

namespace Tphp\Ast\decl;

use Tphp\Ast\dir\CondNode;
use Tphp\Ast\Node;

use Tphp\Ast\Stmt;
use Tphp\Ast\TypeRef;

/** 顶层函数声明（含 extern fn 与 #[export] 标记，规范 18 章）。 */
final class FunctionDecl extends Node
{
    /** @param list<Param> $params @param list<Stmt> $body */
    public function __construct(
        public readonly string $name,
        public readonly array $params,
        public readonly ?TypeRef $ret,
        public readonly array $body,
        public readonly bool $extern = false,     // extern fn C_x(...): T;（无函数体）
        public readonly ?string $export = null,   // #[export("sym")] 导出符号名（缺省 = 函数名）
        public readonly ?CondNode $cond = null,   // #if 块内声明的编译期条件（规范 18 章 §4）：假分支不注册
    ) {}
}
