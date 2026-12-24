<?php

declare(strict_types=1);

namespace Tphp\Checker;

use Tphp\Ast\decl\ClassDecl;
use Tphp\Ast\decl\ConstDecl;
use Tphp\Ast\decl\EnumDecl;
use Tphp\Ast\decl\FunctionDecl;
use Tphp\Ast\decl\InterfaceDecl;
use Tphp\Ast\Expr;
use Tphp\Ast\File;
use Tphp\Ast\expr\ArrayLit;
use Tphp\Ast\expr\AssignExpr;
use Tphp\Ast\expr\BinaryExpr;
use Tphp\Ast\expr\BoolLit;
use Tphp\Ast\expr\CallExpr;
use Tphp\Ast\expr\CastExpr;
use Tphp\Ast\expr\ClosureExpr;
use Tphp\Ast\expr\FloatLit;
use Tphp\Ast\expr\ForExpr;
use Tphp\Ast\expr\IfExpr;
use Tphp\Ast\expr\IndexExpr;
use Tphp\Ast\expr\InterpStr;
use Tphp\Ast\expr\InvokeExpr;
use Tphp\Ast\expr\IntLit;
use Tphp\Ast\expr\MatchExpr;
use Tphp\Ast\expr\MethodCall;
use Tphp\Ast\expr\NewExpr;
use Tphp\Ast\expr\NullLit;
use Tphp\Ast\expr\OrExpr;
use Tphp\Ast\expr\PostfixExpr;
use Tphp\Ast\expr\PropFetch;
use Tphp\Ast\expr\StaticCall;
use Tphp\Ast\expr\StaticConst;
use Tphp\Ast\expr\StrLit;
use Tphp\Ast\expr\TernaryExpr;
use Tphp\Ast\expr\UnaryExpr;
use Tphp\Ast\stmt\BlockStmt;
use Tphp\Ast\stmt\ExprStmt;
use Tphp\Ast\stmt\ForStmt;
use Tphp\Ast\stmt\IfStmt;
use Tphp\Ast\stmt\LocalConstStmt;
use Tphp\Ast\stmt\LocalDecl;
use Tphp\Ast\stmt\ReturnStmt;
use Tphp\Ast\stmt\Stmt;
use Tphp\Table\ClassSymbol;
use Tphp\Table\ConstSymbol;
use Tphp\Table\FnSymbol;
use Tphp\Table\InterfaceSymbol;
use Tphp\Table\ParamSymbol;
use Tphp\Table\Scope;
use Tphp\Table\VarSymbol;
use Tphp\Token\Pos;
use Tphp\Token\TokenKind;
use Tphp\Type\Type;
use Tphp\Gen\Names;

/** 第一遍：收集符号（类 → 成员 → 函数），第二遍：检查函数体。 */
trait CheckDeclTrait
{
    /** 方法注册计数器（决定方法体检查与函数生成顺序）。 */
    private int $methodOrdinal = 0;

    /** 文件命名空间前缀：'' 表示全局。 */
    private function fqPrefix(File $file): string
    {
        return $file->namespace !== '' ? $file->namespace . '\\' : '';
    }

    /** 注册 C 符号名（跨命名空间查重）。 */
    private function registerCSymbol(string $cName, string $phpName, ?Pos $pos): void
    {
        if (!$this->table->registerCSymbol($cName, $phpName)) {
            $other = $this->table->cNames[$cName];
            $this->error(
                "C symbol name conflict: '{$cName}' is already taken by {$other} ({$phpName} has the same name, please rename)",
                $pos,
            );
        }
    }

    /** @param list<File> $files */
    private function collectClasses(array $files): void
    {
        foreach ($files as $file) {
            $prefix = $this->fqPrefix($file);
            foreach ($file->decls as $decl) {
                if (!$decl instanceof ClassDecl) {
                    continue;
                }
                $fq = $prefix . $decl->name;
                if (isset($this->table->classes[$fq]) || isset($this->table->ifaces[$fq])) {
                    $this->error("class '{$fq}' is defined more than once", $decl->pos);
                    continue;
                }
                // Json 内建库优先（架构行为，见 doc/ops/compiler.md）：use Json; 激活后用户类不得占用 Json 名
                if ($fq === 'Json' && $this->jsonLibLoaded()) {
                    $this->error("class 'Json' conflicts with the installed Json base library; please rename your class", $decl->pos);
                }
                if (str_starts_with($decl->name, 'C_')) {
                    $this->error('names starting with C_ are reserved for C interop (spec 18)', $decl->pos);
                    continue;
                }
                $sym = new ClassSymbol($fq, $this->table->allocClassCode(), null, $decl->pos);
                if ($decl->isStruct) {
                    $sym->isStruct = true;
                }
                $this->table->addClass($sym);
                $this->registerCSymbol(($decl->isStruct ? 'tphp_struct_' : 'tphp_class_') . Type::mangleName($fq), $fq, $decl->pos);
            }
        }
    }

    /** @param list<File> $files */
    private function collectInterfaces(array $files): void
    {
        // pass 1：注册接口名（FQ）
        foreach ($files as $file) {
            $prefix = $this->fqPrefix($file);
            foreach ($file->decls as $decl) {
                if (!$decl instanceof InterfaceDecl) {
                    continue;
                }
                $fq = $prefix . $decl->name;
                if (isset($this->table->ifaces[$fq]) || isset($this->table->classes[$fq])) {
                    $this->error("interface '{$fq}' is defined more than once or conflicts with a class name", $decl->pos);
                    continue;
                }
                if (str_starts_with($decl->name, 'C_')) {
                    $this->error('names starting with C_ are reserved for C interop (spec 18)', $decl->pos);
                    continue;
                }
                $sym = new InterfaceSymbol($fq, $this->table->allocClassCode(), $decl->pos);
                $this->table->addInterface($sym);
                $this->registerCSymbol('tphp_itab_' . Type::mangleName($fq), $fq, $decl->pos);
            }
        }

        // pass 2：解析 extends 链（检测循环）
        foreach ($files as $file) {
            foreach ($file->decls as $decl) {
                if (!$decl instanceof InterfaceDecl) {
                    continue;
                }
                $fq = $this->fqPrefix($file) . $decl->name;
                $sym = $this->table->ifaces[$fq];
                foreach ($decl->extends as $parentName) {
                    $parent = $this->table->ifaces[$parentName] ?? null;
                    if ($parent === null) {
                        $this->error("parent interface '{$parentName}' does not exist", $decl->pos);
                    } elseif ($parent === $sym || $parent->isSubinterfaceOf($sym)) {
                        $this->error("interface '{$fq}' has circular inheritance", $decl->pos);
                    } else {
                        $sym->extends[] = $parent;
                    }
                }
            }
        }

        // pass 3：方法签名
        foreach ($files as $file) {
            $prefix = $this->fqPrefix($file);
            foreach ($file->decls as $decl) {
                if (!$decl instanceof InterfaceDecl) {
                    continue;
                }
                $sym = $this->table->ifaces[$prefix . $decl->name];
                foreach ($decl->methods as $method) {
                    if (isset($sym->methods[$method->name]) || isset($sym->staticMethods[$method->name])) {
                        $this->error("interface method '{$method->name}' is defined more than once", $sym->pos);
                        continue;
                    }
                    $fn = new FnSymbol($method->name, $method->ret?->pos);
                    // 接口中的 self 指实现类（延迟绑定，规范 13 章）：签名记录为接口码，
                    // 经接口调用时静态类型为接口本身；实现类签名匹配时按实现类码比对
                    if ($method->ret !== null && $method->ret->name === 'self') {
                        $fn->ret = $sym->code;
                        $fn->retIsSelf = true;
                    } else {
                        $fn->ret = $method->ret !== null ? $this->resolveTypeRef($method->ret) : Type::I_VOID;
                    }
                    $fn->mayPanic = $method->ret->mayPanic ?? false;
                    $this->registerParams($fn, $method->params);
                    if ($method->isStatic) {
                        $sym->staticMethods[$method->name] = $fn; // 静态方法不进 itab
                    } else {
                        $sym->methods[$method->name] = $fn;
                    }
                }
                // 常量与属性契约（规范 13 章；常量值仅支持标量字面量——接口先于枚举收集）
                foreach ($decl->consts as $cc) {
                    $this->registerIfaceConst($sym, $cc);
                }
                foreach ($decl->props as $prop) {
                    $this->registerIfaceProp($sym, $prop);
                }
            }
        }
    }

