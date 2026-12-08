<?php

declare(strict_types=1);

namespace Tphp\Parser;

use Tphp\Ast\dir\CondNode;
use Tphp\Ast\Stmt;
use Tphp\Ast\expr\VarExpr;
use Tphp\Ast\stmt\BlockStmt;
use Tphp\Ast\stmt\BreakStmt;
use Tphp\Ast\stmt\CondStmt;
use Tphp\Ast\stmt\ContinueStmt;
use Tphp\Ast\stmt\ExprStmt;
use Tphp\Ast\stmt\ForStmt;
use Tphp\Ast\stmt\GotoStmt;
use Tphp\Ast\stmt\IfStmt;
use Tphp\Ast\stmt\LabelStmt;
use Tphp\Ast\stmt\LocalConstStmt;
use Tphp\Ast\stmt\LocalDecl;
use Tphp\Ast\stmt\ReturnStmt;
use Tphp\Token\TokenKind;

/** 语句解析：控制流 / 局部声明 / 表达式语句 / 标签与 goto。 */
trait ParserStmtTrait
{
    private function parseStmt(bool $allowBareTail = false): Stmt
    {
        $t = $this->peek();
        $kind = $t->kind;

        $stmt = match (true) {
            $kind === TokenKind::KwIf => $this->parseIf(),
            // $if 编译期条件语句（规范 18 章 §4）：目标平台/架构/C 编译器选择唯一活分支
            $kind === TokenKind::Var && $t->lit === '$if' => $this->parseCondStmt(),
            $kind === TokenKind::KwFor => $this->parseFor(),
            $kind === TokenKind::KwBreak => $this->parseBreakOrContinue(true),
            $kind === TokenKind::KwContinue => $this->parseBreakOrContinue(false),
            $kind === TokenKind::KwReturn => $this->parseReturn(),
            $kind === TokenKind::KwGoto => $this->parseGoto(),
            // match 语句（规范 09 章：结尾无分号，可选消费）
            $kind === TokenKind::KwMatch => $this->parseMatchStmt(),
            // 标签语句（规范 09 章）：loop: —— 标签名后必须跟冒号
            $kind === TokenKind::Ident && $this->peekKindAt(1) === TokenKind::Colon
                => $this->parseLabel(),
            $kind === TokenKind::KwConst => $this->parseLocalConst(),
            $kind === TokenKind::Lbrace => $this->parseBlockStmt(),
            $this->stmtStartsDecl() => $this->parseLocalDecl(),
            default => null,
        };
        if ($stmt === null) {
            // 表达式语句：expr ';'（fn 块体的末表达式可省分号，规范 04 章）
            $expr = $this->parseExpr();
            if ($this->is(TokenKind::DotDot)) {
                $this->errHere('range .. may only be used in for range loops and match range patterns (spec 16)');
                $this->next();
            }
            if (!($allowBareTail && $this->is(TokenKind::Rbrace))) {
                $this->expect(TokenKind::Semicolon, "';'");
            }
            $stmt = new ExprStmt($expr);
        }
        $stmt->pos ??= $t->pos;
        return $stmt;
    }

    private function parseIf(bool $elseif = false): Stmt
    {
        if (!$elseif) {
            $this->expect(TokenKind::KwIf, "'if'");
        } else {
            // elseif / else if（规范 09 章两种写法）统一脱糖为 else 中的嵌套 if
            if ($this->is(TokenKind::KwElseIf)) {
                $this->next();
            } else {
                $this->expect(TokenKind::KwElse, "'else'");
                $this->expect(TokenKind::KwIf, "'if'");
            }
        }
        $this->expect(TokenKind::Lparen, "'('");
        $cond = $this->parseExpr();
        $this->expect(TokenKind::Rparen, "')'");
        $then = $this->parseBracedBlock();

        $else = null;
        if ($this->is(TokenKind::KwElseIf)
            || ($this->is(TokenKind::KwElse) && $this->peekKindAt(1) === TokenKind::KwIf)) {
            $else = [$this->parseIf(true)]; // else-if 链
        } elseif ($this->match(TokenKind::KwElse)) {
            $else = $this->parseBracedBlock();
        }
        return new IfStmt($cond, $then, $else);
    }

