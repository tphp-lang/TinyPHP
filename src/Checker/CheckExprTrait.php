<?php

declare(strict_types=1);

namespace Tphp\Checker;

use Tphp\Ast\Expr;
use Tphp\Ast\expr\ArrayLit;
use Tphp\Ast\expr\AssignExpr;
use Tphp\Ast\expr\BinaryExpr;
use Tphp\Ast\expr\BoolLit;
use Tphp\Ast\expr\CallExpr;
use Tphp\Ast\expr\CastExpr;
use Tphp\Ast\expr\CharLit;
use Tphp\Ast\expr\ClosureExpr;
use Tphp\Ast\expr\FloatLit;
use Tphp\Ast\expr\ForExpr;
use Tphp\Ast\expr\IfExpr;
use Tphp\Ast\expr\IndexExpr;
use Tphp\Ast\expr\IntLit;
use Tphp\Ast\expr\InstanceOfExpr;
use Tphp\Ast\expr\InterpStr;
use Tphp\Ast\expr\InvokeExpr;
use Tphp\Ast\expr\MatchExpr;
use Tphp\Ast\expr\MatchPattern;
use Tphp\Ast\expr\MethodCall;
use Tphp\Ast\expr\NameExpr;
use Tphp\Ast\expr\NewExpr;
use Tphp\Ast\expr\NullLit;
use Tphp\Ast\expr\PostfixExpr;
use Tphp\Ast\expr\OrExpr;
use Tphp\Ast\expr\PropFetch;
use Tphp\Ast\expr\StaticCall;
use Tphp\Ast\expr\StaticConst;
use Tphp\Ast\expr\StaticProp;
use Tphp\Ast\expr\StrLit;
use Tphp\Ast\expr\StructLit;
use Tphp\Ast\expr\TernaryExpr;
use Tphp\Ast\expr\ThisExpr;
use Tphp\Ast\expr\UnaryExpr;
use Tphp\Ast\expr\VarExpr;
use Tphp\Table\ClassSymbol;
use Tphp\Table\ConstSymbol;
use Tphp\Table\FnSymbol;
use Tphp\Table\InterfaceSymbol;
use Tphp\Table\ParamSymbol;
use Tphp\Table\Scope;
use Tphp\Table\TypeKind;
use Tphp\Table\VarSymbol;
use Tphp\Token\Pos;
use Tphp\Ast\stmt\BreakStmt;
use Tphp\Ast\stmt\ContinueStmt;
use Tphp\Ast\stmt\ExprStmt;
use Tphp\Ast\stmt\ReturnStmt;
use Tphp\Type\Type;
use Tphp\Token\TokenKind;

/** 表达式检查：自底向上推导类型，回填到节点。 */
trait CheckExprTrait
{
    /**
     * Json 内建库的赋值位期望类型（架构行为，见 doc/ops/compiler.md）。
     * 由带类型的局部声明/赋值目标设置，仅向内传递到 Json::decode（或表达式的调用侧），
     * 其余表达式入口即清空——裸调用（推不出目标）在 checkJsonStaticCall 报错。
     */
    private ?int $jsonExpected = null;

    /** use Json; 是否已激活安装库 lib/Json（Builder 经构造注入）。 */
    private function jsonLibLoaded(): bool
    {
        return isset($this->loadedLibNs['Json']);
    }

    /**
     * 表达式位的期望类型（数组字面量上下文定型）：由 checkExprWith 设置，
     * checkExpr 入口消费一次并清空（不向内层传播——被调方实参各自有声明类型作期望）。
     * 消费方：ArrayLit（按元素类型核对并回填类型）与必须同型的子表达式（三元/if/match 分支、
     * or 兜底块末表达式、闭包末表达式）。
     */
    private int $expectedType = Type::NONE;

    /**
     * 以期望类型检查表达式（上下文定型入口）。期望类型仅作用于本层表达式及同型子表达式，
     * 不向运算/调用内部传播。非数组期望类型对普通表达式无影响（等价 checkExpr）。
     */
    private function checkExprWith(Expr $e, int $expect): int
    {
        $prev = $this->expectedType;
        $this->expectedType = $expect;
        $t = $this->checkExpr($e);
        $this->expectedType = $prev;
        return $t;
    }

    private function checkExpr(Expr $e): int
    {
        $prev = $this->jsonExpected;
        $expect = $this->expectedType;
        $this->expectedType = Type::NONE; // 期望类型只作用于最外层表达式一次
        // 仅 or 表达式与 Json 静态调用向内传递期望类型；其余入口清空（实参/闭包体/运算式天然隔离）
        if (!($e instanceof OrExpr) && !($e instanceof StaticCall && $e->class === 'Json')) {
            $this->jsonExpected = null;
        }
        $t = $this->doCheckExpr($e, $expect);
        $e->type = $t;
        $this->jsonExpected = $prev;
        return $t;
    }

    private function doCheckExpr(Expr $e, int $expect = Type::NONE): int
    {
        if ($e instanceof IntLit) {
            return $this->intLitBandType($e);
        }
        if ($e instanceof FloatLit) {
            return Type::I_F64;
        }
        if ($e instanceof BoolLit) {
            return Type::I_BOOL;
        }
        if ($e instanceof NullLit) {
            return Type::I_NULL;
        }
        if ($e instanceof StrLit) {
            return Type::I_STRING;
        }
        if ($e instanceof InterpStr) {
            return $this->checkInterpStr($e);
        }
        if ($e instanceof VarExpr) {
            return $this->checkVar($e);
        }
        if ($e instanceof ThisExpr) {
            if ($this->curFn === null || !$this->curFn->isMethod || $this->curFn->isStatic) {
                $this->error('$this can only be used in instance methods', $e->pos);
                return Type::NONE;
            }
            return $this->curFn->ownerClass->code;
        }
        if ($e instanceof ArrayLit) {
            return $this->checkArrayLitWithExpect($e, $expect);
        }
        if ($e instanceof IndexExpr) {
            return $this->checkIndex($e);
        }
        if ($e instanceof InstanceOfExpr) {
            return $this->checkInstanceOf($e);
        }
        if ($e instanceof BinaryExpr) {
            return $this->checkBinary($e);
        }
        if ($e instanceof UnaryExpr) {
            return $this->checkUnary($e);
        }
        if ($e instanceof PostfixExpr) {
            return $this->checkIncDec($e->expr, $e, $e->op);
        }
        if ($e instanceof TernaryExpr) {
            $this->requireBool($e->cond, 'ternary condition');
            // then 分支在条件为真时求值：可据条件中的 instanceof 事实收窄
            $saved = $this->applyFacts($this->narrowFacts($e->cond));
            // 两分支必须同型：外层期望类型传入两分支（数组字面量上下文定型）
            $tt = $this->checkExprWith($e->then, $expect);
            $this->restoreFacts($saved);
            $et = $this->checkExprWith($e->else, $expect);
            $common = $this->commonType($tt, $et);
            if ($common === Type::NONE) {
                $this->error(
                    'ternary branches have mismatched types: '
                    . $this->table->displayName($tt) . ' and ' . $this->table->displayName($et),
                    $e->pos,
                );
            }
            return $common;
        }
        if ($e instanceof AssignExpr) {
            return $this->checkAssign($e);
        }
        if ($e instanceof CallExpr) {
            return $this->checkCall($e);
        }
        if ($e instanceof NewExpr) {
            return $this->checkNew($e);
        }
        if ($e instanceof PropFetch) {
            return $this->resolveProp($e);
        }
        if ($e instanceof MethodCall) {
            return $this->checkMethodCall($e);
        }
        if ($e instanceof StaticCall) {
            return $this->checkStaticCall($e);
        }
        if ($e instanceof StaticProp) {
            return $this->checkStaticProp($e);
        }
        if ($e instanceof CastExpr) {
            return $this->checkCast($e);
        }
        if ($e instanceof StructLit) {
            return $this->checkStructLit($e);
        }
        if ($e instanceof NameExpr) {
            if ($e->fnAdapter !== null) {
                // 具名函数适配 fn 类型形参（规范 04 章 apply(1, 2, sub)）：静态类型即目标类型
                return $this->table->fnTypeOf($e->fnAdapter['params'], $e->fnAdapter['ret']);
            }
            if ($e->fnAdapterFailed) {
                return Type::NONE; // 错误已报（adaptNamedFn）
            }
            return $this->checkName($e);
        }
        if ($e instanceof OrExpr) {
            return $this->checkOr($e);
        }
        if ($e instanceof MatchExpr) {
            return $this->checkMatch($e, $expect);
        }
        if ($e instanceof IfExpr) {
            return $this->checkIfExpr($e, $expect);
        }
        if ($e instanceof ForExpr) {
            return $this->checkForExpr($e);
        }
        if ($e instanceof CharLit) {
            if (!$this->patternCtx) {
                $this->error('backtick char literal can only be used in match range patterns (spec 09)', $e->pos);
                return Type::NONE;
            }
            return Type::I_INT;
        }
        if ($e instanceof StaticConst) {
            return $this->checkStaticConst($e);
        }
        if ($e instanceof ClosureExpr) {
            return $this->checkClosure($e);
        }
        if ($e instanceof InvokeExpr) {
            return $this->checkInvoke($e);
        }
        return Type::NONE;
    }

    // ------------------------------------------------------------------ 基础

    /** 裸名字：函数内常量 → 全局常量（Ns\name 未命中时回退全局 name，PHP 语义）。 */
    private function checkName(NameExpr $e): int
    {
        $local = $this->scope->findConst($e->name);
        if ($local === null && str_contains($e->name, '\\')) {
            // 命名空间限定名对块内注入常量（or 块的 ERR，规范 15 章）的短名回退：
            // 裸名在解析期已被 Ns 限定（Ns\ERR），注入键是裸名（ERR）——与下方
            // 全局回退同语义
            $short = substr($e->name, strrpos($e->name, '\\') + 1);
            $local = $this->scope->findConst($short);
            if ($local !== null) {
                $e->name = $short;
            }
        }
        if ($local !== null) {
            $e->isLocal = true;
            return $local->type;
        }
        $global = $this->table->consts[$e->name] ?? null;
        if ($global === null && str_contains($e->name, '\\')) {
            $short = substr($e->name, strrpos($e->name, '\\') + 1);
            if (isset($this->table->consts[$short])) {
                $e->name = $short; // 全局回退
                $global = $this->table->consts[$short];
            }
        }
        if ($global !== null) {
            $e->isLocal = false;
            // TPHP_VENDOR（规范 07 章）：按引用点所在文件归属解析——vendor 包内
            // 改写到该包的合成常量（每包一值），应用/标准库引用基准常量（= 应用根）
            if ($e->name === 'TPHP_VENDOR') {
                $e->name = $this->vendorConstKey($e->pos);
            }
            return $global->type;
        }
        $this->error("undefined name '{$e->name}'", $e->pos);
        return Type::NONE;
    }

    /**
     * TPHP_VENDOR 引用点 → 包根常量键（规范 07 章）：包内首次引用时按需注册
     * 合成常量（键 = 包相对段哈希，Gen 据 vendorRel 生成 tphp_vendor_dir 包装）；
     * 应用/标准库引用返回基准常量键（Builder 已按应用根注册）。
     */
    private function vendorConstKey(?Pos $pos): string
    {
        $rel = $pos !== null ? ($this->table->vendorRelByFile[$pos->file] ?? '') : '';
        if ($rel === '') {
            return 'TPHP_VENDOR';
        }
        $key = 'TPHP_VENDOR_' . substr(sha1($rel), 0, 10);
        if (!isset($this->table->consts[$key])) {
            $root = rtrim(str_replace('\\', '/', $this->table->projectRoot), '/');
            $this->table->consts[$key] = new ConstSymbol(
                $key,
                Type::I_STRING,
                new StrLit(str_replace('/', DIRECTORY_SEPARATOR, $root . '/' . $rel)),
                vendorRel: $rel,
            );
        }
        return $key;
    }

    /**
     * or 兜底（规范 15 章）：左侧成功取左侧值，失败执行块取兜底值。
     *  形式一（?T）：左侧为 null → 执行块；结果收窄为 T（块尾表达式必须兼容 T）。
     *  形式二（!T）：左侧调用失败（err）→ 执行块；结果类型为左侧返回类型。
     * 块内允许 return/break/continue（不产生兜底值）；不可达兜底值告警。
     */
    private function checkOr(OrExpr $e): int
    {
        $ret = $this->checkExpr($e->call);

        if ($this->table->isNullable($ret)) {
            // 形式一：可空值兜底，结果收窄为 T（空值不是错误，块内无 ERR）
            $elem = $this->table->nullableElemOf($ret);
            $this->checkOrBlock($e, $elem, false);
            return $elem;
        }
        if ($this->exprMayPanic($e->call)) {
            // 形式二：!T 失败兜底，结果 = 左侧返回类型（块内提供 ERR = 错误消息）
            $this->checkOrBlock($e, $ret, true);
            return $ret;
        }
        $this->error('or left side must be a potentially failing expression (?T value or !T call, spec 15)', $e->pos);
        return Type::NONE;
    }

    /** 调用是否可能失败（: !T 声明，FnSymbol.mayPanic）。 */
    private function exprMayPanic(Expr $e): bool
    {
        if ($e instanceof CallExpr) {
            $fn = $this->table->fns[$e->name] ?? null;
            return $fn !== null && $fn->mayPanic;
        }
        if ($e instanceof MethodCall) {
            $ot = $e->obj->type;
            $recv = $this->table->isClass($ot) ? $this->table->classByCode($ot) : null;
            if ($recv !== null) {
                $fn = $recv->findMethod($e->name);
                return $fn !== null && $fn->mayPanic;
            }
            return false;
        }
        if ($e instanceof StaticCall) {
            // Json 内建库无对应类符号：decode 恒可失败（!T），避免 resolveStaticClass 重复报错
            if ($e->class === 'Json' && !isset($this->table->classes['Json'])) {
                return $e->method === 'decode';
            }
            $class = $this->resolveStaticClass($e->class);
            if ($class !== null) {
                $fn = $class->findMethod($e->method);
                return $fn !== null && $fn->mayPanic;
            }
        }
        if ($e instanceof NewExpr) {
            $class = $this->table->classes[$e->class] ?? null;
            if ($class !== null) {
                $ctor = $class->findMethod('__construct');
                return $ctor !== null && $ctor->mayPanic;
            }
        }
        return false;
    }

