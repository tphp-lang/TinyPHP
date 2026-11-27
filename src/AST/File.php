<?php

declare(strict_types=1);

namespace Tphp\Ast;

/**
 * 单个源文件的解析结果：命名空间 + 顶层声明列表。
 */
final class File extends Node
{
    /**
     * @param list<FunctionDecl|ClassDecl|InterfaceDecl|ConstDecl> $decls
     */
    public function __construct(
        public readonly string $path,
        public readonly array $decls,
        public readonly string $namespace = '',
    ) {
        parent::__construct();
    }
}
