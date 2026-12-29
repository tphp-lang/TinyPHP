<?php

declare(strict_types=1);

namespace Tphp\Parser;

use Tphp\Ast\Stmt;
use Tphp\Ast\TypeRef;
use Tphp\Ast\decl\ClassConstDecl;
use Tphp\Ast\decl\ClassDecl;
use Tphp\Ast\decl\ClassMethod;
use Tphp\Ast\decl\ClassProp;
use Tphp\Ast\decl\ConstDecl;
use Tphp\Ast\decl\EnumDecl;
use Tphp\Ast\decl\FunctionDecl;
use Tphp\Ast\decl\InterfaceDecl;
use Tphp\Ast\decl\InterfaceMethod;
use Tphp\Ast\decl\Param;
use Tphp\Ast\dir\CondNode;
use Tphp\Ast\dir\Directive;
use Tphp\Ast\expr\AssignExpr;
use Tphp\Ast\expr\IndexExpr;
use Tphp\Ast\expr\NewExpr;
use Tphp\Ast\expr\PropFetch;
use Tphp\Ast\expr\UnaryExpr;
use Tphp\Ast\expr\ThisExpr;
use Tphp\Ast\expr\VarExpr;
use Tphp\Ast\stmt\ExprStmt;
use Tphp\Token\Pos;
use Tphp\Token\Token;
use Tphp\Token\TokenKind;

/** 顶层声明解析：函数与类。 */
trait ParserDeclTrait
{
    /** @return list<FunctionDecl|ClassDecl|ConstDecl> */
    private function parseTopLevel(): array
    {
        $decls = [];
        $declared = false; // use 必须出现在全部声明之前
        while (!$this->is(TokenKind::Eof)) {
            if ($this->match(TokenKind::KwUse)) {
                if ($declared) {
                    $this->errHere('use must appear before all class/function/constant declarations');
                }
                $this->parseUseDecl();
                continue;
            }
            if ($this->match(TokenKind::KwFunction)) {
                $declared = true;
                $decls[] = $this->parseFunctionRest();
                continue;
            }
            // C 互操作（规范 18 章）：预处理指令 / #[export] 注解 / extern fn
            if ($this->is(TokenKind::DirLine)) {
                $this->parseDirective();
                // #if 块内解析出的条件版 extern fn 归位为顶层声明
                foreach ($this->condDecls as $cd) {
                    $declared = true;
                    $decls[] = $cd;
                }
                $this->condDecls = [];
                continue;
            }
            if ($this->is(TokenKind::DirAttr)) {
                $declared = true;
                $decls[] = $this->parseDirAttr();
                continue;
            }
            if ($this->is(TokenKind::KwExtern)) {
                $declared = true;
                $decls[] = $this->parseExternFn();
                continue;
            }
            if ($this->match(TokenKind::KwEnum)) {
                $declared = true;
                $decls[] = $this->parseEnumDecl();
                continue;
            }
            if ($this->match(TokenKind::KwClass)) {
                $declared = true;
                $decls[] = $this->parseClassRest();
                continue;
            }
            if ($this->match(TokenKind::KwStruct)) {
                $declared = true;
                $decls[] = $this->parseClassRest(isStruct: true);
                continue;
            }
            if ($this->match(TokenKind::KwConst)) {
                $declared = true;
                $decls[] = $this->parseConstRest();
                continue;
            }
            if ($this->match(TokenKind::KwInterface)) {
                $declared = true;
                $decls[] = $this->parseInterfaceRest();
                continue;
            }
            if ($this->is(TokenKind::KwNamespace)) {
                $this->errHere('namespace must be the first declaration in the file, and only one is allowed per file');
                $this->next();
                continue;
            }
            // const 关键字可省略（规范 07 章）：大写名字开头、后跟 : 类型 或 = 值
            if ($this->is(TokenKind::Ident)
                && ($this->peekKindAt(1) === TokenKind::Eq || $this->peekKindAt(1) === TokenKind::Colon)) {
                $declared = true;
                $decls[] = $this->parseConstRest();
                continue;
            }
            $this->errHere('only namespace / use / function / class / struct / interface / enum / const declarations are allowed at the top level');
            $this->next();
        }
        return $decls;
    }

    /**
     * 枚举类：enum Name [: int|string] [implements A, B] { case X [= lit]; ... 方法/常量 }。
     * case = 单例对象（无自动赋值；backed 值必须显式且唯一）。
     */
    private function parseEnumDecl(): EnumDecl
    {
        $nameTok = $this->peek(); // 枚举名（'enum' 已由 parseTopLevel 消费）
        $name = $this->expect(TokenKind::Ident, 'enum name')->lit;

        $backing = null;
        if ($this->match(TokenKind::Colon)) {
            $backing = $this->parseTypeRef();
        }

        $implements = [];
        if ($this->match(TokenKind::KwImplements)) {
            do {
                $implements[] = $this->resolveClassName($this->parseQualifiedName());
            } while ($this->match(TokenKind::Comma));
        }
        $this->expect(TokenKind::Lbrace, "'{'");

        $cases = [];
        $methods = [];
        $consts = [];
        $seenCase = false;
        while (!$this->is(TokenKind::Rbrace) && !$this->is(TokenKind::Eof)) {
            // case X [= literal];
            if ($this->match(TokenKind::KwCase)) {
                $seenCase = true;
                $cTok = $this->expect(TokenKind::Ident, 'case name');
                $value = null;
                if ($this->match(TokenKind::Eq)) {
                    $value = $this->parseUnary(); // 整数/字符串字面量（Checker 校验类型）
                }
                $this->expect(TokenKind::Semicolon, "';'");
                $cases[] = ['name' => $cTok->lit, 'value' => $value, 'pos' => $cTok->pos];
                continue;
            }
            if (!$seenCase && $this->is(TokenKind::KwPublic)) {
                $this->errHere('cases must appear first in the enum body (PHP semantics)');
                $this->next();
                continue;
            }
            // 方法 / 常量：复用类成员解析
            $vis = 'public';
            if ($this->match(TokenKind::KwPublic)) {
                $vis = 'public';
            } elseif ($this->match(TokenKind::KwPrivate) || $this->match(TokenKind::KwProtected)) {
                $this->errHere('enum members must be public');
            }
            $isStatic = $this->match(TokenKind::KwStatic);

            // 枚举常量（规范 11 章：与类常量同为 [const] NAME[:type] [= value];）
            if ($this->is(TokenKind::KwConst)) {
                $cc = $this->parseConstKeywordEntry($vis);
                if ($cc !== null) {
                    $consts[] = $cc;
                }
                continue;
            }
            if ($this->is(TokenKind::Ident)
                && in_array($this->peekKindAt(1), [TokenKind::Colon, TokenKind::Eq, TokenKind::Semicolon], true)) {
                $consts[] = $this->parseNewClassConst($vis);
                continue;
            }
            if ($this->peekKind()->isTypeStart() || $this->is(TokenKind::Question)) {
                $this->warnLegacySyntax('member');
                $typeRef = $this->parseTypeRef();
                $this->match(TokenKind::KwConst);
                if ($this->is(TokenKind::Ident)) {
                    $consts[] = $this->parseClassConstRest($vis, $typeRef);
                    continue;
                }
                $this->errHere('expected constant name');
                $this->recoverMember();
                continue;
            }
            if ($this->is(TokenKind::Var) || $this->is(TokenKind::KwVar)) {
                $this->errHere('enum cannot have properties (spec 11)');
                $this->recoverMember();
                continue;
            }
            $this->expect(TokenKind::KwFunction, "'function' or 'case'");
            $mnameTok = $this->expect(TokenKind::Ident, 'method name');
            $params = $this->parseParamList();
            $ret = $this->match(TokenKind::Colon) ? $this->parseReturnType() : null;
            $body = $this->parseBracedBlock();
            $method = new ClassMethod($vis, $isStatic, $mnameTok->lit, $params, $ret, $body);
            $method->pos = $mnameTok->pos;
            $methods[] = $method;
        }
        $this->expect(TokenKind::Rbrace, "'}'");
        $decl = new EnumDecl($name, $backing, $cases, $methods, $consts, $implements);
        $decl->pos = $nameTok->pos;
        return $decl;
    }

