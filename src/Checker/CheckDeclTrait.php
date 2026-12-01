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
use Tphp\Ast\expr\IndexExpr;
use Tphp\Ast\expr\InterpStr;
use Tphp\Ast\expr\InvokeExpr;
use Tphp\Ast\expr\IntLit;
use Tphp\Ast\expr\MethodCall;
use Tphp\Ast\expr\NewExpr;
use Tphp\Ast\expr\NullLit;
use Tphp\Ast\expr\OrExpr;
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
                "C 符号名冲突：'{$cName}' 已被 {$other} 占用（{$phpName} 与之同名，请调整命名）",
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
                    $this->error("类 '{$fq}' 重复定义", $decl->pos);
                    continue;
                }
                $sym = new ClassSymbol($fq, $this->table->allocClassCode(), null, $decl->pos);
                if ($decl->isAnon) {
                    $sym->displayName = '匿名类';
                }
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
                    $this->error("接口 '{$fq}' 重复定义或与类名冲突", $decl->pos);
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
                        $this->error("父接口 '{$parentName}' 不存在", $decl->pos);
                    } elseif ($parent === $sym || $parent->isSubinterfaceOf($sym)) {
                        $this->error("接口 '{$fq}' 存在循环继承", $decl->pos);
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
                    if (isset($sym->methods[$method->name])) {
                        $this->error("接口方法 '{$method->name}' 重复定义", $sym->pos);
                        continue;
                    }
                    $fn = new FnSymbol($method->name, $method->ret?->pos);
                    $fn->ret = $method->ret !== null ? $this->resolveTypeRef($method->ret) : Type::I_VOID;
                    $fn->mayPanic = $method->ret?->mayPanic ?? false;
                    $this->registerParams($fn, $method->params);
                    $sym->methods[$method->name] = $fn;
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
                    $this->error("常量 '{$fq}' 重复定义", $decl->pos);
                    continue;
                }
                // 规范 07 章：常量名首字母必须大写（首字母小写的标识符按变量处理）
                $first = mb_substr($decl->name, 0, 1);
                if (mb_strtolower($first) === $first && mb_strtoupper($first) !== $first) {
                    $this->error("常量名 '{$decl->name}' 首字母必须大写（首字母小写的标识符按变量处理）", $decl->pos);
                    continue;
                }
                if ($decl->typeRef === null && $decl->value === null) {
                    // 规范 07 章：无类型无值 → 编译错误
                    $this->error("常量 '{$decl->name}' 必须给出值或用 : 声明类型", $decl->pos);
                    continue;
                }
                $type = $decl->typeRef !== null
                    ? $this->resolveTypeRef($decl->typeRef)
                    : $this->inferLiteralType($decl->value);
                if (!$this->validConstType($type, $decl->typeRef !== null, $decl->pos)) {
                    continue;
                }
                if ($decl->value !== null && !$this->literalMatchesType($decl->value, $type)) {
                    $this->error(
                        "常量值类型与 {$this->table->displayName($type)} 不匹配",
                        $decl->value->pos,
                    );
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
            $this->error('常量不允许可空类型（const X:?int = null 编译不通过）', $pos);
            return false;
        }
        if ($this->table->isArray($type)) {
            return true; // 数组常量：运行期惰性构建 + 只读冻结（frozen 标志）
        }
        if ($this->table->isScalar($type)) {
            return true;
        }
        $this->error('常量类型必须是标量或数组（对象不是常量的合法类型，命名对象集合请用枚举）', $pos);
        return false;
    }

    /** 从字面量推断常量类型（无值为 NONE → 已由调用方报错）。 */
    private function inferLiteralType(?Expr $e): int
    {
        if ($e === null) {
            return Type::NONE;
        }
        if ($e instanceof IntLit) {
            return Type::I_INT;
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
        if ($e instanceof UnaryExpr && in_array($e->op, [TokenKind::Minus, TokenKind::Plus, TokenKind::Tilde], true)) {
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
                $this->error('数组常量的元素必须是字面量（标量或嵌套数组字面量）', $item->pos);
                return Type::NONE;
            }
            $t = $this->inferLiteralType($item);
            if ($t === Type::NONE) {
                return Type::NONE;
            }
            $elem = $elem === null ? $t : $this->commonType($elem, $t);
            if ($elem === Type::NONE) {
                $this->error('数组常量元素类型不一致', $item->pos);
                return Type::NONE;
            }
        }
        if ($elem === Type::I_VOID || $this->table->isNullable($elem) || $elem === Type::I_NULL) {
            $this->error('数组常量元素不能是可空类型或 void', $e->pos);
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
                        $this->error("父类 '{$decl->extends}' 不存在", $decl->pos);
                    } elseif ($parent === $sym || $parent->isSubclassOf($sym)) {
                        $this->error("类 '{$decl->name}' 存在循环继承", $decl->pos);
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
                        $this->error("接口 '{$ifaceName}' 不存在", $decl->pos);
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
                        "类 {$this->clsLabel($sym)} 实现接口 {$iface->name} 缺少方法 {$name}()",
                        $sig->pos,
                    );
                    continue;
                }
                if (!$this->signaturesMatch($fn, $sig)) {
                    $this->error(
                        "类 {$this->clsLabel($sym)} 的 {$name}() 签名与接口 {$iface->name} 不一致",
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
                        "覆盖接口 {$iface->name} 常量 {$iname} 类型必须相同：接口为 "
                        . $this->table->displayName($iconst->type)
                        . '，实现类为 ' . $this->table->displayName($own->type),
                        $own->pos,
                    );
                }
                if ($own->vis !== 'public') {
                    $this->error(
                        "覆盖接口 {$iface->name} 常量 {$iname} 可见性必须为 public（不能收窄）",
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
                        "实现类属性 \${$pname} 类型与接口 {$iface->name} 契约不一致：契约为 "
                        . $this->table->displayName($ip['type'])
                        . '，实现类为 ' . $this->table->displayName($own->type),
                        $own->pos,
                    );
                }
            }
        }
    }

    private function signaturesMatch(FnSymbol $impl, FnSymbol $sig): bool
    {
        if (count($impl->params) !== count($sig->params) || $impl->ret !== $sig->ret) {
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
        $pos = $cc->typeRef?->pos ?? $cc->pos;
        // 规范 12 章：类常量名首字母必须大写
        $first = mb_substr($cc->name, 0, 1);
        if (mb_strtolower($first) === $first && mb_strtoupper($first) !== $first) {
            $this->error("类常量 '{$cc->name}' 首字母必须大写", $pos);
            return;
        }
        if (isset($sym->consts[$cc->name])) {
            $this->error("类常量 '{$cc->name}' 在类 {$this->clsLabel($sym)} 中重复定义", $pos);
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
                $this->error("常量值必须引用枚举 case（如 {$refClass->name}::CaseName）", $cc->value->pos);
                return;
            }
            $type = $cc->typeRef !== null ? $this->resolveTypeRef($cc->typeRef) : $refClass->code;
            if ($type !== $refClass->code) {
                $this->error(
                    "常量类型 {$this->table->displayName($type)} 与 case 所属枚举 {$refClass->name} 不匹配",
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
                $this->error('无法推导常量类型（值必须是标量字面量）', $cc->value?->pos ?? $pos);
                return;
            }
        }
        if (!$this->validConstType($type, true, $pos)) {
            return;
        }
        // 类常量数组（#5，规范 07/12 章：与普通常量同机制）：Gen 走惰性初始化全局通道
        if ($cc->value !== null && !$this->literalMatchesType($cc->value, $type)) {
            $this->error(
                "类常量值类型与 {$this->table->displayName($type)} 不匹配",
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
                "覆盖父类常量类型必须相同：父类为 {$this->table->displayName($inherited->type)}"
                . '，本类为 ' . $this->table->displayName($type),
                $pos,
            );
        }
        if ($this->visRank($vis) < $this->visRank($inherited->vis)) {
            $this->error(
                "覆盖父类常量可见性不可收窄：父类为 {$inherited->vis}，本类为 {$vis}",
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
        $pos = $cc->typeRef?->pos ?? $cc->pos;
        if (isset($sym->consts[$cc->name])) {
            $this->error("接口常量 '{$cc->name}' 在接口 {$sym->name} 中重复定义", $pos);
            return;
        }
        if ($sym->findConst($cc->name) !== null) {
            $this->error("接口常量 '{$cc->name}' 与父接口继承的常量冲突", $pos);
            return;
        }
        if ($cc->typeRef !== null) {
            $type = $this->resolveTypeRef($cc->typeRef);
        } else {
            $type = $this->inferLiteralType($cc->value);
            if ($type === Type::NONE) {
                $this->error('无法推导接口常量类型（值必须是标量字面量；接口先于枚举收集）', $cc->value?->pos ?? $pos);
                return;
            }
        }
        if (!$this->validConstType($type, true, $pos)) {
            return;
        }
        if ($cc->value === null) {
            $this->error('接口常量必须给出值（类型和值不能同时省略）', $pos);
            return;
        }
        if (!$this->literalMatchesType($cc->value, $type)) {
            $this->error("接口常量值类型与 {$this->table->displayName($type)} 不匹配", $cc->value->pos);
        }
        $sym->consts[$cc->name] = new ConstSymbol($cc->name, $type, $cc->value, 'public', null, $pos);
    }

    /** 接口属性契约（规范 13 章：不占存储，实现类提供；对象类型不给默认值）。 */
    private function registerIfaceProp(InterfaceSymbol $sym, object $prop): void
    {
        $pos = $prop->typeRef?->pos ?? $prop->pos;
        if (isset($sym->props[$prop->name])) {
            $this->error("接口属性 '\${$prop->name}' 在接口 {$sym->name} 中重复定义", $pos);
            return;
        }
        if ($sym->findProp($prop->name) !== null) {
            $this->error("接口属性 '\${$prop->name}' 与父接口继承的契约冲突", $pos);
            return;
        }
        if ($prop->typeRef === null) {
            $this->error("接口属性 '\${$prop->name}' 必须声明类型（契约要求类型明确）", $pos);
            return;
        }
        $type = $this->resolveTypeRef($prop->typeRef);
        if ($prop->hasDefault) {
            // 规范 13 章：不能在接口中初始化对象类型（对象属性无默认值，初始化留给实现类）
            if ($this->table->isClass($type) && !$this->table->classByCode($type)?->isStruct
                || $this->table->isInterface($type)
            ) {
                $this->error("接口属性 '\${$prop->name}' 不能初始化对象类型（初始化留给实现类）", $pos);
                return;
            }
            if ($prop->default === null || !$this->isLiteralScalar($prop->default)) {
                $this->error('接口属性默认值必须是标量或 null 字面量', $pos);
                return;
            }
            if (!$this->literalMatchesType($prop->default, $type)) {
                $this->error("接口属性默认值类型与 {$this->table->displayName($type)} 不匹配", $prop->default->pos);
                return;
            }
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
        $pos = $prop->typeRef?->pos ?? $prop->pos;
        if (isset($sym->props[$prop->name])) {
            $this->error("属性 '{$prop->name}' 在类 {$this->clsLabel($sym)} 中重复定义", $pos);
            return;
        }
        if ($sym->findProp($prop->name) !== null) {
            $this->error(
                "属性 '\${$prop->name}' 与父类中继承的属性冲突（本语言不允许属性遮蔽）",
                $pos,
            );
            return;
        }
        if ($prop->typeRef === null) {
            if ($sym->isStruct) {
                // 规范 17 章：struct 字段必须有类型（大小编译期确定）
                $this->error("struct 字段 \${$prop->name} 必须声明类型（值语义要求大小编译期确定）", $pos);
                return;
            }
            // 规范 12 章：类型可省略（按值推导）——必须有默认值
            if (!$prop->hasDefault || $prop->default === null) {
                $this->error("属性 \${$prop->name} 省略类型时必须给出默认值（用于推导）", $pos);
                return;
            }
            $type = $this->inferLiteralType($prop->default);
            if ($type === Type::NONE) {
                $this->error("属性 \${$prop->name} 的默认值必须是标量字面量（用于推导类型）", $pos);
                return;
            }
        } else {
            $type = $this->resolveTypeRef($prop->typeRef);
            if ($sym->isStruct && $type === $sym->code) {
                // 规范 17 章：struct 按值包含自身无意义（无限大小）
                $this->error("struct 字段 \${$prop->name} 不能按值包含自身类型", $pos);
                return;
            }
        }
        if ($prop->hasDefault) {
            if ($prop->default === null || !$this->isLiteralScalar($prop->default)) {
                $this->error('属性默认值必须是标量或 null 字面量', $pos);
            } elseif (!$this->literalMatchesType($prop->default, $type)) {
                $this->error(
                    "属性默认值类型与 {$this->table->displayName($type)} 不匹配",
                    $prop->default->pos,
                );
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
            $this->error('struct 不能定义 __destruct（值语义无引用计数，规范 17 章）', $method->pos);
            return;
        }
        if (isset($sym->methods[$method->name])) {
            $this->error("方法 '{$method->name}' 在类 {$this->clsLabel($sym)} 中重复定义", $method->ret?->pos);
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
        $fn->mayPanic = $method->ret?->mayPanic ?? false;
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
                $this->error("参数 '\${$param->name}' 重复", $param->typeRef->pos);
                continue;
            }
            $seen[$param->name] = true;
            $type = $this->resolveTypeRef($param->typeRef);
            if ($type === Type::I_VOID) {
                $this->error('参数类型不能是 void', $param->typeRef->pos);
            }
            if ($param->hasDefault) {
                if ($param->default === null || !$this->isLiteralScalar($param->default)) {
                    $this->error('参数默认值必须是标量或 null 字面量', $param->typeRef->pos);
                } elseif (!$this->literalMatchesType($param->default, $type)) {
                    $this->error(
                        "参数默认值类型与 {$this->table->displayName($type)} 不匹配",
                        $param->typeRef->pos,
                    );
                }
            }
            $sym = new ParamSymbol($type, $param->name, $param->hasDefault, $param->default, $param->typeRef->pos);
            $sym->byRef = $param->byRef;
            if ($param->isVariadic) {
                if ($type === Type::NONE || $type === Type::I_VOID || $this->table->isNullable($type)) {
                    $this->error('可变参数类型无效（不能是 void / 可空类型）', $param->typeRef->pos);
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
                    $this->error("类/枚举 '{$decl->name}' 重复定义", $decl->pos);
                    continue;
                }
                $sym = new ClassSymbol($fq, $this->table->allocClassCode(), pos: $decl->pos);
                $sym->isEnum = true;
                if ($decl->backing !== null) {
                    $backing = $this->resolveTypeRef($decl->backing);
                    if ($backing !== Type::I_INT && $backing !== Type::I_STRING) {
                        $this->error('枚举 backing 类型只能是 int 或 string', $decl->backing->pos);
                        $backing = Type::I_INT;
                    }
                    $sym->enumBacking = $backing;
                }
                $this->table->addClass($sym);
                $this->registerCSymbol(Names::classStruct($fq), $fq, $decl->pos);

                $seen = [];
                foreach ($decl->cases as $c) {
                    if (isset($seen[$c['name']])) {
                        $this->error("case '{$c['name']}' 重复定义", $c['pos']);
                        continue;
                    }
                    $seen[$c['name']] = true;
                    $value = $c['value'];
                    if ($sym->enumBacking !== null) {
                        if ($value === null) {
                            $this->error("backed 枚举 case '{$c['name']}' 必须显式赋值（无自动赋值）", $c['pos']);
                            continue;
                        }
                        $inner = $value instanceof UnaryExpr ? $value->expr : $value;
                        $ok = $sym->enumBacking === Type::I_INT
                            ? $inner instanceof IntLit
                            : $inner instanceof StrLit;
                        if (!$ok) {
                            $this->error('case 值必须是与 backing 匹配的字面量（int → 整数，string → 单引号字符串）', $c['pos']);
                            continue;
                        }
                        // 值唯一性（按字面量文本归一）
                        $vt = $sym->enumBacking === Type::I_INT ? $inner->value : $inner->value;
                        if (in_array($vt, array_column($sym->enumCases, 'v'), true)) {
                            $this->error("case 值 {$vt} 与既有 case 重复", $c['pos']);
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
                                $this->error('纯枚举 case 值必须是整数字面量（规范 11：自定义整数值）', $c['pos']);
                                continue;
                            }
                            $ival = $value instanceof UnaryExpr ? -$inner->value : $inner->value;
                        }
                        if (in_array($ival, array_column($sym->enumCases, 'v'), true)) {
                            $this->error("case 值 {$ival} 与既有 case 重复", $c['pos']);
                            continue;
                        }
                        $sym->enumCases[] = ['name' => $c['name'], 'value' => $value, 'v' => $ival];
                    }
                }
                if ($sym->enumBacking !== null && $sym->enumCases === []) {
                    $this->error("backed 枚举 '{$decl->name}' 至少需要一个 case", $decl->pos);
                }

                // 方法 / 常量（复用类通道；: self 返回等特性自动可用）
                $this->curClass = $sym;
                foreach ($decl->consts as $cc) {
                    $this->registerClassConst($sym, $cc);
                }
                foreach ($decl->methods as $method) {
                    if ($method->name === '__construct' || $method->name === '__destruct') {
                        $this->error("枚举不能声明 {$method->name}", $method->pos);
                        continue;
                    }
                    $this->registerMethod($sym, $method);
                }
                // 合成静态方法：values()（全部枚举，规范 11 章枚举遍历）；from/tryFrom（backed）
                $casesRet = $this->table->arrayOf($sym->code);
                $casesFn = new FnSymbol('values', null, isMethod: true, ownerClass: $sym, isStatic: true);
                $casesFn->ret = $casesRet;
                $sym->methods['values'] = $casesFn;
                if ($sym->enumBacking !== null) {
                    $from = new FnSymbol('from', null, isMethod: true, ownerClass: $sym, isStatic: true);
                    $from->ret = $sym->code;
                    $from->params[] = new ParamSymbol($sym->enumBacking, 'value');
                    $sym->methods['from'] = $from;
                    $tryFrom = new FnSymbol('tryFrom', null, isMethod: true, ownerClass: $sym, isStatic: true);
                    $tryFrom->ret = $sym->code;
                    $tryFrom->params[] = new ParamSymbol($sym->enumBacking, 'value');
                    $sym->methods['tryFrom'] = $tryFrom;
                }
                foreach ($decl->implements as $ifaceName) {
                    $iface = $this->table->ifaces[$ifaceName] ?? null;
                    if ($iface === null) {
                        $this->error("接口 '{$ifaceName}' 不存在", $decl->pos);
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
                    $this->error('__destruct 不能是 static', $fn->pos);
                }
                if ($fn->params !== []) {
                    $this->error('__destruct 不能有参数', $fn->pos);
                }
                if (!$this->table->isVoid($fn->ret)) {
                    $this->error('__destruct 返回类型必须是 void', $fn->pos);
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
                if (isset($this->table->fns[$fq])) {
                    $this->error("函数 '{$decl->name}' 重复定义（或与内置函数冲突）", $decl->pos);
                    continue;
                }
                $fn = new FnSymbol($fq, $decl->pos);
                $fn->ret = $decl->ret !== null ? $this->resolveTypeRef($decl->ret) : Type::I_VOID;
                $fn->mayPanic = $decl->ret?->mayPanic ?? false;
                $this->registerParams($fn, $decl->params);
                $this->table->fns[$fq] = $fn;
                $this->registerCSymbol('tphp_' . Type::mangleName($fq), $fq, $decl->pos);
            }
        }
    }

    private function validateEntry(string $entryPath): void
    {
        // 入口 = 全局命名空间的 function main(): void（规范 01.语法：入口规则和 C 一样）
        $fn = $this->table->fns['main'] ?? null;
        if ($fn === null) {
            $this->error('程序入口必须是全局 function main(): void', new Pos($entryPath, 1, 1));
            return;
        }
        if ($fn->params !== []) {
            $this->error('function main() 不能有参数（规范入口签名为 function main(): void）', $fn->pos);
        }
        if ($fn->ret !== Type::I_VOID) {
            $this->error('function main() 的返回类型必须是 void', $fn->pos);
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
                "函数 '{$fn->name}' 非空返回类型必须有 return 值（得到 "
                . $this->table->displayName($ret) . '，规范 14 章）',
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
                    "goto 目标标签 '{$g['name']}' 在当前函数内不存在"
                    . '（goto 只能跳转同一函数内的标签，规范 09 章）',
                    $g['pos'],
                );
                continue;
            }
            if ($depth > $g['depth']) {
                $this->error(
                    "goto 不能跳入更深的块（标签 '{$g['name']}' 位于更内层作用域；"
                    . '跳入会跳过堆变量的初始化，引用计数无法保证）',
                    $g['pos'],
                );
            }
        }
    }

    // ------------------------------------------------------------------ 闭包引用捕获预扫描

    /** 预扫描函数体：收集全部 use (&$var) 捕获名（声明落地为堆盒子用，doc/closure.md §3.5）。 */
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
            $this->scanStmts($s->body);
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
    {        if ($e instanceof IntLit || $e instanceof FloatLit || $e instanceof StrLit || $e instanceof BoolLit || $e instanceof NullLit) {
            return true;
        }
        if ($e instanceof UnaryExpr
            && in_array($e->op, [\Tphp\Token\TokenKind::Minus, \Tphp\Token\TokenKind::Plus], true)) {
            return $this->isLiteralScalar($e->expr);
        }
        return false;
    }

    /** 字面量默认值与声明类型是否同族。 */
    private function literalMatchesType(Expr $e, int $type): bool
    {
        if ($type === Type::NONE) {
            return true; // 类型解析已报错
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
        $unwrapUnary = static function (Expr $x) use (&$unwrapUnary): ?Expr {
            if ($x instanceof UnaryExpr && in_array($x->op, [TokenKind::Minus, TokenKind::Plus, TokenKind::Tilde], true)) {
                return $unwrapUnary($x->expr);
            }
            return $x;
        };
        $inner = $unwrapUnary($e);
        if ($inner instanceof IntLit) {
            return $this->table->isIntLike($type);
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
            return $this->table->isNullable($type); // null 只能赋给 ?T
        }
        return false;
    }
}