    /** @param list<File> $files */
    private function collectConsts(array $files): void
    {
        foreach ($files as $file) {
            $prefix = $this->fqPrefix($file);
            foreach ($file->decls as $decl) {
                if (!$decl instanceof ConstDecl) {
                    continue;
                }
                $fq = $prefix . $decl->name;
                if (isset($this->table->consts[$fq])) {
                    $this->error("constant '{$fq}' is defined more than once", $decl->pos);
                    continue;
                }
                // 规范 07 章：常量名首字母必须大写（首字母小写的标识符按变量处理）
                // 标识符在 Scanner 层即 ASCII，首字符取单字节即可（不引入 mbstring 依赖）
                $first = $decl->name[0];
                if (ctype_lower($first)) {
                    $this->error("constant name '{$decl->name}' must start with an uppercase letter (identifiers starting with a lowercase letter are treated as variables)", $decl->pos);
                    continue;
                }
                if ($decl->typeRef === null && $decl->value === null) {
                    // 规范 07 章：无类型无值 → 编译错误
                    $this->error("constant '{$decl->name}' must have a value or declare a type with :", $decl->pos);
                    continue;
                }
                $type = $decl->typeRef !== null
                    ? $this->resolveTypeRef($decl->typeRef)
                    : $this->inferLiteralType($decl->value);
                if (!$this->validConstType($type, $decl->typeRef !== null, $decl->pos)) {
                    continue;
                }
                if ($decl->value !== null && !$this->literalMatchesType($decl->value, $type)) {
                    $inner = $decl->value;
                    while ($inner instanceof UnaryExpr && in_array($inner->op, [TokenKind::Minus, TokenKind::Plus, TokenKind::Tilde], true)) {
                        $inner = $inner->expr;
                    }
                    if ($inner instanceof IntLit && $this->table->isIntLike($type) && $this->decLitDigits($inner) !== null) {
                        $this->error(
                            'constant integer value out of range for ' . $this->table->displayName($type),
                            $decl->value->pos,
                        );
                    } else {
                        $this->error(
                            "constant value type does not match {$this->table->displayName($type)}",
                            $decl->value->pos,
                        );
                    }
                }
                $this->table->consts[$fq] = new ConstSymbol($fq, $type, $decl->value, pos: $decl->pos);
                $this->registerCSymbol('TPHP_CONST_' . strtoupper(Type::mangleName($fq)), $fq, $decl->pos);
            }
        }
    }

    /**
     * 常量类型合法性：标量（int/float/bool/string 及 c.* 标量别名）与数组（规范 07 章，
     * 2026-11-30 修订：对象不是常量的合法类型）。
     */
    private function validConstType(int $type, bool $explicit, ?Pos $pos): bool
    {
        if ($type === Type::NONE) {
            return false; // 类型解析已报错
        }
        if ($this->table->isNullable($type)) {
            // 规范 14 章：常量值不可变，null 常量没有意义
            $this->error('constants cannot be nullable (const X:?int = null does not compile)', $pos);
            return false;
        }
        if ($this->table->isArray($type)) {
            return true; // 数组常量：运行期惰性构建 + 只读冻结（frozen 标志）
        }
        if ($this->table->isScalar($type)) {
            return true;
        }
        $this->error('constant type must be a scalar or array (objects are not valid constant types, use an enum for named object collections)', $pos);
        return false;
    }

    /** 从字面量推断常量类型（无值为 NONE → 已由调用方报错）。 */
    private function inferLiteralType(?Expr $e): int
    {
        if ($e === null) {
            return Type::NONE;
        }
        if ($e instanceof IntLit) {
            return $this->intLitBandType($e);
        }
        if ($e instanceof FloatLit) {
            return Type::I_F64;
        }
        if ($e instanceof StrLit) {
            return Type::I_STRING;
        }
        if ($e instanceof BoolLit) {
            return Type::I_BOOL;
        }
        if ($e instanceof UnaryExpr && $e->op === TokenKind::Minus && $e->expr instanceof IntLit) {
            // 负字面量按值归型：-2147483648 → int(i32)、-9223372036854775808 → i64
            return $this->negDecLitType($e->expr, $e->pos) ?? $this->inferLiteralType($e->expr);
        }
        if ($e instanceof UnaryExpr && in_array($e->op, [TokenKind::Plus, TokenKind::Tilde], true)) {
            return $this->inferLiteralType($e->expr);
        }
        if ($e instanceof ArrayLit) {
            return $this->inferArrayConstType($e);
        }
        return Type::NONE;
    }

    /**
     * 数组常量的元素类型推断：字面量元素公共类型；元素必须是字面量（标量/嵌套数组字面量）。
     */
    private function inferArrayConstType(ArrayLit $e): int
    {
        if ($e->items === []) {
            return Type::NONE; // 空数组常量需要显式类型（无上下文可推）
        }
        $elem = null;
        foreach ($e->items as $item) {
            if (!$this->isConstLiteral($item)) {
                $this->error('elements of array constants must be literals (scalars or nested array literals)', $item->pos);
                return Type::NONE;
            }
            $t = $this->inferLiteralType($item);
            if ($t === Type::NONE) {
                return Type::NONE;
            }
            $elem = $elem === null ? $t : $this->commonType($elem, $t);
            if ($elem === Type::NONE) {
                $this->error('array constant element types are inconsistent', $item->pos);
                return Type::NONE;
            }
        }
        if ($elem === Type::I_VOID || $this->table->isNullable($elem) || $elem === Type::I_NULL) {
            $this->error('array constant elements cannot be nullable or void', $e->pos);
            return Type::NONE;
        }
        $type = $this->table->arrayOf($elem);
        $e->type = $type; // 回填节点类型（Gen 构建体内层复用）
        return $type;
    }

    /** 常量字面量：标量字面量 / 数组字面量（递归）。 */
    private function isConstLiteral(Expr $e): bool
    {
        if ($e instanceof ArrayLit) {
            foreach ($e->items as $item) {
                if (!$this->isConstLiteral($item)) {
                    return false;
                }
            }
            return true;
        }
        return $this->isLiteralScalar($e);
    }