    /**
     * use 导入（每文件独立，PHP 全形式）：
     * use A\B; / use A\B as C; / use function A\f as g; / use const A\K;
     * use A\{B, C as D, function f, const K}; / use function A\{f1, f2 as g};
     */
    private function parseUseDecl(): void
    {
        $kind = 'class'; // class | function | const
        if ($this->match(TokenKind::KwFunction)) {
            $kind = 'function';
        } elseif ($this->match(TokenKind::KwConst)) {
            $kind = 'const';
        }

        // use 前缀：遇到 "\ {" 停止（分组导入），保留反斜杠给下方判断
        $prefix = $this->parseQualifiedName(true);

        // 分组导入：use 前缀\{ A, B as C, function f, const K };
        if ($this->match(TokenKind::Backslash) && $this->peekKind() === TokenKind::Lbrace) {
            $this->next(); // {
            do {
                $itemKind = $kind;
                if ($kind === 'class') {
                    if ($this->match(TokenKind::KwFunction)) {
                        $itemKind = 'function';
                    } elseif ($this->match(TokenKind::KwConst)) {
                        $itemKind = 'const';
                    }
                }
                $name = $this->parseQualifiedName();
                $alias = $this->match(TokenKind::KwAs)
                    ? $this->expect(TokenKind::Ident, 'alias')->lit
                    : (($pos = strrpos($name, '\\')) !== false ? substr($name, $pos + 1) : $name);
                $this->registerUse($itemKind, $prefix . '\\' . $name, $alias);
            } while ($this->match(TokenKind::Comma));
            $this->expect(TokenKind::Rbrace, "'}'");
        } else {
            // 普通导入：use 前缀 [as 别名];
            $alias = $this->match(TokenKind::KwAs)
                ? $this->expect(TokenKind::Ident, 'alias')->lit
                : (($pos = strrpos($prefix, '\\')) !== false ? substr($prefix, $pos + 1) : $prefix);
            $this->registerUse($kind, $prefix, $alias);
        }
        $this->expect(TokenKind::Semicolon, "';'");
    }

    private function registerUse(string $kind, string $fq, string $alias): void
    {
        if ($kind === 'function') {
            $this->functionImports[$alias] = $fq;
        } elseif ($kind === 'const') {
            $this->constImports[$alias] = $fq;
        } else {
            $this->classImports[$alias] = $fq;
        }
    }

    /** 接口声明（规范 13 章）：interface I [extends A, B] { 方法签名; 常量; 属性契约; } */
    private function parseInterfaceRest(): InterfaceDecl
    {
        $nameTok = $this->expect(TokenKind::Ident, 'interface name');
        $extends = [];
        if ($this->match(TokenKind::KwExtends)) {
            do {
                $extends[] = $this->resolveClassName($this->parseQualifiedName());
            } while ($this->match(TokenKind::Comma));
        }
        $this->expect(TokenKind::Lbrace, "'{'");

        $methods = [];
        $consts = [];
        $props = [];
        while (!$this->is(TokenKind::Rbrace) && !$this->is(TokenKind::Eof)) {
            if ($this->match(TokenKind::KwPrivate) || $this->match(TokenKind::KwProtected)) {
                $this->errHere('interface members must be public (spec 13)');
                $this->recoverMember();
                continue;
            }
            $this->match(TokenKind::KwPublic);
            $isStatic = $this->match(TokenKind::KwStatic);

            if ($this->match(TokenKind::KwFunction)) {
                $mname = $this->expect(TokenKind::Ident, 'method name')->lit;
                $params = $this->parseParamList();
                $this->rejectPromotedParams($params, 'interface method');
                foreach ($params as $p) {
                    if ($p->hasDefault) {
                        $this->errHere('interface method parameters cannot have default values (signatures are pure contracts; defaults belong to implementations)');
                        break;
                    }
                }
                $ret = $this->match(TokenKind::Colon) ? $this->parseReturnType() : null;
                $this->expect(TokenKind::Semicolon, "';' (interface methods have only a signature, no body)");
                $methods[] = new InterfaceMethod($mname, $params, $ret, $isStatic);
                continue;
            }
            if ($isStatic) {
                $this->errHere('static is only allowed on interface methods (spec 13)');
                $this->recoverMember();
                continue;
            }

            // 新形式：var/$ 开头属性契约、const 或非 $ 标识符常量（规范 13 章同 12 章）
            if ($this->is(TokenKind::KwVar) && $this->peekKindAt(1) === TokenKind::Var) {
                $this->next();
                $props[] = $this->parseNewClassProp('public', false);
                continue;
            }
            if ($this->is(TokenKind::Var)) {
                $props[] = $this->parseNewClassProp('public', false);
                continue;
            }
            if ($this->is(TokenKind::KwConst)) {
                $cc = $this->parseConstKeywordEntry('public');
                if ($cc !== null) {
                    $consts[] = $cc;
                }
                continue;
            }
            if ($this->is(TokenKind::Ident)
                && in_array($this->peekKindAt(1), [TokenKind::Colon, TokenKind::Eq, TokenKind::Semicolon], true)) {
                $consts[] = $this->parseNewClassConst('public');
                continue;
            }

            // 兼容期旧形式（type-first）
            $typeRef = null;
            if ($this->peekKind()->isTypeStart() || $this->is(TokenKind::Question)) {
                $this->warnLegacySyntax('member');
                $typeRef = $this->parseTypeRef();
                $this->match(TokenKind::KwConst);
                if ($this->is(TokenKind::Var) || $this->is(TokenKind::KwVar)) {
                    $this->match(TokenKind::KwVar);
                    $pnameTok = $this->expect(TokenKind::Var, 'property name');
                    $hasDefault = false;
                    $default = null;
                    if ($this->match(TokenKind::Eq)) {
                        $hasDefault = true;
                        $default = $this->parseExpr();
                    }
                    $this->expect(TokenKind::Semicolon, "';'");
                    $prop = new ClassProp('public', false, $typeRef, substr($pnameTok->lit, 1), $hasDefault, $default);
                    $prop->pos = $typeRef->pos;
                    $props[] = $prop;
                    continue;
                }
                if ($this->is(TokenKind::Ident)) {
                    $consts[] = $this->parseClassConstRest('public', $typeRef);
                    continue;
                }
                $this->errHere('expected method name, property name, or constant name');
                $this->recoverMember();
                continue;
            }

            $this->errHere("expected 'function', property, or constant declaration");
            $this->recoverMember();
        }
        $this->expect(TokenKind::Rbrace, "'}'");
        $decl = new InterfaceDecl($nameTok->lit, $extends, $methods, $consts, $props);
        $decl->pos = $nameTok->pos;
        return $decl;
    }

