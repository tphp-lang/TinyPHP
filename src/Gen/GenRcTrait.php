<?php

declare(strict_types=1);

namespace Tphp\Gen;

use Tphp\Ast\Expr;
use Tphp\Ast\expr\ArrayLit;
use Tphp\Ast\expr\BinaryExpr;
use Tphp\Ast\expr\CallExpr;
use Tphp\Ast\expr\ForExpr;
use Tphp\Ast\expr\IfExpr;
use Tphp\Ast\expr\InterpStr;
use Tphp\Ast\expr\InvokeExpr;
use Tphp\Ast\expr\MatchExpr;
use Tphp\Ast\expr\MethodCall;
use Tphp\Ast\expr\NewExpr;
use Tphp\Ast\expr\OrExpr;
use Tphp\Ast\expr\PropFetch;
use Tphp\Ast\expr\StaticCall;
use Tphp\Ast\expr\TernaryExpr;
use Tphp\Table\FnSymbol;
use Tphp\Table\VarSymbol;
use Tphp\Type\Type;

/**
 * 内存安全插桩（引用计数）。
 *
 * 模型：堆值表达式求值即持有（owned），语句结束释放未转移的持有，
 * 作用域退出释放堆局部变量，容器写经 runtime 钩子转移所有权。
 * string（池）/ C 侧标量与指针（C 所有）不插桩。
 */
trait GenRcTrait
{
    /** @var list<array{kind: string, vars: array<string, int>}> RC 作用域栈（C 名 → 类型码） */
    /** @var list<array{kind: string, vars: array<string, array{t: int, keep: bool, taken?: bool}>}> */
    private array $rcScopes = [];

    /** @var list<array{string, int}> 当前语句的 hoist 临时（语句尾释放） */
    /* 第3元可缺省，缺省=true（rcStmtEnd 口径） */
    /** @var list<array{0: string, 1: int, 2?: bool}> */
    private array $rcStmtReleases = [];

    private int $rcTmpSeq = 0;

    // ------------------------------------------------------------------ 判定

    public function isHeapType(int $code): bool
    {
        // 单一事实来源在 Table（Gen/Checker 共用，不再平行定义）
        return $this->table->isHeapType($code);
    }

    /** 是否堆值产生式（new / 函数与方法调用 / 静态方法调用 / 数组字面量 / 带堆字段的 struct 字面量 / 可空链访问 / 串并接与插值）。 */
    private function isFreshProducer(Expr $e): bool
    {
        if ($e instanceof NewExpr || $e instanceof ArrayLit) {
            return $this->isHeapType($e->type);
        }
        if ($e instanceof \Tphp\Ast\expr\StructLit) {
            // 带堆字段的 struct 字面量：字段 move 入值、值本身即自有堆值（同数组字面量）；
            // 未被列为 fresh 时借用赋值路径会把字面量文本求值两次（rcRefText(&(字面量))）
            return $this->isHeapType($e->type);
        }
        if ($e instanceof BinaryExpr) {
            return $e->type === Type::I_STRING; // concat 产生新堆串（比较/算术结果非堆串）
        }
        if ($e instanceof InterpStr) {
            return true; // 插值产生新串（SSO 结果运行时免计，插桩无害）
        }
        if (($e instanceof PropFetch || $e instanceof MethodCall) && $e->nullSafe) {
            // ?-> 结果：值路径为自有堆值 / 值副本，null 路径为 RC 中性的空值
            return $this->isHeapType($e->type);
        }
        if ($e instanceof CallExpr) {
            return $e->name !== 'len' && $e->name !== 'dump' && $e->name !== 'println' && $e->name !== 'print' && $this->isHeapType($e->type);
        }
        if ($e instanceof MethodCall) {
            return $this->isHeapType($e->type);
        }
        if ($e instanceof StaticCall) {
            return $this->isHeapType($e->type);
        }
        if ($e instanceof OrExpr || $e instanceof TernaryExpr || $e instanceof MatchExpr
            || $e instanceof IfExpr || $e instanceof ForExpr || $e instanceof InvokeExpr) {
            // 值表达式控制流 / 闭包调用：结果变量（或分支结果）已持有自有堆值
            // （分支经 rcAssignText / genValueAs 统一自有化，见 genTernary / captureValueBlock）
            return $this->isHeapType($e->type);
        }
        return false;
    }