    /** @param list<File> $files */
    private function collectMembers(array $files): void
    {
        // 先解析继承关系（全部类名已注册）
        foreach ($files as $file) {
            $prefix = $this->fqPrefix($file);
            foreach ($file->decls as $decl) {
                if (!$decl instanceof ClassDecl) {
                    continue;
                }
                $sym = $this->table->classes[$prefix . $decl->name];
                if ($decl->extends !== null) {
                    $parent = $this->table->classes[$decl->extends] ?? null;
                    if ($parent === null) {
                        $this->error("parent class '{$decl->extends}' does not exist", $decl->pos);
                    } elseif ($parent === $sym || $parent->isSubclassOf($sym)) {
                        $this->error("class '{$decl->name}' has circular inheritance", $decl->pos);
                    } else {
                        $sym->parent = $parent;
                    }
                }
            }
        }

        foreach ($files as $file) {
            $prefix = $this->fqPrefix($file);
            foreach ($file->decls as $decl) {
                if (!$decl instanceof ClassDecl) {
                    continue;
                }
                $sym = $this->table->classes[$prefix . $decl->name];
                // 解析 implements（接口已在 collectInterfaces 注册）
                foreach ($decl->implements as $ifaceName) {
                    $iface = $this->table->ifaces[$ifaceName] ?? null;
                    if ($iface === null) {
                        $this->error("interface '{$ifaceName}' does not exist", $decl->pos);
                        continue;
                    }
                    $sym->implements[] = $iface;
                }
                foreach ($decl->classConsts as $cc) {
                    $this->registerClassConst($sym, $cc);
                }
                foreach ($decl->props as $prop) {
                    $this->registerProp($sym, $prop);
                }
                foreach ($decl->methods as $method) {
                    $this->curClass = $sym; // : self 等类型解析需要类上下文
                    $this->registerMethod($sym, $method);
                    $this->curClass = null;
                }
                $this->buildVtable($sym);
            }
        }

        // implements 校验：所需接口方法必须存在且签名一致
        foreach ($files as $file) {
            foreach ($file->decls as $decl) {
                if ($decl instanceof ClassDecl) {
                    $sym = $this->table->classes[$this->fqPrefix($file) . $decl->name] ?? null;
                    if ($sym !== null) {
                        $this->validateImplements($sym);
                    }
                }
            }
        }
    }

    /** 类沿继承链实现的全部接口（含接口 extends 闭包）。 @return array<string, InterfaceSymbol> */
    private function requiredInterfaces(ClassSymbol $class): array
    {
        $out = [];
        for ($c = $class; $c !== null; $c = $c->parent) {
            foreach ($c->implements as $iface) {
                foreach ($iface->extendsClosure() as $name => $ancestor) {
                    $out[$name] = $ancestor;
                }
            }
        }
        return $out;
    }

    /** 诊断用的类名（匿名类显示为「匿名类」，不泄漏合成名）。 */
    private function clsLabel(ClassSymbol $sym): string
    {
        return $sym->displayName ?? $sym->name;
    }

    private function validateImplements(ClassSymbol $sym): void
    {
        foreach ($this->requiredInterfaces($sym) as $iface) {
            foreach ($iface->orderedMethods() as $name => $sig) {
                $fn = $sym->findMethod($name);
                if ($fn === null) {
                    $this->error(
                        "class {$this->clsLabel($sym)} implements interface {$iface->name} but is missing method {$name}()",
                        $sig->pos,
                    );
                    continue;
                }
                if (!$this->signaturesMatch($fn, $sig, $sym)) {
                    $this->error(
                        "signature of {$name}() in class {$this->clsLabel($sym)} does not match interface {$iface->name}",
                        $fn->pos,
                    );
                }
            }
            // 接口静态方法（规范 13 章）：实现类必须提供同签名 public static 方法
            foreach ($iface->staticMethods as $name => $sig) {
                $fn = $sym->findMethod($name);
                if ($fn === null || !$fn->isStatic) {
                    $this->error(
                        "class {$this->clsLabel($sym)} implements interface {$iface->name} but is missing static method {$name}()",
                        $sig->pos,
                    );
                    continue;
                }
                if (!$this->signaturesMatch($fn, $sig, $sym)) {
                    $this->error(
                        "signature of static {$name}() in class {$this->clsLabel($sym)} does not match interface {$iface->name}",
                        $fn->pos,
                    );
                }
            }
            // 常量覆盖（规范 13 章：实现类可覆盖接口常量，类型不能变、可见性必须 public）
            foreach ($iface->consts as $iname => $iconst) {
                $own = $sym->consts[$iname] ?? null;
                if ($own === null) {
                    continue;
                }
                if ($own->type !== $iconst->type) {
                    $this->error(
                        "type of constant {$iname} overriding interface {$iface->name} must be the same: interface has "
                        . $this->table->displayName($iconst->type)
                        . ', implementing class has ' . $this->table->displayName($own->type),
                        $own->pos,
                    );
                }
                if ($own->vis !== 'public') {
                    $this->error(
                        "visibility of constant {$iname} overriding interface {$iface->name} must be public (cannot be narrowed)",
                        $own->pos,
                    );
                }
            }
            // 属性契约（规范 13 章：实现类必须提供——未声明时按接口契约合成，
            // 类型/默认值取自接口；用户裁决 2026-11-30「沿用接口默认值」）
            foreach ($iface->props as $pname => $ip) {
                $own = $sym->findProp($pname);
                if ($own === null) {
                    $v = new VarSymbol($pname, $ip['type'], $ip['pos'], 'public', false, $ip['hasDefault'], $ip['default']);
                    $v->owner = $sym;
                    $sym->props[$pname] = $v;
                    continue;
                }
                if ($own->type !== $ip['type']) {
                    $this->error(
                        "type of property \${$pname} in the implementing class does not match contract of interface {$iface->name}: contract is "
                        . $this->table->displayName($ip['type'])
                        . ', implementing class has ' . $this->table->displayName($own->type),
                        $own->pos,
                    );
                }
            }
        }
    }

    private function signaturesMatch(FnSymbol $impl, FnSymbol $sig, ClassSymbol $class): bool
    {
        if (count($impl->params) !== count($sig->params)) {
            return false;
        }
        // 接口方法 : self（延迟绑定）：实现类返回类型须为实现类自身
        if ($sig->retIsSelf) {
            if ($impl->ret !== $class->code) {
                return false;
            }
        } elseif ($impl->ret !== $sig->ret) {
            return false;
        }
        foreach ($impl->params as $i => $param) {
            if ($param->type !== $sig->params[$i]->type) {
                return false;
            }
        }
        return true;
    }

