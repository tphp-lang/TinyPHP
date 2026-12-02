<?php

declare(strict_types=1);

namespace Tphp\Ast\expr;

use Tphp\Ast\Expr;

/**
 * 反引号字符字面量（规范 09 章）：`0`、`a` —— 值为字符码（int）。
 * 仅允许出现在 match 范围模式中（Checker 上下文校验）。
 */
final class CharLit extends Expr
{
    public function __construct(public readonly int $code)
    {
        parent::__construct();
    }
}
