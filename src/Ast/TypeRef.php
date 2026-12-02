<?php

declare(strict_types=1);

namespace Tphp\Ast;

use Tphp\Token\Pos;

/**
 * 语法层类型引用：'int' / 'T[]'（name='array' + elem） / '?T' / '!T'（仅返回位置） /
 * 'fn(T): R'（name='fn' + fnParams/fnRet） / 类名。
 * Parser 只记录名字结构，解析成 Type 编码由 Checker 完成。
 */
final class TypeRef extends Node
{
    public function __construct(
        public readonly string $name,
        public readonly ?self $elem = null,          // T[] 的元素类型（name='array' 时）
        public readonly bool $nullable = false,      // ?T 前缀
        public readonly bool $mayPanic = false,      // !T / : ! 简写（仅返回类型位置）
        /** @var list<self>|null fn(T, U): R 的参数类型 */
        public readonly ?array $fnParams = null,
        public readonly ?self $fnRet = null,         // fn(T): R 的返回类型
    ) {
        $this->pos = null;
    }

    public function withPos(Pos $pos): self
    {
        $this->pos = $pos;
        $this->elem?->withPos($pos);
        $this->fnRet?->withPos($pos);
        foreach ($this->fnParams ?? [] as $p) {
            $p->withPos($pos);
        }
        return $this;
    }
}