    /**
     * 借用读：变量 / 字段 / 元素 / 静态属性的求值结果不拥有引用，消费方（声明初始化、return、
     * match 主体临时）需要自己 incref。可空链 ?->field 的结果在非空路径已 incref、null 路径 RC
     * 中性——是自有值而非借用（与 isFreshProducer 的同名分支同一口径），再补引用即泄漏。
     */
    private function isBorrowRead(Expr $e): bool
    {
        if ($e instanceof PropFetch && $e->nullSafe) {
            return false;
        }
        return $e instanceof \Tphp\Ast\expr\VarExpr || $e instanceof PropFetch
            || $e instanceof \Tphp\Ast\expr\IndexExpr || $e instanceof \Tphp\Ast\expr\StaticProp;
    }

    // ------------------------------------------------------------------ ref/unref

    /** 接口胖指针的引用计数走 .obj 成员。 */
    private function rcHeapPath(string $c, int $t): string
    {
        return $this->table->isInterface($t) ? $c . '.obj' : $c;
    }

    private function rcRefStmt(string $c, int $t): void
    {
        $this->w($this->rcRefText($c, $t) . ';');
    }

    private function rcUnrefText(string $c, int $t): string
    {
        // weak<T>：放弃弱观察（壳管理，不涉强引用）
        if ($this->table->isWeak($t)) {
            return 'tphp_weak_drop(' . $c . ')';
        }
        // ?string 值型 tag：堆串计数挂在 v 字段的 slot 头
        if ($this->table->isNullable($t) && $this->table->nullableElemOf($t) === Type::I_STRING) {
            return 'tphp_opt_str_unref(' . $c . ')';
        }
        // ?struct 内联 tag（规范 17 章）：ok 守卫的字段级 unref 助手（无堆字段则无操作）
        if ($this->table->isNullable($t)) {
            $optElem = $this->table->nullableElemOf($t);
            if ($this->table->isClass($optElem) && $this->table->classByCode($optElem)?->isStruct) {
                $optCls = $this->table->classByCode($optElem);
                return $this->structNeedsRc($optCls)
                    ? $this->structOptRcHelper($optCls, false) . '(' . $c . ')'
                    : '(void)0';
            }
        }
        $t = $this->derefNullable($t);
        if ($t === Type::I_STRING) {
            return 'tphp_str_unref(' . $c . ')'; // 按值 API：左值/右值通吃（slot 头计数）
        }
        if ($this->table->isArray($t)) {
            return 'tphp_arr_unref(' . $c . ')';
        }
        if ($this->table->isClass($t)) {
            $cls = $this->table->classByCode($t);
            if ($cls?->isStruct) {
                // 无堆字段的 struct 不生成 rc 函数（GenDeclTrait 按 structNeedsRc 生成）
                return $this->structNeedsRc($cls)
                    ? $this->structRcHelper($cls, false) . '(&(' . $c . '))'
                    : '(void)0';
            }
        }
        return 'tphp_object_unref(' . $this->rcHeapPath($c, $t) . ')';
    }

    private function rcUnrefStmt(string $c, int $t): void
    {
        $this->w($this->rcUnrefText($c, $t) . ';');
    }

    // ------------------------------------------------------------------ 作用域

    private function rcScopeBegin(string $kind): void
    {
        $this->rcScopes[] = ['kind' => $kind, 'vars' => []];
    }

    private function rcScopeEnd(): void
    {
        $scope = array_pop($this->rcScopes);
        foreach (array_reverse($scope['vars'], true) as $name => $v) {
            if (!$v['keep'] && empty($v['taken']) && $this->isHeapType($v['t'])) {
                $this->rcUnrefStmt($name, $v['t']);
            }
        }
    }

    /**
     * 登记一个局部变量到当前作用域（全部类型登记，供"是否已声明"判定；清理时仅堆类型递减）。
     * $keep=true：所有权不归本作用域（闭包捕获字段 / 引用盒子内容），退出不递减。
     */
    private function rcDeclareLocal(string $cName, int $type, bool $keep = false): void
    {
        $top = count($this->rcScopes) - 1;
        $this->rcScopes[$top]['vars'][$cName] = ['t' => $type, 'keep' => $keep];
    }