    /** $if 编译期条件语句（规范 18 章 §4）：$if cond { } [$elseif cond { }] [$else { }]。 */
    private function parseCondStmt(): Stmt
    {
        $this->next(); // $if
        $branches = [['cond' => $this->parseCondTokens(), 'body' => $this->parseBracedBlock()]];
        while (true) {
            $t = $this->peek();
            if ($t->kind === TokenKind::Var && $t->lit === '$elseif') {
                $this->next();
                $branches[] = ['cond' => $this->parseCondTokens(), 'body' => $this->parseBracedBlock()];
                continue;
            }
            if ($t->kind === TokenKind::Var && $t->lit === '$else') {
                $this->next();
                $branches[] = ['cond' => null, 'body' => $this->parseBracedBlock()];
                break;
            }
            break;
        }
        return new CondStmt($branches);
    }

    /** $if 条件（与 #if 同语法，规范 18 章 §4）：NAME | !c | (c) | c && c | c || c。 */
    private function parseCondTokens(): CondNode
    {
        $parseOr = null;
        $parseAnd = null;
        $parseUnary = null;
        $parseOr = function () use (&$parseOr, &$parseAnd): CondNode {
            $left = $parseAnd();
            while ($this->is(TokenKind::OrOr)) {
                $this->next();
                $left = new CondNode('or', '', $left, $parseAnd());
            }
            return $left;
        };
        $parseAnd = function () use (&$parseAnd, &$parseUnary): CondNode {
            $left = $parseUnary();
            while ($this->is(TokenKind::AndAnd)) {
                $this->next();
                $left = new CondNode('and', '', $left, $parseUnary());
            }
            return $left;
        };
        $parseUnary = function () use (&$parseUnary): CondNode {
            $t = $this->peek();
            if ($t->kind === TokenKind::Not) {
                $this->next();
                return new CondNode('not', '', $parseUnary());
            }
            if ($t->kind === TokenKind::Lparen) {
                $this->next();
                $node = $parseOr();
                $this->expect(TokenKind::Rparen, "')'");
                return $node;
            }
            if ($t->kind === TokenKind::Ident && in_array($t->lit, CondNode::COND_NAMES, true)) {
                $this->next();
                return new CondNode('name', $t->lit);
            }
            $this->errHere('expected a $if condition name (windows/linux/darwin/x86_64/i386/arm64/tcc/gcc/clang)');
            $this->next();
            return new CondNode('name', 'linux'); // 容错占位
        };
        $node = $parseOr();
        if (!$this->is(TokenKind::Lbrace)) {
            $this->errHere("expected '{' after \$if condition");
        }
        return $node;
    }

    /** match 语句（规范 09 章）：分支分发，结尾分号可选。 */
    private function parseMatchStmt(): Stmt
    {
        $m = $this->parseMatch();
        $this->match(TokenKind::Semicolon);
        return new ExprStmt($m);
    }

