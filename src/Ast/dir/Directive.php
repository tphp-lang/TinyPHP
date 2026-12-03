<?php

declare(strict_types=1);

namespace Tphp\Ast\dir;

use Tphp\Ast\Node;

/**
 * C 互操作预处理指令（规范 18 章）：#include / #flag / #pkgconfig。
 * 仅文件顶层；所属 #if 分支条件折叠进 cond（null = 无条件）。
 */
final class Directive extends Node
{
    public function __construct(
        public readonly string $kind,          // 'include' | 'flag' | 'pkgconfig'
        public readonly string $text,          // 参数原文（include 为 <x.h> / "x.h" 全文）
        public readonly ?CondNode $cond = null,
    ) {}
}