    /**
     * or 块检查（两种形式共用）：子作用域 + 末表达式提供兜底值（$expectType）；
     * 末语句为跳转（return/break/continue）时不产生兜底值；error(...) 为「永不返回」可作块尾；
     * 跳转之后的兜底值不可达 → 告警。
     */
    private function checkOrBlock(OrExpr $e, int $expectType, bool $injectErr): void
    {
        $saved = $this->scope;
        $this->scope = new Scope($saved, $saved->fn);
        $this->blockDepth++;
        if ($injectErr) {
            // 形式二（!T 失败兜底）块内可读 ERR（错误消息 string，规范 15 章）
            $this->scope->consts['ERR'] = new ConstSymbol('ERR', Type::I_STRING, null, pos: $e->pos);
        }
        // or 块是语句上下文：清空赋值位期望类型（块内裸 decode 不得借用外层目标类型）
        $prevExpected = $this->jsonExpected;
        $this->jsonExpected = null;
        $this->orBlockDepth++;
        // 末表达式是兜底值位：按结果类型上下文定型（or { [] } 等数组字面量）
        $this->checkStmts($e->block, $expectType);
        $this->orBlockDepth--;
        $this->jsonExpected = $prevExpected;
        $this->blockDepth--;
        $this->scope = $saved;

        $last = $e->block !== [] ? $e->block[count($e->block) - 1] : null;
        // 不可达兜底值告警：跳转语句之后仍有语句（规范 15 章「块内跳转」）
        foreach ($e->block as $i => $stmt) {
            if (($stmt instanceof ReturnStmt || $stmt instanceof BreakStmt || $stmt instanceof ContinueStmt)
                && $i < count($e->block) - 1) {
                $this->errors->warn('statement after a jump in an or block is unreachable (including the fallback value)', $e->block[$i + 1]->pos);
                break;
            }
        }
        if ($last instanceof ReturnStmt || $last instanceof BreakStmt || $last instanceof ContinueStmt) {
            return; // 块以跳转终止：不产生兜底值
        }
        if ($last instanceof ExprStmt) {
            if ($last->expr instanceof CallExpr && $last->expr->name === 'error' && $last->expr->args !== []) {
                return; // error(...) 永不返回，可与任何兜底类型兼容
            }
            if ($expectType !== Type::NONE && !$this->assignableExpr($expectType, $last->expr)) {
                $this->error(
                    'or block fallback value type mismatch: expected ' . $this->table->displayName($expectType)
                    . ', got ' . $this->table->displayName($last->expr->type) . $this->narrowHint($expectType, $last->expr->type),
                    $e->pos,
                );
            }
            return;
        }
        $this->error('or block must end with an expression or a jump statement (return/break/continue)', $e->pos);
    }

    // ------------------------------------------------------------------ match / if 表达式 / for 表达式

    /**
     * match（规范 09 章）：主体求值一次；模式与主体类型核对；
     * 穷尽性编译检查（决策表：无 else 且未覆盖 → 编译错误）。
     */
    private function checkMatch(MatchExpr $e, int $expect = Type::NONE): int
    {
        $subjT = $this->checkExpr($e->subject);
        $subjClass = $this->table->isClass($subjT) ? $this->table->classByCode($subjT) : null;
        if ($subjT === Type::NONE) {
            return Type::NONE; // 主体已报错
        }

        $savedPattern = $this->patternCtx;
        $this->patternCtx = true; // 反引号字符字面量仅模式上下文合法

        $armTypes = [];
        $elseSeen = false;
        $coveredEnumCases = [];
        $coveredBools = [];

        foreach ($e->arms as $arm) {
            foreach ($arm->patterns as $p) {
                if ($p->kind === 'else') {
                    if ($elseSeen) {
                        $this->error('match can only have one else branch', $p->pos);
                    }
                    $elseSeen = true;
                    continue;
                }
                $this->checkMatchPattern($p, $subjT, $subjClass, $coveredEnumCases, $coveredBools);
            }
            // 分支体：子作用域（标签/goto 深度同步 +1）；末表达式按外层期望类型上下文定型
            $saved = $this->scope;
            $this->scope = new Scope($saved, $saved->fn);
            $this->blockDepth++;
            $this->checkStmts($arm->body, $expect);
            $this->blockDepth--;
            $this->scope = $saved;
            $last = $arm->body !== [] ? $arm->body[count($arm->body) - 1] : null;
            $armTypes[] = $last instanceof ExprStmt ? $last->expr->type : Type::I_VOID;
        }
        $this->patternCtx = $savedPattern;

        // 穷尽性（规范 09 章 + 决策表第六节）
        if (!$elseSeen) {
            $this->checkMatchExhaustive($e, $subjT, $subjClass, $coveredEnumCases, $coveredBools);
        }

        // 分支类型统合：全 void → void（语句式）；有值分支 → 公共类型（表达式式）
        $common = null;
        foreach ($armTypes as $t) {
            if ($t === Type::NONE) {
                return Type::NONE; // 分支已报错
            }
            $common = $common === null ? $t : $this->commonType($common, $t);
            if ($common === Type::NONE) {
                $this->error(
                    'match arm types are inconsistent (mixing void and non-void): cannot unify, '
                    . 'all arms of an expression match must produce values of the same type',
                    $e->pos,
                );
                return Type::NONE;
            }
        }
        return $common ?? Type::I_VOID;
    }

    /** 单个模式检查：范围 / 字面 / 常量 / 枚举 case / 类名（裸类名由 Checker 重分类）。 */
    private function checkMatchPattern(
        MatchPattern $p,
        int $subjT,
        ?ClassSymbol $subjClass,
        array &$coveredEnumCases,
        array &$coveredBools,
    ): void {
        if ($p->kind === 'range') {
            $lt = $this->checkExpr($p->low);
            $rt = $this->checkExpr($p->high);
            if (!$this->table->isIntLike($lt) || !$this->table->isIntLike($rt)) {
                $this->error(
                    'range pattern bounds must be integers or backtick chars (got '
                    . $this->table->displayName($lt) . ' and ' . $this->table->displayName($rt) . ')',
                    $p->pos,
                );
                return;
            }
            // 主体：整数直接比较；单字符 string 按首字符码比较（规范 09 章示例 $c = "t"）
            if (!$this->table->isIntLike($subjT) && $subjT !== Type::I_STRING) {
                $this->error(
                    'range pattern subject must be an integer or string (got ' . $this->table->displayName($subjT) . ')',
                    $p->pos,
                );
                return;
            }
            $t = $this->promoteInts($lt, $rt);
            if ($t === Type::NONE) {
                $this->error('range pattern bounds have no common integer type, an explicit cast is required', $p->pos);
                return;
            }
            $p->type = $t;
            return;
        }

        // 'lit'：字面量 / 常量名 / 枚举 case / 裸类名（Checker 按名字解析重分类）
        if ($p->lit instanceof NameExpr && !$p->lit->isLocal) {
            $name = $p->lit->name;
            $isConst = $this->scope->findConst($name) !== null
                || isset($this->table->consts[$name])
                || (str_contains($name, '\\')
                    && isset($this->table->consts[substr($name, strrpos($name, '\\') + 1)]));
            if (!$isConst) {
                $class = $this->table->classes[$name] ?? null;
                $iface = $this->table->ifaces[$name] ?? null;
                if ($class !== null || $iface !== null) {
                    // 类名模式（对象使用模式，规范 09 章）
                    $p->kind = 'class';
                    $p->class = $name;
                    if (!$this->table->isClass($subjT) && !$this->table->isInterface($subjT)) {
                        $this->error(
                            'class-name pattern subject must be an object (got '
                            . $this->table->displayName($subjT) . ')',
                            $p->pos,
                        );
                    }
                    return;
                }
            }
        }

        $t = $this->checkExpr($p->lit);
        if ($t === Type::NONE) {
            return; // 已报错
        }
        // 枚举 case 覆盖登记（穷尽性检查用）
        if ($p->lit instanceof StaticConst && $p->lit->isEnumCase && $subjClass?->isEnum) {
            $caseClass = $this->resolveStaticClass($p->lit->class);
            if ($caseClass !== null && $caseClass->name === $subjClass->name) {
                $coveredEnumCases[$p->lit->name] = true;
            }
        }
        if ($p->lit instanceof BoolLit) {
            $coveredBools[$p->lit->value ? 'true' : 'false'] = true;
        }
        if (!$this->comparable($t, $subjT)) {
            $this->error(
                'match pattern type does not match subject: pattern '
                . $this->table->displayName($t) . ', subject '
                . $this->table->displayName($subjT),
                $p->pos,
            );
        }
    }

    /** 穷尽性编译检查：枚举全 case / bool 全值可编译期验证；其余主体必须带 else。 */
    private function checkMatchExhaustive(
        MatchExpr $e,
        int $subjT,
        ?ClassSymbol $subjClass,
        array $coveredEnumCases,
        array $coveredBools,
    ): void {
        if ($subjClass?->isEnum) {
            $missing = [];
            foreach ($subjClass->enumCases as $c) {
                if (!isset($coveredEnumCases[$c['name']])) {
                    $missing[] = $c['name'];
                }
            }
            if ($missing !== []) {
                $this->error(
                    'match not exhaustive: enum ' . $subjClass->name . ' is missing case '
                    . implode(', ', $missing) . ' (no else branch, spec 09)',
                    $e->pos,
                );
            }
            return;
        }
        if ($subjT === Type::I_BOOL) {
            if (!isset($coveredBools['true']) || !isset($coveredBools['false'])) {
                $this->error('match not exhaustive: bool subject is missing true/false branch (no else branch, spec 09)', $e->pos);
            }
            return;
        }
        $this->error(
            'match not exhaustive: coverage completeness of subject type ' . $this->table->displayName($subjT)
            . ' cannot be verified at compile time, add an else branch (spec 09)',
            $e->pos,
        );
    }

    /** if 表达式（规范 09 章）：条件 bool；两分支末表达式类型统合。 */
    private function checkIfExpr(IfExpr $e, int $expect = Type::NONE): int
    {
        $this->requireBool($e->cond, 'if expression condition');
        $tt = $this->checkBranchValue($e->then, 'if expression then branch', $e->pos, $expect);
        if ($e->else === null) {
            return Type::NONE; // Parser 已报错
        }
        $et = $this->checkBranchValue($e->else, 'if expression else branch', $e->pos, $expect);
        if ($tt === Type::NONE || $et === Type::NONE) {
            return Type::NONE;
        }
        $common = $this->commonType($tt, $et);
        if ($common === Type::NONE) {
            $this->error(
                'if expression branches have mismatched types: '
                . $this->table->displayName($tt) . ' and ' . $this->table->displayName($et),
                $e->pos,
            );
        }
        return $common;
    }

    /** 值分支块检查：子作用域 + 末表达式提供值（按 $expect 上下文定型）。 */
    private function checkBranchValue(array $stmts, string $what, ?Pos $pos, int $expect = Type::NONE): int
    {
        $saved = $this->scope;
        $this->scope = new Scope($saved, $saved->fn);
        $this->blockDepth++;
        $this->checkStmts($stmts, $expect);
        $this->blockDepth--;
        $this->scope = $saved;
        $last = $stmts !== [] ? $stmts[count($stmts) - 1] : null;
        if (!$last instanceof ExprStmt) {
            $this->error("{$what} must end with an expression statement providing a value", $pos);
            return Type::NONE;
        }
        $t = $last->expr->type;
        if ($t === Type::NONE || $t === Type::I_VOID) {
            $this->error("{$what} last expression must produce a value", $pos);
            return Type::NONE;
        }
        return $t;
    }

    /** for 表达式（规范 09 章）：值 = 循环体末表达式的最后一次求值结果。 */
    private function checkForExpr(ForExpr $e): int
    {
        $this->checkStmt($e->loop); // 复用 ForStmt 的作用域/循环变量/主体检查
        $last = $e->loop->body !== [] ? $e->loop->body[count($e->loop->body) - 1] : null;
        if (!$last instanceof ExprStmt) {
            $this->error('for expression loop body must end with an expression statement providing a value (spec 09)', $e->pos);
            return Type::NONE;
        }
        $t = $last->expr->type;
        if ($t === Type::NONE || $t === Type::I_VOID) {
            $this->error('for expression last expression must produce a value', $e->pos);
            return Type::NONE;
        }
        return $t;
    }

    private function checkStaticConst(StaticConst $e): int
    {
        // 接口常量（规范 13 章：Shape::MAX_SIDES——经接口名访问恒为接口值）
        $iface = $e->class === 'self' ? null : ($this->table->ifaces[$e->class] ?? null);
        if ($iface !== null) {
            $c = $iface->findConst($e->name);
            if ($c === null) {
                $this->error("interface {$iface->name} has no constant {$e->name}", $e->pos);
                return Type::NONE;
            }
            return $c->type;
        }
        $class = $this->resolveStaticClass($e->class);
        if ($class === null) {
            return Type::NONE;
        }
        $this->markLsbUse($e->class);
        if ($class->isEnum) {
            $case = $class->findEnumCase($e->name);
            if ($case !== null) {
                $e->isEnumCase = true;
                return $class->code;
            }
        }
        $const = $class->findConst($e->name);
        if ($const === null) {
            // 类未声明时继承实现的接口常量（规范 13 章：实现类直接继承）
            foreach ($this->requiredInterfaces($class) as $iconstIface) {
                $c = $iconstIface->findConst($e->name);
                if ($c !== null) {
                    return $c->type;
                }
            }
            $this->error("class {$class->name} has no constant {$e->name}", $e->pos);
            return Type::NONE;
        }
        if ($const->owner !== null && !$this->canAccess($const->owner, $const->vis)) {
            $this->error("cannot access {$const->owner->name}'s {$const->vis} constant {$e->name}", $e->pos);
            return Type::NONE;
        }
        return $const->type;
    }

    private function checkVar(VarExpr $e): int
    {
        $sym = $this->scope->find($e->name);
        if ($sym === null) {
            $this->error("undefined variable \${$e->name}", $e->pos);
            return Type::NONE;
        }
        $this->gateClosureVar($e->name, $e->pos);
        $e->sym = $sym;
        $e->ifaceUnwrap = $sym->ifaceCValue;
        $e->narrowCast = $sym->narrowShadow && $sym->cStorageType !== $sym->type;
        return $sym->type;
    }

    /**
     * 闭包体变量访问门（doc/guide/closure.md §3.7）：
     * 箭头闭包自动按值捕获"直接外层函数/闭包"的变量；function 闭包必须显式 use。
     * 跨越闭包边界的传递捕获报错。
     */
    private function gateClosureVar(string $name, Pos $pos): void
    {
        if ($this->closureCtx === []) {
            return;
        }
        $ctx = $this->closureCtx[count($this->closureCtx) - 1];
        if (isset($ctx['scope']->vars[$name])) {
            return; // 已是本闭包的捕获 / 参数 / 局部
        }
        $owner = $this->findOwnerScope($name);
        if ($owner === null) {
            return; // 未定义：由调用方报错
        }
        // owner 在本闭包体内的子作用域（for/if/while 局部）：沿父链可达闭包作用域
        // → 本闭包局部，非捕获（否则误报 nested closures——2026-12-23 实测修复）
        for ($s = $owner; $s !== null; $s = $s->parent) {
            if ($s === $ctx['scope']) {
                return;
            }
        }
        if ($owner->fn !== $ctx['containerFn']) {
            $this->error('nested closures can only capture variables of the directly enclosing function/closure', $pos);
            return;
        }
        if (!$ctx['auto']) {
            $this->error("variable \${$name} in closure body must be captured with use (...)", $pos);
            return;
        }
        $sym = $owner->vars[$name];
        // 借用禁捕获（规范 18 章 §6）：借用指针进闭包 env = 存入堆（C_ 句柄豁免）
        if ($this->table->isBorrowedPtr($sym->type)) {
            $this->error("a borrowed pointer \${$name} cannot be captured by a closure (spec 18)", $pos);
        }
        $ctx['node']->resolvedCaptures[] = ['name' => $name, 'byRef' => false, 'type' => $sym->type, 'boxed' => $sym->boxed];
        $vs = new VarSymbol($name, $sym->type, $pos);
        $vs->isCapture = true;
        $ctx['scope']->vars[$name] = $vs;
    }

