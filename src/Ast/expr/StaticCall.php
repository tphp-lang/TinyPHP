<?php

declare(strict_types=1);

namespace Tphp\Ast\expr;

use Tphp\Ast\Expr;

/**
 * 静态方法调用：ClassName::method(args) / self::method(args) / parent::method(args)。
 * self/parent 在 Checker 解析到具体类。
 */
final class StaticCall extends Expr
{
    /**
     * Json 内建库单态目标（Checker 回填）：decode 的目标类型 / encode 的实参类型。
     * 非 Json 调用恒为 null；Gen 据此发射 tphp_json_* 单态助手（架构行为，见 doc/ops/compiler.md）。
     */
    public ?int $jsonTarget = null;

    /** @param list<Expr> $args */
    public function __construct(
        public readonly string $class,
        public readonly string $method,
        public readonly array $args,
    ) {
        parent::__construct();
    }
}