    /**
     * for 六式（规范 09 章）：
     *   C 式三段 for (init; cond; post) / 条件式 for (cond) /
     *   数组迭代 for ($arr as [$k =>] $v) / 范围迭代 for (low..high as $i)。
     * for 表达式由 parsePrimary 包一层 ForExpr（值 = 末表达式）。
     */
    private function parseFor(): ForStmt
    {
        $this->expect(TokenKind::KwFor, "'for'");
        $this->expect(TokenKind::Lparen, "'('");

        // C 式三段：初始化段是类型化声明或推断声明（作用域限本次循环）
        if ($this->stmtStartsDecl()) {
            $init = $this->parseLocalDecl(false);
            [$cond, $post] = $this->parseForTail();
            return new ForStmt($init, $cond, $post, $this->parseBracedBlock());
        }
        if ($this->peekKind() === TokenKind::Var && $this->peekKindAt(1) === TokenKind::Eq) {
            // for ($i = 0; ...)：循环局部推断声明（规范 09 章 C 式三段）
            $name = substr($this->next()->lit, 1);
            $this->expect(TokenKind::Eq, "'='");
            $init = new LocalDecl(null, $name, $this->parseExpr());
            [$cond, $post] = $this->parseForTail();
            return new ForStmt($init, $cond, $post, $this->parseBracedBlock());
        }

        if ($this->is(TokenKind::Semicolon)) {
            // 空初始化段（for (; cond; post)）：规范 09 章未定义该形态 → 专门报错，按三段恢复解析
            $this->errHere('for loop initialization must be a declaration (spec 09 defines for ($i = 0; ...))');
            $this->next();
            [$cond, $post] = $this->parseForTail();
            return new ForStmt(null, $cond, $post, $this->parseBracedBlock());
        }

        $subject = $this->parseExpr();

        if ($this->is(TokenKind::KwAs)) {
            // 数组迭代：for ($arr as [$k =>] $v)
            $this->next();
            if ($this->match(TokenKind::Amp)) {
                $this->errHere('for loop variables do not support references (loop variables are copies; see spec 09 for modifying by index)');
                if (!$this->is(TokenKind::Var)) {
                    $this->next();
                }
            }
            $first = $this->expect(TokenKind::Var, 'loop variable')->lit;
            $valName = substr($first, 1);
            $keyName = null;
            if ($this->match(TokenKind::FatArrow)) {
                $keyName = $valName;
                $valName = substr($this->expect(TokenKind::Var, 'loop variable')->lit, 1);
            }
            $this->expect(TokenKind::Rparen, "')'");
            return new ForStmt(null, null, null, $this->parseBracedBlock(), $subject, $valName, $keyName);
        }

        if ($this->is(TokenKind::DotDot)) {
            // 范围迭代：for (0..4 as $i)，闭区间含 high（规范 09 章）
            $this->next();
            $high = $this->parseExpr();
            if (!$this->is(TokenKind::KwAs)) {
                $this->errHere('a range must be used with as (for (low..high as $i))');
            }
            $this->next();
            if ($this->match(TokenKind::FatArrow)) {
                $this->errHere('range loops do not support the $k => $v form (a range has no indices)');
                $this->next();
            }
            $valName = substr($this->expect(TokenKind::Var, 'loop variable')->lit, 1);
            $this->expect(TokenKind::Rparen, "')'");
            return new ForStmt(null, null, null, $this->parseBracedBlock(),
                new \Tphp\Ast\expr\BinaryExpr(TokenKind::DotDot, $subject, $high), $valName);
        }

        if ($this->is(TokenKind::Semicolon)) {
            [$cond, $post] = $this->parseForTail();
            return new ForStmt(new ExprStmt($subject), $cond, $post, $this->parseBracedBlock());
        }
        if ($this->is(TokenKind::Rparen)) {
            // 条件式：for (true) { ... }
            $this->next();
            return new ForStmt(null, $subject, null, $this->parseBracedBlock());
        }
        $this->errHere("expected 'as', ';' or ')'");
        $this->next();
        return new ForStmt(null, null, null, $this->parseBracedBlock());
    }

    /** C 式三段的后两段：init 后的 `; cond ; post )`。 @return array{?Expr, ?Expr} */
    private function parseForTail(): array
    {
        $this->expect(TokenKind::Semicolon, "';'");
        $cond = $this->is(TokenKind::Semicolon) ? null : $this->parseExpr();
        $this->expect(TokenKind::Semicolon, "';'");
        $post = $this->is(TokenKind::Rparen) ? null : $this->parseExpr();
        $this->expect(TokenKind::Rparen, "')'");
        return [$cond, $post];
    }

    /** goto 语句（规范 09 章）：goto loop; */
    private function parseGoto(): Stmt
    {
        $this->expect(TokenKind::KwGoto, "'goto'");
        $name = $this->expect(TokenKind::Ident, 'label name')->lit;
        $this->expect(TokenKind::Semicolon, "';'");
        return new GotoStmt($name);
    }

    /** 标签语句（规范 09 章）：loop: */
    private function parseLabel(): Stmt
    {
        $name = $this->expect(TokenKind::Ident, 'label name')->lit;
        $this->expect(TokenKind::Colon, "':'");
        return new LabelStmt($name);
    }

