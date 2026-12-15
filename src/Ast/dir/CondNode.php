<?php

declare(strict_types=1);

namespace Tphp\Ast\dir;

use Tphp\Ast\Node;

/**
 * #if 编译期条件（规范 18 章 §4）：平台/架构/C 编译器名字 + ! && || 与括号。
 * 求值目标 = -os/-arch/--cc（缺省本机探测 + tcc），假分支整块跳过。
 */
final class CondNode extends Node
{
    /** 条件名白名单（规范 18 章 §4）：平台 / 架构 / C 编译器。 */
    public const COND_NAMES = ['windows', 'linux', 'darwin', 'freestanding', 'x86_64', 'i386', 'arm64', 'tcc', 'gcc', 'clang'];

    public function __construct(
        public readonly string $op,            // 'name' | 'not' | 'and' | 'or'
        public readonly string $name = '',     // op=name：白名单名（COND_NAMES）
        public readonly ?self $l = null,
        public readonly ?self $r = null,
    ) {}

    /** 编译期求值（#if 指令块与条件 extern 声明共用；假分支整块跳过）。 */
    public static function eval(self $node, string $os, string $arch, string $cc): bool
    {
        return match ($node->op) {
            'name' => in_array($node->name, [$os, $arch, $cc], true),
            'not' => !self::eval($node->l ?? new self('name', 'linux'), $os, $arch, $cc),
            'and' => self::eval($node->l ?? new self('name', 'linux'), $os, $arch, $cc)
                && self::eval($node->r ?? new self('name', 'linux'), $os, $arch, $cc),
            'or' => self::eval($node->l ?? new self('name', 'linux'), $os, $arch, $cc)
                || self::eval($node->r ?? new self('name', 'linux'), $os, $arch, $cc),
            default => false,
        };
    }
}