    private function findOwnerScope(string $name): ?Scope
    {
        for ($s = $this->scope; $s !== null; $s = $s->parent) {
            if (isset($s->vars[$name])) {
                return $s;
            }
        }
        return null;
    }

    // ------------------------------------------------------------------ 闭包与调用

    private function checkClosure(ClosureExpr $e): int
    {
        $paramTypes = [];
        // FnSymbol 按 AST 节点记忆化：两遍检查共用（参数重建幂等）
        if (isset($this->closureFns[$e])) {
            $closureFn = $this->closureFns[$e];
            $closureFn->params = [];
        } else {
            $closureFn = new FnSymbol('%closure', $e->pos);
            $this->closureFns[$e] = $closureFn;
        }
        if ($e->sigOverride !== null) {
            // 具名函数适配 fn 类型实参：签名直接给定（apply(1, 2, sub)）
            foreach ($e->sigOverride['params'] as $i => $pt) {
                $paramTypes[] = $pt;
                $closureFn->params[] = new ParamSymbol($pt, 'arg' . $i, false, null, $e->pos);
            }
            $closureFn->ret = $e->sigOverride['ret'];
        } else {
            foreach ($e->params as $p) {
                $t = $this->resolveTypeRef($p->typeRef);
                if ($t === Type::NONE || $t === Type::I_VOID) {
                    $this->error('invalid closure parameter type', $p->pos);
                }
                $paramTypes[] = $t;
                $closureFn->params[] = new ParamSymbol($t, $p->name, $p->hasDefault, $p->default, $p->pos);
            }
        }

        // 捕获列表：类型取自创建点作用域；byRef 标记外层变量为盒子存储
        $resolved = [];
        foreach ($e->captures as $c) {
            $sym = $this->scope->find($c['name']);
            if ($sym === null) {
                $this->error("captured variable \${$c['name']} does not exist", $e->pos);
                continue;
            }
            // 借用禁捕获（规范 18 章 §6）：借用指针进闭包 env = 存入堆（C_ 句柄豁免）
            if ($this->table->isBorrowedPtr($sym->type)) {
                $this->error("a borrowed pointer \${$c['name']} cannot be captured by a closure (spec 18)", $e->pos);
            }
            if ($c['byRef']) {
                if ($this->closureDepth > 0 || $sym->isCapture) {
                    $this->error('by-reference captured variable must be a local variable/parameter of the directly enclosing function', $e->pos);
                } else {
                    $sym->boxed = true;
                }
            }
            $resolved[] = ['name' => $c['name'], 'byRef' => $c['byRef'], 'type' => $sym->type, 'boxed' => $sym->boxed];
        }
        foreach ($e->params as $p) {
            foreach ($resolved as $c) {
                if ($c['name'] === $p->name) {
                    $this->error("captured variable \${$p->name} has the same name as a closure parameter", $p->pos);
                }
            }
        }
        $e->resolvedCaptures = $resolved;

        $ret = $closureFn->ret;
        if ($ret === Type::NONE) {
            if ($e->sigOverride !== null) {
                $ret = $closureFn->ret = $e->sigOverride['ret'];
            } else {
                $ret = $e->ret !== null ? $this->resolveTypeRef($e->ret) : Type::NONE;
                if ($ret === Type::NONE && !$e->isArrow) {
                    $ret = Type::I_VOID; // 块体闭包省略返回类型 = void
                }
                $closureFn->ret = $ret;
            }
        }

        // 闭包体：独立作用域（穿透查外层由 gateClosureVar 把关）+ 独立函数上下文
        $savedScope = $this->scope;
        $savedFn = $this->curFn;
        // 标签/goto 是函数级概念：闭包体是独立函数，标签空间与外层隔离
        $savedLabels = $this->curLabels;
        $savedGotos = $this->pendingGotos;
        $savedBlockDepth = $this->blockDepth;
        $this->curLabels = [];
        $this->pendingGotos = [];
        $this->blockDepth = 0;
        $scope = new Scope($savedScope, $closureFn);
        foreach ($resolved as $c) {
            $vs = new VarSymbol($c['name'], $c['type'], $e->pos);
            $vs->isCapture = true;
            $scope->vars[$c['name']] = $vs;
        }
        foreach ($closureFn->params as $ps) {
            $vs = new VarSymbol($ps->name, $ps->type, $ps->pos);
            $scope->vars[$ps->name] = $vs;
        }
        $this->scope = $scope;
        $this->curFn = $closureFn;
        $this->closureCtx[] = ['auto' => $e->isArrow, 'scope' => $scope, 'node' => $e, 'containerFn' => $savedFn];
        $this->closureDepth++;
        // 箭头闭包末表达式即返回值（tail return）：声明了返回类型时按之上下文定型
        $bodyExpect = ($e->isArrow && $closureFn->ret !== Type::NONE) ? $closureFn->ret : Type::NONE;
        $this->checkStmts($e->body, $bodyExpect);
        $this->closureDepth--;
        array_pop($this->closureCtx);
        $this->validateGotos(); // 闭包自身的 goto 校验
        $this->curLabels = $savedLabels;
        $this->pendingGotos = $savedGotos;
        $this->blockDepth = $savedBlockDepth;
        $this->scope = $savedScope;
        $this->curFn = $savedFn;

        // fn 块体隐式返回（规范 04 章）：末表达式即返回值（无显式 return 时；仅 fn）
        if ($e->isArrow && $closureFn->ret !== Type::I_VOID) {
            $hasReturn = false;
            foreach ($e->body as $st) {
                if ($st instanceof ReturnStmt) {
                    $hasReturn = true;
                    break;
                }
            }
            if (!$hasReturn) {
                $last = $e->body === [] ? null : $e->body[count($e->body) - 1];
                if ($last instanceof ExprStmt && $last->expr->type !== Type::NONE) {
                    if ($closureFn->ret === Type::NONE) {
                        $closureFn->ret = $last->expr->type;
                    } elseif (!$this->assignable($closureFn->ret, $last->expr->type)) {
                        $this->error(
                            'fn block last expression type does not match return type: expected '
                            . $this->table->displayName($closureFn->ret) . ', got '
                            . $this->table->displayName($last->expr->type),
                            $last->expr->pos,
                        );
                    }
                    $last->tailReturn = true;
                }
            }
        }

        $ret = $closureFn->ret;
        if ($ret === Type::NONE) {
            $ret = Type::I_VOID; // 箭头闭包体无 return
        }
        $e->sig = ['ret' => $ret, 'params' => $paramTypes];
        // 闭包静态类型 = 具名 fn 类型；赋值/传参按签名一致检查
        return $this->table->fnTypeOf($paramTypes, $ret);
    }

    private function checkInvoke(InvokeExpr $e): int
    {
        // 闭包字面量直接调用（管道右侧 (fn...) 等）：签名在节点上
        if ($e->callee instanceof ClosureExpr) {
            $this->checkExpr($e->callee); // 先检查闭包（填充 sig / 捕获）
            $sig = $e->callee->sig;
            if ($sig === null) {
                return Type::NONE;
            }
            $e->sig = $sig;
            // 闭包字面量直接调用：经 thunk 间接执行，静态不可分析 → 强制深度保护
            if ($this->curFn !== null) {
                $this->curFn->forceDepthGuard = true;
            }
            return $this->checkClosureCallArgs($sig, $e->args, $e->pos, 'closure');
        }
        $name = $e->callee instanceof VarExpr ? $e->callee->name : '';
        $sym = $name !== '' ? $this->scope->find($name) : null;
        if ($sym === null || (!$this->table->isFnType($sym->type) && !$this->table->isCfunType($sym->type))) {
            $this->error(
                $sym === null
                    ? "undefined variable \${$name}"
                    : "variable \${$name} is not callable (type {$this->table->displayName($sym->type)} is not an fn/cfun type)",
                $e->pos,
            );
            foreach ($e->args as $arg) {
                $this->checkExpr($arg);
            }
            return Type::NONE;
        }
        $this->gateClosureVar($name, $e->pos);
        // fn/cfun 类型变量的静态签名直接来自类型系统（无需运行期推导）
        $ft = $sym->type;
        $sig = ['ret' => $this->table->fnRetOf($ft), 'params' => $this->table->fnParamsOf($ft)];
        $e->sig = $sig;
        $e->isCfn = $this->table->isCfunType($ft);
        // 间接调用（经 thunk 或 C 函数指针）静态不可分析 → 调用方强制深度保护
        if ($this->curFn !== null) {
            $this->curFn->forceDepthGuard = true;
        }
        return $this->checkClosureCallArgs($sig, $e->args, $e->pos, $e->isCfn ? 'callback' : 'closure');
    }

    /** 闭包/fn 调用的实参检查（含具名函数适配 fn 类型形参）。 */
    private function checkClosureCallArgs(array $sig, array $args, ?Pos $pos, string $what): int
    {
        $n = count($args);
        if ($n > count($sig['params'])) {
            $this->error($what . ' call has too many arguments', $pos);
        }
        foreach ($sig['params'] as $i => $pt) {
            if ($i >= $n) {
                $this->error($what . ' call is missing argument ' . ($i + 1), $pos);
                continue;
            }
            if ($this->table->isFnType($pt) && $args[$i] instanceof NameExpr) {
                $this->adaptNamedFn($args[$i], $pt);
            }
            // cfun 只收回调闭包，不收裸具名函数（规范 18 章 §3：TPHP 侧函数值 = 闭包）
            if ($this->table->isCfunType($pt) && $args[$i] instanceof NameExpr) {
                $this->error('a named function cannot be passed as a C callback; wrap it in a closure: fn(...) => ... (spec 18)', $args[$i]->pos);
                $args[$i]->fnAdapterFailed = true; // 已报错：不再追加裸名字的 undefined name
            }
            $at = $this->checkExprWith($args[$i], $pt);
            if ($this->table->isCfunType($pt)) {
                if ($args[$i] instanceof ClosureExpr) {
                    // 闭包先 check（回填捕获/签名）再校验；零捕获闭包由 Gen 发零 env 转发 thunk
                    $this->checkCfunClosure($args[$i], $pt);
                } elseif (!($args[$i] instanceof NameExpr) && !$this->assignableExpr($pt, $args[$i])) {
                    $this->error($what . ' call argument ' . ($i + 1) . ' type mismatch: expected '
                        . $this->table->displayName($pt) . ', got '
                        . $this->table->displayName($at), $args[$i]->pos);
                }
                continue;
            }
            if (!$this->assignableExpr($pt, $args[$i])) {
                $this->error($what . ' call argument ' . ($i + 1) . ' type mismatch: expected '
                    . $this->table->displayName($pt) . ', got '
                    . $this->table->displayName($at), $args[$i]->pos);
            }
        }
        return $sig['ret'];
    }

    /**
     * cfun 形参的闭包实参校验（规范 18 章 §3）：
     * 零捕获（C 单字函数指针没有 env 位置，带捕获走 user_data 模式）+ 签名逐一同型。
     */
    private function checkCfunClosure(ClosureExpr $e, int $cfunType, bool $hasCtx = false): void
    {
        // 捕获闭包需要 cfun+ctx 自动配对（spec 18 §3 方向 A'）：extern 末位 voidptr
        // ctx 形参的实参被省略（hasCtx）时放行——ctx 由调用点装箱自动补；
        // 无 ctx 通道（qsort 形态）或显式传了 ctx 实参则维持禁令（user_data 提示）。
        if ($e->resolvedCaptures !== [] && !$hasCtx) {
            $this->error(
                'a capturing closure cannot be a C callback (C function pointers carry no environment; use the user_data pattern: a cfun parameter plus a voidptr ctx with the ctx argument omitted, spec 18)',
                $e->pos,
            );
            return;
        }
        $sig = $e->sig;
        if ($sig === null || $sig['ret'] === Type::NONE) {
            return; // 闭包自身已报错
        }
        $params = $this->table->fnParamsOf($cfunType);
        $ret = $this->table->fnRetOf($cfunType);
        $m = count($params);
        $n = count($sig['params']);
        // 全参（含末位 ctx，闭包自行处置）或少末位（ctx 由语言接管）两种形态
        if ($n !== $m && $n !== $m - 1) {
            $this->error(
                'closure parameter count (' . $n . ') does not match cfun type (' . $m . ')'
                . ' — omit the trailing voidptr ctx parameter or match all ' . $m,
                $e->pos,
            );
            return;
        }
        for ($i = 0; $i < $n; $i++) {
            if (!$this->assignable($sig['params'][$i], $params[$i])) {
                $this->error(
                    'closure parameter ' . ($i + 1) . ' type does not match cfun: cfun requires '
                    . $this->table->displayName($params[$i]) . ', closure declares '
                    . $this->table->displayName($sig['params'][$i]),
                    $e->pos,
                );
                return;
            }
        }
        if ($ret !== Type::I_VOID && !$this->assignable($ret, $sig['ret'])) {
            $this->error(
                'closure return type does not match cfun: cfun requires '
                . $this->table->displayName($ret) . ', closure declares '
                . $this->table->displayName($sig['ret']),
                $e->pos,
            );
        }
    }

