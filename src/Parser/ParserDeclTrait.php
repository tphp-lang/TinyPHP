<?php

declare(strict_types=1);

namespace Tphp\Parser;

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
use Tphp\Ast\expr\NewExpr;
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
                    $this->errHere('use 必须出现在所有类/函数/常量声明之前');
                }
                $this->parseUseDecl();
                continue;
            }
            if ($this->match(TokenKind::KwFunction)) {
                $declared = true;
                $decls[] = $this->parseFunctionRest();
                continue;
            }
            if ($this->match(TokenKind::KwEnum)) {
                $declared = true;
                $decls[] = $this->parseEnumDecl();
                continue;
            }
            if ($this->is(TokenKind::KwFinal) || $this->is(TokenKind::KwAbstract)) {
                // final class / abstract class（前置修饰符；同一修饰符重复或同用报错）
                $isFinal = $this->match(TokenKind::KwFinal);
                $isAbstract = !$isFinal && $this->match(TokenKind::KwAbstract);
                if (!$this->match(TokenKind::KwClass)) {
                    $this->errHere('final / abstract 仅可用于类声明与方法声明');
                    $this->next();
                    continue;
                }
                $declared = true;
                $decls[] = $this->parseClassRest($isFinal, $isAbstract);
                continue;
            }
            if ($this->match(TokenKind::KwClass)) {
                $declared = true;
                $decls[] = $this->parseClassRest(false, false);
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
                $this->errHere('namespace 必须是文件第一条声明，且每文件只能有一个');
                $this->next();
                continue;
            }
            $this->errHere('顶层只允许 namespace / use / function / class / interface / enum / const 声明');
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
        $name = $this->expect(TokenKind::Ident, '枚举名')->lit;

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
                $cTok = $this->expect(TokenKind::Ident, 'case 名');
                $value = null;
                if ($this->match(TokenKind::Eq)) {
                    $value = $this->parseUnary(); // 整数/字符串字面量（Checker 校验类型）
                }
                $this->expect(TokenKind::Semicolon, "';'");
                $cases[] = ['name' => $cTok->lit, 'value' => $value, 'pos' => $cTok->pos];
                continue;
            }
            if (!$seenCase && $this->is(TokenKind::KwPublic)) {
                $this->errHere('case 必须出现在枚举体最前（PHP 语义）');
                $this->next();
                continue;
            }
            // 方法 / 常量：复用类成员解析
            $vis = 'public';
            if ($this->match(TokenKind::KwPublic)) {
                $vis = 'public';
            } elseif ($this->match(TokenKind::KwPrivate) || $this->match(TokenKind::KwProtected)) {
                $this->errHere('枚举成员只能是 public');
            }
            $isStatic = $this->match(TokenKind::KwStatic);

            if ($this->match(TokenKind::KwConst)) {
                $typeRef = $this->parseTypeRef();
                $cnameTok = $this->expect(TokenKind::Ident, '常量名');
                $this->expect(TokenKind::Eq, "'='");
                $value = $this->parseExpr();
                $this->expect(TokenKind::Semicolon, "';'");
                $cc = new ClassConstDecl($vis, $typeRef, $cnameTok->lit, $value);
                $cc->pos = $typeRef->pos;
                $consts[] = $cc;
                continue;
            }
            $this->expect(TokenKind::KwFunction, "'function' 或 'case'");
            $mnameTok = $this->expect(TokenKind::Ident, '方法名');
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
                    ? $this->expect(TokenKind::Ident, '别名')->lit
                    : (($pos = strrpos($name, '\\')) !== false ? substr($name, $pos + 1) : $name);
                $this->registerUse($itemKind, $prefix . '\\' . $name, $alias);
            } while ($this->match(TokenKind::Comma));
            $this->expect(TokenKind::Rbrace, "'}'");
        } else {
            // 普通导入：use 前缀 [as 别名];
            $alias = $this->match(TokenKind::KwAs)
                ? $this->expect(TokenKind::Ident, '别名')->lit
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

    /** 接口声明：interface I [extends A, B] { 方法签名; } */
    private function parseInterfaceRest(): InterfaceDecl
    {
        $nameTok = $this->expect(TokenKind::Ident, '接口名');
        $extends = [];
        if ($this->match(TokenKind::KwExtends)) {
            do {
                $extends[] = $this->resolveClassName($this->parseQualifiedName());
            } while ($this->match(TokenKind::Comma));
        }
        $this->expect(TokenKind::Lbrace, "'{'");

        $methods = [];
        while (!$this->is(TokenKind::Rbrace) && !$this->is(TokenKind::Eof)) {
            if ($this->match(TokenKind::KwPrivate) || $this->match(TokenKind::KwProtected)) {
                $this->errHere('接口方法只能是 public');
            } else {
                $this->match(TokenKind::KwPublic);
            }
            if ($this->match(TokenKind::KwStatic)) {
                $this->errHere('接口不支持静态方法');
            }
            $this->expect(TokenKind::KwFunction, "'function'");
            $mname = $this->expect(TokenKind::Ident, '方法名')->lit;
            $params = $this->parseParamList();
            $ret = $this->match(TokenKind::Colon) ? $this->parseReturnType() : null;
            $this->expect(TokenKind::Semicolon, "';'（接口方法只有签名，没有方法体）");
            $methods[] = new InterfaceMethod($mname, $params, $ret);
        }
        $this->expect(TokenKind::Rbrace, "'}'");
        $decl = new InterfaceDecl($nameTok->lit, $extends, $methods);
        $decl->pos = $nameTok->pos;
        return $decl;
    }

    /** 顶层常量：const [TYPE] NAME = 字面量;（类型注解可选，与旧版一致）。 */
    private function parseConstRest(): ConstDecl
    {
        $kwTok = $this->peek();
        $typeRef = $this->peekIsConstTypeStart() ? $this->parseTypeRef() : null;
        $nameTok = $this->expect(TokenKind::Ident, '常量名');
        $this->expect(TokenKind::Eq, "'='");
        $value = $this->parseUnary(); // 字面量 + 一元（Checker 校验）
        $this->expect(TokenKind::Semicolon, "';'");
        $decl = new ConstDecl($nameTok->lit, $typeRef, $value);
        $decl->pos = $kwTok->pos;
        return $decl;
    }

    /** const 声明处是否有类型注解：内置类型关键字。 */
    private function peekIsConstTypeStart(): bool
    {
        $kind = $this->peekKind();
        return in_array($kind, [TokenKind::KwInt, TokenKind::KwFloat, TokenKind::KwI8,
            TokenKind::KwI16, TokenKind::KwI32, TokenKind::KwI64, TokenKind::KwU8,
            TokenKind::KwU16, TokenKind::KwU32, TokenKind::KwU64, TokenKind::KwF32,
            TokenKind::KwF64, TokenKind::KwBool, TokenKind::KwString], true);
    }

    private function parseFunctionRest(): object
    {
        $nameTok = $this->expect(TokenKind::Ident, '函数名');
        $params = $this->parseParamList();
        $ret = $this->match(TokenKind::Colon) ? $this->parseReturnType() : null;
        $body = $this->parseBracedBlock();
        $decl = new FunctionDecl($nameTok->lit, $params, $ret, $body);
        $decl->pos = $nameTok->pos;
        return $decl;
    }

    /** @return list<Param> */
    private function parseParamList(): array
    {
        $this->expect(TokenKind::Lparen, "'('");
        $params = [];
        if (!$this->is(TokenKind::Rparen)) {
            while (true) {
                $typeRef = $this->parseTypeRef();
                $name = substr($this->expect(TokenKind::Var, '参数名')->lit, 1);
                $hasDefault = false;
                $default = null;
                if ($this->match(TokenKind::Eq)) {
                    $hasDefault = true;
                    $default = $this->parseExpr();
                }
                $params[] = new Param($typeRef, $name, $hasDefault, $default);
                if (!$this->match(TokenKind::Comma)) {
                    break;
                }
            }
        }
        $this->expect(TokenKind::Rparen, "')'");
        return $params;
    }

    private function parseClassRest(bool $isFinal, bool $isAbstract): object
    {
        $nameTok = $this->expect(TokenKind::Ident, '类名');
        $name = $nameTok->lit;
        $extends = $this->match(TokenKind::KwExtends)
            ? $this->resolveClassName($this->parseQualifiedName())
            : null;
        $implements = [];
        if ($this->match(TokenKind::KwImplements)) {
            do {
                $implements[] = $this->resolveClassName($this->parseQualifiedName());
            } while ($this->match(TokenKind::Comma));
        }
        $this->expect(TokenKind::Lbrace, "'{'");
        [$props, $methods, $classConsts] = $this->parseMemberList();
        $this->expect(TokenKind::Rbrace, "'}'");
        $decl = new ClassDecl($name, $extends, $props, $methods, $classConsts, $implements, $isFinal, $isAbstract);
        $decl->pos = $nameTok->pos;
        return $decl;
    }

    /**
     * 匿名类表达式 `new class [(args)] [extends X] implements A [, B ...] { members }`
     * （`class` 已由调用方确认，尚未消费）。
     *
     * 「升格」：Parser 就地构造一个合成命名的普通 ClassDecl，NewExpr 引用其合成名；
     * 下游（Checker / Gen）与普通 `new 类名(...)` 走同一通路。
     * 强制 `implements`：匿名类 = 就地写的接口实现，必须至少实现一个具名接口。
     */
    private function parseAnonClass(): NewExpr
    {
        $classTok = $this->expect(TokenKind::KwClass, "'class'");
        $args = [];
        if ($this->match(TokenKind::Lparen)) {
            $args = $this->parseArgs();
        }
        $extends = $this->match(TokenKind::KwExtends)
            ? $this->resolveClassName($this->parseQualifiedName())
            : null;
        $implements = [];
        if ($this->match(TokenKind::KwImplements)) {
            do {
                $implements[] = $this->resolveClassName($this->parseQualifiedName());
            } while ($this->match(TokenKind::Comma));
        }
        if ($implements === []) {
            $this->errHere('匿名类必须 implements 至少一个接口（匿名类 = 就地的接口实现；本语言没有 object 那样的万能擦除写头）');
        }
        $this->expect(TokenKind::Lbrace, "'{'");
        [$props, $methods, $classConsts] = $this->parseMemberList();
        $this->expect(TokenKind::Rbrace, "'}'");
        $name = '_anon_class_' . (++$this->anonClassSeq);
        $decl = new ClassDecl($name, $extends, $props, $methods, $classConsts, $implements, false, false);
        $decl->pos = $classTok->pos;
        $decl->isAnon = true;
        $this->anonClassDecls[] = $decl;
        return new NewExpr($name, $args);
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
            $isAbstractMember = false;
            $isFinalMember = false;
            // 成员修饰符（任意顺序：vis / static / abstract / final）
            while (true) {
                if ($this->match(TokenKind::KwPublic)) {
                    $vis = 'public';
                } elseif ($this->match(TokenKind::KwPrivate)) {
                    $vis = 'private';
                } elseif ($this->match(TokenKind::KwProtected)) {
                    $vis = 'protected';
                } elseif ($this->match(TokenKind::KwStatic)) {
                    $isStatic = true;
                } elseif ($this->match(TokenKind::KwAbstract)) {
                    $isAbstractMember = true;
                } elseif ($this->match(TokenKind::KwFinal)) {
                    $isFinalMember = true;
                } else {
                    break;
                }
            }

            if ($this->match(TokenKind::KwConst)) {
                if ($isAbstractMember) {
                    $this->errHere('abstract 不能修饰类常量（PHP 亦不允许）');
                }
                if ($isFinalMember && $vis === 'private') {
                    // 对齐 PHP（zend_compile.c:9035）：private 常量对其它类不可见，final 无意义
                    $this->errHere('private 常量不能声明 final（对其它类不可见，final 无意义）');
                }
                // final 类常量：PHP 8.1+ 语法；本语言常量本就不可被子类重定义，语义天然满足
                // 类常量：类型必填（与旧版一致）
                $typeRef = $this->parseTypeRef();
                $cnameTok = $this->expect(TokenKind::Ident, '常量名');
                $this->expect(TokenKind::Eq, "'='");
                $value = $this->parseExpr();
                $this->expect(TokenKind::Semicolon, "';'");
                $cc = new ClassConstDecl($vis, $typeRef, $cnameTok->lit, $value);
                $cc->pos = $typeRef->pos;
                $classConsts[] = $cc;
                continue;
            }

            if ($this->match(TokenKind::KwFunction)) {
                $mnameTok = $this->expect(TokenKind::Ident, '方法名');
                $params = $this->parseParamList();
                $ret = $this->match(TokenKind::Colon) ? $this->parseReturnType() : null;
                if ($isAbstractMember) {
                    // 抽象方法：声明以 ';' 结束，无函数体
                    $this->expect(TokenKind::Semicolon, "';'（抽象方法无函数体）");
                    $body = [];
                } else {
                    $body = $this->parseBracedBlock();
                }
                $method = new ClassMethod($vis, $isStatic, $mnameTok->lit, $params, $ret, $body, $isAbstractMember, $isFinalMember);
                $method->pos = $mnameTok->pos;
                $methods[] = $method;
                continue;
            }

            if ($isAbstractMember) {
                $this->errHere('abstract 只能修饰方法');
            }
            // final 属性：PHP 8.4+ 语法；本语言本就禁止属性遮蔽，语义天然满足
            $typeRef = $this->parseTypeRef();
            $pname = substr($this->expect(TokenKind::Var, '属性名')->lit, 1);
            $hasDefault = false;
            $default = null;
            if ($this->match(TokenKind::Eq)) {
                $hasDefault = true;
                $default = $this->parseExpr();
            }
            $this->expect(TokenKind::Semicolon, "';'");
            $prop = new ClassProp($vis, $isStatic, $typeRef, $pname, $hasDefault, $default);
            $prop->pos = $typeRef->pos;
            $props[] = $prop;
        }
        return [$props, $methods, $classConsts];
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
                $this->errHere('?? 是非法的重复前缀（可空类型不存在嵌套）');
                $this->next();
                return new TypeRef('<error>')->withPos($t->pos);
            }
            if (!$nt->kind->isTypeStart()) {
                $this->errHere("'?' 后必须跟类型");
                $this->next();
                return new TypeRef('<error>')->withPos($t->pos);
            }
            $nullable = true;
        }

        $ref = $this->parseTypePrimary($afterBang);

        // T[] 数组后缀（可连用：int[][]）
        while ($this->is(TokenKind::Lbracket)) {
            $this->next();
            $this->expect(TokenKind::Rbracket, "']'（T[] 数组后缀）");
            $ref = new TypeRef('array', $ref);
        }

        if ($nullable) {
            if ($ref->name === 'void') {
                $this->errHere('?void 不成立（void 不是值类型）');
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
            return $this->parseTypeRef();
        }
        $this->next();
        if (!$this->peek()->kind->isTypeStart()) {
            // `: !` 简写 = !void（后随函数体 / 抽象方法分号）
            return new TypeRef('void', null, false, true)->withPos($t->pos);
        }
        $ref = $this->parseTypeRef(afterBang: true);
        return new TypeRef($ref->name, $ref->elem, $ref->nullable, true, $ref->fnParams, $ref->fnRet)->withPos($t->pos);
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
            TokenKind::KwSelf => 'self', // : self 链式返回（Checker 解析为声明类）
            default => null,
        };
        if ($simple !== null) {
            $this->next();
            return new TypeRef($simple)->withPos($t->pos);
        }

        if ($kind === TokenKind::KwFn) {
            return $this->parseFnTypeRef();
        }

        if ($kind === TokenKind::Question) {
            // ?!int / 裸 ? 出现在 T 位置
            $this->errHere($afterBang ? '! 与 ? 不能组合（!?int 非法）' : '? 与 ! 不能组合（?!int 非法）');
            $this->next();
            return new TypeRef('<error>')->withPos($t->pos);
        }
        if ($kind === TokenKind::Not) {
            $this->errHere('! 只能出现在返回类型位置（: !T）');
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
            // self 返回类型：保留原名，Checker 解析为当前类（: self 链式返回）
            if ($name === 'self') {
                return new TypeRef('self')->withPos($t->pos);
            }
            while ($this->is(TokenKind::Backslash)) {
                $this->next();
                $name .= '\\' . $this->expect(TokenKind::Ident, '名字')->lit;
            }
            return new TypeRef($this->resolveClassName($name))->withPos($t->pos);
        }

        $this->errHere('期望类型');
        $this->next();
        return new TypeRef('<error>')->withPos($t->pos);
    }

    /** fn(T, U): R 函数类型；参数只写类型（不带 $ 变量名）。 */
    private function parseFnTypeRef(): TypeRef
    {
        $t = $this->expect(TokenKind::KwFn, "'fn'");
        $this->expect(TokenKind::Lparen, "'('");
        $params = [];
        if (!$this->is(TokenKind::Rparen)) {
            while (true) {
                if ($this->is(TokenKind::Var)) {
                    $this->errHere('fn 类型参数只写类型，不带 $ 变量名');
                }
                $params[] = $this->parseTypeRef();
                if (!$this->match(TokenKind::Comma)) {
                    break;
                }
            }
        }
        $this->expect(TokenKind::Rparen, "')'");
        $this->expect(TokenKind::Colon, "':'（fn 类型必须写返回类型）");
        $ret = $this->parseTypeRef();
        return new TypeRef('fn', null, false, false, $params, $ret)->withPos($t->pos);
    }
}
