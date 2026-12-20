<?php

declare(strict_types=1);

namespace Tphp\Ast;

use Tphp\Ast\decl\ClassDecl;
use Tphp\Ast\decl\ConstDecl;
use Tphp\Ast\decl\EnumDecl;
use Tphp\Ast\decl\FunctionDecl;
use Tphp\Ast\decl\InterfaceDecl;
use Tphp\Ast\dir\Directive;

/**
 * 单个源文件的解析结果：命名空间 + 顶层声明列表 + C 互操作指令列表。
 */
final class File extends Node
{
    /**
     * @param list<FunctionDecl|ClassDecl|InterfaceDecl|EnumDecl|ConstDecl> $decls
     * @param list<Directive> $directives #include/#flag/#pkgconfig（含 #if 条件，规范 18 章）
     * @param list<string> $useFq 本文件 use 导入的全限定名（安装库自动加载的触发依据，见 doc/ops/compiler.md）
     */
    public function __construct(
        public readonly string $path,
        public readonly array $decls,
        public readonly string $namespace = '',
        public readonly array $directives = [],
        public readonly array $useFq = [],
    ) {
        parent::__construct();
    }
}