    private function registerClassConst(ClassSymbol $sym, object $cc): void
    {
        $pos = $cc->typeRef->pos ?? $cc->pos;
        // 规范 12 章：类常量名首字母必须大写
        // 标识符在 Scanner 层即 ASCII，首字符取单字节即可（不引入 mbstring 依赖）
        $first = $cc->name[0];
        if (ctype_lower($first)) {
            $this->error("class constant '{$cc->name}' must start with an uppercase letter", $pos);
            return;
        }
        if (isset($sym->consts[$cc->name])) {
            $this->error("class constant '{$cc->name}' is defined more than once in class {$this->clsLabel($sym)}", $pos);
            return;
        }
        $inherited = $sym->findConst($cc->name); // 规范 12 章：子类可覆盖父类常量（类型必须相同）
        // 枚举 case 引用常量（规范 11 章：public Color DEFAULT = Color::Red）
        if ($cc->value instanceof StaticConst) {
            $refClass = $this->resolveStaticClass($cc->value->class);
            if ($refClass === null) {
                return; // resolveStaticClass 已报错
            }
            if (!$refClass->isEnum || $refClass->findEnumCase($cc->value->name) === null) {
                $this->error("constant value must reference an enum case (e.g. {$refClass->name}::CaseName)", $cc->value->pos);
                return;
            }
            $type = $cc->typeRef !== null ? $this->resolveTypeRef($cc->typeRef) : $refClass->code;
            if ($type !== $refClass->code) {
                $this->error(
                    "constant type {$this->table->displayName($type)} does not match enum {$refClass->name} that owns the case",
                    $pos,
                );
                return;
            }
            $cc->value->isEnumCase = true; // Gen：按单例指针表达式生成
            $this->checkConstOverride($sym, $inherited, $type, $cc->vis, $pos);
            $sym->consts[$cc->name] = new ConstSymbol($cc->name, $type, $cc->value, $cc->vis, $sym, $pos);
            return;
        }
        // 类型可省 → 按值推导（规范 12 章）；类型与值不能同时省略（Parser 已拒）
        if ($cc->typeRef !== null) {
            $type = $this->resolveTypeRef($cc->typeRef);
        } else {
            $type = $this->inferLiteralType($cc->value);
            if ($type === Type::NONE) {
                $this->error('cannot infer constant type (value must be a scalar literal)', $cc->value->pos ?? $pos);
                return;
            }
        }
        if (!$this->validConstType($type, true, $pos)) {
            return;
        }
        // 类常量数组（#5，规范 07/12 章：与普通常量同机制）：Gen 走惰性初始化全局通道
        if ($cc->value !== null && !$this->literalMatchesType($cc->value, $type)) {
            $this->error(
                "class constant value type does not match {$this->table->displayName($type)}",
                $cc->value->pos,
            );
        }
        $this->checkConstOverride($sym, $inherited, $type, $cc->vis, $pos);
        $sym->consts[$cc->name] = new ConstSymbol($cc->name, $type, $cc->value, $cc->vis, $sym, $pos);
    }

    /** 规范 12 章：子类覆盖父类常量时类型必须相同、可见性不可收窄。 */
    private function checkConstOverride(ClassSymbol $sym, ?ConstSymbol $inherited, int $type, string $vis, ?Pos $pos): void
    {
        if ($inherited === null) {
            return;
        }
        if ($inherited->type !== $type) {
            $this->error(
                "type of constant overriding parent class must be the same: parent class has {$this->table->displayName($inherited->type)}"
                . ', this class has ' . $this->table->displayName($type),
                $pos,
            );
        }
        if ($this->visRank($vis) < $this->visRank($inherited->vis)) {
            $this->error(
                "visibility of constant overriding parent class cannot be narrowed: parent class has {$inherited->vis}, this class has {$vis}",
                $pos,
            );
        }
    }

    /** 可见性等级：private(0) < protected(1) < public(2)。 */
    private function visRank(string $vis): int
    {
        return match ($vis) {
            'private' => 0,
            'protected' => 1,
            default => 2,
        };
    }

    /** 接口常量（规范 13 章：public NAME = 值;——实现类可覆盖，经接口名访问恒为接口值）。 */
    private function registerIfaceConst(InterfaceSymbol $sym, object $cc): void
    {
        $pos = $cc->typeRef->pos ?? $cc->pos;
        if (isset($sym->consts[$cc->name])) {
            $this->error("interface constant '{$cc->name}' is defined more than once in interface {$sym->name}", $pos);
            return;
        }
        if ($sym->findConst($cc->name) !== null) {
            $this->error("interface constant '{$cc->name}' conflicts with a constant inherited from a parent interface", $pos);
            return;
        }
        if ($cc->typeRef !== null) {
            $type = $this->resolveTypeRef($cc->typeRef);
        } else {
            $type = $this->inferLiteralType($cc->value);
            if ($type === Type::NONE) {
                $this->error('cannot infer interface constant type (value must be a scalar literal)', $cc->value->pos ?? $pos);
                return;
            }
        }
        if (!$this->validConstType($type, true, $pos)) {
            return;
        }
        if ($cc->value === null) {
            $this->error('interface constant must have a value (type and value cannot both be omitted)', $pos);
            return;
        }
        if (!$this->literalMatchesType($cc->value, $type)) {
            $this->error("interface constant value type does not match {$this->table->displayName($type)}", $cc->value->pos);
        }
        $sym->consts[$cc->name] = new ConstSymbol($cc->name, $type, $cc->value, 'public', null, $pos);
    }

    /** 接口属性契约（规范 13 章：不占存储，实现类提供；对象类型不给默认值）。 */
    private function registerIfaceProp(InterfaceSymbol $sym, object $prop): void
    {
        $pos = $prop->typeRef->pos ?? $prop->pos;
        if (isset($sym->props[$prop->name])) {
            $this->error("interface property '\${$prop->name}' is defined more than once in interface {$sym->name}", $pos);
            return;
        }
        if ($sym->findProp($prop->name) !== null) {
            $this->error("interface property '\${$prop->name}' conflicts with a contract inherited from a parent interface", $pos);
            return;
        }
        if ($prop->typeRef === null) {
            $this->error("interface property '\${$prop->name}' must declare a type (the contract requires an explicit type)", $pos);
            return;
        }
        $type = $this->resolveTypeRef($prop->typeRef);
        if ($prop->hasDefault) {
            // 规范 13 章：不能在接口中初始化对象类型（对象属性无默认值，初始化留给实现类）
            if ($this->table->isClass($type) && !$this->table->classByCode($type)?->isStruct
                || $this->table->isInterface($type)
            ) {
                $this->error("interface property '\${$prop->name}' cannot be initialized with an object type (initialization is left to the implementing class)", $pos);
                return;
            }
            if ($prop->default === null || !$this->isDefaultLiteral($prop->default)) {
                $this->error('interface property default must be a scalar, null, or array literal', $pos);
                return;
            }
            if (!$this->literalMatchesType($prop->default, $type)) {
                $this->error("interface property default type does not match {$this->table->displayName($type)}", $prop->default->pos);
                return;
            }
            $this->annotateDefaultType($prop->default, $type);
        }
        $sym->props[$prop->name] = [
            'type' => $type,
            'hasDefault' => $prop->hasDefault,
            'default' => $prop->default,
            'pos' => $pos,
        ];
    }

    private function registerProp(ClassSymbol $sym, object $prop): void
    {
        $pos = $prop->typeRef->pos ?? $prop->pos;
        if (isset($sym->props[$prop->name])) {
            $this->error("property '{$prop->name}' is defined more than once in class {$this->clsLabel($sym)}", $pos);
            return;
        }
        if ($sym->findProp($prop->name) !== null) {
            $this->error(
                "property '\${$prop->name}' conflicts with a property inherited from the parent class (property shadowing is not allowed in this language)",
                $pos,
            );
            return;
        }
        if ($prop->typeRef === null) {
            if ($sym->isStruct) {
                // 规范 17 章：struct 字段必须有类型（大小编译期确定）
                $this->error("struct field \${$prop->name} must declare a type (value semantics require the size to be known at compile time)", $pos);
                return;
            }
            // 规范 12 章：类型可省略（按值推导）——必须有默认值
            if (!$prop->hasDefault || $prop->default === null) {
                $this->error("property \${$prop->name} must have a default value when the type is omitted (used for inference)", $pos);
                return;
            }
            $type = $this->inferLiteralType($prop->default);
            if ($type === Type::NONE) {
                $this->error("default value of property \${$prop->name} must be a scalar literal (used to infer the type)", $pos);
                return;
            }
        } else {
            $type = $this->resolveTypeRef($prop->typeRef);
            if ($sym->isStruct && $type === $sym->code) {
                // 规范 17 章：struct 按值包含自身无意义（无限大小）
                $this->error("struct field \${$prop->name} cannot contain its own type by value", $pos);
                return;
            }
        }
        if ($prop->hasDefault) {
            if ($prop->default === null || !$this->isDefaultLiteral($prop->default)) {
                $this->error('property default must be a scalar, null, or array literal', $pos);
            } elseif (!$this->literalMatchesType($prop->default, $type)) {
                $this->error(
                    "property default type does not match {$this->table->displayName($type)}",
                    $prop->default->pos,
                );
            } else {
                $this->annotateDefaultType($prop->default, $type);
            }
        }
        $var = new VarSymbol($prop->name, $type, $pos, $prop->vis, $prop->isStatic);
        $var->hasDefault = $prop->hasDefault;
        $var->default = $prop->default;
        $var->owner = $sym;
        $sym->props[$prop->name] = $var;
    }