    /** 顶层常量：const [TYPE] NAME = 字面量;（类型注解可选，与旧版一致）。 */
    /** 顶层常量（规范 07 章）：[const] NAME [: Type] [= 字面量];（const 可省略；无值取类型默认值）。 */
    private function parseConstRest(): ConstDecl
    {
        $kwTok = $this->peek();
        $nameTok = $this->expect(TokenKind::Ident, 'constant name');
        $typeRef = $this->match(TokenKind::Colon) ? $this->parseTypeRef() : null;
        $value = null;
        if ($this->match(TokenKind::Eq)) {
            $value = $this->parseUnary(); // 字面量 + 一元（Checker 校验）
        } elseif ($typeRef === null) {
            $this->errHere('constant must have a value or an explicit type (type cannot be inferred without either)');
        }
        $this->expect(TokenKind::Semicolon, "';'");
        $decl = new ConstDecl($nameTok->lit, $typeRef, $value);
        $decl->pos = $kwTok->pos;
        return $decl;
    }

    private function parseFunctionRest(bool $export = false, bool $extern = false, ?string $exportSym = null, ?\Tphp\Ast\dir\CondNode $cond = null): object
    {
        $nameTok = $this->expect(TokenKind::Ident, 'function name');
        if ($extern && !str_starts_with($nameTok->lit, 'C_')) {
            $this->errHere('extern function name must start with C_ (spec 18)');
        }
        $params = $this->parseParamList($extern);
        if (!$extern) {
            $this->rejectPromotedParams($params, 'global function');
        }
        $ret = $this->match(TokenKind::Colon) ? $this->parseReturnType() : null;
        if ($extern) {
            // extern fn 无函数体，以分号结束（规范 18 章）
            $this->expect(TokenKind::Semicolon, "';' (extern fn takes no body)");
            $body = [];
        } else {
            $body = $this->parseBracedBlock();
        }
        // 导出符号名 = #[export("sym")] 参数（缺省 = 函数名，规范 18 章 §7）
        $decl = new FunctionDecl($nameTok->lit, $params, $ret, $body, $extern,
            $export ? ($exportSym ?? $nameTok->lit) : null, $cond);
        $decl->pos = $nameTok->pos;
        return $decl;
    }

    /** extern fn C_name(...): T;（'extern' 由 parseTopLevel 消费，此处接 'fn'）。
     * $cond：#if 块内声明时的编译期条件（规范 18 章 §4），假分支不注册。 */
    private function parseExternFn(?\Tphp\Ast\dir\CondNode $cond = null): FunctionDecl
    {
        $this->next(); // extern
        $this->expect(TokenKind::KwFn, "'fn' after 'extern'");
        return $this->parseFunctionRest(export: false, extern: true, cond: $cond);
    }

    /** #[export("sym")] 注解 + 紧随的函数声明（规范 18 章）。 */
    private function parseDirAttr(): FunctionDecl
    {
        $tok = $this->next(); // #[export...]
        $text = $tok->lit;
        $sym = null;
        if (preg_match('/^#\[export(?:\((?:"([^"]*)"|\'([^\']*)\')\))?\]$/', $text, $m) === 1) {
            $sym = ($m[1] ?? '') !== '' ? $m[1] : (($m[2] ?? '') !== '' ? $m[2] : null);
        } else {
            $this->errors->add("unknown annotation '{$text}' (only #[export] is supported, spec 18)", $tok->pos);
        }
        if (!$this->is(TokenKind::KwFunction)) {
            $this->errHere('#[export] must be directly above a function declaration');
            return $this->parseFunctionRest();
        }
        $this->next(); // function
        return $this->parseFunctionRest(export: true, exportSym: $sym);
    }

    // ---------------------------------------------------------- C 互操作指令（规范 18 章）

    /** @var list<Directive> 当前文件收集的指令 */
    private array $dirs = [];

    /** @var list<CondNode|null> #if 分支条件栈（指令的所属分支条件） */
    private array $dirStack = [];

    /** @var list<FunctionDecl> #if 块内解析出的顶层声明（条件版 extern fn，规范 18 章 §4），parseTopLevel 统一收取 */
    private array $condDecls = [];

    /** 解析一条 # 指令行（include/flag/pkgconfig/if/elseif/else）。 */
    private function parseDirective(): void
    {
        $tok = $this->next(); // DirLine（lit 含 #）
        $body = trim(substr($tok->lit, 1));
        $sp = strpos($body, ' ');
        $word = $sp === false ? $body : substr($body, 0, $sp);
        $rest = $sp === false ? '' : trim(substr($body, $sp + 1));

        switch ($word) {
            case 'include':
                if ($rest === '') {
                    $this->errors->add('#include expects <header.h> or "header.h"', $tok->pos);
                    return;
                }
                $this->dirs[] = new Directive('include', $this->stripTrailSemi($rest), $this->dirCond());
                return;
            case 'flag':
                if ($rest === '') {
                    $this->errors->add('#flag expects compiler flags', $tok->pos);
                    return;
                }
                $this->dirs[] = new Directive('flag', $this->stripTrailSemi($rest), $this->dirCond());
                return;
            case 'pkgconfig':
                if ($rest === '') {
                    $this->errors->add('#pkgconfig expects a package name', $tok->pos);
                    return;
                }
                $this->dirs[] = new Directive('pkgconfig', $this->stripTrailSemi($rest), $this->dirCond());
                return;
            case 'if':
                $this->parseIfBlock($tok, $rest);
                return;
            case 'elseif':
            case 'else':
                $this->errors->add("#{$word} without a matching #if", $tok->pos);
                return;
            default:
                $this->errors->add("unknown directive '#{$word}'", $tok->pos);
        }
    }

