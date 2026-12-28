<?php

declare(strict_types=1);

namespace Tphp\Ast\expr;

use Tphp\Ast\Expr;

/**
 * 具名函数调用（含内置 len/dump）。
 * isCtorCall：Point(...) ≡ new Point(...)（规范 17 章，Checker 回填 class 名）。
 */
final class CallExpr extends Expr
{
    /** 构造调用形式（Checker 回填目标类名到 $class） */
    public bool $isCtorCall = false;

    public ?string $class = null;

    /** error() 调用（永不返回，Checker 标记；Gen 据此生成 raise/panic） */
    public bool $never = false;

    /** cfun+ctx 自动配对（spec 18 §3 方向 A'）：末位 voidptr ctx 形参无实参，
     *  Gen 在调用点把闭包装箱（或零捕获填 NULL）自动补上（Checker 标记） */
    public bool $autoCtxArg = false;

    /** @param list<Expr> $args */
    public function __construct(
        public string $name,
        public readonly array $args,
    ) {
        parent::__construct();
    }
}