    /** case 体内的语句，直到下一个 case / default / 右花括号。 */
    private function parseCaseBody(): array
    {
        $stmts = [];
        while (!$this->is(TokenKind::KwCase) && !$this->is(TokenKind::KwDefault)
            && !$this->is(TokenKind::Rbrace) && !$this->is(TokenKind::Eof)) {
            $stmts[] = $this->parseStmt();
        }
        return $stmts;
    }

    private function parseBreakOrContinue(bool $isBreak): Stmt
    {
        $this->next();
        $this->expect(TokenKind::Semicolon, "';'");
        return $isBreak ? new BreakStmt() : new ContinueStmt();
    }

    private function parseReturn(): Stmt
    {
        $this->expect(TokenKind::KwReturn, "'return'");
        $expr = null;
        if (!$this->is(TokenKind::Semicolon)) {
            $expr = $this->parseExpr();
        }
        $this->expect(TokenKind::Semicolon, "';'");
        return new ReturnStmt($expr);
    }

    private function parseBlockStmt(): Stmt
    {
        $this->expect(TokenKind::Lbrace, "'{'");
        $stmts = [];
        while (!$this->is(TokenKind::Rbrace) && !$this->is(TokenKind::Eof)) {
            $stmts[] = $this->parseStmt();
        }
        $this->expect(TokenKind::Rbrace, "'}'");
        return new BlockStmt($stmts);
    }

    /**
     * 局部变量声明（规范 03 章）：[var] $name [: Type] (= expr)? ';'。
     * for 循环初始化段用 $consumeSemi=false。
     */
    private function parseLocalDecl(bool $consumeSemi = true): Stmt
    {
        $hasVar = $this->match(TokenKind::KwVar);
        $nameTok = $this->expect(TokenKind::Var, 'variable name');
        $name = substr($nameTok->lit, 1);
        $typeRef = null;
        if ($this->match(TokenKind::Colon)) {
            $typeRef = $this->parseTypeRef();
        }
        $init = null;
        if ($this->match(TokenKind::Eq)) {
            $init = $this->parseExpr();
            $this->rejectDanglingRange();
        }        if ($consumeSemi) {
            $this->expect(TokenKind::Semicolon, "';'");
        }
        $decl = new LocalDecl($typeRef, $name, $init);
        $decl->pos = $nameTok->pos;
        return $decl;
    }

    /**
     * 语句是否为局部变量声明（规范 03 章后置类型格式）。
     * `$name:Type ...` / `var $name ...` 是声明；`$name = ...`（推断声明）与
     * `$name[i] = ...` 走表达式语句路径。
     */
    private function stmtStartsDecl(): bool
    {
        $kind = $this->peekKind();
        if ($kind === TokenKind::KwVar) {
            return true;
        }
        return $kind === TokenKind::Var && $this->peekKindAt(1) === TokenKind::Colon;
    }

    /** 函数内常量（规范 07 章）：const NAME [: Type] = 字面量; */
    private function parseLocalConst(): Stmt
    {
        $this->expect(TokenKind::KwConst, "'const'");
        $name = $this->expect(TokenKind::Ident, 'constant name')->lit;
        $typeRef = $this->match(TokenKind::Colon) ? $this->parseTypeRef() : null;
        $this->expect(TokenKind::Eq, "'='");
        $value = $this->parseUnary(); // 字面量 + 一元（Checker 校验）
        $this->expect(TokenKind::Semicolon, "';'");
        return new LocalConstStmt($name, $typeRef, $value);
    }

    /** @return list<object> */
    private function parseBracedBlock(bool $allowBareTail = false): array
    {
        $this->expect(TokenKind::Lbrace, "'{'");
        $stmts = [];
        while (!$this->is(TokenKind::Rbrace) && !$this->is(TokenKind::Eof)) {
            $stmts[] = $this->parseStmt($allowBareTail);
        }
        $this->expect(TokenKind::Rbrace, "'}'");
        return $stmts;
    }
}