    /**
     * 具名函数 → fn 类型实参适配（规范 04 章 apply(1, 2, sub)）。
     * 校验签名一致后打标记（fnAdapter），Gen 生成适配 thunk；
     * 名字不是用户函数（内置不可作值传递 / 未定义）时静默交回 checkName 报错。
     * cfun（C 函数指针）不收具名函数——只收回调闭包（规范 18 章 §3）。
     */
    private function adaptNamedFn(NameExpr $arg, int $fnType): void
    {
        $fn = $this->table->fns[$arg->name] ?? null;
        if ($fn === null || $fn->isBuiltin) {
            return; // 未定义 / 内置函数不可作值传递（规范 04 章）→ checkName 原路径报错
        }
        foreach ($fn->params as $p) {
            if ($p->byRef) {
                $this->error(
                    "function {$arg->name}() has by-reference parameters and cannot be used as an fn type value (fn type signatures cannot express &, spec 04/16)",
                    $arg->pos,
                );
                $arg->fnAdapterFailed = true;
                return;
            }
        }
        $params = $this->table->fnParamsOf($fnType);
        $ret = $this->table->fnRetOf($fnType);
        if (count($fn->params) !== count($params)) {
            $this->error(
                "function {$arg->name}() parameter count (" . count($fn->params) . ') does not match fn type ('
                . count($params) . ')',
                $arg->pos,
            );
            $arg->fnAdapterFailed = true;
            return;
        }
        foreach ($params as $i => $pt) {
            if (!$this->assignable($fn->params[$i]->type, $pt)) {
                $this->error(
                    "function {$arg->name}() parameter " . ($i + 1) . " type does not match fn type: fn requires "
                    . $this->table->displayName($pt) . ', function declares '
                    . $this->table->displayName($fn->params[$i]->type),
                    $arg->pos,
                );
                $arg->fnAdapterFailed = true;
                return;
            }
        }
        if ($ret !== Type::I_VOID && !$this->assignable($ret, $fn->ret)) {
            $this->error(
                "function {$arg->name}() return type does not match fn type: fn requires "
                . $this->table->displayName($ret) . ', function declares '
                . $this->table->displayName($fn->ret),
                $arg->pos,
            );
            $arg->fnAdapterFailed = true;
            return;
        }
        $arg->fnAdapter = ['ret' => $ret, 'params' => $params];
    }

    private function checkInterpStr(InterpStr $e): int
    {
        foreach ($e->parts as $part) {
            if (is_string($part)) {
                continue;
            }
            $t = $this->checkExpr($part);
            if (!$this->table->isScalar($t)) {
                $this->error(
                    'interpolated expression must be a scalar (got ' . $this->table->displayName($t) . ')',
                    $part->pos,
                );
            }
        }
        return Type::I_STRING;
    }

    private function checkArrayLit(ArrayLit $e): int
    {
        if ($e->items === []) {
            return Type::I_ARRAY; // 空数组：借赋值目标的元素类型
        }
        $t = $this->checkExpr($e->items[0]);
        for ($i = 1; $i < count($e->items); $i++) {
            $et = $this->checkExpr($e->items[$i]);
            $common = $this->commonType($t, $et);
            if ($common === Type::NONE) {
                $this->error(
                    'array element types are inconsistent: ' . $this->table->displayName($t)
                    . ' and ' . $this->table->displayName($et),
                    $e->items[$i]->pos,
                );
                return Type::NONE;
            }
            $t = $common;
        }
        return $this->table->arrayOf($t);
    }

    /** 数组字面量按目标元素类型做上下文检查（new Cat(...) → Cat[]）。 */
    private function checkArrayLitAgainst(ArrayLit $e, int $elem): void
    {
        foreach ($e->items as $item) {
            // 元素位同样带期望类型：嵌套数组字面量借元素类型递归定型
            //（[[]] → 内层 [] 必须定型为内层数组类型，否则 Gen 按裸 I_ARRAY 建错尺寸数组）
            $t = $this->checkExprWith($item, $elem);
            if (!$this->assignableExpr($elem, $item)) {
                $this->error(
                    'array element type mismatch: expected ' . $this->table->displayName($elem)
                    . ', got ' . $this->table->displayName($t) . $this->narrowHint($elem, $t),
                    $item->pos,
                );
            }
        }
    }

    /** 类型上下文中的数组类型码：T[] 或可空 ?T[] 的内层数组；非数组上下文返回 Type::NONE。 */
    private function arrayContextOf(int $type): int
    {
        if ($this->table->isArray($type)) {
            return $type;
        }
        if ($this->table->isNullable($type)) {
            $inner = $this->table->nullableElemOf($type);
            if ($this->table->isArray($inner)) {
                return $inner;
            }
        }
        return Type::NONE;
    }

    /**
     * 带期望类型的数组字面量检查（上下文定型）：期望为数组 / 可空数组时，字面量借元素
     * 类型逐元素核对并返回内层数组类型（可空包装由消费侧的 nullableWrap 按声明类型生成）；
     * 非数组期望退回普通 checkArrayLit（裸 I_ARRAY 交由调用方报类型不匹配）。
     * 不能退回普通 checkArrayLit：空字面量只得到裸 I_ARRAY、非空字面量得到无元素上下文
     * 的数组类型，进 Gen 都会按错误元素尺寸/释放标志建数组（sizeof(void) 仅 1 字节）。
     */
    private function checkArrayLitWithExpect(ArrayLit $e, int $expect): int
    {
        $arrT = $this->arrayContextOf($expect);
        if ($arrT === Type::NONE) {
            return $this->checkArrayLit($e);
        }
        $this->checkArrayLitAgainst($e, $this->table->arrayElemOf($arrT));
        return $arrT;
    }

    /** instanceof：左侧须为对象；右侧为类/接口并尝试编译期折叠。 */
    private function checkInstanceOf(InstanceOfExpr $e): int
    {
        $objT = $this->checkExpr($e->obj);
        if (!$this->table->isClass($objT) && !$this->table->isInterface($objT)) {
            $this->error(
                'instanceof left side must be an object (got ' . $this->table->displayName($objT) . ')',
                $e->obj->pos,
            );
            return Type::I_BOOL;
        }
        if ($this->table->classByCode($objT)?->isStruct) {
            // struct 是值类型（无对象头）：类型判定静态可定（无继承层次），走编译期折叠
            // （右侧为接口时：装箱 vtable 的类型头参与运行期判定，见 foldInstanceOf 返回 null 的兜底）
        }
        $cls = $this->table->classes[$e->class] ?? null;
        $iface = $this->table->ifaces[$e->class] ?? null;
        if ($cls === null && $iface === null) {
            if ($e->class !== '<error>') {
                $this->error("undefined class/interface '{$e->class}' on the right of instanceof", $e->pos);
            }
            return Type::I_BOOL;
        }
        $e->folded = $this->foldInstanceOf($objT, $cls, $iface);
        return Type::I_BOOL;
    }

    /**
     * 编译期折叠：静态类型足以判定结果时返回常量，否则 null（运行时判定）。
     * 规则（单继承下后代集合不相交即可判定 false）：
     *  - 左侧类型是右侧类的后代 → true；两者无继承关系（类/类）→ false
     *  - 右侧类是左侧类的后代 → 运行时（实例可能是该类或其子类）
     *  - 接口参与（左侧为接口，或右侧为接口且左侧类未实现且非 final）→ 运行时
     */
    private function foldInstanceOf(int $objT, ?ClassSymbol $cls, ?InterfaceSymbol $iface): ?bool
    {
        $objIsClass = $this->table->isClass($objT);
        $objIsIface = $this->table->isInterface($objT);

        if ($cls !== null) {
            if ($objT === $cls->code) {
                return true;
            }
            if ($objIsClass) {
                $sc = $this->table->classByCode($objT);
                if ($sc === null) {
                    return null;
                }
                if ($sc->isSubclassOf($cls)) {
                    return true;
                }
                if ($cls->isSubclassOf($sc)) {
                    return null; // 右侧是左侧的后代：实例可能是它
                }
                return false; // 类/类无继承关系 → 后代集合不相交
            }
            return null; // 左侧是接口：实现类未知
        }

        // 右侧是接口
        if ($objIsClass) {
            $sc = $this->table->classByCode($objT);
            if ($sc !== null && $this->classImplements($sc, $iface)) {
                return true;
            }
            if ($sc !== null && $sc->isStruct) {
                return false; // struct 无子类：未实现该接口即为 false（静态可判）
            }
            return null; // 子类可能实现
        }
        if ($objIsIface) {
            $si = $this->table->interfaceByCode($objT);
            if ($si !== null && $si->isSubinterfaceOf($iface)) {
                return true; // 子接口的实现类必然实现该接口
            }
            return null;
        }
        return null;
    }

    // -------------------------------------------------------------- 流敏感收窄

    /**
     * 从 `$x instanceof C` 提取「收窄事实」。
     * 仅当 C 为具体类（非接口/未定义/trait）且与 $x 当前静态类型构成合法收窄（`refinedClass`）时成立。
     *
     * @return array{name:string,class:int,cStorageType:int,pos:Pos}|null
     */
    private function instanceofFact(Expr $e): ?array
    {
        if (!$e instanceof InstanceOfExpr || !$e->obj instanceof VarExpr) {
            return null;
        }
        $cls = $this->table->classes[$e->class] ?? null;
        if ($cls === null) {
            return null; // 右侧为接口 / 未定义 / trait：不收窄（硬边界）
        }
        $sym = $this->scope->find($e->obj->name);
        if ($sym === null) {
            return null;
        }
        $refined = $this->refinedClass($sym->type, $cls->code);
        if ($refined === null) {
            return null;
        }
        // 存储类型取原始声明类型：影子叠加时沿用外层的存储类型（C 变量未变）
        return [
            'name' => $e->obj->name,
            'class' => $refined,
            'cStorageType' => $sym->narrowShadow ? $sym->cStorageType : $sym->type,
            'pos' => $e->obj->pos,
        ];
    }

    /**
     * 从条件表达式提取「正向收窄事实」。
     * 递归分解 `&&`（左右并集）；`!` / `||` / 三元不产生正向事实。
     * 支持 `$x != null`（可空收窄为 T，规范 14 章流程收窄形式一）。
     *
     * @return list<array{name:string,class:int,cStorageType:int,pos:Pos}>
     */
    private function narrowFacts(Expr $cond): array
    {
        if ($cond instanceof BinaryExpr && $cond->op === TokenKind::AndAnd) {
            return array_merge($this->narrowFacts($cond->left), $this->narrowFacts($cond->right));
        }
        $fact = $this->instanceofFact($cond);
        if ($fact !== null) {
            return [$fact];
        }
        $fact = $this->nullNarrowFact($cond, TokenKind::NotEq);
        return $fact === null ? [] : [$fact];
    }

    /**
     * 从条件表达式提取「否定收窄事实」：
     *  - `!($x instanceof C)`：条件为假 ⇒ $x 必为具体类 C
     *  - `$x == null`：条件为真 ⇒ 提前返回/跳出后 $x 非空（规范 14 章流程收窄形式二）
     * 其它形态返回 null。
     *
     * @return array{name:string,class:int,cStorageType:int,pos:Pos}|null
     */
    private function negativeNarrowFact(Expr $cond): ?array
    {
        if ($cond instanceof UnaryExpr && $cond->op === TokenKind::Not) {
            return $this->instanceofFact($cond->expr);
        }
        return $this->nullNarrowFact($cond, TokenKind::EqEq);
    }

    /**
     * 判空收窄事实：`$x != null`（$op=NotEq，条件为真 ⇒ 非空）或
     * `$x == null`（$op=EqEq，配合守卫子句使用）。非变量 / 非可空返回 null。
     *
     * @return array{name:string,class:int,cStorageType:int,pos:Pos}|null
     */
    private function nullNarrowFact(Expr $cond, TokenKind $op): ?array
    {
        if (!$cond instanceof BinaryExpr || $cond->op !== $op) {
            return null;
        }
        $var = null;
        if ($cond->right instanceof NullLit && $cond->left instanceof VarExpr) {
            $var = $cond->left;
        } elseif ($cond->left instanceof NullLit && $cond->right instanceof VarExpr) {
            $var = $cond->right;
        }
        if ($var === null) {
            return null;
        }
        $sym = $this->scope->find($var->name);
        if ($sym === null || !$this->table->isNullable($sym->type)) {
            return null; // 非可空变量与 null 比较本就是编译错误
        }
        $elem = $this->table->nullableElemOf($sym->type);
        if ($elem === Type::NONE) {
            return null;
        }
        return [
            'name' => $var->name,
            'class' => $elem,
            'cStorageType' => $sym->narrowShadow ? $sym->cStorageType : $sym->type,
            'pos' => $var->pos,
        ];
    }

    /**
     * 在**当前作用域**写入收窄事实，返回被覆盖的旧符号表。
     * 有语句作用域处（if/while/for 体）依托子作用域自然失效，无需回退；
     * 无语句作用域处（`&&` 右侧、三元 then）需成对 `restoreFacts` 回退。
     */
    private function applyFacts(array $facts): array
    {
        $saved = [];
        foreach ($facts as $f) {
            if (array_key_exists($f['name'], $saved)) {
                continue; // 同段内同名事实只保存一次原始符号
            }
            $saved[$f['name']] = $this->writeNarrow($f['name'], $f['class'], $f['cStorageType'], $f['pos']);
        }
        return $saved;
    }

    /** 回退 `applyFacts` 写入的收窄影子（恢复原符号或删除）。 */
    private function restoreFacts(array $saved): void
    {
        foreach ($saved as $name => $old) {
            if ($old === null) {
                unset($this->scope->vars[$name]);
            } else {
                $this->scope->vars[$name] = $old;
            }
        }
    }

    /**
     * 语句序列按控制流是否「必然终止」（所有路径以 return / break / continue /
     * error() 结束）。至少覆盖「最后一条语句即上述之一」的常见形态，供守卫子句收窄使用。
     */
    private function alwaysTerminates(array $stmts): bool
    {
        if ($stmts === []) {
            return false;
        }
        $last = $stmts[count($stmts) - 1];
        if ($last instanceof ReturnStmt || $last instanceof BreakStmt || $last instanceof ContinueStmt) {
            return true;
        }
        // error(...) 永不返回（规范 15 章）：守卫子句以 error 收尾同样使
        // 后续代码不可达——可空收窄在其后同样成立
        return $last instanceof ExprStmt && $last->expr instanceof CallExpr && $last->expr->never;
    }

    private function checkIndex(IndexExpr $e): int
    {
        $base = $this->checkExpr($e->base);
        if ($this->table->isString($base)) {
            if ($e->index === null) {
                $this->error('strings are immutable and cannot be append-assigned', $e->pos);
                return Type::NONE;
            }
            $this->requireIntLike($e->index, 'string index');
            return Type::I_STRING;
        }
        if ($this->table->isArray($base)) {
            if ($e->index === null) {
                $this->error('array append assignment ($a[] = v) can only be used as an assignment target', $e->pos);
                return Type::NONE;
            }
            $this->requireIntLike($e->index, 'array index');
            return $this->table->arrayElemOf($base);
        }
        $this->error(
            $e->index === null
                ? 'only arrays can be append-assigned'
                : $this->table->displayName($base) . ' type does not support index access',
            $e->pos,
        );
        return Type::NONE;
    }

    // ------------------------------------------------------------------ 运算