    private function registerMethod(ClassSymbol $sym, object $method): void
    {
        if ($sym->isStruct && $method->name === '__destruct') {
            $this->error('struct cannot define __destruct (value semantics have no reference counting, spec 17)', $method->pos);
            return;
        }
        if (isset($sym->methods[$method->name])) {
            $this->error("method '{$method->name}' is defined more than once in class {$this->clsLabel($sym)}", $method->ret?->pos);
            return;
        }
        $fn = new FnSymbol(
            $method->name,
            $method->ret?->pos,
            isMethod: true,
            ownerClass: $sym,
            isStatic: $method->isStatic,
            isCtor: $method->name === '__construct',
            isDtor: $method->name === '__destruct',
            vis: $method->vis,
        );
        $fn->ret = $method->ret !== null ? $this->resolveTypeRef($method->ret) : Type::I_VOID;
        $fn->mayPanic = $method->ret->mayPanic ?? false;
        $this->registerParams($fn, $method->params);
        $fn->body = $method->body;
        $fn->ordinal = ++$this->methodOrdinal;
        $sym->methods[$method->name] = $fn;
    }

    /** @param list<object> $params */
    private function registerParams(FnSymbol $fn, array $params): void
    {
        $seen = [];
        foreach ($params as $param) {
            if (isset($seen[$param->name])) {
                $this->error("parameter '\${$param->name}' is duplicated", $param->typeRef->pos);
                continue;
            }
            $seen[$param->name] = true;
            $type = $this->resolveTypeRef($param->typeRef);
            if ($type === Type::I_VOID) {
                $this->error('parameter type cannot be void', $param->typeRef->pos);
            }
            if ($param->hasDefault) {
                if ($param->default === null || !$this->isDefaultLiteral($param->default)) {
                    $this->error('parameter default must be a scalar, null, or array literal', $param->typeRef->pos);
                } elseif (!$this->literalMatchesType($param->default, $type)) {
                    $this->error(
                        "parameter default type does not match {$this->table->displayName($type)}",
                        $param->typeRef->pos,
                    );
                } else {
                    $this->annotateDefaultType($param->default, $type);
                }
            }
            $sym = new ParamSymbol($type, $param->name, $param->hasDefault, $param->default, $param->typeRef->pos);
            $sym->byRef = $param->byRef;
            if ($param->isVariadic) {
                if ($type === Type::NONE || $type === Type::I_VOID || $this->table->isNullable($type)) {
                    $this->error('invalid variadic parameter type (cannot be void or a nullable type)', $param->typeRef->pos);
                }
                // 函数体内按数组访问（规范 04 章）；实参校验用元素类型
                $sym->isVariadic = true;
                $sym->variadicElem = $type;
                $sym->type = $this->table->arrayOf($type);
            }
            $fn->params[] = $sym;
        }
    }

    /** 枚举类：注册符号、校验 case（无自动赋值、值唯一）、注册方法/常量/接口与合成方法。 */
    private function collectEnums(array $files): void
    {
        foreach ($files as $file) {
            $prefix = $this->fqPrefix($file);
            foreach ($file->decls as $decl) {
                if (!$decl instanceof EnumDecl) {
                    continue;
                }
                $fq = $prefix . $decl->name;
                if (isset($this->table->classes[$fq])) {
                    $this->error("class/enum '{$decl->name}' is defined more than once", $decl->pos);
                    continue;
                }
                if (str_starts_with($decl->name, 'C_')) {
                    $this->error('names starting with C_ are reserved for C interop (spec 18)', $decl->pos);
                    continue;
                }
                $sym = new ClassSymbol($fq, $this->table->allocClassCode(), pos: $decl->pos);
                $sym->isEnum = true;
                if ($decl->backing !== null) {
                    $backing = $this->resolveTypeRef($decl->backing);
                    if ($backing !== Type::I_INT && $backing !== Type::I_STRING) {
                        $this->error('enum backing type must be int or string', $decl->backing->pos);
                        $backing = Type::I_INT;
                    }
                    $sym->enumBacking = $backing;
                }
                $this->table->addClass($sym);
                $this->registerCSymbol(Names::classStruct($fq), $fq, $decl->pos);

                $seen = [];
                foreach ($decl->cases as $c) {
                    if (isset($seen[$c['name']])) {
                        $this->error("case '{$c['name']}' is defined more than once", $c['pos']);
                        continue;
                    }
                    $seen[$c['name']] = true;
                    $value = $c['value'];
                    if ($sym->enumBacking !== null) {
                        if ($value === null) {
                            $this->error("backed enum case '{$c['name']}' must be assigned a value explicitly (no automatic assignment)", $c['pos']);
                            continue;
                        }
                        $inner = $value instanceof UnaryExpr ? $value->expr : $value;
                        $ok = $sym->enumBacking === Type::I_INT
                            ? $inner instanceof IntLit
                            : $inner instanceof StrLit;
                        if (!$ok) {
                            $this->error('case value must be a literal matching the backing type (int → integer, string → single-quoted string)', $c['pos']);
                            continue;
                        }
                        // 值唯一性（按字面量文本归一）
                        $vt = $inner->value;
                        if (in_array($vt, array_column($sym->enumCases, 'v'), true)) {
                            $this->error("case value {$vt} duplicates an existing case", $c['pos']);
                            continue;
                        }
                        $sym->enumCases[] = ['name' => $c['name'], 'value' => $value, 'v' => $vt];
                    } else {
                        // 纯枚举：case 可带自定义整数值（规范 11「自定义枚举值」，无 backing）；
                        // 未赋值按声明序取 0,1,2...（规范「默认从0开始的整型值」）；值不可重复
                        $ival = count($sym->enumCases);
                        if ($value !== null) {
                            $inner = $value instanceof UnaryExpr ? $value->expr : $value;
                            if (!$inner instanceof IntLit) {
                                $this->error('pure enum case value must be an integer literal (spec 11: custom integer values)', $c['pos']);
                                continue;
                            }
                            $ival = $value instanceof UnaryExpr ? -$inner->value : $inner->value;
                        }
                        if (in_array($ival, array_column($sym->enumCases, 'v'), true)) {
                            $this->error("case value {$ival} duplicates an existing case", $c['pos']);
                            continue;
                        }
                        $sym->enumCases[] = ['name' => $c['name'], 'value' => $value, 'v' => $ival];
                    }
                }
                if ($sym->enumBacking !== null && $sym->enumCases === []) {
                    $this->error("backed enum '{$decl->name}' needs at least one case", $decl->pos);
                }

                // 方法 / 常量（复用类通道；: self 返回等特性自动可用）
                $this->curClass = $sym;
                foreach ($decl->consts as $cc) {
                    $this->registerClassConst($sym, $cc);
                }
                foreach ($decl->methods as $method) {
                    if ($method->name === '__construct' || $method->name === '__destruct') {
                        $this->error("enum cannot declare {$method->name}", $method->pos);
                        continue;
                    }
                    $this->registerMethod($sym, $method);
                }
                // 合成静态方法：values()（全部枚举，规范 11 章枚举遍历）
                $casesRet = $this->table->arrayOf($sym->code);
                $casesFn = new FnSymbol('values', null, isMethod: true, ownerClass: $sym, isStatic: true);
                $casesFn->ret = $casesRet;
                $sym->methods['values'] = $casesFn;
                foreach ($decl->implements as $ifaceName) {
                    $iface = $this->table->ifaces[$ifaceName] ?? null;
                    if ($iface === null) {
                        $this->error("interface '{$ifaceName}' does not exist", $decl->pos);
                        continue;
                    }
                    $sym->implements[] = $iface;
                }
                $this->buildVtable($sym);
                $this->curClass = null;
            }
        }

        // 枚举的接口校验（与类同一规则）
        foreach ($files as $file) {
            $prefix = $this->fqPrefix($file);
            foreach ($file->decls as $decl) {
                if (!$decl instanceof EnumDecl) {
                    continue;
                }
                $sym = $this->table->classes[$prefix . $decl->name];
                $this->validateImplements($sym);
            }
        }
    }