    /** 当前所属分支条件（#if 嵌套栈顶；null = 无条件）。 */
    private function dirCond(): ?CondNode
    {
        return $this->dirStack === [] ? null : $this->dirStack[array_key_last($this->dirStack)];
    }

    /** 指令行行尾 `;` 可选（规范 18 章）：剥离行尾分号与空白，PHP 习惯写法不污染 flag 词。 */
    private function stripTrailSemi(string $s): string
    {
        return rtrim(rtrim(rtrim($s), ';'));
    }

    /**
     * #if <cond> { ... } [#elseif <cond> { ... }] [#else { ... }]（规范 18 章）。
     * 每分支指令带「外层条件 ∧ 本分支精确条件」；else = ¬(此前全部分支)。
     */
    private function parseIfBlock(Token $ifTok, string $rest): void
    {
        $base = $this->dirCond();
        $prior = []; // 已处理分支的条件（算 elseif/else 的补）
        $first = true;
        $bWord = 'if';
        while (true) {
            $branchTok = $ifTok;
            $condText = $rest;
            if (!$first) {
                $branchTok = $this->next(); // elseif/else 行
                $bBody = trim(substr($branchTok->lit, 1));
                $sp = strpos($bBody, ' ');
                $bWord = $sp === false ? $bBody : substr($bBody, 0, $sp);
                $condText = $sp === false ? '' : trim(substr($bBody, $sp + 1));
            }
            $first = false;

            if ($bWord === 'else') {
                $branch = $this->negateAll($prior);
            } else {
                $branch = $this->parseCond($condText, $branchTok->pos);
                $neg = $this->negateAll($prior);
                if ($neg !== null) {
                    $branch = new CondNode('and', '', $neg, $branch);
                }
            }
            if ($branch === null) {
                $branch = new CondNode('name', 'linux'); // else 且无前分支：容错占位
            }
            $prior[] = $branch;

            $this->dirStack[] = $base === null ? $branch : new CondNode('and', '', $base, $branch);
            $closed = $this->collectDirBlock();
            array_pop($this->dirStack);

            if ($closed === 'end') {
                return;
            }
            if (!$this->is(TokenKind::DirLine)) {
                $this->errHere('expected #elseif, #else or the closing } of #if');
                return;
            }
        }
    }

    /** ¬c1 ∧ ¬c2 ∧ …（无 prior 时 null）。 */
    private function negateAll(array $prior): ?CondNode
    {
        $acc = null;
        foreach ($prior as $p) {
            $n = new CondNode('not', '', $p);
            $acc = $acc === null ? $n : new CondNode('and', '', $acc, $n);
        }
        return $acc;
    }

    /**
     * 收集 #if 块内的指令直到闭合。
     * @return 'end'|'branch' —— `}` 结束 / 遇到 elseif|else 行
     */
    private function collectDirBlock(): string
    {
        while (!$this->is(TokenKind::Eof)) {
            if ($this->is(TokenKind::DirLine)) {
                $lit = trim(substr($this->peek()->lit, 1));
                $sp = strpos($lit, ' ');
                $w = $sp === false ? $lit : substr($lit, 0, $sp);
                if ($w === 'elseif' || $w === 'else') {
                    return 'branch';
                }
                $this->parseDirective();
                continue;
            }
            if ($this->is(TokenKind::Rbrace)) {
                $this->next();
                // `} #elseif ...` / `} #else ...`：} 只闭合当前分支，不是 #if 整体结束
                if ($this->is(TokenKind::DirLine)) {
                    $lit = trim(substr($this->peek()->lit, 1));
                    $sp = strpos($lit, ' ');
                    $w = $sp === false ? $lit : substr($lit, 0, $sp);
                    if ($w === 'elseif' || $w === 'else') {
                        return 'branch';
                    }
                }
                return 'end';
            }
            if ($this->is(TokenKind::KwExtern)) {
                // #if 块内允许 extern fn 声明（规范 18 章 §4）：带当前分支条件，假分支不注册
                $this->condDecls[] = $this->parseExternFn($this->dirCond());
                continue;
            }
            $this->errHere('only #include / #flag / #pkgconfig / #if / extern fn are allowed inside an #if block');
            $this->next();
        }
        return 'end';
    }

    /**
     * 条件表达式解析：NAME | !c | (c) | c && c | c || c（编译期求值，规范 18 章）。
     * 行尾的 { 已剥。
     */
    private function parseCond(string $text, Pos $pos): CondNode
    {
        $text = rtrim($text);
        if (str_ends_with($text, '{')) {
            $text = rtrim(substr($text, 0, -1));
        }
        $tokens = [];
        $i = 0;
        $len = strlen($text);
        while ($i < $len) {
            $c = $text[$i];
            if ($c === ' ' || $c === "\t") {
                $i++;
                continue;
            }
            if (substr($text, $i, 2) === '&&') {
                $tokens[] = '&&';
                $i += 2;
                continue;
            }
            if (substr($text, $i, 2) === '||') {
                $tokens[] = '||';
                $i += 2;
                continue;
            }
            if ($c === '!' || $c === '(' || $c === ')') {
                $tokens[] = $c;
                $i++;
                continue;
            }
            if (ctype_alpha($c) || $c === '_') {
                $j = $i;
                while ($j < $len && (ctype_alnum($text[$j]) || $text[$j] === '_')) {
                    $j++;
                }
                $tokens[] = substr($text, $i, $j - $i);
                $i = $j;
                continue;
            }
            $this->errors->add("unexpected character '{$c}' in #if condition", $pos);
            $i++;
        }

        $names = \Tphp\Ast\dir\CondNode::COND_NAMES;
        $k = 0;
        // 三个互相递归的解析闭包：先声明后接线（引用捕获让后定义者可见）
        /** @var callable(): CondNode $parseOr */
        $parseOr = null;
        /** @var callable(): CondNode $parseAnd */
        $parseAnd = null;
        /** @var callable(): CondNode $parseUnary */
        $parseUnary = null;
        $parseOr = function () use (&$parseAnd, &$k, $tokens): CondNode {
            $left = $parseAnd();
            while (($tokens[$k] ?? null) === '||') {
                $k++;
                $left = new CondNode('or', '', $left, $parseAnd());
            }
            return $left;
        };
        $parseAnd = function () use (&$parseUnary, &$k, $tokens): CondNode {
            $left = $parseUnary();
            while (($tokens[$k] ?? null) === '&&') {
                $k++;
                $left = new CondNode('and', '', $left, $parseUnary());
            }
            return $left;
        };
        $parseUnary = function () use (&$parseUnary, &$parseOr, &$k, $tokens, $names, $pos): CondNode {
            $t = $tokens[$k] ?? null;
            if ($t === '!') {
                $k++;
                return new CondNode('not', '', $parseUnary());
            }
            if ($t === '(') {
                $k++;
                $node = $parseOr();
                if (($tokens[$k] ?? null) === ')') {
                    $k++;
                } else {
                    $this->errors->add('missing ) in #if condition', $pos);
                }
                return $node;
            }
            if (in_array($t, $names, true)) {
                $k++;
                return new CondNode('name', $t);
            }
            $this->errors->add(($t ?? 'end of line') . ' is not a valid #if condition (use windows/linux/darwin/x86_64/i386/arm64/tcc/gcc/clang, !, &&, ||, parentheses)', $pos);
            if ($t !== null) {
                $k++;
            }
            return new CondNode('name', 'linux'); // 容错占位
        };

        $cond = $parseOr();
        if ($k < count($tokens)) {
            $this->errors->add("unexpected '{$tokens[$k]}' after #if condition", $pos);
        }
        return $cond;
    }