    private function checkBinary(BinaryExpr $e): int
    {
        $op = $e->op;

        if ($op === TokenKind::AndAnd) {
            // 短路：右侧仅在左侧为真时求值，可用左侧的 instanceof 事实收窄后再检查右侧
            $lt = $this->checkExpr($e->left);
            $saved = $this->applyFacts($this->narrowFacts($e->left));
            $rt = $this->checkExpr($e->right);
            $this->restoreFacts($saved);
            if ($this->table->isBool($lt) && $this->table->isBool($rt)) {
                return Type::I_BOOL;
            }
            $this->error('logical operators only support bool', $e->pos);
            return Type::NONE;
        }

        $lt = $this->checkExpr($e->left);
        $rt = $this->checkExpr($e->right);
        $table = $this->table;

        switch ($op) {
            case TokenKind::Plus:
                if ($table->isArray($lt) || $table->isArray($rt)) {
                    // 规范 16 章：数组 + 拼接已移除（同名运算符语义反转会静默产出错误结果）
                    $this->error(
                        'arrays do not support + (spec 16: $a->concat($b) returns a new array / $a->pushAll($b) appends in place)',
                        $e->pos,
                    );
                    return Type::NONE;
                }
                // fallthrough
            case TokenKind::Minus:
            case TokenKind::Star:
            case TokenKind::Slash:
                if ($lt === Type::I_STRING || $rt === Type::I_STRING) {
                    if ($lt === Type::I_STRING && $rt === Type::I_STRING && $op === TokenKind::Plus) {
                        return Type::I_STRING; // string + string = 拼接（规范 06/16 章）
                    }
                    $this->error(
                        $op === TokenKind::Plus
                            ? 'string and numbers do not convert implicitly, use an explicit strval() (spec 16)'
                            : 'string can only be concatenated with + and cannot take part in arithmetic (spec 16)',
                        $e->pos,
                    );
                    return Type::NONE;
                }
                return $this->requireNumericPair($lt, $e->left, $rt, $e->right, $e->pos);

            case TokenKind::Percent:
                if ($table->isIntLike($lt) && $table->isIntLike($rt)) {
                    return $this->numericPromoteExpr($lt, $e->left, $rt, $e->right);
                }
                $this->error('modulo only supports integer types', $e->pos);
                return Type::NONE;

            case TokenKind::EqEq:
            case TokenKind::NotEq:
                if ($this->comparable($lt, $rt)) {
                    return Type::I_BOOL;
                }
                $this->error(
                    $this->table->displayName($lt) . ' and '
                    . $this->table->displayName($rt) . ' are not comparable',
                    $e->pos,
                );
                return Type::NONE;

            case TokenKind::Lt:
            case TokenKind::Gt:
            case TokenKind::LtEq:
            case TokenKind::GtEq:
                if ($this->orderable($lt, $rt)) {
                    return Type::I_BOOL;
                }
                $this->error('relational comparison only supports numbers and strings', $e->pos);
                return Type::NONE;

            case TokenKind::KwIn:
            case TokenKind::NotIn:
                // 成员判断（规范 16 章）：字符串按子串、数组按元素值、左侧类型须一致
                if ($rt === Type::I_STRING) {
                    if ($lt !== Type::I_STRING) {
                        $this->error(
                            'string membership test requires the left side to be string (got ' . $this->table->displayName($lt) . ')',
                            $e->pos,
                        );
                        return Type::NONE;
                    }
                    return Type::I_BOOL;
                }
                if ($this->table->isArray($rt)) {
                    $elem = $this->table->arrayElemOf($rt);
                    if ($this->table->isNullable($elem) || $this->table->isInterface($elem)) {
                        $this->error(
                            'in does not yet support arrays with nullable or interface elements',
                            $e->pos,
                        );
                        return Type::NONE;
                    }
                    if ($this->table->isClass($elem) && $this->table->classByCode($elem)?->isStruct) {
                        $this->error('in does not support arrays with struct elements (structs have no value-equality semantics)', $e->pos);
                        return Type::NONE;
                    }
                    if (!$this->assignableExpr($elem, $e->left)) {
                        $this->error(
                            'in left side type must match the array element type: container element '
                            . $this->table->displayName($elem) . ', left side '
                            . $this->table->displayName($lt),
                            $e->pos,
                        );
                        return Type::NONE;
                    }
                    return Type::I_BOOL;
                }
                $this->error(
                    'in right side must be an array or string (got ' . $this->table->displayName($rt) . ')',
                    $e->pos,
                );
                return Type::NONE;

            case TokenKind::OrOr:
                if ($table->isBool($lt) && $table->isBool($rt)) {
                    return Type::I_BOOL;
                }
                $this->error('logical operators only support bool', $e->pos);
                return Type::NONE;

            default:
                $this->error('unsupported operator', $e->pos);
                return Type::NONE;
        }
    }

    private function requireNumericPair(int $lt, Expr $le, int $rt, Expr $re, ?Pos $pos): int
    {
        if ($lt === Type::I_BOOL || $rt === Type::I_BOOL) {
            $this->error('bool does not take part in arithmetic', $pos);
            return Type::NONE;
        }
        if (!$this->table->isNumeric($lt) || !$this->table->isNumeric($rt)) {
            $this->error(
                $this->table->displayName($lt) . ' and '
                . $this->table->displayName($rt) . ' cannot perform arithmetic',
                $pos,
            );
            return Type::NONE;
        }
        $p = $this->numericPromoteExpr($lt, $le, $rt, $re);
        if ($p === Type::NONE) {
            $this->error('i64 and u64 have no common integer type, the operation requires an explicit cast to the same type', $pos);
        }
        return $p;
    }

    private function checkUnary(UnaryExpr $e): int
    {
        switch ($e->op) {
            case TokenKind::Amp:
                // & 取地址（规范 18 章）：局部变量/数组元素 → &T（借用）
                $t = $this->checkExpr($e->expr);
                if ($t === Type::NONE) {
                    return Type::NONE;
                }
                return $this->table->ptrTo($t);
            case TokenKind::Star:
                // * 解引用（规范 18 章）：仅 &T（voidptr/C_ 句柄无底类型；?&T 须先判空收窄）
                $t = $this->checkExpr($e->expr);
                if ($t === Type::NONE) {
                    return Type::NONE;
                }
                if (!$this->table->isPtr($t)) {
                    $hint = $this->table->isBarePtr($t) || $this->table->isNullable($t)
                        ? ' (dereference only a non-null &T; voidptr/C_ handles are opaque, ?&T must be narrowed first)'
                        : '';
                    $this->error('cannot dereference a value of type ' . $this->table->displayName($t) . $hint, $e->pos);
                    return Type::NONE;
                }
                return $this->table->ptrElemOf($t);
            case TokenKind::Minus:
            case TokenKind::Plus:
                $t = $this->checkExpr($e->expr);
                if (!$this->table->isNumeric($t) || $t === Type::I_BOOL) {
                    $this->error('unary +/- only supports numeric types', $e->pos);
                    return Type::NONE;
                }
                // 负整数字面量按值归型：-2147483648 → int(i32)、-9223372036854775808 → i64
                //（band 分型只看无符号文本，负号边界在此校正；低于 i64min 专属报错）
                if ($e->op === TokenKind::Minus && $e->expr instanceof IntLit) {
                    $neg = $this->negDecLitType($e->expr, $e->pos);
                    if ($neg !== null) {
                        return $neg;
                    }
                }
                return $t;
            case TokenKind::Not:
                $t = $this->checkExpr($e->expr);
                if (!$this->table->isBool($t)) {
                    $this->error('! requires a bool operand', $e->pos);
                    return Type::NONE;
                }
                return Type::I_BOOL;
            case TokenKind::Tilde:
                $t = $this->checkExpr($e->expr);
                if (!$this->table->isIntLike($t)) {
                    $this->error('~ only supports integer types', $e->pos);
                    return Type::NONE;
                }
                return $t;
            default:
                return $this->checkIncDec($e->expr, $e, $e->op);
        }
    }

    private function checkIncDec(Expr $operand, Expr $node, TokenKind $op): int
    {
        $t = $this->checkExpr($operand);
        if (!$this->table->isNumeric($t) || $t === Type::I_BOOL) {
            $this->error('increment/decrement only supports numeric variables', $node->pos);
            return Type::NONE;
        }
        if (!$operand instanceof VarExpr && !$operand instanceof PropFetch
            && !$operand instanceof StaticProp && !$operand instanceof IndexExpr) {
            $this->error('increment/decrement operand must be a variable', $node->pos);
            return Type::NONE;
        }
        return $t;
    }

    // ------------------------------------------------------------------ 赋值

    private function checkAssign(AssignExpr $e): int
    {
        $target = $e->target;

        // 常量数组不可修改（规范 07 章）：经常量名直接写元素/追加 → 编译错误
        if ($target instanceof IndexExpr && $target->base instanceof NameExpr) {
            $base = $target->base;
            $csym = $this->scope->findConst($base->name) ?? $this->table->consts[$base->name] ?? null;
            if ($csym !== null && $this->table->isArray($csym->type)) {
                $this->error(
                    "constant array '{$base->name}' cannot be modified (array constants are read-only, spec 07)",
                    $target->pos,
                );
            }
        }
        // 类/接口常量数组同规则（规范 12 章「和普通常量定义机制一样」）
        if ($target instanceof IndexExpr && $target->base instanceof StaticConst) {
            $t = $this->checkExpr($target->base);
            if ($this->table->isArray($t)) {
                $this->error(
                    "constant array '{$target->base->class}::{$target->base->name}' cannot be modified (array constants are read-only, spec 07)",
                    $target->pos,
                );
            }
        }

        // 赋值即失效：该变量此前若处于收窄态，赋值后不再成立
        if ($target instanceof VarExpr) {
            $this->clearNarrowShadow($target->name);
        }

        // 未定义变量的首次赋值 = 类型推断声明（PHP 类型；C 类型必须显式声明）
        if ($e->op === TokenKind::Eq && $target instanceof VarExpr
            && $this->scope->find($target->name) === null
            && $this->scope->findConst($target->name) === null) {
            return $this->inferDeclare($e);
        }

        $targetType = $this->resolveAssignTarget($target, $e->op !== TokenKind::Eq);

        if ($e->op === TokenKind::Eq) {
            $arrCtx = $this->arrayContextOf($targetType);
            if ($e->value instanceof ArrayLit && $arrCtx !== Type::NONE) {
                // 数组字面量借目标元素类型做上下文检查（含可空数组目标 ?T[] 的内层数组）
                $this->checkArrayLitAgainst($e->value, $this->table->arrayElemOf($arrCtx));
                $e->value->type = $arrCtx;
                $this->warnCycle($target, $e->value, $targetType, $targetType);
            } else {
                $prevExpected = $this->jsonExpected;
                // 赋值位期望类型（Json::decode 单态推导用；非赋值/无类型目标为 null）
                $this->jsonExpected = $targetType !== Type::NONE ? $targetType : null;
                $vt = $this->checkExprWith($e->value, $targetType);
                $this->jsonExpected = $prevExpected;
                $this->warnSelfCycle($target, $e->value);
                $this->warnCycle($target, $e->value, $vt, $targetType);
                // 借用生命周期（规范 18 章 §6）：借用指针不得存入对象属性、struct 字段、
                // 数组元素（C_ 句柄归 C 侧管生命周期，不在禁令内——isBorrowedPtr）
                if ($this->table->isBorrowedPtr($vt)) {
                    if ($target instanceof PropFetch || $target instanceof IndexExpr) {
                        $this->error(
                            'a borrowed pointer cannot be stored here (pointers live only as local variables, spec 18)',
                            $e->value->pos,
                        );
                    }
                }
                if ($targetType !== Type::NONE && !$this->assignableExpr($targetType, $e->value)) {
                    $this->error(
                        'assignment type mismatch: expected ' . $this->table->displayName($targetType)
                        . ', got ' . $this->table->displayName($vt)
                        . $this->narrowHint($targetType, $vt) . $this->nullAssignHint($targetType, $e->value),
                        $e->value->pos,
                    );
                }
                if ($e->value instanceof ClosureExpr && $target instanceof VarExpr) {
                    $tsym = $this->scope->find($target->name);
                    if ($tsym !== null) {
                        $tsym->closureFn = $this->closureFns[$e->value] ?? null;
                    }
                } elseif ($e->value instanceof VarExpr && $target instanceof VarExpr) {
                    $ssym = $this->scope->find($e->value->name);
                    $tsym = $this->scope->find($target->name);
                    if ($ssym !== null && $tsym !== null) {
                        $tsym->closureFn = $ssym->closureFn;
                    }
                }
            }
            return $targetType;
        }

        $vt = $this->checkExpr($e->value);
        if ($targetType === Type::NONE) {
            return Type::NONE;
        }
        $common = match ($e->op) {
            TokenKind::PlusEq, TokenKind::MinusEq, TokenKind::StarEq, TokenKind::SlashEq, TokenKind::PercentEq =>
                $this->requireNumericPair($targetType, $e->target, $vt, $e->value, $e->pos),
            default => Type::NONE,
        };
        if ($common === Type::NONE || !$this->assignable($targetType, $common)) {
            $this->error(
                "compound assignment operator does not match target type {$this->table->displayName($targetType)}"
                . $this->narrowHint($targetType, $common),
                $e->pos,
            );
            return $targetType;
        }
        return $targetType;
    }

    /**
     * 首次赋值推断声明：$x = expr; → 类型由值推断并定死。
     * C 侧类型（c.* 别名 / C 指针）禁止推断——必须显式声明。
     */
    private function inferDeclare(AssignExpr $e): int
    {
        /** @var VarExpr $target 调用方保证：推断声明只针对简单变量 */
        $target = $e->target;
        if ($e->value instanceof ArrayLit && $e->value->items === []) {
            $this->error(
                'cannot infer element type of an empty array, declare it explicitly: T[] $' . $target->name . ' = []',
                $e->pos,
            );
            return Type::NONE;
        }
        $vt = $this->checkExpr($e->value);
        if ($vt === Type::NONE || $vt === Type::I_ARRAY) {
            return Type::NONE; // 值检查已报错 / 裸数组
        }
        $vs = new VarSymbol($target->name, $vt, $e->pos);
        if ($e->value instanceof ClosureExpr) {
            $vs->closureFn = $this->closureFns[$e->value] ?? null;
        } elseif ($e->value instanceof VarExpr) {
            $ssym = $this->scope->find($e->value->name);
            if ($ssym !== null) {
                $vs->closureFn = $ssym->closureFn;
            }
        }
        if (isset($this->boxedNames[$target->name])) {
            $vs->boxed = true;
            $e->boxedDecl = true;
        }
        $this->scope->vars[$target->name] = $vs;
        return $vt;
    }