    /** vtable 顺序：父类方法在前（保持前缀布局），本类新增方法追加在后。 */
    private function buildVtable(ClassSymbol $sym): void
    {
        $order = $sym->parent !== null ? $sym->parent->vtableOrder : [];
        foreach ($sym->methods as $name => $fn) {
            if ($fn->isDtor) {
                if ($fn->isStatic) {
                    $this->error('__destruct cannot be static', $fn->pos);
                }
                if ($fn->params !== []) {
                    $this->error('__destruct cannot have parameters', $fn->pos);
                }
                if (!$this->table->isVoid($fn->ret)) {
                    $this->error('__destruct return type must be void', $fn->pos);
                }
                continue; // 不进 vtable（仅由运行时析构路径调用）
            }
            if (!$fn->isStatic && !$fn->isCtor && !in_array($name, $order, true)) {
                $order[] = $name;
            }
        }
        $sym->vtableOrder = $order;
    }

    /** @param list<File> $files */
    private function collectFunctions(array $files): void
    {
        foreach ($files as $file) {
            $prefix = $this->fqPrefix($file);
            foreach ($file->decls as $decl) {
                if (!$decl instanceof FunctionDecl) {
                    continue;
                }
                $fq = $prefix . $decl->name;
                // #if 块内的条件版 extern：假分支完全不注册（规范 18 章 §4）——
                // 必须先于符号注册判断，否则会在 Table 里残留空体非 extern 符号
                if ($decl->extern && $decl->cond !== null
                    && !\Tphp\Ast\dir\CondNode::eval($decl->cond, $this->targetOs, $this->targetArch, $this->targetCc)) {
                    continue;
                }
                // extern 的 C_ 符号全局保留（不挂 ns 前缀——与调用侧 resolveFunctionName 豁免一致）；
                // 同一 C 函数的重复 extern 声明幂等（多文件各声明一次是常态）
                if ($decl->extern) {
                    $fq = $decl->name;
                    $exist = $this->table->fns[$fq] ?? null;
                    if ($exist !== null && $exist->isExtern) {
                        continue;
                    }
                }
                if (isset($this->table->fns[$fq])) {
                    $this->error("function '{$decl->name}' is defined more than once (or conflicts with a built-in function)", $decl->pos);
                    continue;
                }
                // C_ 保留前缀（规范 18 章）：普通函数不得以 C_ 开头（extern fn 例外，它就是互操作声明）
                if (!$decl->extern && str_starts_with($decl->name, 'C_')) {
                    $this->error('names starting with C_ are reserved for C interop extern declarations (spec 18)', $decl->pos);
                    continue;
                }
                $fn = new FnSymbol($fq, $decl->pos);
                $fn->ret = $decl->ret !== null ? $this->resolveTypeRef($decl->ret) : Type::I_VOID;
                $fn->mayPanic = $decl->ret->mayPanic ?? false;
                $this->registerParams($fn, $decl->params);
                $this->table->fns[$fq] = $fn;

                if ($decl->extern) {
                    // extern fn：C 符号 = 去掉 C_ 前缀；签名白名单（规范 18 章）
                    // 原型必须来自头文件：声明文件必须含 #include 指令（规范 18 章 §1）——
                    // gcc 14+ 隐式声明即硬错，tcc 仅警告，此处统一为编译错
                    $hasInclude = false;
                    foreach ($file->directives as $d) {
                        if ($d->kind === 'include') {
                            $hasInclude = true;
                            break;
                        }
                    }
                    if (!$hasInclude) {
                        $this->error("extern declaration '{$decl->name}' requires a #include in the same file"
                            . ' (C prototype must come from a header, spec 18)', $decl->pos);
                    }
                    $fn->isExtern = true;
                    $fn->cName = substr($decl->name, 2);
                    $this->checkExternSignature($decl, $fn);
                    $this->registerCSymbol($fn->cName, $fq, $decl->pos);
                    continue;
                }

                // 普通函数不得返回指针（借用不得离开作用域，规范 18 章 §6）
                if ($this->returnsBarePtr($fn->ret)) {
                    $this->error('functions cannot return pointers (borrowed pointers must not escape their scope, spec 18)', $decl->pos);
                }

                // #[export]（规范 18 章）：导出符号名 = 注解参数（缺省 = 函数名）
                if ($decl->export !== null) {
                    $fn->exportAs = $decl->export;
                    $this->registerCSymbol($decl->export, $fq, $decl->pos);
                } else {
                    $this->registerCSymbol('tphp_' . Type::mangleName($fq), $fq, $decl->pos);
                }
            }
        }
    }

    /** 返回类型是否为裸指针（&T / voidptr / C_ 句柄，含可空形态）。 */
    private function returnsBarePtr(int $t): bool
    {
        if ($this->table->isNullable($t)) {
            $t = $this->table->nullableElemOf($t);
        }
        return $this->table->isBarePtr($t);
    }

    /**
     * extern fn 签名白名单（规范 18 章 §1）：
     * 允许标量/bool/voidptr/C_ 句柄/&T/?指针/struct 按值/void；
     * 禁 string/数组/类/接口/枚举/fn/!T/引用参数/默认参数。
     */
    private function checkExternSignature(FunctionDecl $decl, FnSymbol $fn): void
    {
        foreach ($decl->params as $i => $p) {
            if ($p->hasDefault) {
                $this->error('default parameter values are not allowed in extern functions (spec 18)', $p->typeRef->pos);
            }
            if ($p->byRef) {
                $this->error('reference parameters are not allowed in extern functions; pass pointers instead (spec 18)', $p->typeRef->pos);
            }
            $sym = $fn->params[$i] ?? null;
            if ($sym !== null && !$this->isExternType($sym->isVariadic ? $sym->variadicElem : $sym->type)) {
                $this->error(
                    'type ' . $this->table->displayName($sym->isVariadic ? $sym->variadicElem : $sym->type)
                    . ' is not allowed in an extern signature (allowed: scalars, bool, voidptr, C_ handles, &T, ?pointer, struct by value, spec 18)',
                    $p->typeRef->pos,
                );
            }
        }
        if ($decl->ret?->mayPanic) {
            $this->error('!T is not allowed in an extern signature (C has no such convention, spec 18)', $decl->pos);
        }
        if ($fn->ret !== Type::NONE && $fn->ret !== Type::I_VOID && !$this->isExternType($fn->ret)) {
            $this->error(
                'return type ' . $this->table->displayName($fn->ret) . ' is not allowed in an extern signature (spec 18)',
                $decl->pos,
            );
        }
    }