    /** @return list<Param> */
    private function parseParamList(bool $extern = false): array
    {
        $this->expect(TokenKind::Lparen, "'('");
        $params = [];
        $seenVariadic = false;
        if (!$this->is(TokenKind::Rparen)) {
            while (true) {
                // extern 裸可变参数（规范 18 章 §1）：`...` 无类型无名，对应 C 的 varargs
                if ($extern && $this->is(TokenKind::Ellipsis) && $this->peekKindAt(1) === TokenKind::Rparen) {
                    $this->next();
                    $params[] = new Param(new TypeRef('int'), '', false, null, true, null, false);
                    break;
                }
                // 构造器属性提升（规范 12 章）：参数带可见性修饰符 → 提升为属性
                $vis = null;
                if ($this->is(TokenKind::KwPublic) || $this->is(TokenKind::KwPrivate) || $this->is(TokenKind::KwProtected)) {
                    $visTok = $this->next();
                    $vis = $visTok->kind === TokenKind::KwPublic ? 'public'
                        : ($visTok->kind === TokenKind::KwPrivate ? 'private' : 'protected');
                }

                // 新形式（规范 04 章 name-first）：`$name: type`、`&$name: type`、`...$name: type`
                $isNewForm = $this->is(TokenKind::Var)
                    || ($this->is(TokenKind::Amp) && $this->peekKindAt(1) === TokenKind::Var)
                    || ($this->is(TokenKind::Ellipsis) && $this->peekKindAt(1) === TokenKind::Var);

                $isVariadic = false;
                $byRef = false;
                if ($isNewForm) {
                    if ($this->match(TokenKind::Amp)) {
                        $byRef = true;
                    }
                    if ($this->match(TokenKind::Ellipsis)) {
                        $isVariadic = true;
                    }
                    if ($byRef && $isVariadic) {
                        $this->errHere('reference and variadic cannot be combined (spec 16)');
                    }
                    if ($isVariadic && $seenVariadic) {
                        $this->errHere('a variadic parameter must be the last parameter (only one allowed)');
                    }
                    $seenVariadic = $seenVariadic || $isVariadic;
                    $nameTok = $this->expect(TokenKind::Var, 'parameter name ($name)');
                    $name = substr($nameTok->lit, 1);
                    $typeRef = null;
                    if ($this->match(TokenKind::Colon)) {
                        $typeRef = $this->parseTypeRef();
                    } else {
                        $this->errHere("parameter '{$nameTok->lit}' must have a type after ':' (spec 04: \$name: type)");
                        $typeRef = new TypeRef('int'); // 错误恢复占位
                    }
                    if ($byRef) {
                        $this->checkByRefType($typeRef);
                    }
                    $hasDefault = false;
                    $default = null;
                    if ($this->match(TokenKind::Eq)) {
                        if ($byRef) {
                            $this->errHere('a reference parameter cannot have a default value (spec 16)');
                        }
                        if ($isVariadic) {
                            $this->errHere('a variadic parameter cannot have a default value (its argument count is already zero to many)');
                            $this->parseExpr();
                        } else {
                            $hasDefault = true;
                            $default = $this->parseExpr();
                        }
                    }
                    $params[] = new Param($typeRef, $name, $hasDefault, $default, $isVariadic, $vis, $byRef);
                } else {
                    // —— 兼容期旧形式（规范 04 章 type-first：`type $name` / `type &$name` / `type ...$name`）——
                    $this->warnLegacySyntax('parameter');
                    if ($this->match(TokenKind::Ellipsis)) {
                        $isVariadic = true;
                    }
                    $typeRef = $this->parseTypeRef();
                    // 引用参数（规范 16 章）：& 写在类型与变量名之间
                    if ($this->is(TokenKind::Amp)) {
                        $this->next();
                        $byRef = true;
                        $this->checkByRefType($typeRef);
                    }
                    if (!$isVariadic && $this->match(TokenKind::Ellipsis)) {
                        $isVariadic = true;
                    }
                    if ($byRef && $isVariadic) {
                        $this->errHere('reference and variadic cannot be combined (spec 16)');
                    }
                    if ($isVariadic && $seenVariadic) {
                        $this->errHere('a variadic parameter must be the last parameter (only one allowed)');
                    }
                    $seenVariadic = $seenVariadic || $isVariadic;
                    $name = substr($this->expect(TokenKind::Var, 'parameter name')->lit, 1);
                    $hasDefault = false;
                    $default = null;
                    if ($this->match(TokenKind::Eq)) {
                        if ($byRef) {
                            $this->errHere('a reference parameter cannot have a default value (spec 16)');
                        }
                        if ($isVariadic) {
                            $this->errHere('a variadic parameter cannot have a default value (its argument count is already zero to many)');
                            $this->parseExpr();
                        } else {
                            $hasDefault = true;
                            $default = $this->parseExpr();
                        }
                    }
                    $params[] = new Param($typeRef, $name, $hasDefault, $default, $isVariadic, $vis, $byRef);
                }

                if (!$this->match(TokenKind::Comma)) {
                    break;
                }
                if ($this->is(TokenKind::Rparen)) {
                    break; // 尾逗号（多行参数声明的标准写法）
                }
                if ($seenVariadic) {
                    $this->errHere('a variadic parameter must be the last parameter');
                    // 继续解析以消费后续参数（尽量多报错）
                }
            }
        }
        $this->expect(TokenKind::Rparen, "')'");
        return $params;
    }