    /** 解析赋值目标类型。$forWrite=true 时下标必须有索引。 */
    private function resolveAssignTarget(Expr $t, bool $forWrite): int
    {
        if ($t instanceof VarExpr) {
            $sym = $this->scope->find($t->name);
            if ($sym === null) {
                $this->error("undefined variable \${$t->name}", $t->pos);
                return Type::NONE;
            }
            $this->gateClosureVar($t->name, $t->pos);
            $t->sym = $sym;
            $t->ifaceUnwrap = $sym->ifaceCValue;
            return $sym->type;
        }

        if ($t instanceof IndexExpr) {
            $base = $this->checkExpr($t->base);
            if ($this->table->isString($base)) {
                $this->error('strings are immutable and cannot be assigned by index', $t->pos);
                return Type::NONE;
            }
            if (!$this->table->isArray($base)) {
                $this->error($this->table->displayName($base) . ' type cannot be assigned by index', $t->pos);
                return Type::NONE;
            }
            if ($t->index === null) {
                if ($forWrite) {
                    // $a[] += v：追加写没有"当前值"可参与运算（否则被静默编译成 $a[] = v）
                    $this->error('$a[] append cannot be used with a compound assignment operator', $t->pos);
                    return Type::NONE;
                }
                return $this->table->arrayElemOf($base); // $a[] = v
            }
            $this->requireIntLike($t->index, 'array index');
            return $this->table->arrayElemOf($base);
        }

        if ($t instanceof PropFetch) {
            // 枚举 case 的 name/value 只读（赋值目标拦截）
            if ($t->obj instanceof VarExpr || $t->obj instanceof ThisExpr) {
                $ot = $this->checkExpr($t->obj);
                if ($this->table->isClass($ot)) {
                    $cls = $this->table->classByCode($ot);
                    if ($cls->isEnum && ($t->name === 'name' || $t->name === 'value')) {
                        $this->error("enum case ->{$t->name} is read-only", $t->pos);
                        return Type::NONE;
                    }
                }
            }
            return $this->resolveProp($t);
        }

        if ($t instanceof StaticProp) {
            return $this->resolveStaticProp($t);
        }

        // *p 解引用写入（规范 18 章）：elem 为裸值/string/指针可直写；
        // 引用类型（数组/类/接口/struct）经指针写入暂不支持（RC 语义未定义）
        if ($t instanceof UnaryExpr && $t->op === TokenKind::Star) {
            $pt = $this->checkExpr($t->expr);
            if ($pt === Type::NONE) {
                return Type::NONE;
            }
            if (!$this->table->isPtr($pt)) {
                $this->error('cannot dereference a value of type ' . $this->table->displayName($pt) . ' for assignment', $t->pos);
                return Type::NONE;
            }
            $elem = $this->table->ptrElemOf($pt);
            if ($this->table->isRefType($elem)) {
                $this->error('assigning a reference type (' . $this->table->displayName($elem) . ') through a pointer is not supported (spec 18)', $t->pos);
                return Type::NONE;
            }
            return $elem;
        }

        $this->error('invalid assignment target', $t->pos);
        return Type::NONE;
    }

    private function resolveProp(PropFetch $e): int
    {
        $ot = $this->checkExpr($e->obj);

        // 可空链 $obj?->field（规范 14 章）：接收者须为可空的对象类型；结果 = ?T
        if ($e->nullSafe) {
            $this->requireNullSafeReceiver($e->obj, $ot);
            // weak<T> 接收者：解 weak 元素（死观察者 = null 语义，与可空同构）
            $base = $this->table->isWeak($ot) ? $this->table->weakElemOf($ot) : $this->table->nullableElemOf($ot);
            // 可空接口接收者：接口属性是契约（规范 13 章），不经接口值访问——与普通 -> 一致
            if ($this->table->isInterface($base)) {
                $this->error(
                    'interface receivers do not support -> properties (interface properties are contracts only, spec 13)',
                    $e->pos,
                );
                return Type::NONE;
            }
            $class = $this->table->classByCode($base);
            if ($class === null) {
                $this->error('receiver of ?-> must be a nullable object type', $e->pos);
                return Type::NONE;
            }
            $prop = $class->findProp($e->name);
            if ($prop === null) {
                $this->error("class {$this->clsLabel($class)} has no property \${$e->name}", $e->pos);
                return Type::NONE;
            }
            if (!$this->canAccess($prop->owner, $prop->vis)) {
                $this->error("cannot access {$prop->owner->name}'s {$prop->vis} property \${$e->name}", $e->pos);
                return Type::NONE;
            }
            $e->nullSafeInnerType = $prop->type;
            return $this->table->nullableOf($prop->type);
        }

        if (!$this->table->isClass($ot)) {
            if ($this->table->isWeak($ot)) {
                $this->error(
                    'weak observers only support ?-> access (use ?->' . $e->name
                    . ' or ->upgrade() to obtain ?T first)',
                    $e->pos,
                );
                return Type::NONE;
            }
            if ($this->table->isNullable($ot)) {
                $this->error(
                    'nullable value may be null, null-check it before accessing properties ('
                    . $this->table->displayName($ot) . ')',
                    $e->pos,
                );
            } else {
                $this->error(
                    $this->table->displayName($ot) . ' type has no property $' . $e->name,
                    $e->pos,
                );
            }
            return Type::NONE;
        }
        $class = $this->table->classByCode($ot);
        // 枚举的隐式只读属性：->name / ->value（纯枚举 value 为 int，默认 0,1,2...，规范 11 章）
        if ($class->isEnum && ($e->name === 'name' || $e->name === 'value')) {
            if ($e->name === 'value' && $class->enumBacking === null) {
                return Type::I_INT;
            }
            return $e->name === 'name' ? Type::I_STRING : $class->enumBacking;
        }
        $prop = $class->findProp($e->name);
        if ($prop === null) {
            $this->error("class {$this->clsLabel($class)} has no property \${$e->name}", $e->pos);
            return Type::NONE;
        }
        if ($prop->isStatic) {
            $this->error("static property; use {$this->clsLabel($class)}::\${$e->name} to access it", $e->pos);
            return Type::NONE;
        }
        if (!$this->canAccess($prop->owner, $prop->vis)) {
            $this->error("cannot access {$this->clsLabel($prop->owner)}'s {$prop->vis} property \${$e->name}", $e->pos);
            return Type::NONE;
        }
        return $prop->type;
    }

    private function resolveStaticClass(string $name): ?ClassSymbol
    {
        if ($name === 'static') {
            // 延迟静态绑定（规范 12 章）：类型按当前类解析（覆盖类型必须一致）；Gen 按运行时链分派
            if ($this->curClass === null) {
                $this->error('static:: can only be used inside a class', null);
                return null;
            }
            if ($this->closureDepth > 0) {
                $this->error('static:: is not supported inside closures', null);
                return null;
            }
            return $this->curClass;
        }
        if ($name === 'self') {
            if ($this->curClass === null) {
                $this->error('self:: can only be used inside a class', null);
                return null;
            }
            return $this->curClass;
        }
        if ($name === 'parent') {
            if ($this->curClass?->parent === null) {
                $this->error('current class has no parent class, parent:: cannot be used', null);
                return null;
            }
            return $this->curClass->parent;
        }
        $class = $this->table->classes[$name] ?? null;
        if ($class === null) {
            $this->error("undefined class '{$name}'", null);
        }
        return $class;
    }

    private function checkStaticProp(StaticProp $e): int
    {
        return $this->resolveStaticProp($e);
    }

    /**
     * static:: 出现在静态方法体内 → 标记需要延迟链参数（规范 12 章）。
     *  实例方法经 self 的 vt 链取运行时类，无需参数；静态属性不允许遮蔽，static::$prop ≡ self::$prop。
     */
    private function markLsbUse(string $cls): void
    {
        if ($cls !== 'static') {
            return;
        }
        $fn = $this->curFn;
        if ($fn !== null && $fn->isStatic && $fn->isMethod) {
            $fn->usesLsb = true;
        }
    }

    private function resolveStaticProp(StaticProp $e): int
    {
        $class = $this->resolveStaticClass($e->class);
        if ($class === null) {
            return Type::NONE;
        }
        $prop = $class->findProp($e->name);
        if ($prop === null) {
            $this->error("class {$this->clsLabel($class)} has no property \${$e->name}", $e->pos);
            return Type::NONE;
        }
        if (!$prop->isStatic) {
            $this->error("instance property; use ->\${$e->name} to access it", $e->pos);
            return Type::NONE;
        }
        if (!$this->canAccess($prop->owner, $prop->vis)) {
            $this->error("cannot access {$this->clsLabel($prop->owner)}'s {$prop->vis} property \${$e->name}", $e->pos);
            return Type::NONE;
        }
        return $prop->type;
    }

    // ------------------------------------------------------------------ 调用

    private function checkCall(CallExpr $e): int
    {
        // error(msg)（规范 15 章）：主动触发失败。!T 函数体内为「软 raise」
        // （err_set + 返回零值，可被调用点 or{} 捕获）；其余上下文为硬 panic。
        // 返回类型 = 永不返回（NONE），可与任何类型兼容。
        if ($e->name === 'error') {
            if (count($e->args) !== 1) {
                $this->error('error() takes exactly 1 string parameter', $e->pos);
                return Type::NONE;
            }
            $t = $this->checkExpr($e->args[0]);
            if ($t !== Type::I_STRING) {
                $this->error('error() message must be a string (got ' . $this->table->displayName($t) . ')', $e->args[0]->pos);
            }
            $e->never = true;
            // error() 是失败通道（软 raise），「可能失败」必须出现在签名上（规范 15 章）：
            // 仅允许在 !T / !void 函数体内直接调用——非 !T 上下文编译错误。
            // 豁免：or{} 兜底块内的 error(...)（规范的「失败转 panic」转换器，任何上下文合法）；
            // 闭包体无 ! 形态，同样禁止；sigOnly 静默遍不产出诊断。
            if (!$this->sigOnly && $this->orBlockDepth === 0
                && ($this->curFn === null || !$this->curFn->mayPanic)) {
                $owner = $this->curFn?->ownerClass;
                $where = $owner !== null ? $owner->name . '::' . $this->curFn->name : ($this->curFn->name ?? 'closure');
                $this->error(
                    "error() is only allowed inside a function with a !T return type (soft raise, spec 15);"
                    . " declare '{$where}()' as !T, or convert a caught failure with or { error(...) }",
                    $e->pos,
                );
            }
            return Type::NONE;
        }
        // panic(msg)（规范 15 章）：断言语义——永不返回（NONE），但**无上下文限制**
        //（构造函数、void、防御分支皆可），硬终止不可被 or 捕获；与 error 的
        // 分工：可恢复失败走 error/!T，不变量破坏走 panic。
        if ($e->name === 'panic') {
            if (count($e->args) !== 1) {
                $this->error('panic() takes exactly 1 string parameter', $e->pos);
                return Type::NONE;
            }
            $t = $this->checkExpr($e->args[0]);
            if ($t !== Type::I_STRING) {
                $this->error('panic() message must be a string (got ' . $this->table->displayName($t) . ')', $e->args[0]->pos);
            }
            $e->never = true;
            return Type::NONE;
        }
        $fn = $this->table->fns[$e->name] ?? null;
        if ($fn === null && str_contains($e->name, '\\')) {
            // 全局回退（PHP 语义）：Ns\name 未命中时尝试全局 name
            $short = substr($e->name, strrpos($e->name, '\\') + 1);
            if (isset($this->table->fns[$short])) {
                $e->name = $short;
                $fn = $this->table->fns[$short];
            }
        }
        if ($fn === null) {
            // Point(...) ≡ new Point(...)（规范 17 章，struct 与 class 皆可用）
            $cls = $this->table->classes[$e->name] ?? null;
            if ($cls !== null && !$cls->isEnum) {
                $e->isCtorCall = true;
                $e->class = $e->name;
                return $this->checkConstruction($cls, $e->args, $e->pos, $cls->name);
            }
            $this->error("undefined function '{$e->name}()'", $e->pos);
            return Type::NONE;
        }
        if ($fn->isBuiltin) {
            return $this->checkBuiltinCall($fn, $e);
        }
        if ($fn->isExtern) {
            // extern C 调用（规范 18 章）：固定参数按声明校验，... 后的额外实参限标量
            return $this->checkExternCall($fn, $e);
        }
        if ($this->curFn !== null) {
            $this->table->addCallEdge($this->table->symbolId($this->curFn), $this->table->symbolId($fn));
        }
        $this->checkArgs($fn, $e->args, $e->pos);
        return $fn->ret;
    }

    /** extern 调用的参数检查（... = C varargs 直通，额外实参限标量，规范 18 章）。 */
    private function checkExternCall(FnSymbol $fn, CallExpr $e): int
    {
        $n = count($e->args);
        $fixed = [];
        $variadic = false;
        foreach ($fn->params as $p) {
            if ($p->isVariadic) {
                $variadic = true;
                break;
            }
            $fixed[] = $p;
        }
        $m = count($fixed);
        // cfun+ctx 自动配对（spec 18 §3 方向 A'）：cfun 在倒数第二位、末位是
        // voidptr ctx 形参、ctx 实参被省略且闭包实参就位 → 放行少一个实参，
        // Gen 在调用点把闭包装箱（零捕获填 NULL）自动补上
        $autoCtx = !$variadic && $n === $m - 1 && $m >= 2
            && $this->table->isCfunType($fixed[$m - 2]->type)
            && $this->table->isBorrowedPtr($fixed[$m - 1]->type)
            && ($e->args[$m - 2] ?? null) instanceof ClosureExpr;
        if ($autoCtx) {
            $e->autoCtxArg = true;
        }
        if ($n < $m - ($autoCtx ? 1 : 0) || (!$variadic && $n > $m)) {
            $this->error(
                "'{$fn->cName}()' expects {$m} argument(s)" . ($variadic ? ' or more (variadic)' : '') . ", got {$n}",
                $e->pos,
            );
        }
        foreach ($fixed as $i => $p) {
            if ($i < $n) {
                // cfun 形参（规范 18 章 §3 方向 A）：只收回调闭包，不收裸具名函数
                if ($this->table->isCfunType($p->type) && $e->args[$i] instanceof NameExpr) {
                    $this->error('a named function cannot be passed as a C callback; wrap it in a closure: fn(...) => ... (spec 18)', $e->args[$i]->pos);
                    $named = $e->args[$i]; // $e->args 是 readonly 数组：经局部变量承接对象再写标记
                    $named->fnAdapterFailed = true; // 已报错：不再追加裸名字的 undefined name
                }
                $at = $this->checkExpr($e->args[$i]);
                if ($this->table->isCfunType($p->type)) {
                    if ($e->args[$i] instanceof ClosureExpr) {
                        // 闭包先 check（回填捕获/签名）再校验；零捕获闭包由 Gen 发零 env 转发 thunk；
                        // 捕获闭包放行条件 = 紧邻 voidptr ctx 形参且其 ctx 实参被省略（自动配对）
                        $hasCtx = $i + 1 < $m && $this->table->isBorrowedPtr($fixed[$i + 1]->type) && $i + 1 >= $n;
                        $this->checkCfunClosure($e->args[$i], $p->type, $hasCtx);
                    } elseif (!($e->args[$i] instanceof NameExpr) && !$this->assignable($p->type, $at)) {
                        $this->error(
                            "'{$fn->cName}()' argument " . ($i + 1) . ' type mismatch: expected '
                            . $this->table->displayName($p->type) . ', got ' . $this->table->displayName($at)
                            . $this->narrowHint($p->type, $at),
                            $e->args[$i]->pos,
                        );
                    }
                    continue;
                }
                if (!$this->assignable($p->type, $at)) {
                    $this->error(
                        "'{$fn->cName}()' argument " . ($i + 1) . ' type mismatch: expected '
                        . $this->table->displayName($p->type) . ', got ' . $this->table->displayName($at)
                        . $this->narrowHint($p->type, $at),
                        $e->args[$i]->pos,
                    );
                }
            }
        }
        for ($j = $m; $j < $n; $j++) {
            $at = $this->checkExpr($e->args[$j]);
            if ($variadic && !$this->table->isNumeric($at) && !$this->table->isBool($at)
                && !$this->table->isBarePtr($at)
                && !($this->table->isNullable($at) && $this->table->isBarePtr($this->table->nullableElemOf($at)))) {
                $this->error(
                    "'{$fn->cName}()' variadic argument " . ($j + 1) . ' must be a scalar or pointer (got '
                    . $this->table->displayName($at) . ', spec 18)',
                    $e->args[$j]->pos,
                );
            }
        }
        return $fn->ret;
    }