    /** 查找变量当前持有的类型码（未声明返回 null）。 */
    private function rcScopeFind(string $cName): ?int
    {
        for ($i = count($this->rcScopes) - 1; $i >= 0; $i--) {
            if (isset($this->rcScopes[$i]['vars'][$cName])) {
                return $this->rcScopes[$i]['vars'][$cName]['t'];
            }
        }
        return null;
    }

    /** 所有权转移：把变量标记为 taken（return 转移，退出不递减）。
     * 不摘除登记键——后续作用域对同一变量的赋值仍须命中既有 C 存储，
     * 否则会降级成 shadow 声明（early return 后的循环内赋值，实测段错误源）。 */
    private function rcScopeTake(string $cName): bool
    {
        for ($i = count($this->rcScopes) - 1; $i >= 0; $i--) {
            if (isset($this->rcScopes[$i]['vars'][$cName])) {
                $this->rcScopes[$i]['vars'][$cName]['taken'] = true;
                return true;
            }
        }
        return false;
    }

    // ------------------------------------------------------------------ 控制流清理

    private function rcCleanupScope(array $scope): void
    {
        foreach (array_reverse($scope['vars'], true) as $name => $v) {
            if (!$v['keep'] && empty($v['taken']) && $this->isHeapType($v['t'])) {
                $this->rcUnrefStmt($name, $v['t']);
            }
        }
    }

    /** 与 rcCleanupScope 同序的释放文本——软 raise 内联 return 用（语句表达式内不能 w()）。 */
    private function rcCleanupScopeText(array $scope): string
    {
        $parts = [];
        foreach (array_reverse($scope['vars'], true) as $name => $v) {
            if (!$v['keep'] && empty($v['taken']) && $this->isHeapType($v['t'])) {
                $parts[] = $this->rcUnrefText($name, $v['t']) . ';';
            }
        }
        return implode(' ', $parts);
    }

    /** break：清理到最近的 loop / switch / foreach 作用域（含——foreach 连同遍历数组一起清理）。 */
    private function rcCleanupBreak(): void
    {
        for ($i = count($this->rcScopes) - 1; $i >= 0; $i--) {
            $scope = $this->rcScopes[$i];
            $this->rcCleanupScope($scope);
            if (in_array($scope['kind'], ['loop', 'switch', 'foreach'], true)) {
                return;
            }
        }
    }

    /** continue：清理到最近的 loop 作用域（含）；foreach 作用域是屏障（遍历数组仍存活）。 */
    private function rcCleanupContinue(): void
    {
        for ($i = count($this->rcScopes) - 1; $i >= 0; $i--) {
            $scope = $this->rcScopes[$i];
            if ($scope['kind'] === 'foreach') {
                return; // 遍历数组在后续迭代还要用
            }
            $this->rcCleanupScope($scope);
            if ($scope['kind'] === 'loop') {
                return;
            }
        }
    }

    /** return：清理全部作用域。 */
    private function rcCleanupReturn(): void
    {
        for ($i = count($this->rcScopes) - 1; $i >= 0; $i--) {
            $this->rcCleanupScope($this->rcScopes[$i]);
        }
    }

    // ------------------------------------------------------------------ 语句临时

    /** 语句开始：清空 hoist 临时收集。 */
    private function rcStmtBegin(): void
    {
        $this->rcStmtReleases = [];
    }

    /** hoist 一个堆值产生式到临时变量（用于实参等借用位置）。 */
    private function rcHoist(Expr $e, ?int $typeOverride = null, bool $flushable = true): string
    {
        $tmp = '__h' . ($this->rcTmpSeq++);
        $ctype = $typeOverride !== null ? $this->cType($typeOverride) : $this->cType($e->type);
        $this->w($ctype . ' ' . $tmp . ' = ' . $this->genExpr($e) . ';');
        // flushable：return 短路语句流时可在 return __rv 前补释放（临时已被被调方 incref）；
        // false = move 语义（struct 字面量字段直塞返回值），提前释放会崩（03_struct 实证）
        $this->rcStmtReleases[] = [$tmp, $typeOverride ?? $e->type, $flushable];
        return $tmp;
    }

