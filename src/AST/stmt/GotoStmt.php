<?php

declare(strict_types=1);

namespace Tphp\Ast\stmt;

use Tphp\Ast\Stmt;

/** goto 语句（规范 09 章）：goto loop; —— 只能跳转到同函数内的标签。 */
final class GotoStmt extends Stmt
{
    public function __construct(public readonly string $name)
    {
        parent::__construct();
    }
}
