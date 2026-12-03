<?php

declare(strict_types=1);

namespace Tphp\Ast\dir;

use Tphp\Ast\Node;

/**
 * #if 编译期条件（规范 18 章）：平台/架构名字 + ! && || 与括号。
 * 求值在 Builder（目标 = -os/-arch，缺省本机探测），假分支整块跳过。
 */
final class CondNode extends Node
{
    public function __construct(
        public readonly string $op,            // 'name' | 'not' | 'and' | 'or'
        public readonly string $name = '',     // op=name：windows/linux/darwin/x86_64/i386/arm64
        public readonly ?self $l = null,
        public readonly ?self $r = null,
    ) {}
}