    /**
     * 容器方法（push/pushAll/insert）实参统一入口：容器助手 incref 拿自己的引用，
     * fresh 堆值实参须 hoist 入临时、语句尾释放创建者本份，否则引用失衡泄漏
     * （Http dispatch 头枚举 strFromC 实参实证）；借用值直出（genExpr）。
     */
    private function hoistFreshArg(Expr $e): string
    {
        if ($this->isFreshProducer($e) && $this->isHeapType($e->type)) {
            return $this->rcHoist($e);
        }
        return $this->genExpr($e);
    }

    /**
     * 语句结束：释放 hoist 临时。
     * flushable=false 的临时（struct 字面量字段直塞 move，见 rcHoist）所有权已随值转移，
     * 不在此释放——否则变量/返回值里的字段指针悬垂（UAF：struct 字面量配数组字面量字段）。
     */
    private function rcStmtEnd(): void
    {
        // 第 3 元素可缺省（部分登记点只写 [临时, 类型]，缺省 = true，语义即"语句尾释放"）
        foreach (array_reverse($this->rcStmtReleases) as $rel) {
            [$name, $t] = $rel;
            $flush = $rel[2] ?? true;
            if ($flush === false) {
                continue;
            }
            $this->rcUnrefStmt($name, $t);
        }
        $this->rcStmtReleases = [];
    }

    // ------------------------------------------------------------------ 赋值辅助

    /**
     * 生成堆变量的赋值序列（R4/R5）。
     * $rhsFresh：RHS 是堆值产生式（所有权移交，无需 incref）；
     * 否则 RHS 是借用（先 incref 源，再 decref 旧目标，再赋值）。
     */
    private function rcAssignText(string $lhs, int $lhsType, string $rhs, bool $rhsFresh): string
    {
        // 重新赋值恢复所有权归属：早前 return 转移（taken）后本作用域又对该变量赋值
        // → 新值归本作用域清理（taken 复位），否则未走 return 的路径会泄漏新值
        foreach ($this->rcScopes as $si => $sc) {
            if (isset($this->rcScopes[$si]['vars'][$lhs])) {
                $this->rcScopes[$si]['vars'][$lhs]['taken'] = false;
                break;
            }
        }
        // weak<T> 赋值：hold 建立观察 + drop 旧观察。
        // fresh 源（new/调用结果）强引用无人接收——hold 后立即 unref（对象立即进入
        // 僵尸判定，weak 观察者读 null）；borrow 源（变量/字段）强引用归源所有。
        if ($this->table->isWeak($lhsType)) {
            $elem = $this->cType($this->table->weakElemOf($lhsType));
            if ($rhsFresh) {
                return '({ ' . $elem . ' __r = ' . $rhs . '; tphp_weak_hold(__r); tphp_object_unref(__r); '
                    . 'tphp_weak_drop(' . $lhs . '); ' . $lhs . ' = __r; })';
            }
            return '({ ' . $elem . ' __r = (tphp_weak_hold(' . $rhs . '), ' . $rhs . '); '
                . 'tphp_weak_drop(' . $lhs . '); ' . $lhs . ' = __r; })';
        }
        if (!$this->isHeapType($lhsType)) {
            return $lhs . ' = ' . $rhs;
        }
        if (!$rhsFresh) {
            $rhs = '(' . $this->rcRefText($rhs, $lhsType) . ', ' . $rhs . ')';
        }
        // 先求值 RHS 入临时，再释放旧值，再赋值（self-assign 安全）
        return '({ ' . $this->cType($lhsType) . ' __r = ' . $rhs . '; '
            . $this->rcUnrefText($lhs, $lhsType) . '; ' . $lhs . ' = __r; })';
    }

