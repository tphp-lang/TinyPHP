<?php

declare(strict_types=1);

namespace Tphp\Gen;

use Tphp\Ast\Expr;
use Tphp\Ast\expr\ArrayLit;
use Tphp\Ast\expr\BinaryExpr;
use Tphp\Ast\expr\CallExpr;
use Tphp\Ast\expr\InterpStr;
use Tphp\Ast\expr\MethodCall;
use Tphp\Ast\expr\NewExpr;
use Tphp\Ast\expr\StaticCall;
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
    private array $rcScopes = [];

    /** @var list<array{string, int}> 当前语句的 hoist 临时（语句尾释放） */
    private array $rcStmtReleases = [];

    private int $rcTmpSeq = 0;

    // ------------------------------------------------------------------ 判定

    public function isHeapType(int $code): bool
    {
        // ?string 是值型 tag（{ok, v}）：堆串计数挂在 v 的 slot 头
        if ($this->table->isNullable($code) && $this->table->nullableElemOf($code) === Type::I_STRING) {
            return true;
        }
        $code = $this->derefNullable($code);
        // string：堆串 slot 头计数（SSO/字面量运行时免计，插桩无害）
        if ($code === Type::I_STRING) {
            return true;
        }
        // weak<T>：weak_count 观察计数（hold/drop），复用堆插桩骨架
        if ($this->table->isWeak($code)) {
            return true;
        }
        if ($this->table->isArray($code) || $this->table->isInterface($code)) {
            return true;
        }
        if ($this->table->isClass($code)) {
            $class = $this->table->classByCode($code);
            if ($class === null) {
                return false;
            }
            // struct 是值类型：仅含堆字段（数组/接口/类/嵌套 struct）时需要字段级引用计数
            return $class->isStruct ? $this->structNeedsRc($class) : true;
        }
        return false;
        // fn 类型（Callable）是值结构，按值拷贝，不走引用计数
    }

    /** 是否堆值产生式（new / 函数与方法调用 / 静态方法调用 / 数组字面量 / 可空链访问 / 串并接与插值）。 */
    private function isFreshProducer(Expr $e): bool
    {
        if ($e instanceof NewExpr || $e instanceof ArrayLit) {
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
        return false;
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
                return $this->structRcHelper($cls, false) . '(&(' . $c . '))';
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

    /** 语句结束：释放全部 hoist 临时。 */
    private function rcStmtEnd(): void
    {
        foreach (array_reverse($this->rcStmtReleases) as [$name, $t]) {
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
                // struct 值拷贝：字段级 incref（&c 必须是左值：变量/字段/元素）
                return $this->structRcHelper($cls, true) . '(&(' . $c . '))';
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