    /** extern 白名单类型判定（含 &T 目标与 ?指针递归）。 */
    private function isExternType(int $t): bool
    {
        $tb = $this->table;
        if ($t === Type::NONE) {
            return false;
        }
        if ($tb->isNullable($t)) {
            return $this->isExternType($tb->nullableElemOf($t));
        }
        if ($tb->isNumeric($t) || $tb->isBool($t) || $t === Type::I_VOID) {
            return true;
        }
        if ($t === Type::I_VOIDPTR || $t === Type::I_CHANDLE) {
            return true;
        }
        if ($tb->isCfunType($t)) {
            return true; // 单字 C 函数指针（规范 18 章 §1 白名单）
        }
        if ($tb->isPtr($t)) {
            return $this->isExternType($tb->ptrElemOf($t));
        }
        if ($tb->isClass($t) && $tb->classByCode($t)?->isStruct) {
            return true; // struct 按值（布局兼容性由用户保证，规范 18 章 §5）
        }
        return false;
    }

    private function validateEntry(string $entryPath): void
    {
        // 入口 = 全局命名空间的 function main(): void（规范 01.语法：入口规则和 C 一样）
        $fn = $this->table->fns['main'] ?? null;
        if ($fn === null) {
            $this->error('program entry must be the global function main(): void', new Pos($entryPath, 1, 1));
            return;
        }
        if ($fn->params !== []) {
            $this->error('function main() cannot have parameters (the spec entry signature is function main(): void)', $fn->pos);
        }
        if ($fn->ret !== Type::I_VOID) {
            $this->error('return type of function main() must be void', $fn->pos);
        }
    }

    /** @param list<File> $files */
    private function checkBodies(array $files): void
    {
        // 第一遍：闭包签名流动（实参→形参、return→函数、赋值→变量）。
        // 跨函数传播依赖"调用点先于被调体检查"的顺序不可保证，故先静默跑一遍。
        $this->sigOnly = true;
        foreach ($files as $file) {
            $this->checkBodiesOnce($file);
        }
        $this->sigOnly = false;
        foreach ($files as $file) {
            $this->checkBodiesOnce($file);
        }
    }

    private function checkBodiesOnce(File $file): void
    {
        {
            foreach ($file->decls as $decl) {
                if ($decl instanceof FunctionDecl) {
                    $fn = $this->table->fns[$this->fqPrefix($file) . $decl->name] ?? null;
                    if ($fn === null) {
                        continue; // 注册阶段报过错
                    }
                    if ($fn->isExtern) {
                        continue; // extern fn 无函数体（签名已在注册时校验）
                    }
                    $this->checkFnBody($fn, $decl->body);
                    continue;
                }
                if ($decl instanceof ClassDecl) {
                    $sym = $this->table->classes[$this->fqPrefix($file) . $decl->name];
                    $this->curClass = $sym;
                    // 遍历方法符号：body 挂在符号上
                    foreach ($sym->methods as $fn) {
                        if ($fn->body === null) {
                            continue; // 抽象方法无函数体
                        }
                        $this->checkFnBody($fn, $fn->body);
                    }
                    $this->curClass = null;
                }
                if ($decl instanceof EnumDecl) {
                    $sym = $this->table->classes[$this->fqPrefix($file) . $decl->name];
                    $this->curClass = $sym;
                    foreach ($sym->methods as $fn) {
                        if ($fn->body === null) {
                            continue;
                        }
                        $this->checkFnBody($fn, $fn->body);
                    }
                    $this->curClass = null;
                }
            }
        }
    }

    /** @param list<object> $body */
    private function checkFnBody(FnSymbol $fn, array $body): void
    {
        $this->curFn = $fn;
        $this->scope = new Scope(null, $fn);
        $this->boxedNames = [];
        $this->curLabels = [];
        $this->pendingGotos = [];
        $this->blockDepth = 0;
        $this->scanClosureRefCaptures($body); // 预扫描：本函数体内 use (&$var) 名单

        foreach ($fn->params as $param) {
            $sym = new VarSymbol($param->name, $param->type, $param->pos);
            $sym->byRef = $param->byRef;
            if (isset($this->boxedNames[$param->name])) {
                $sym->boxed = true;
                $param->boxed = true;
            }
            $this->scope->vars[$param->name] = $sym;
        }
        if ($fn->isMethod && !$fn->isStatic) {
            $this->scope->vars['this'] = new VarSymbol('this', $fn->ownerClass->code, $fn->pos);
        }

        $this->checkStmts($body);
        $this->validateGotos();

        // 规范 14 章：非空返回类型必须有 return 值（?T / void 隐式兜底豁免）
        $ret = $fn->ret;
        if ($ret !== Type::NONE && !$this->table->isVoid($ret) && !$this->table->isNullable($ret)
            && !$this->bodyTerminates($body)) {
            $this->error(
                "function '{$fn->name}' with a non-nullable return type must return a value (got "
                . $this->table->displayName($ret) . ', spec 14)',
                $fn->pos,
            );
        }

        $this->scope = new Scope();
        $this->curFn = null;
    }

    /** 函数体检查完毕：goto 目标必须存在且不得跳入更深的块（规范 09 章 + 内存安全约束）。 */
    private function validateGotos(): void
    {
        foreach ($this->pendingGotos as $g) {
            $depth = $this->curLabels[$g['name']] ?? null;
            if ($depth === null) {
                $this->error(
                    "goto target label '{$g['name']}' does not exist in the current function"
                    . ' (goto can only jump to labels within the same function, spec 09)',
                    $g['pos'],
                );
                continue;
            }
            if ($depth > $g['depth']) {
                $this->error(
                    "goto cannot jump into a deeper block (label '{$g['name']}' is in a deeper scope; "
                    . 'jumping there would skip heap variable initialization and reference counting cannot be guaranteed)',
                    $g['pos'],
                );
            }
        }
    }

    // ------------------------------------------------------------------ 闭包引用捕获预扫描

    /** 预扫描函数体：收集全部 use (&$var) 捕获名（声明落地为堆盒子用，doc/guide/closure.md §3.5）。 */
    private function scanClosureRefCaptures(array $body): void
    {
        $this->scanStmts($body);
    }

    /** @param list<object> $stmts */
    private function scanStmts(array $stmts): void
    {
        foreach ($stmts as $s) {
            $this->scanStmt($s);
        }
    }

    private function scanStmt(object $s): void
    {
        if ($s instanceof BlockStmt) {
            $this->scanStmts($s->stmts);
        } elseif ($s instanceof IfStmt) {
            $this->scanExpr($s->cond);
            $this->scanStmts($s->then);
            if ($s->else !== null) {
                $this->scanStmts($s->else);
            }
        } elseif ($s instanceof ReturnStmt) {
            if ($s->expr !== null) {
                $this->scanExpr($s->expr);
            }
        } elseif ($s instanceof ForStmt) {
            if ($s->init !== null) {
                $this->scanStmt($s->init);
            }
            if ($s->cond !== null) {
                $this->scanExpr($s->cond);
            }
            if ($s->post !== null) {
                $this->scanExpr($s->post);
            }
            if ($s->subject !== null) {
                $this->scanExpr($s->subject);
            }
            $this->scanStmts($s->body);
        } elseif ($s instanceof ExprStmt) {
            $this->scanExpr($s->expr);
        } elseif ($s instanceof LocalConstStmt) {
            $this->scanExpr($s->value);
        } elseif ($s instanceof LocalDecl) {
            if ($s->init !== null) {
                $this->scanExpr($s->init);
            }
        }
        // Break / Continue / Label / Goto 无需下钻的子语句
    }