    private function rcRefText(string $c, int $t): string
    {
        // weak<T>：建立弱观察（weak_count +1，不持强引用）
        if ($this->table->isWeak($t)) {
            return 'tphp_weak_hold(' . $c . ')';
        }
        // ?string 值型 tag：堆串计数挂在 v 字段的 slot 头
        if ($this->table->isNullable($t) && $this->table->nullableElemOf($t) === Type::I_STRING) {
            return 'tphp_opt_str_ref(' . $c . ')';
        }
        // ?struct 内联 tag（规范 17 章）：ok 守卫的字段级 ref 助手（无堆字段则无操作）
        if ($this->table->isNullable($t)) {
            $optElem = $this->table->nullableElemOf($t);
            if ($this->table->isClass($optElem) && $this->table->classByCode($optElem)?->isStruct) {
                $optCls = $this->table->classByCode($optElem);
                return $this->structNeedsRc($optCls)
                    ? $this->structOptRcHelper($optCls, true) . '(' . $c . ')'
                    : '(void)0';
            }
        }
        $t = $this->derefNullable($t);
        if ($t === Type::I_STRING) {
            return 'tphp_str_ref(' . $c . ')'; // 按值 API：左值/右值通吃
        }
        if ($this->table->isArray($t)) {
            return 'tphp_arr_ref(' . $c . ')';
        }
        if ($this->table->isClass($t)) {
            $cls = $this->table->classByCode($t);
            if ($cls?->isStruct) {
                // struct 值拷贝：字段级 incref（&c 必须是左值：变量/字段/元素）；
                // 无堆字段的 struct 不生成 rc 函数——零操作
                return $this->structNeedsRc($cls)
                    ? $this->structRcHelper($cls, true) . '(&(' . $c . '))'
                    : '(void)0';
            }
        }
        return 'tphp_object_ref(' . $this->rcHeapPath($c, $t) . ')';
    }

    /** foreach 元素绑定后的 incref（get 返回借用，值变量需要持有）。 */
    private function rcElemRefStmt(string $c, int $elem): void
    {
        if ($elem === Type::I_STRING) {
            $this->w('tphp_str_ref(' . $c . ');');
        } elseif ($this->table->isNullable($elem) && $this->table->nullableElemOf($elem) === Type::I_STRING) {
            $this->w('tphp_opt_str_ref(' . $c . ');');
        } elseif ($this->table->isArray($elem)) {
            $this->w('tphp_arr_ref(' . $c . ');');
        } elseif ($this->table->isClass($elem) && $this->table->classByCode($elem)?->isStruct) {
            // 带堆字段的 struct 元素借用转自有：字段级 incref（无堆字段为 no-op）
            if ($this->structNeedsRc($this->table->classByCode($elem))) {
                $this->w($this->structRcHelper($this->table->classByCode($elem), true) . '(&(' . $c . '));');
            }
        } elseif ($this->table->isClass($elem) || $this->table->isInterface($elem)) {
            $this->w('tphp_object_ref(' . $this->rcHeapPath($c, $elem) . ');');
        }
    }

    // ------------------------------------------------------------------ 参数

    /** 函数入口：堆形参 incref（形参拥有自己的引用）；引用参数是借用（调用方持有），不增引用。 */
    private function rcParamIncrefs(FnSymbol $fn): void
    {
        foreach ($fn->params as $param) {
            if ($param->byRef) {
                continue;
            }
            if ($this->isHeapType($param->type)) {
                $this->rcRefStmt(Names::localVar($param->name), $param->type);
            }
        }
    }

    /** 函数出口：堆形参与局部变量的 decref 由 rcCleanupReturn/rcScopeEnd 统一处理。 */

    /** 形参登记到函数作用域（引用参数不登记：其读写是调用方存储的借用，所有权不转移）。 */
    private function rcRegisterParams(FnSymbol $fn): void
    {
        foreach ($fn->params as $param) {
            if ($param->byRef) {
                continue;
            }
            $this->rcDeclareLocal(Names::localVar($param->name), $param->type);
        }
    }

    // ------------------------------------------------------------------ 杂项

    /** dump 的参数位置也允许借用（dump 不持有）。 */
    private function rcBorrowArg(Expr $arg): string
    {
        if ($this->isFreshProducer($arg)) {
            return $this->rcHoist($arg);
        }
        return $this->genExpr($arg);
    }
}