    /** 引用参数类型限制（规范 16 章，新旧两种参数书写顺序共用）。 */
    private function checkByRefType(TypeRef $typeRef): void
    {
        if ($typeRef->nullable) {
            $this->errHere('a reference cannot be a nullable type (spec 16)');
        }
        if ($typeRef->name === 'string') {
            $this->errHere('string cannot be taken by reference; it is immutable (spec 16)');
        }
        if ($typeRef->name === '&' || $typeRef->name === 'voidptr') {
            $this->errHere('a pointer cannot be taken by reference; pointers are passed by value (spec 18)');
        }
    }

    /** 参数表内不允许出现可见性修饰符（全局函数/接口方法的提升参数直接报错）。 */
    private function rejectPromotedParams(array $params, string $where): void
    {
        foreach ($params as $p) {
            if ($p->vis !== null) {
                $this->errHere($where . ' parameters cannot have visibility modifiers (property promotion is limited to __construct parameters, spec 12)');
                return;
            }
        }
    }

    private function parseClassRest(bool $isStruct = false): object
    {
        $nameTok = $this->expect(TokenKind::Ident, $isStruct ? 'struct name' : 'class name');
        $name = $nameTok->lit;
        $extends = null;
        if ($this->match(TokenKind::KwExtends)) {
            if ($isStruct) {
                $this->errHere('struct cannot extend another type (spec 17: value-semantic composite type)');
                $this->parseQualifiedName(); // 消费，尽量多报错
            } else {
                $extends = $this->resolveClassName($this->parseQualifiedName());
            }
        }
        $implements = [];
        if ($this->match(TokenKind::KwImplements)) {
            do {
                $implements[] = $this->resolveClassName($this->parseQualifiedName());
            } while ($this->match(TokenKind::Comma));
        }
        $this->expect(TokenKind::Lbrace, "'{'");
        [$props, $methods, $classConsts] = $this->parseMemberList();
        $this->expect(TokenKind::Rbrace, "'}'");
        $decl = new ClassDecl($name, $extends, $props, $methods, $classConsts, $implements, $isStruct);
        $decl->pos = $nameTok->pos;
        return $decl;
    }

    /**
     * 类体的成员列表。
     *
     * @return array{0: list<ClassProp>, 1: list<ClassMethod>, 2: list<ClassConstDecl>}
     */
    private function parseMemberList(): array
    {
        $props = [];
        $methods = [];
        $classConsts = [];
        while (!$this->is(TokenKind::Rbrace) && !$this->is(TokenKind::Eof)) {
            $vis = 'public';
            $isStatic = false;
            // 成员修饰符（任意顺序：vis / static；规范 12 章无 final/abstract）
            while (true) {
                if ($this->match(TokenKind::KwPublic)) {
                    $vis = 'public';
                } elseif ($this->match(TokenKind::KwPrivate)) {
                    $vis = 'private';
                } elseif ($this->match(TokenKind::KwProtected)) {
                    $vis = 'protected';
                } elseif ($this->match(TokenKind::KwStatic)) {
                    $isStatic = true;
                } else {
                    break;
                }
            }

            if ($this->match(TokenKind::KwFunction)) {
                $mnameTok = $this->expect(TokenKind::Ident, 'method name');
                $params = $this->parseParamList();
                $ret = $this->match(TokenKind::Colon) ? $this->parseReturnType() : null;
                $body = $this->parseBracedBlock();
                if ($mnameTok->lit === '__construct' && !$isStatic) {
                    // 构造器属性提升（规范 12 章）：提升参数 → 属性声明 + 构造体开头隐式赋值
                    $body = $this->desugarPromotedParams($params, $body, $props, $mnameTok->pos);
                } else {
                    $this->rejectPromotedParams($params, $isStatic ? 'static method' : 'regular method');
                }
                $method = new ClassMethod($vis, $isStatic, $mnameTok->lit, $params, $ret, $body);
                $method->pos = $mnameTok->pos;
                $methods[] = $method;
                continue;
            }

            // —— 成员属性 / 常量分派（规范 12/17 章：`$` 开头恒为属性，非 `$` 标识符开头为常量；
            // var / const 均为可选自文档关键词）——
            if ($this->is(TokenKind::KwVar) && $this->peekKindAt(1) === TokenKind::Var) {
                $this->next(); // var
                $props[] = $this->parseNewClassProp($vis, $isStatic);
                continue;
            }
            if ($this->is(TokenKind::Var)) {
                $props[] = $this->parseNewClassProp($vis, $isStatic);
                continue;
            }
            if ($this->is(TokenKind::KwConst)) {
                $cc = $this->parseConstKeywordEntry($vis);
                if ($cc !== null) {
                    $classConsts[] = $cc;
                }
                continue;
            }
            if ($this->is(TokenKind::Ident)
                && in_array($this->peekKindAt(1), [TokenKind::Colon, TokenKind::Eq, TokenKind::Semicolon], true)) {
                $classConsts[] = $this->parseNewClassConst($vis);
                continue;
            }

            // —— 兼容期旧形式（type-first：`type [var] $name` / `[type] [const] NAME`）——
            $this->warnLegacySyntax('member');
            $typeRef = null;
            $isConst = false;
            if ($this->is(TokenKind::KwVar)) {
                // 旧式 var 前缀（类型可后接）
            } elseif ($this->peekKind()->isTypeStart() || $this->is(TokenKind::Question)) {
                $typeRef = $this->parseTypeRef();
                if ($this->match(TokenKind::KwVar)) {
                    // 旧式 type var $name（属性尾部按有类型属性解析）
                } elseif ($this->match(TokenKind::KwConst)) {
                    $isConst = true;
                } elseif ($this->is(TokenKind::Var)) {
                    // 属性（类型已解析，落到下方属性尾部）
                } elseif ($this->is(TokenKind::Ident)) {
                    $isConst = true; // public string TYPE = "dog"
                } else {
                    $this->errHere('expected property name ($name) or constant name');
                    $this->recoverMember();
                    continue;
                }
            } else {
                $this->errHere('expected property, method, or constant declaration');
                $this->next(); // 防死循环
                continue;
            }

            if ($isConst) {
                $classConsts[] = $this->parseClassConstRest($vis, $typeRef);
                continue;
            }

            // —— 旧式属性尾部 ——
            if ($typeRef === null) {
                $this->match(TokenKind::KwVar);
                $typeRef = ($this->peekKind()->isTypeStart() || $this->is(TokenKind::Question))
                    ? $this->parseTypeRef()
                    : null;
            }
            $pnameTok = $this->expect(TokenKind::Var, 'property name');
            $pname = substr($pnameTok->lit, 1);
            $hasDefault = false;
            $default = null;
            if ($this->match(TokenKind::Eq)) {
                $hasDefault = true;
                $default = $this->parseExpr();
            }
            $this->expect(TokenKind::Semicolon, "';'");
            $prop = new ClassProp($vis, $isStatic, $typeRef, $pname, $hasDefault, $default);
            $prop->pos = $typeRef->pos ?? $pnameTok->pos;
            $props[] = $prop;
        }
        return [$props, $methods, $classConsts];
    }

