<?php

declare(strict_types=1);

namespace Tphp\Table;

use Tphp\Ast\Expr;
use Tphp\Token\Pos;

/** 函数参数符号。default 必须是标量字面量（Checker 校验）。 */
final class ParamSymbol
{
    /** 被 use (&$var) 引用捕获：入口落地为堆盒子（Checker 预扫描回填） */
    public bool $boxed = false;

    /** 引用参数（规范 16 章）：C 侧为指针，读写经 (*name) 解引用，入口/出口不做 RC 增减 */
    public bool $byRef = false;

    /** ... 可变参数（规范 04 章）：函数体内类型为 elem 的 T[] */
    public bool $isVariadic = false;

    /** 可变参数元素类型码 */
    public int $variadicElem = 0;

    public function __construct(
        public int $type = 0,
        public readonly string $name = '',
        public bool $hasDefault = false,
        public ?Expr $default = null,
        public readonly ?Pos $pos = null,
    ) {}
}