    private function checkBuiltinCall(FnSymbol $fn, CallExpr $e): int
    {
        if ($fn->name === 'printf') {
            return $this->checkPrintf($e);
        }
        if (in_array($fn->name, ['strval', 'intval', 'floatval', 'boolval'], true)) {
            return $this->checkConvertCall($e, $fn->name);
        }
        if ($fn->name === 'cStr') {
            // string → voidptr 借用（规范 18 章 §5）：实参须为字面量或可取址 lvalue
            if (count($e->args) !== 1) {
                $this->error('cStr() takes exactly 1 string argument', $e->pos);
                foreach ($e->args as $arg) {
                    $this->checkExpr($arg);
                }
                return Type::I_VOIDPTR;
            }
            $t = $this->checkExpr($e->args[0]);
            if ($t !== Type::I_STRING) {
                $this->error('cStr() expects a string (got ' . $this->table->displayName($t) . ')', $e->args[0]->pos);
            }
            $a = $e->args[0];
            if (!($a instanceof \Tphp\Ast\expr\StrLit)
                && !($a instanceof VarExpr) && !($a instanceof IndexExpr) && !($a instanceof PropFetch)) {
                $this->error(
                    'cStr() only takes a string literal or a variable; assign intermediate expressions to a variable first (spec 18)',
                    $a->pos,
                );
            }
            return Type::I_VOIDPTR;
        }
        if ($fn->name === 'strFromC') {
            // voidptr/句柄 → string 拷贝（null 时运行时 panic，规范 18 章 §5）
            $argc = count($e->args);
            if ($argc !== 1 && $argc !== 2) {
                $this->error('strFromC() takes 1 or 2 arguments (pointer[, length])', $e->pos);
                foreach ($e->args as $arg) {
                    $this->checkExpr($arg);
                }
                return Type::I_STRING;
            }
            $t = $this->checkExpr($e->args[0]);
            $ok = $t === Type::I_VOIDPTR || $t === Type::I_CHANDLE
                || ($this->table->isNullable($t)
                    && in_array($this->table->nullableElemOf($t), [Type::I_VOIDPTR, Type::I_CHANDLE], true));
            if (!$ok) {
                $this->error('strFromC() expects a pointer (got ' . $this->table->displayName($t) . ')', $e->args[0]->pos);
            }
            if ($argc === 2) {
                $lt = $this->checkExpr($e->args[1]);
                if (!isset(Type::INT_TYPES[$lt])) {
                    $this->error('strFromC() length expects an int (got '
                        . $this->table->displayName($lt) . ')', $e->args[1]->pos);
                }
            }
            return Type::I_STRING;
        }

        if ($fn->name === 'cAlloc') {
            // C 侧堆分配（规范 18 章 §5）：单 int 字节数，零初始化；进 --mem-stats 泄漏统计
            if (count($e->args) !== 1) {
                $this->error('cAlloc() takes exactly 1 int argument', $e->pos);
                foreach ($e->args as $arg) {
                    $this->checkExpr($arg);
                }
                return Type::I_VOIDPTR;
            }
            $t = $this->checkExpr($e->args[0]);
            if (!isset(Type::INT_TYPES[$t])) {
                $this->error('cAlloc() expects an int byte count (got ' . $this->table->displayName($t) . ')', $e->args[0]->pos);
            }
            return Type::I_VOIDPTR;
        }
        if ($fn->name === 'cFree') {
            // 归还 cAlloc 分配（规范 18 章 §5）：null 为 no-op；野指针/双重 free 运行时 panic
            if (count($e->args) !== 1) {
                $this->error('cFree() takes exactly 1 pointer argument', $e->pos);
                foreach ($e->args as $arg) {
                    $this->checkExpr($arg);
                }
                return Type::I_VOID;
            }
            $t = $this->checkExpr($e->args[0]);
            $ok = $this->table->isBarePtr($t)
                || ($this->table->isNullable($t) && $this->table->isBarePtr($this->table->nullableElemOf($t)));
            if (!$ok) {
                $this->error('cFree() expects a cAlloc() pointer (got ' . $this->table->displayName($t) . ')', $e->args[0]->pos);
            }
            return Type::I_VOID;
        }

        if ($fn->name === 'println' || $fn->name === 'print') {
            // 规范 04 章：单参数任意类型（数组/对象的递归打印语义属阶段 8，暂限标量）
            if (count($e->args) !== 1) {
                $this->error("{$fn->name}() takes only one argument", $e->pos);
                foreach ($e->args as $arg) {
                    $this->checkExpr($arg);
                }
                return Type::I_VOID;
            }
            $t = $this->checkExpr($e->args[0]);
            if (!$this->printableType($t)) {
                $this->error(
                    "{$fn->name}() cannot print this type (got " . $this->table->displayName($t) . ')',
                    $e->args[0]->pos,
                );
            }
            return Type::I_VOID;
        }

        // 其余内置已随规范 04 章移除（len/dump/implode/unset）；未知内置兜底
        $this->error("unknown builtin function {$fn->name}()", $e->pos);
        foreach ($e->args as $arg) {
            $this->checkExpr($arg);
        }
        return Type::I_VOID;
    }

    private function checkArgs(FnSymbol $fn, array $args, ?Pos $pos): void
    {
        $n = count($args);
        foreach ($fn->params as $i => $param) {
            if ($param->isVariadic) {
                // 剩余实参全部收进数组；允许为零个（规范 04 章 sum()）
                for ($j = $i; $j < $n; $j++) {
                    $at = $this->checkExpr($args[$j]);
                    if (!$this->assignableExpr($param->variadicElem, $args[$j])) {
                        $this->error(
                            "'{$fn->name}()' argument " . ($j + 1) . " type mismatch: expected "
                            . $this->table->displayName($param->variadicElem) . ', got '
                            . $this->table->displayName($at) . $this->narrowHint($param->variadicElem, $at),
                            $args[$j]->pos,
                        );
                    }
                }
                return;
            }
            if ($i < $n) {
                // fn 类型形参 + 具名函数实参 → 校验签名并打适配标记（规范 04 章 apply(1, 2, sub)）
                if ($this->table->isFnType($param->type) && $args[$i] instanceof NameExpr) {
                    $this->adaptNamedFn($args[$i], $param->type);
                }
                // cfun 形参（规范 18 章 §3，与 checkExternCall 同口径）：只收回调闭包，不收裸具名函数
                $isCfun = $this->table->isCfunType($param->type);
                if ($isCfun && $args[$i] instanceof NameExpr) {
                    $this->error('a named function cannot be passed as a C callback; wrap it in a closure: fn(...) => ... (spec 18)', $args[$i]->pos);
                    $args[$i]->fnAdapterFailed = true; // 已报错：不再追加裸名字的 undefined name
                }
                $at = $this->checkExprWith($args[$i], $param->type);
                if ($isCfun && $args[$i] instanceof \Tphp\Ast\expr\ClosureExpr) {
                    // 闭包先 check（回填捕获/签名）再校验；零捕获闭包由 Gen 发零 env 转发 thunk
                    $this->checkCfunClosure($args[$i], $param->type);
                    continue; // 签名已逐一同型校验（fn 与 cfun 类型码不同，不走 assignable）
                }
                if ($param->byRef) {
                    // 引用实参必须是可写存储位置（规范 16 章：只能传变量）
                    $a = $args[$i];
                    if ($a instanceof UnaryExpr && $a->op === TokenKind::Amp) {
                        // 调用处写 & 是指针参数的取地址形式（规范 18 章），引用参数调用处不写 &
                        $this->error('reference parameters are written only in the declaration; pass the variable directly at the call site (spec 16)', $a->pos);
                    } else {
                        if ($a instanceof NameExpr) {
                            $this->error('constants cannot be passed by reference (spec 16)', $a->pos);
                        } elseif (!($a instanceof VarExpr || $a instanceof PropFetch
                            || $a instanceof IndexExpr || $a instanceof StaticProp)) {
                            $this->error('argument of a by-reference parameter must be a variable, array element, or property - expressions have no storage location (spec 16)', $a->pos);
                        }
                        // 引用不支持隐式转换：取址要求实参类型与形参完全一致（否则 C 指针类型不匹配）
                        if ($at !== $param->type && $at !== Type::NONE) {
                            $this->error(
                                'by-reference parameter requires argument and parameter types to match exactly (references do not support implicit conversion): expected '
                                . $this->table->displayName($param->type) . ', got '
                                . $this->table->displayName($at),
                                $a->pos,
                            );
                        }
                    }
                }
                // cfun 形参收裸具名函数的错误已在上方报过（其 fn 类型必然对不上，不重复报类型不符）
                if (!$this->assignableExpr($param->type, $args[$i])
                    && !($isCfun && $args[$i] instanceof NameExpr)) {
                    $this->error(
                        "'{$fn->name}()' argument " . ($i + 1) . " type mismatch: expected "
                        . $this->table->displayName($param->type) . ', got '
                        . $this->table->displayName($at) . $this->narrowHint($param->type, $at),
                        $args[$i]->pos,
                    );
                }
            } elseif (!$param->hasDefault) {
                $this->error("'{$fn->name}()' missing parameter \${$param->name}", $pos);
            }
        }
        if ($n > count($fn->params)) {
            $this->error("'{$fn->name}()' has too many arguments", $pos);
        }
    }

    /** struct 字面量（规范 17 章）：按名/位置两形式；未给出的字段取零值（决策见计划第六节）。 */
    private function checkStructLit(StructLit $e): int
    {
        $cls = $this->table->classes[$e->class] ?? null;
        if ($cls === null || !$cls->isStruct) {
            $this->error("{$e->class} is not a struct ({...} literals are only for value-semantics structs, spec 17)", $e->pos);
            return Type::NONE;
        }
        $instance = [];
        foreach ($cls->props as $p) {
            if (!$p->isStatic) {
                $instance[] = $p;
            }
        }
        $positional = false;
        $seen = [];
        foreach ($e->fields as $i => $f) {
            if ($f['name'] === null) {
                $positional = true;
            } elseif ($positional) {
                $this->error('struct literal cannot mix named and positional forms', $e->pos);
                return Type::NONE;
            }
            $prop = $f['name'] !== null ? $cls->findProp($f['name']) : ($instance[$i] ?? null);
            if ($prop === null) {
                $this->error($f['name'] !== null
                    ? "struct {$cls->name} has no field \${$f['name']}"
                    : "struct {$cls->name} has too many positional arguments (at position " . ($i + 1) . ")", $f['value']->pos);
                continue;
            }
            if (isset($seen[$prop->name])) {
                $this->error("struct literal has duplicate field \${$prop->name}", $f['value']->pos);
                continue;
            }
            $seen[$prop->name] = true;
            $vt = $this->checkExprWith($f['value'], $prop->type);
            if (!$this->assignableExpr($prop->type, $f['value'])) {
                $this->error(
                    'struct field type mismatch: expected ' . $this->table->displayName($prop->type)
                    . ', got ' . $this->table->displayName($vt),
                    $f['value']->pos,
                );
            }
        }
        return $cls->code;
    }
    private function checkNew(NewExpr $e): int
    {
        if (isset($this->table->ifaces[$e->class])) {
            $this->error("interface '{$e->class}' cannot be instantiated", $e->pos);
            return Type::NONE;
        }
        $class = $this->table->classes[$e->class] ?? null;
        if ($class === null) {
            $this->error("undefined class '{$e->class}'", $e->pos);
            return Type::NONE;
        }
        return $this->checkConstruction($class, $e->args, $e->pos, $e->class);
    }

    /** 构造检查（new / 直接调用两种形式共用，规范 17 章）。 */
    private function checkConstruction(ClassSymbol $class, array $args, ?Pos $pos, string $label): int
    {
        if ($class->isEnum) {
            $this->error("enum '{$label}' cannot be instantiated (cases are the only instances)", $pos);
            return Type::NONE;
        }
        $ctor = $class->findMethod('__construct'); // struct 无继承：仅自身构造器
        if ($ctor !== null) {
            if (!$this->canAccess($ctor->ownerClass, $ctor->vis)) {
                $this->error("constructor of class {$class->name} is not accessible", $pos);
            }
            $this->checkArgs($ctor, $args, $pos);
        } elseif ($args !== []) {
            $this->error("class {$class->name} has no __construct, arguments cannot be passed", $pos);
        }
        return $class->code;
    }

