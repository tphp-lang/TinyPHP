<?php

declare(strict_types=1);

namespace Tphp\Ast\decl;

use Tphp\Ast\Node;

/**
 * 接口（规范 13 章）：方法签名 + 可选常量（`public NAME = 值`，实现类可覆盖）
 * + 可选属性契约（`$prop: type [= 默认]`（var 可省），不占存储，实现类提供）。
 */
final class InterfaceDecl extends Node
{
    /**
     * @param list<string> $extends
     * @param list<InterfaceMethod> $methods
     * @param list<ClassConstDecl> $consts
     * @param list<ClassProp> $props 属性契约
     */
    public function __construct(
        public readonly string $name,
        public readonly array $extends,
        public readonly array $methods,
        public readonly array $consts = [],
        public readonly array $props = [],
    ) {
        parent::__construct();
    }
}
