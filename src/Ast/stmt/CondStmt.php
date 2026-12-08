<?php

declare(strict_types=1);

namespace Tphp\Ast\stmt;

use Tphp\Ast\Stmt;
use Tphp\Ast\dir\CondNode;

/**
 * $if 编译期条件语句（规范 18 章 §4）：按目标平台/架构/C 编译器选择唯一活分支。
 * 死分支完全不生成、不校验（平台专有 extern 只出现在自己的分支里）。
 */
final class CondStmt extends Stmt
{
    /**
     * @param list<array{cond: ?CondNode, body: list<Stmt>}> $branches
     *     cond 为 null 的分支 = $else（此前全部为假时生效）。
     */
    public function __construct(public readonly array $branches)
    {
        parent::__construct();
    }

    /** 求值取唯一活分支；全部为假且无 $else 时返回 null（该语句零生成）。 */
    public function activeBranch(string $os, string $arch, string $cc): ?array
    {
        foreach ($this->branches as $b) {
            if ($b['cond'] === null || CondNode::eval($b['cond'], $os, $arch, $cc)) {
                return $b;
            }
        }
        return null;
    }
}
