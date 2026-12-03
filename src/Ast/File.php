<?php

declare(strict_types=1);

namespace Tphp\Ast;

use Tphp\Ast\dir\Directive;

/**
 * 单个源文件的解析结果：命名空间 + 顶层声明列表 + C 互操作指令列表。
 */
final class File extends Node
{
    /**
     * @param list<FunctionDecl|ClassDecl|InterfaceDecl|ConstDecl> $decls
     * @param list<Directive> $directives #include/#flag/#pkgconfig（含 #if 条件，规范 18 章）
     */
    public function __construct(
        public readonly string $path,
        public readonly array $decls,
        public readonly string $namespace = '',
        public readonly array $directives = [],
    ) {
        parent::__construct();
    }
}
