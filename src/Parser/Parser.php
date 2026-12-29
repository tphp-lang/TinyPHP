<?php

declare(strict_types=1);

namespace Tphp\Parser;

use Tphp\Ast\Expr;
use Tphp\Ast\File;
use Tphp\Ast\Node;
use Tphp\Errors\Errors;
use Tphp\Scanner\Scanner;
use Tphp\Table\Builtins;
use Tphp\Token\Pos;
use Tphp\Token\Token;
use Tphp\Token\TokenKind;

/**
 * 递归下降语法分析：Token 流 → AST。
 *
 * 主类只持 Token 流与导航辅助；表达式 / 语句 / 声明三个语法域
 * 分别在 trait 中实现（按域拆分）。
 */
final class Parser
{
    use ParserExprTrait;
    use ParserStmtTrait;
    use ParserDeclTrait;

    private string $file = '';

    /** @var list<Token> */
    private array $toks = [];

    private int $i = 0;

    /** 当前文件的命名空间（'' = 全局）。 */
    private string $fileNs = '';

    /** @var array<string, string> use 导入表：短名 → FQ（类/接口） */
    private array $classImports = [];

    /** @var array<string, string> use function 导入表 */
    private array $functionImports = [];

    /** @var array<string, string> use const 导入表 */
    private array $constImports = [];

    /** 旧式 type-first 声明迁移警告每文件最多报一次（防刷屏） */
    private bool $legacySyntaxWarned = false;

    public function __construct(private readonly Errors $errors) {}

    public function parseFile(string $path, string $src): File
    {
        $this->file = $path;
        $this->toks = (new Scanner($path, $src, $this->errors))->scan();
        $this->i = 0;
        $this->fileNs = '';
        $this->classImports = [];
        $this->functionImports = [];
        $this->constImports = [];
        $this->legacySyntaxWarned = false;
        $this->dirs = [];
        $this->dirStack = [];

        // namespace 必须是文件第一条声明（语句式，每文件最多一个）
        $namespace = '';
        if ($this->is(TokenKind::KwNamespace)) {
            $this->next();
            $namespace = $this->parseQualifiedName();
            $this->expect(TokenKind::Semicolon, "';'");
            $this->fileNs = $namespace;
        }

        $decls = $this->parseTopLevel();
        $useFq = array_values(array_merge(
            $this->classImports,
            $this->functionImports,
            $this->constImports,
        ));
        $file = new File($path, $decls, $namespace, $this->dirs, $useFq);
        return $file;
    }

    // ---------------------------------------------------- 名字解析（Parser 阶段 FQ 化）

    /** 类/接口名：use 表 → 当前 ns 前缀（不回退全局，PHP 语义）。 */
    public function resolveClassName(string $name): string
    {
        if (str_contains($name, '\\')) {
            return $name; // 已是 FQ
        }
        if (isset($this->classImports[$name])) {
            return $this->classImports[$name];
        }
        return $this->fileNs !== '' ? $this->fileNs . '\\' . $name : $name;
    }

    /** 函数名：内置豁免 → C_ 互操作前缀豁免（规范 18 章，不加 ns 前缀）→ use function 表 → use 类表（裸构造 Point(...) ≡ new，规范 17）→ 当前 ns 前缀。 */
    public function resolveFunctionName(string $name): string
    {
        if (in_array($name, Builtins::FUNCTIONS, true)
            || str_starts_with($name, 'C_')
            || str_contains($name, '\\')) {
            return $name;
        }
        if (isset($this->functionImports[$name])) {
            return $this->functionImports[$name];
        }
        if (isset($this->classImports[$name])) {
            return $this->classImports[$name]; // use 类导入的别名：裸构造调用按类解析
        }
        return $this->fileNs !== '' ? $this->fileNs . '\\' . $name : $name;
    }

    /** 常量名：use const 表 → use 类表（Point{...} struct 字面量按类解析，规范 17）→ 当前 ns 前缀。 */
    public function resolveConstName(string $name): string
    {
        if (str_contains($name, '\\')) {
            return $name;
        }
        if (isset($this->constImports[$name])) {
            return $this->constImports[$name];
        }
        if (isset($this->classImports[$name])) {
            return $this->classImports[$name]; // use 类导入的别名：Point{x...} 字面量按类解析
        }
        return $this->fileNs !== '' ? $this->fileNs . '\\' . $name : $name;
    }

