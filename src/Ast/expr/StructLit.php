<?php

declare(strict_types=1);

namespace Tphp\Ast\expr;

use Tphp\Ast\Expr;

/**
 * struct 字面量（规范 17 章）：Point{x: 1.0, y: 2.0}（按名）/ Point{1.0, 2.0}（位置形式）。
 * fields 为 name→value；位置形式 name 为 null（按字段声明顺序）。
 */
final class StructLit extends Expr
{
    /** @param list<array{name: ?string, value: Expr}> $fields */
    public function __construct(
        public readonly string $class,
        public readonly array $fields,
    ) {
        parent::__construct();
    }
}
