<?php

declare(strict_types=1);

namespace Tphp\Ast\expr;

use Tphp\Ast\Expr;

/** 整数字面量。$text 是可直接进入 C 的字面文本（0x 保持原样，0b/0o 已转十进制）。 */
final class IntLit extends Expr
{
    public function __construct(
        public readonly string $text,
        public readonly int $value,
    ) {
        parent::__construct();
    }

    /**
     * 十进制数字串精确比较：$a 是否严格大于 $b。
     * PHP int 只有 63 位精度，超出 i64max 的字面量（u64 段）无法用 int 比较，
     * 必须 数字串比较（u64 上限 18446744073709551615 共 20 位）。
     * 两侧应为无符号十进制数字串（调用方负责 ltrim 前导零）。
     */
    public static function decGt(string $a, string $b): bool
    {
        $a = ltrim($a, '0');
        $b = ltrim($b, '0');
        $la = strlen($a);
        $lb = strlen($b);
        if ($la !== $lb) {
            return $la > $lb;
        }
        return $a > $b;
    }
}
