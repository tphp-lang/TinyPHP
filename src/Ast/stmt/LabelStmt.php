<?php

declare(strict_types=1);

namespace Tphp\Ast\stmt;

use Tphp\Ast\Stmt;

/** 标签语句（规范 09 章）：loop: —— goto 的跳转目标，函数内唯一。 */
final class LabelStmt extends Stmt
{
    public function __construct(public readonly string $name)
    {
        parent::__construct();
    }
}