    /** 新形式属性尾部：`$name [: type] [= value];`（类型与值不能同时省略）。 */
    private function parseNewClassProp(string $vis, bool $isStatic): ClassProp
    {
        $pnameTok = $this->expect(TokenKind::Var, 'property name');
        $typeRef = $this->match(TokenKind::Colon) ? $this->parseTypeRef() : null;
        $hasDefault = false;
        $default = null;
        if ($this->match(TokenKind::Eq)) {
            $hasDefault = true;
            $default = $this->parseExpr();
        } elseif ($typeRef === null) {
            $this->errHere("property '{$pnameTok->lit}' must have a type or a value");
        }
        $this->expect(TokenKind::Semicolon, "';'");
        $prop = new ClassProp($vis, $isStatic, $typeRef, substr($pnameTok->lit, 1), $hasDefault, $default);
        $prop->pos = $typeRef->pos ?? $pnameTok->pos;
        return $prop;
    }

    /** 新形式常量尾部：`NAME [: type] [= value];`（类型与值不能同时省略）。 */
    private function parseNewClassConst(string $vis): ClassConstDecl
    {
        $nameTok = $this->expect(TokenKind::Ident, 'constant name');
        $typeRef = $this->match(TokenKind::Colon) ? $this->parseTypeRef() : null;
        $value = null;
        if ($this->match(TokenKind::Eq)) {
            $value = $this->parseExpr();
        } elseif ($typeRef === null) {
            $this->errHere("a constant's type and value cannot both be omitted (spec 12)");
        }
        $this->expect(TokenKind::Semicolon, "';'");
        $cc = new ClassConstDecl($vis, $typeRef, $nameTok->lit, $value);
        $cc->pos = $typeRef->pos ?? $nameTok->pos;
        return $cc;
    }

    /** `const` 关键词消费与常量分派；返回 null 表示已报错恢复。 */
    private function parseConstKeywordEntry(string $vis): ?ClassConstDecl
    {
        $this->expect(TokenKind::KwConst, "'const'");
        if ($this->is(TokenKind::Var)) {
            $this->errHere("constant name cannot start with '$' (drop const for a property)");
            $this->recoverMember();
            return null;
        }
        if ($this->is(TokenKind::Ident)
            && in_array($this->peekKindAt(1), [TokenKind::Colon, TokenKind::Eq, TokenKind::Semicolon], true)) {
            return $this->parseNewClassConst($vis);
        }
        if ($this->peekKind()->isTypeStart() || $this->is(TokenKind::Question)) {
            $this->errHere('expected constant name after const (write const NAME: type; const cannot precede the type)');
            $this->recoverMember();
            return null;
        }
        $this->errHere('expected constant name after const');
        $this->recoverMember();
        return null;
    }

    /**
     * 兼容期旧形式类/枚举常量尾部：NAME [= 值] ';'（规范 12 章槽位，类型与 const 已解析或省略）。
     * 类型与值不能同时省略（规范 12 章）。
     */
    private function parseClassConstRest(string $vis, ?TypeRef $typeRef): ClassConstDecl
    {
        $nameTok = $this->expect(TokenKind::Ident, 'constant name');
        $value = null;
        if ($this->match(TokenKind::Eq)) {
            $value = $this->parseExpr();
        } elseif ($typeRef === null) {
            $this->errHere("a constant's type and value cannot both be omitted (spec 12)");
        }
        $this->expect(TokenKind::Semicolon, "';'");
        $cc = new ClassConstDecl($vis, $typeRef, $nameTok->lit, $value);
        $cc->pos = $typeRef->pos ?? $nameTok->pos;
        return $cc;
    }

    /** 成员解析错误恢复：跳到 ';' 或 '}'（不消费 '}'）。 */
    private function recoverMember(): void
    {
        while (!$this->is(TokenKind::Semicolon) && !$this->is(TokenKind::Rbrace)
            && !$this->is(TokenKind::Eof)) {
            $this->next();
        }
        $this->match(TokenKind::Semicolon);
    }

    /**
     * 构造器属性提升（规范 12 章）：__construct(public string $name) ≡
     * 声明 public string $name + 构造体开头隐式 $this->name = $name。
     * 提升属性按声明顺序追加到类属性列表尾部；提升参数默认值同时作为属性默认值。
     *
     * @param list<Param> $params
     * @param list<Stmt> $body
     * @param list<ClassProp> $props
     * @return list<Stmt>
     */
    private function desugarPromotedParams(array $params, array $body, array &$props, object $pos): array
    {
        $injected = [];
        foreach ($params as $p) {
            if ($p->vis === null) {
                continue;
            }
            if ($p->isVariadic) {
                $this->errHere("variadic parameter \${$p->name} cannot be promoted to a property");
                continue;
            }
            $prop = new ClassProp($p->vis, false, $p->typeRef, $p->name, $p->hasDefault, $p->default);
            $prop->pos = $p->pos;
            $props[] = $prop;
            // 隐式赋值节点全部携带位置（Checker/Gen 的诊断与 RC 路径依赖 pos 非 null）
            $thisExpr = new ThisExpr();
            $thisExpr->pos = $pos;
            $varExpr = new VarExpr($p->name);
            $varExpr->pos = $pos;
            $assign = new AssignExpr(TokenKind::Eq, new PropFetch($thisExpr, $p->name), $varExpr);
            $assign->pos = $pos;
            $assign->target->pos = $pos;
            $stmt = new ExprStmt($assign);
            $stmt->pos = $pos;
            $injected[] = $stmt;
        }
        return array_merge($injected, $body);
    }