    private function checkMethodCall(MethodCall $e): int
    {
        $ot = $this->checkExpr($e->obj);

        // 可空链 $obj?->method()（规范 14 章）：接收者须为可空的对象类型；结果 = ?ret
        if ($e->nullSafe) {
            $this->requireNullSafeReceiver($e->obj, $ot);
            // weak<T> 接收者：解 weak 元素（死观察者 = null 语义，与可空同构）
            $elem = $this->table->isWeak($ot) ? $this->table->weakElemOf($ot) : $this->table->nullableElemOf($ot);
            // 可空接口接收者（?Iface，#2）：签名查接口、结果 = ?ret（null → 零值短路）
            $iface = $this->table->interfaceByCode($elem);
            if ($iface !== null) {
                $sig = $iface->findMethod($e->name);
                if ($sig === null) {
                    $this->error("interface {$iface->name} has no method {$e->name}()", $e->pos);
                    foreach ($e->args as $arg) {
                        $this->checkExpr($arg);
                    }
                    return Type::NONE;
                }
                // 动态分发保守集：边到全部实现类的最近实现（与普通接口调用一致）
                if ($this->curFn !== null) {
                    foreach ($this->table->implsOf($iface) as $impl) {
                        $m = $impl->findMethod($e->name);
                        if ($m !== null) {
                            $this->table->addCallEdge($this->table->symbolId($this->curFn), $this->table->symbolId($m));
                        }
                    }
                }
                $this->checkArgs($sig, $e->args, $e->pos);
                $e->nullSafeInnerType = $sig->ret;
                return $sig->ret === Type::NONE || $this->table->isVoid($sig->ret)
                    ? Type::NONE
                    : $this->table->nullableOf($sig->ret);
            }
            $class = $this->table->classByCode($elem);
            if ($class === null) {
                $this->error('receiver of ?-> must be a nullable object type', $e->pos);
                foreach ($e->args as $arg) {
                    $this->checkExpr($arg);
                }
                return Type::NONE;
            }
            $fn = $class->findMethod($e->name);
            if ($fn === null || $fn->isStatic) {
                // 编译器生成成员：dump / clone（规范 12/17 章）
                $r = $fn === null ? $this->checkObjectBuiltinMethod($e, $class) : null;
                if ($r !== null) {
                    $e->nullSafeInnerType = $r;
                    return $this->table->nullableOf($r);
                }
                $this->error("class {$this->clsLabel($class)} has no method {$e->name}()", $e->pos);
                foreach ($e->args as $arg) {
                    $this->checkExpr($arg);
                }
                return Type::NONE;
            }
            if (!$this->canAccess($fn->ownerClass, $fn->vis)) {
                $this->error("cannot access {$fn->ownerClass->name}'s {$fn->vis} method {$e->name}()", $e->pos);
                return Type::NONE;
            }
            if ($this->curFn !== null) {
                $this->table->addCallEdge($this->table->symbolId($this->curFn), $this->table->symbolId($fn));
            }
            $this->checkArgs($fn, $e->args, $e->pos);
            $e->nullSafeInnerType = $fn->ret;
            return $fn->ret === Type::NONE || $this->table->isVoid($fn->ret)
                ? Type::NONE
                : $this->table->nullableOf($fn->ret);
        }

        // 接口上的方法调用（itab 分发）：边到全部实现类的最近实现（动态分发保守集）
        if ($this->table->isInterface($ot)) {
            $iface = $this->table->interfaceByCode($ot);
            $sig = $iface->findMethod($e->name);
            if ($sig === null) {
                $this->error("interface {$iface->name} has no method {$e->name}()", $e->pos);
                foreach ($e->args as $arg) {
                    $this->checkExpr($arg);
                }
                return Type::NONE;
            }
            if ($this->curFn !== null) {
                foreach ($this->table->implsOf($iface) as $impl) {
                    $m = $impl->findMethod($e->name);
                    if ($m !== null) {
                        $this->table->addCallEdge($this->table->symbolId($this->curFn), $this->table->symbolId($m));
                    }
                }
            }
            $this->checkArgs($sig, $e->args, $e->pos);
            return $sig->ret;
        }

        // 内置方法（规范 08 数组 / 06 字符串章）：数组与字符串的方法表
        if ($this->table->isString($ot)) {
            $r = $this->checkStringMethod($e);
            if ($r !== null) {
                return $r;
            }
        }
        if ($this->table->isArray($ot)) {
            $r = $this->checkArrayMethod($e, $ot);
            if ($r !== null) {
                return $r;
            }
        }

        // weak<T> 接收者的唯一方法：upgrade() —— 判活取强引用（返回 ?T）
        if ($this->table->isWeak($ot)) {
            if ($e->name === 'upgrade') {
                if ($e->args !== []) {
                    $this->error('upgrade() takes no arguments', $e->pos);
                }
                $elem = $this->table->weakElemOf($ot);
                return $this->table->nullableOf($elem);
            }
            $this->error(
                'weak<' . $this->table->displayName($this->table->weakElemOf($ot))
                . '> only supports ?-> access and upgrade() (call ->upgrade() to obtain ?T first)',
                $e->pos,
            );
            foreach ($e->args as $arg) {
                $this->checkExpr($arg);
            }
            return Type::NONE;
        }

        if (!$this->table->isClass($ot)) {
            if ($this->table->isNullable($ot)) {
                $this->error(
                    'nullable value may be null, null-check it before calling methods ('
                    . $this->table->displayName($ot) . ')',
                    $e->pos,
                );
            } else {
                $this->error(
                    $this->table->displayName($ot) . ' type cannot call method ->' . $e->name . '()',
                    $e->pos,
                );
            }
            foreach ($e->args as $arg) {
                $this->checkExpr($arg);
            }
            return Type::NONE;
        }
        $class = $this->table->classByCode($ot);
        $fn = $class->findMethod($e->name);
        if ($fn === null) {
            // 编译器生成成员：dump(depth) / clone（规范 12/17 章；枚举不提供）
            $r = $this->checkObjectBuiltinMethod($e, $class);
            if ($r !== null) {
                return $r;
            }
            $this->error("class {$this->clsLabel($class)} has no method {$e->name}()", $e->pos);
            foreach ($e->args as $arg) {
                $this->checkExpr($arg);
            }
            return Type::NONE;
        }
        if ($fn->isStatic) {
            $this->error("static method; call it with {$this->clsLabel($class)}::{$e->name}()", $e->pos);
        }
        if (!$this->canAccess($fn->ownerClass, $fn->vis)) {
            $this->error("cannot access {$this->clsLabel($fn->ownerClass)}'s {$fn->vis} method {$e->name}()", $e->pos);
        }
        // 动态分发保守集：接收者类 + 全部子类的最近实现（运行时实际可能执行的符号）
        if ($this->curFn !== null) {
            foreach ($this->table->subclassesOf($class) as $cls) {
                $m = $cls->findMethod($e->name);
                if ($m !== null) {
                    $this->table->addCallEdge($this->table->symbolId($this->curFn), $this->table->symbolId($m));
                }
            }
        }
        $this->checkArgs($fn, $e->args, $e->pos);
        return $fn->ret;
    }

    private function checkStaticCall(StaticCall $e): int
    {
        // Json 内建库（lib/Json C payload）：无类符号，须先于 resolveStaticClass 拦截
        if ($e->class === 'Json' && !isset($this->table->classes['Json'])) {
            return $this->checkJsonStaticCall($e);
        }
        $class = $this->resolveStaticClass($e->class);
        if ($class === null) {
            foreach ($e->args as $arg) {
                $this->checkExpr($arg);
            }
            return Type::NONE;
        }
        $this->markLsbUse($e->class);
        $fn = $class->findMethod($e->method);
        if ($fn === null) {
            $this->error("class {$this->clsLabel($class)} has no method {$e->method}()", $e->pos);
            foreach ($e->args as $arg) {
                $this->checkExpr($arg);
            }
            return Type::NONE;
        }
        if (!$fn->isStatic && !$fn->isCtor) {
            $this->error("cannot call an instance method with ::, use ->{$e->method}() instead", $e->pos);
        }
        if (!$this->canAccess($fn->ownerClass, $fn->vis)) {
            $this->error("cannot access {$fn->ownerClass->name}'s {$fn->vis} method {$e->method}()", $e->pos);
        }
        // 静态调用的动态绑定保守集（self::/parent:: 在子类上下文可能指向重写）
        if ($this->curFn !== null) {
            foreach ($this->table->subclassesOf($class) as $cls) {
                $m = $cls->findMethod($e->method);
                if ($m !== null) {
                    $this->table->addCallEdge($this->table->symbolId($this->curFn), $this->table->symbolId($m));
                }
            }
        }
        $this->checkArgs($fn, $e->args, $e->pos);
        return $fn->ret;
    }

    // ------------------------------------------------------------------ Json 内建库（架构行为，见 doc/ops/compiler.md）

    private function checkJsonStaticCall(StaticCall $e): int
    {
        if (!$this->jsonLibLoaded()) {
            $this->error("Json library is not loaded; ensure 'use Json;' is present and the installation lib/Json directory exists", $e->pos);
            foreach ($e->args as $arg) {
                $this->checkExpr($arg);
            }
            return Type::NONE;
        }
        if ($e->method === 'decode') {
            return $this->checkJsonDecode($e);
        }
        if ($e->method === 'encode') {
            return $this->checkJsonEncode($e);
        }
        $this->error("class Json has no method {$e->method}()", $e->pos);
        foreach ($e->args as $arg) {
            $this->checkExpr($arg);
        }
        return Type::NONE;
    }

    /**
     * Json::decode：从赋值位的期望类型推导目标（单态直取，无中间树，spec 见 doc/ops/compiler.md）。
     * 返回目标类型；失败返回 NONE（错误已报）。mayPanic 语义由 exprMayPanic 特判提供（15 章 or 形式二）。
     */
    private function checkJsonDecode(StaticCall $e): int
    {
        $expected = $this->jsonExpected;
        $this->jsonExpected = null; // 消费：期望类型只作用于本次 decode

        if (count($e->args) !== 1) {
            $this->error('Json::decode takes exactly 1 argument (the JSON string)', $e->pos);
            foreach ($e->args as $arg) {
                $this->checkExpr($arg);
            }
            return Type::NONE;
        }
        $at = $this->checkExpr($e->args[0]);
        if (!$this->table->isString($at)) {
            $this->error('Json::decode expects a string argument, got ' . $this->table->displayName($at), $e->args[0]->pos);
        } elseif (!($e->args[0] instanceof StrLit || $e->args[0] instanceof VarExpr)) {
            // Gen 侧需取 cStr 与长度：仅字面量/变量可直取（规范 18 章借用规则同款限制）
            $this->error('Json::decode takes a string literal or a variable; assign intermediate expressions to a variable first (spec 18)', $e->args[0]->pos);
        }
        if ($expected === null) {
            $this->error("Json::decode must appear in a typed assignment like '\$x:T = Json::decode(\$s) or { ... }'", $e->pos);
            return Type::NONE;
        }
        $cls = $this->table->isClass($expected) ? $this->table->classByCode($expected) : null;
        if ($cls === null || $cls->isEnum) {
            $this->error('unsupported decode target type ' . $this->table->displayName($expected) . '; expected a struct or class', $e->pos);
            return Type::NONE;
        }
        $visited = [];
        if (!$this->jsonFieldsOk($cls, $visited)) {
            return Type::NONE; // 字段白名单错误已报
        }
        $e->jsonTarget = $expected;
        return $expected;
    }

    /** Json::encode：按实参静态类型分发（struct/class 单态字段遍历）。返回 string。 */
    private function checkJsonEncode(StaticCall $e): int
    {
        if (count($e->args) < 1 || count($e->args) > 2) {
            $this->error('Json::encode takes 1 or 2 arguments (value, optional pretty)', $e->pos);
            foreach ($e->args as $arg) {
                $this->checkExpr($arg);
            }
            return Type::I_STRING;
        }
        $arg0 = $e->args[0];
        $at = $this->checkExpr($arg0);
        $cls = $this->table->isClass($at) ? $this->table->classByCode($at) : null;
        if ($cls === null || $cls->isEnum) {
            $this->error('Json::encode expects a struct or class argument, got ' . $this->table->displayName($at), $arg0->pos);
        } elseif (!($arg0 instanceof VarExpr || $arg0 instanceof PropFetch || $arg0 instanceof IndexExpr)) {
            // 取址借用实参：临时值（调用返回/字面量）不持有，先落变量（与 decode 同款限制）
            $this->error('Json::encode takes a variable, property or array element; assign intermediate expressions to a variable first', $arg0->pos);
        } else {
            $visited = [];
            if ($this->jsonFieldsOk($cls, $visited)) {
                $e->jsonTarget = $at;
            }
        }
        if (count($e->args) === 2) {
            $pt = $this->checkExpr($e->args[1]);
            if (!$this->table->isBool($pt)) {
                $this->error("Json::encode's second argument must be bool (pretty), got " . $this->table->displayName($pt), $e->args[1]->pos);
            }
        }
        return Type::I_STRING;
    }

    /** 目标类/struct 的字段类型白名单（decode 与 encode 共用，递归 + visited 防环）。 */
    private function jsonFieldsOk(ClassSymbol $cls, array &$visited): bool
    {
        if (isset($visited[$cls->name])) {
            return true;
        }
        $visited[$cls->name] = true;
        $ok = true;
        for ($c = $cls; $c !== null; $c = $c->parent) {
            foreach ($c->props as $prop) {
                if ($prop->isStatic) {
                    continue; // 静态属性不属于实例数据
                }
                if (!$this->jsonTypeOk($prop->type, $visited)) {
                    $this->error(
                        "Json does not support field \${$prop->name} of type " . $this->table->displayName($prop->type),
                        $prop->pos ?? null,
                    );
                    $ok = false;
                }
            }
        }
        return $ok;
    }

    /** 单个字段类型是否可与 JSON 互转（标量/字符串/struct/class/数组/?T；enum、接口、指针、fn、uint64 拒）。 */
    private function jsonTypeOk(int $t, array &$visited): bool
    {
        if ($this->table->isNullable($t)) {
            return $this->jsonTypeOk($this->table->nullableElemOf($t), $visited);
        }
        if ($this->table->isArray($t)) {
            return $this->jsonTypeOk($this->table->arrayElemOf($t), $visited);
        }
        if ($this->table->isString($t) || $this->table->isBool($t) || $this->table->isFloatLike($t)) {
            return true;
        }
        if ($this->table->isIntLike($t)) {
            // uint64 与 JSON 整数范围/负值编码冲突，v1 不支持
            return ($this->table->cnames[$t] ?? '') !== 'uint64_t';
        }
        if ($this->table->isClass($t)) {
            $cls = $this->table->classByCode($t);
            if ($cls === null || $cls->isEnum) {
                return false;
            }
            return $this->jsonFieldsOk($cls, $visited);
        }
        return false; // 接口 / fn / cfun / 指针族 / void …
    }

    private function checkCast(CastExpr $e): int
    {
        $target = $this->resolveTypeRef($e->target);
        $src = $this->checkExpr($e->expr);
        if ($target === Type::NONE) {
            return Type::NONE;
        }
        if ($this->table->isVoid($target)) {
            $this->error('cannot cast to void', $e->pos);
            return Type::NONE;
        }
        if (!$this->allowedCast($target, $src)) {
            // ?指针 → 指针族：规范 18 章要求先判空收窄（强转不消可空）
            if ($this->table->isNullable($src) && $this->table->isBarePtr($this->table->nullableElemOf($src))
                && $this->table->isBarePtr($target)) {
                $this->error(
                    'cannot cast ' . $this->table->displayName($src) . ' to ' . $this->table->displayName($target)
                    . ' directly; check for null first (the cast does not unwrap nullability, spec 18)',
                    $e->pos,
                );
                return Type::NONE;
            }
            $this->error(
                'cannot cast ' . $this->table->displayName($src)
                . ' to ' . $this->table->displayName($target),
                $e->pos,
            );
            return Type::NONE;
        }
        return $target;
    }

    private function requireIntLike(Expr $e, string $what): void
    {
        $t = $this->checkExpr($e);
        if (!$this->table->isIntLike($t)) {
            $this->error(
                "{$what} must be an integer type (got " . $this->table->displayName($t) . ')',
                $e->pos,
            );
        }
    }
}