    /** 限定名：[\] IDENT (\ IDENT)*，规范化去掉前导反斜杠。
     *  $stopBeforeGroup=true 时遇到 "\ {" 停止（use 分组导入的前缀）。 */
    public function parseQualifiedName(bool $stopBeforeGroup = false): string
    {
        $leading = $this->match(TokenKind::Backslash);
        $parts = [$this->expect(TokenKind::Ident, 'name')->lit];
        while ($this->is(TokenKind::Backslash)
            && !($stopBeforeGroup && $this->peekKindAt(1) === TokenKind::Lbrace)) {
            $this->next();
            $parts[] = $this->expect(TokenKind::Ident, 'name')->lit;
        }
        $name = implode('\\', $parts);
        return $leading ? ltrim($name, '\\') : $name;
    }

    // ------------------------------------------------------------------ 导航

    public function peek(): Token
    {
        return $this->toks[$this->i];
    }

    public function peekKind(): TokenKind
    {
        return $this->toks[$this->i]->kind;
    }

    public function peekKindAt(int $offset): TokenKind
    {
        $j = min($this->i + $offset, count($this->toks) - 1);
        return $this->toks[$j]->kind;
    }

    public function next(): Token
    {
        $t = $this->toks[$this->i];
        if ($t->kind !== TokenKind::Eof) {
            $this->i++;
        }
        return $t;
    }

    public function is(TokenKind $kind): bool
    {
        return $this->peekKind() === $kind;
    }

    public function match(TokenKind $kind): bool
    {
        if ($this->is($kind)) {
            $this->next();
            return true;
        }
        return false;
    }

    public function expect(TokenKind $kind, string $what): Token
    {
        if ($this->is($kind)) {
            return $this->next();
        }
        // 悬空的 `..`（表达式后的下一 token）：给出区间运算符的专门提示而非通用「期望 X」
        if ($this->is(TokenKind::DotDot)) {
            $this->errHere('range .. may only be used in for range loops and match range patterns (spec 16)');
            return $this->peek();
        }
        $found = $this->peek()->lit !== '' ? "'{$this->peek()->lit}'" : $this->peekKind()->name;
        $this->errHere("expected {$what}, got {$found}");
        return $this->peek();
    }

    public function errHere(string $msg): void
    {
        $this->errors->add($msg, $this->peek()->pos);
    }

    /** 旧式 type-first 声明兼容期警告（每文件一条，提示迁移到 name-first 形式）。 */
    private function warnLegacySyntax(string $what): void
    {
        if ($this->legacySyntaxWarned) {
            return;
        }
        $this->legacySyntaxWarned = true;
        $this->errors->warn(
            "deprecated type-first {$what} syntax (write name-first: param/property '\$name: type', "
                . "constant '[const] NAME: type'); run the syntax migration before removing legacy syntax",
            $this->peek()->pos,
        );
    }

    /**
     * @template T of Node
     * @param T $node
     * @return T
     */
    public function at($node, Pos $pos)
    {
        $node->pos ??= $pos;
        return $node;
    }

    /** 在字符串插值 `{$expr}` 中解析子表达式。 */
    public function parseSubExpr(string $inner, Pos $pos): Expr
    {
        $tokens = (new Scanner($this->file, $inner, $this->errors))->scan();
        [$savedToks, $savedI] = [$this->toks, $this->i];
        $this->toks = $tokens;
        $this->i = 0;
        $expr = $this->parseExpr();
        if (!$this->is(TokenKind::Eof)) {
            $this->errHere('extra content in interpolation {}');
        }
        $this->toks = $savedToks;
        $this->i = $savedI;
        return $expr;
    }

    public function isIdentStart(string $c): bool
    {
        return $c === '_' || ctype_alpha($c);
    }

    public function isIdentChar(string $c): bool
    {
        return $c === '_' || ctype_alnum($c);
    }
}