    /**
     * 类型引用（规范 05/14 章）：内置类型 / T[] 后缀 / ?T 前缀 / fn(T): R / void / 类名。
     *
     * @param bool $afterBang 处于 `!T` 的 T 位置：禁止再出现 `?`（!?int 非法）
     */
    private function parseTypeRef(bool $afterBang = false): TypeRef
    {
        $t = $this->peek();
        $nullable = false;
        if (!$afterBang && $t->kind === TokenKind::Question) {
            $this->next();
            $nt = $this->peek();
            if ($nt->kind === TokenKind::Question) {
                $this->errHere('?? is an illegal repeated prefix (nullable types cannot nest)');
                $this->next();
                return new TypeRef('<error>')->withPos($t->pos);
            }
            if (!$nt->kind->isTypeStart()) {
                $this->errHere("'?' must be followed by a type");
                $this->next();
                return new TypeRef('<error>')->withPos($t->pos);
            }
            $nullable = true;
        }

        $ref = $this->parseTypePrimary($afterBang);

        // T[] 数组后缀（可连用：int[][]）
        while ($this->is(TokenKind::Lbracket)) {
            $this->next();
            $this->expect(TokenKind::Rbracket, "']' (T[] array suffix)");
            $ref = new TypeRef('array', $ref);
        }

        if ($nullable) {
            if ($ref->name === 'void') {
                $this->errHere('?void is invalid (void is not a value type)');
            }
            $ref = new TypeRef($ref->name, $ref->elem, true, false, $ref->fnParams, $ref->fnRet);
        }
        return $ref->withPos($t->pos);
    }

    /** 返回类型：额外允许 `!T` panic 标记与 `: !` 简写（= !void），见规范 14 章。 */
    private function parseReturnType(): TypeRef
    {
        $t = $this->peek();
        if ($t->kind !== TokenKind::Not) {
            $ref = $this->parseTypeRef();
        } else {
            $this->next();
            // `: !` 简写 = !void（后随函数体 / 抽象方法分号）；
            // self 是合法类型起始（: !self —— 可失败方法链式返回声明类）
            if (!$this->peek()->kind->isTypeStart() && $this->peek()->kind !== TokenKind::KwSelf) {
                $ref = new TypeRef('void', null, false, true)->withPos($t->pos);
            } else {
                $inner = $this->parseTypeRef(afterBang: true);
                $ref = new TypeRef($inner->name, $inner->elem, $inner->nullable, true, $inner->fnParams, $inner->fnRet)->withPos($t->pos);
            }
        }
        if ($this->is(TokenKind::Amp)) {
            // 规范 16 章：不能返回引用
            $this->errHere('cannot return a reference (spec 16)');
            $this->next();
        }
        return $ref;
    }

    /** 单个类型主单元：内置关键字 / fn 类型 / 括号组合 / 类名。 */
    private function parseTypePrimary(bool $afterBang): TypeRef
    {
        $t = $this->peek();
        $kind = $t->kind;
        $simple = match ($kind) {
            TokenKind::KwInt => 'int',
            TokenKind::KwFloat => 'float',
            TokenKind::KwI8 => 'i8',
            TokenKind::KwI16 => 'i16',
            TokenKind::KwI32 => 'i32',
            TokenKind::KwI64 => 'i64',
            TokenKind::KwU8 => 'u8',
            TokenKind::KwU16 => 'u16',
            TokenKind::KwU32 => 'u32',
            TokenKind::KwU64 => 'u64',
            TokenKind::KwF32 => 'f32',
            TokenKind::KwF64 => 'f64',
            TokenKind::KwBool => 'bool',
            TokenKind::KwString => 'string',
            TokenKind::KwVoid => 'void',
            TokenKind::KwVoidptr => 'voidptr',
            TokenKind::KwSelf => 'self', // : self 链式返回（Checker 解析为声明类）
            default => null,
        };
        if ($simple !== null) {
            $this->next();
            return new TypeRef($simple)->withPos($t->pos);
        }

        // &T 指针类型（规范 18 章）：&int / &Point / &C_FILE / &(int)...
        if ($kind === TokenKind::Amp) {
            $this->next();
            $elem = $this->parseTypePrimary($afterBang);
            return new TypeRef('&', $elem)->withPos($t->pos);
        }

        if ($kind === TokenKind::KwFn || $kind === TokenKind::KwCfun) {
            return $this->parseFnTypeRef($kind);
        }

        if ($kind === TokenKind::Question) {
            // ?!int / 裸 ? 出现在 T 位置
            $this->errHere($afterBang ? '! and ? cannot be combined (!?int is invalid)' : '? and ! cannot be combined (?!int is invalid)');
            $this->next();
            return new TypeRef('<error>')->withPos($t->pos);
        }
        if ($kind === TokenKind::Not) {
            $this->errHere('! can only appear in a return type position (: !T)');
            $this->next();
            return new TypeRef('<error>')->withPos($t->pos);
        }

        if ($kind === TokenKind::Lparen) {
            // 括号组合：(?int)[] 数组元素可空
            $this->next();
            $inner = $this->parseTypeRef();
            $this->expect(TokenKind::Rparen, "')'");
            return $inner;
        }

        if ($kind === TokenKind::Ident) {
            $this->next();
            $name = $t->lit;
            // weak<T> 弱引用（name='weak' + elem；Checker 解析为 Weak 类型码）
            if ($name === 'weak' && $this->is(TokenKind::Lt)) {
                $this->next();
                $elem = $this->parseTypeRef();
                $this->expect(TokenKind::Gt, "'>' (weak<T> suffix)");
                return new TypeRef('weak', $elem)->withPos($t->pos);
            }
            // self 返回类型：保留原名，Checker 解析为当前类（: self 链式返回）
            if ($name === 'self') {
                return new TypeRef('self')->withPos($t->pos);
            }
            // C_ 前缀句柄类型（规范 18 章）：保留原名，不加命名空间前缀
            if (str_starts_with($name, 'C_')) {
                return new TypeRef($name)->withPos($t->pos);
            }
            while ($this->is(TokenKind::Backslash)) {
                $this->next();
                $name .= '\\' . $this->expect(TokenKind::Ident, 'name')->lit;
            }
            return new TypeRef($this->resolveClassName($name))->withPos($t->pos);
        }

        $this->errHere('expected type');
        $this->next();
        return new TypeRef('<error>')->withPos($t->pos);
    }

    /** fn(T, U): R / cfun(T, U): R 函数类型；参数只写类型（不带 $ 变量名）。 */
    private function parseFnTypeRef(TokenKind $kw = TokenKind::KwFn): TypeRef
    {
        $t = $this->expect($kw, $kw === TokenKind::KwCfun ? "'cfun'" : "'fn'");
        $this->expect(TokenKind::Lparen, "'('");
        $params = [];
        if (!$this->is(TokenKind::Rparen)) {
            while (true) {
                if ($this->is(TokenKind::Var)) {
                    $this->errHere('fn type parameters write only the type, without a $ variable name');
                }
                $params[] = $this->parseTypeRef();
                if (!$this->match(TokenKind::Comma)) {
                    break;
                }
            }
        }
        $this->expect(TokenKind::Rparen, "')'");
        $this->expect(TokenKind::Colon, "':' (function type must specify a return type)");
        $ret = $this->parseTypeRef();
        $name = $kw === TokenKind::KwCfun ? 'cfun' : 'fn';
        return new TypeRef($name, null, false, false, $params, $ret)->withPos($t->pos);
    }
}
