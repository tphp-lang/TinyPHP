<?php

declare(strict_types=1);

namespace Tphp\Table;

use Tphp\Ast\Expr;
use Tphp\Token\Pos;

/**
 * 常量符号（与旧版机制一致）：
 * 顶层常量 / 类常量 / 函数内常量共用；类常量带 vis 与 owner。
 * C 生成：#define TPHP_CONST_<UPPER>（顶层）、#define TPHP_CONST_<CLASS>_<UPPER>（类）。
 */
final class ConstSymbol
{
    public function __construct(
        public readonly string $name,
        public int $type = 0,
        public readonly ?Expr $value = null,
        public string $vis = 'public',
        public ?ClassSymbol $owner = null,
        public readonly ?Pos $pos = null,
        /** TPHP_VENDOR 家族标记（规范 07 章）：非 null = 引用点包根常量——
         *  '' = 应用根（基准常量），'vendor/<name>' = 包相对段。Gen 据此生成
         *  tphp_vendor_dir 运行期包装（每包一值，与全程序单值常量不同）。 */
        public readonly ?string $vendorRel = null,
    ) {}
}