    private function scanExpr(Expr $e): void
    {
        if ($e instanceof ClosureExpr) {
            // 闭包体不进入，但其 use (&$var) 引用捕获名要登记（外层变量提升为盒子）
            foreach ($e->captures as $c) {
                if ($c['byRef']) {
                    $this->boxedNames[$c['name']] = true;
                }
            }
            return;
        }
        if ($e instanceof MatchExpr) {
            $this->scanExpr($e->subject);
            foreach ($e->arms as $arm) {
                foreach ($arm->patterns as $p) {
                    if ($p->lit !== null) {
                        $this->scanExpr($p->lit);
                    }
                    if ($p->low !== null) {
                        $this->scanExpr($p->low);
                    }
                    if ($p->high !== null) {
                        $this->scanExpr($p->high);
                    }
                }
                $this->scanStmts($arm->body);
            }
            return;
        }
        if ($e instanceof IfExpr) {
            $this->scanExpr($e->cond);
            $this->scanStmts($e->then);
            if ($e->else !== null) {
                $this->scanStmts($e->else);
            }
            return;
        }
        if ($e instanceof ForExpr) {
            $this->scanStmt($e->loop);
            return;
        }
        if ($e instanceof AssignExpr) {
            $this->scanExpr($e->target);
            $this->scanExpr($e->value);
        } elseif ($e instanceof BinaryExpr) {
            $this->scanExpr($e->left);
            $this->scanExpr($e->right);
        } elseif ($e instanceof TernaryExpr) {
            $this->scanExpr($e->cond);
            $this->scanExpr($e->then);
            $this->scanExpr($e->else);
        } elseif ($e instanceof UnaryExpr) {
            $this->scanExpr($e->expr);
        } elseif ($e instanceof PostfixExpr) {
            $this->scanExpr($e->expr);
        } elseif ($e instanceof CastExpr) {
            $this->scanExpr($e->expr);
        } elseif ($e instanceof IndexExpr) {
            $this->scanExpr($e->base);
            if ($e->index !== null) {
                $this->scanExpr($e->index);
            }
        } elseif ($e instanceof PropFetch) {
            $this->scanExpr($e->obj);
        } elseif ($e instanceof MethodCall) {
            $this->scanExpr($e->obj);
            $this->scanExprs($e->args);
        } elseif ($e instanceof InvokeExpr) {
            $this->scanExpr($e->callee);
            $this->scanExprs($e->args);
        } elseif ($e instanceof OrExpr) {
            $this->scanExpr($e->call);
            $this->scanStmts($e->block);
        } elseif ($e instanceof InterpStr) {
            foreach ($e->parts as $p) {
                if (!is_string($p)) {
                    $this->scanExpr($p);
                }
            }
        } elseif ($e instanceof ArrayLit) {
            $this->scanExprs($e->items);
        } elseif ($e instanceof CallExpr
            || $e instanceof NewExpr || $e instanceof StaticCall) {
            $this->scanExprs($e->args);
        }
        // 字面量 / Var / This / Name / StaticProp / StaticConst 无需下钻
    }

    /** @param list<Expr> $exprs */
    private function scanExprs(array $exprs): void
    {
        foreach ($exprs as $e) {
            $this->scanExpr($e);
        }
    }

    /** 属性/参数默认值必须是标量或 null 字面量。 */
    private function isLiteralScalar(Expr $e): bool
    {
        if ($e instanceof IntLit || $e instanceof FloatLit || $e instanceof StrLit || $e instanceof BoolLit || $e instanceof NullLit) {
            return true;
        }
        if ($e instanceof UnaryExpr
            && in_array($e->op, [\Tphp\Token\TokenKind::Minus, \Tphp\Token\TokenKind::Plus], true)) {
            return $this->isLiteralScalar($e->expr);
        }
        return false;
    }

    /** 属性/参数默认值：标量 / null 字面量，或元素全为字面量的数组字面量（递归）。 */
    private function isDefaultLiteral(Expr $e): bool
    {
        if ($this->isLiteralScalar($e)) {
            return true;
        }
        // 数组字面量默认值：元素须全为字面量（isConstLiteral 递归——非空数组列二期已放开；
        // 元素类型仍由 literalMatchesType 逐元素核对）
        return $e instanceof ArrayLit && $this->isConstLiteral($e);
    }

    /**
     * 默认值表达式的类型回填（Checker 标注、Gen 纯消费的边界）：
     * 标量字面量在 Gen 侧不读 type 字段；数组字面量（含嵌套）必须回填声明类型——
     * genArrayLit 经 arrayElemOf/arrayElemFlags 取元素类型与释放标志，未标注会生成错误 C。
     * 可空类型（?T[]）回填内层数组类型：可空包装由消费侧（nullableWrap）按声明类型生成。
     */
    private function annotateDefaultType(Expr $e, int $type): void
    {
        if (!$e instanceof ArrayLit || $type === Type::NONE) {
            return;
        }
        if ($this->table->isNullable($type)) {
            $type = $this->table->nullableElemOf($type);
        }
        if (!$this->table->isArray($type)) {
            return;
        }
        $e->type = $type;
        $elem = $this->table->arrayElemOf($type);
        foreach ($e->items as $item) {
            if ($item instanceof ArrayLit) {
                $this->annotateDefaultType($item, $elem);
            }
        }
    }

    /** 字面量默认值与声明类型是否同族。 */
    private function literalMatchesType(Expr $e, int $type): bool
    {
        if ($type === Type::NONE) {
            return true; // 类型解析已报错
        }
        // 可空类型：非 null 字面量按内层类型核对（T 字面量提升为 ?T，与 assignable 一致）
        if ($this->table->isNullable($type) && !($e instanceof NullLit)) {
            return $this->literalMatchesType($e, $this->table->nullableElemOf($type));
        }
        // 数组字面量 ↔ 数组类型：逐元素按元素类型核对（空数组恒匹配）
        if ($e instanceof ArrayLit) {
            if (!$this->table->isArray($type)) {
                return false;
            }
            $elem = $this->table->arrayElemOf($type);
            foreach ($e->items as $item) {
                if (!$this->literalMatchesType($item, $elem)) {
                    return false;
                }
            }
            return true;
        }
        $neg = false;
        $inner = $e;
        while ($inner instanceof UnaryExpr && in_array($inner->op, [TokenKind::Minus, TokenKind::Plus, TokenKind::Tilde], true)) {
            if ($inner->op === TokenKind::Minus) {
                $neg = !$neg;
            }
            $inner = $inner->expr;
        }
        if ($inner instanceof IntLit) {
            if (!$this->table->isIntLike($type)) {
                return false;
            }
            // 按值核对（与变量初始化同口径，规范 03/07 章）；hex 文本不可判 → 维持旧口径
            $fit = $this->intLiteralTextFits($e, $type);
            return $fit ?? true;
        }
        if ($inner instanceof FloatLit) {
            return $this->table->isFloatLike($type);
        }
        if ($inner instanceof StrLit) {
            return $type === Type::I_STRING;
        }
        if ($inner instanceof BoolLit) {
            return $type === Type::I_BOOL;
        }
        if ($inner instanceof NullLit) {
            return $this->table->isNullable($type) || $this->table->isWeak($type); // null → ?T / weak<T>（空观察者）
        }
        return false;
    }
}
