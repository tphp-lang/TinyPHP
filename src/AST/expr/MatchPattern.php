<?php

declare(strict_types=1);

namespace Tphp\Ast\expr;

use Tphp\Ast\Expr;
use Tphp\Ast\Node;
use Tphp\Type\Type;

/**
 * match 分支模式（规范 09 章）。
 *
 * kind：
 *  - 'lit'   字面/常量模式（$lit 为字面量、常量名或枚举 case 引用）
 *  - 'range' 范围模式（low..high，含两端；反引号字符或整型）
 *  - 'class' 类名模式（对象使用模式，$class 为 FQ 类名）
 *  - 'else'  兜底分支（无数据）
 *
 * 裸 Ident 的「类名 vs 常量」歧义由 Checker 按名字解析结果把 'lit' 重分类为 'class'；
 * $type 由 Checker 回填（range 模式的提升整型），Gen 只消费。
 */
final class MatchPattern extends Node
{
    public int $type = Type::NONE;

    public function __construct(
        public string $kind,
        public ?Expr $lit = null,
        public ?Expr $low = null,
        public ?Expr $high = null,
        public ?string $class = null,
    ) {
        parent::__construct();
    }
}
