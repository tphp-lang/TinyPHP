<?php

declare(strict_types=1);

namespace Tphp\Gen;

use Tphp\Ast\Expr;
use Tphp\Ast\Stmt;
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
use Tphp\Ast\expr\InstanceOfExpr;
use Tphp\Ast\expr\IntLit;
use Tphp\Ast\expr\InterpStr;
use Tphp\Ast\expr\InvokeExpr;
use Tphp\Ast\expr\MatchExpr;
use Tphp\Ast\expr\MatchPattern;
use Tphp\Ast\expr\MethodCall;
use Tphp\Ast\expr\NameExpr;
use Tphp\Ast\expr\NewExpr;
use Tphp\Ast\expr\NullLit;
use Tphp\Ast\expr\OrExpr;
use Tphp\Ast\stmt\ExprStmt;
use Tphp\Ast\expr\PostfixExpr;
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
use Tphp\Token\TokenKind;
use Tphp\Type\Type;

/**
 * 表达式生成：返回 C 表达式文本。
 *
 * 需要提前执行语句的场景（数组字面量、c.* 数组元素读取等）
 * 使用 GCC 语句表达式 ({ ... })，TCC/GCC/Clang 均支持。
 */
trait GenExprTrait
{
    /** 当前生成的类（self::/parent:: 解析用）。 */
    private ?ClassSymbol $curClassSym = null;

    /** 当前函数是否静态方法：static:: 的链取自 __lsb 参数（否则取 self 的 vt 链）。 */
    private bool $curIsStatic = false;

    /** @var array<string, bool> 已生成的 static:: 分派器（方法/常量各一份，按名去重） */
    private array $lsbEmitted = [];

    /** @var array<string, bool> 无子类的类缓存 */
    private array $leafCache = [];

    /** @var array<string, bool> 已生成的具名函数适配 thunk */
    private array $fnAdapterEmitted = [];

    // ------------------------------------------------------------------ 分发

    private function genExpr(Expr $e): string
    {
        if ($e instanceof IntLit) {
            return $e->text;
        }
        if ($e instanceof FloatLit) {
            return $e->text;
        }
        if ($e instanceof BoolLit) {
            return $e->value ? 'true' : 'false';
        }
        if ($e instanceof NullLit) {
            return 'NULL';
        }
        if ($e instanceof StrLit) {
            return $this->strLitExpr($e->value);
        }
        if ($e instanceof InterpStr) {
            return $this->genInterp($e);
        }
        if ($e instanceof StructLit) {
            return $this->genStructLit($e);
        }
        if ($e instanceof NameExpr && $e->fnAdapter !== null) {
            // 具名函数适配 fn 类型实参（规范 04 章）：生成签名适配 thunk
            return $this->genNamedFnAdapter($e);
        }
        if ($e instanceof VarExpr) {
            return $this->varReadText($e);
        }
        if ($e instanceof ThisExpr) {
            return $this->genThis($e);
        }
        if ($e instanceof ArrayLit) {
            return $this->genArrayLit($e);
        }
        if ($e instanceof IndexExpr) {
            return $this->genIndex($e);
        }
        if ($e instanceof InstanceOfExpr) {
            return $this->genInstanceOf($e);
        }
        if ($e instanceof BinaryExpr) {
            return $this->genBinary($e);
        }
        if ($e instanceof UnaryExpr) {
            return $this->genUnary($e);
        }
        if ($e instanceof PostfixExpr) {
            return '(' . $this->genIncDec($e->expr, $e->op, false) . ')';
        }
        if ($e instanceof TernaryExpr) {
            return $this->genTernary($e);
        }
        if ($e instanceof AssignExpr) {
            return $this->genAssign($e);
        }
        if ($e instanceof CallExpr) {
            // 失败包裹（!T 门控）已内聚在 genCall（含 error()/implode/len/dump/println/print 分支）
            return $this->genCall($e);
        }
        if ($e instanceof OrExpr) {
            return $this->genOrExpr($e);
        }
        if ($e instanceof MatchExpr) {
            return $this->genMatch($e);
        }
        if ($e instanceof IfExpr) {
            return $this->genIfExpr($e);
        }
        if ($e instanceof ForExpr) {
            return $this->genForExpr($e);
        }
        if ($e instanceof CharLit) {
            return (string) $e->code;
        }
        if ($e instanceof NewExpr) {
            return $this->wrapFailable($this->genNew($e), $e->type);
        }
        if ($e instanceof PropFetch) {
            return $e->nullSafe ? $this->genNullSafeMember($e) : $this->genPropFetch($e);
        }
        if ($e instanceof MethodCall) {
            return $e->nullSafe ? $this->genNullSafeMember($e) : $this->genMethodCall($e);
        }
        if ($e instanceof StaticCall) {
            return $this->genStaticCall($e);
        }
        if ($e instanceof StaticProp) {
            return $this->genStaticPropName($e);
        }
        if ($e instanceof NameExpr) {
            // 常量引用（Checker 已解析 isLocal）；数组常量经惰性初始化包装访问
            if (!$e->isLocal) {
                $csym = $this->table->consts[$e->name] ?? null;
                if ($csym !== null && $this->table->isArray($csym->type)) {
                    return '({ tphp_const_ready_' . Names::mangle($csym->name) . '(); '
                        . Names::constMacro($csym->name) . '; })';
                }
            }
            return $e->isLocal ? Names::localVar($e->name) : Names::constMacro($e->name);
        }
        if ($e instanceof StaticConst) {
            return $this->genStaticConstName($e);
        }
        if ($e instanceof ClosureExpr) {
            return $this->genClosureExpr($e);
        }
        if ($e instanceof InvokeExpr) {
            return $this->wrapFailable($this->genInvoke($e), $e->type);
        }
        if ($e instanceof CastExpr) {
            return $this->genCast($e);
        }
        return '0 /* unreachable */';
    }

    // ------------------------------------------------------------------ 字符串

    private function genInterp(InterpStr $e): string
    {
        // 累加器形态：首个 part 初始化 __acc（lit 免计 / 借用先 incref / owned 直入），
        // 其余 part 经 tphp_str_append 追加（append 放掉 part 所有权——借用 part 用
        // 序列表达式先 incref 提升，owned 产生式直入，lit 的 unref 为 no-op）
        $acc = $this->tmp('acc');
        $lines = ['({', $this->indentText() . '    String ' . $acc . ';'];
        $first = true;
        foreach ($e->parts as $part) {
            $text = is_string($part)
                ? $this->strLitExpr($part)
                : $this->toStrExpr($this->genExpr($part), $part->type);
            // part 语义：lit 免计直入；string 类型 part 是借用（先 incref 提升）——
            // 但新鲜产生式（拼接/插值/回调三元等）本身自有，append 直接消费其所有权
            // （再 incref 会让原持有泄漏：实测 "pre {$a + $b}" 泄漏一条堆串）；
            // 非 string part 经 toStrExpr 产生 owned 新串（直入）
            $isBorrow = !is_string($part) && $this->table->isString($part->type)
                && !$this->isFreshProducer($part);
            $arg = $isBorrow ? '(tphp_str_ref(' . $text . '), ' . $text . ')' : $text;
            if ($first) {
                $lines[] = $this->indentText() . '    ' . $acc . ' = ' . $arg . ';';
                $first = false;
                continue;
            }
            $lines[] = $this->indentText() . '    tphp_str_append(&' . $acc . ', ' . $arg . ');';
        }
        $lines[] = $this->indentText() . '    ' . $acc . ';';
        $lines[] = $this->indentText() . '})';
        return implode("\n", $lines);
    }

    // ------------------------------------------------------------------ 数组

    private function genArrayLit(ArrayLit $e): string
    {
        $elem = $this->table->arrayElemOf($e->type);
        $flags = $this->table->arrayElemFlags($e->type);
        $t = $this->tmp('arr');
        $lines = [
            '({',
            $this->indentText() . '    Array* ' . $t . ' = tphp_arr_new(sizeof('
                . $this->elemCType($elem) . '), ' . count($e->items) . ', ' . $flags . ');',
        ];
        $hookLines = $this->arrayElemHookStmts($t, $elem);
        if ($hookLines !== '') {
            foreach (explode("\n", rtrim($hookLines)) as $hl) {
                $lines[] = $this->indentText() . '    ' . $hl;
            }
        }
        foreach ($e->items as $item) {
            // 新鲜堆值元素：先入临时（容器 incref 借用，语句尾释放临时）；
            // 带堆字段的 struct 字面量元素经 isFreshProducer 同入临时（容器按裸值存 struct，
            // 字段级 RC 未支持，见 doc/guide/type.md；语句尾 unref 字段与旧行为一致，不泄漏）
            $itemText = $this->isFreshProducer($item) && $this->isHeapType($item->type)
                ? $this->rcHoist($item)
                : $this->genExpr($item);
            $lines[] = $this->indentText() . '    ' . $this->pushCall($t, $elem, $itemText, $item) . ';';
        }
        $lines[] = $this->indentText() . '    ' . $t . ';';
        $lines[] = $this->indentText() . '})';
        return implode("\n", $lines);
    }

    private function pushCall(string $arr, int $elem, string $value, ?Expr $item = null): string
    {
        if ($this->table->isNullable($elem)) {
            $value = $this->nullableWrap($value, $elem, $item);
        }
        if ($elem === Type::I_INT) {
            return 'tphp_arr_push_int(' . $arr . ', ' . $value . ')';
        }
        if ($elem === Type::I_F64) {
            return 'tphp_arr_push_double(' . $arr . ', ' . $value . ')';
        }
        if ($elem === Type::I_FLOAT) {
            return 'tphp_arr_push_float(' . $arr . ', ' . $value . ')';
        }
        if ($elem === Type::I_BOOL) {
            return 'tphp_arr_push_bool(' . $arr . ', ' . $value . ')';
        }
        if ($elem === Type::I_STRING) {
            return 'tphp_arr_push_str(' . $arr . ', ' . $value . ')';
        }
        if ($this->table->isArray($elem)) {
            return 'tphp_arr_push_arr(' . $arr . ', ' . $value . ')';
        }
        if ($this->table->isClass($elem) && !$this->table->classByCode($elem)?->isStruct) {
            return 'tphp_arr_push_obj(' . $arr . ', ' . $value . ')';
        }
        // 带堆字段的 struct 元素：容器按值存字段拷贝，push 前补字段级 incref（数组持自己的
        // 引用；fresh 实参的 hoist 临时语句尾释放后余量归数组），与 push_str/push_obj 同型。
        // 实参文本恒为可取址左值（fresh 已 hoist、借用是变量/字段/元素读）；语句表达式形态
        // 兼容语句位（genArrayLit/variadic）与表达式位（$r = push(...) 的 map 路径）
        $pushHooks = $this->arrayElemRcHooks($elem);
        if ($pushHooks !== null) {
            return '({ ' . $pushHooks['ref'] . '(&(' . $value . ')); tphp_arr_push_raw(' . $arr . ', &(' . $value . ')); })';
        }
        if ($item !== null && $this->needsIfaceWrap($item, $elem)) {
            // 装箱值是新鲜堆值：入临时、语句尾释放，容器 push 自己会补引用
            $wrapped = $this->genIfaceWrap($item, $value, $elem);
            $iw = $this->tmp('iw');
            $this->w('TphpIface ' . $iw . ' = ' . $wrapped . ';');
            $this->rcStmtReleases[] = [$iw, $elem];
            $value = $iw;
        }
        if ($this->table->isInterface($elem)) {
            // 裸拷贝胖指针，容器需要自己的对象引用
            return '({ TphpIface __v = (' . $value . '); if (__v.obj) tphp_object_ref(__v.obj); '
                . 'tphp_arr_push_raw(' . $arr . ', &__v); })';
        }
        // c.* 标量：取地址推送
        $ctype = $this->elemCType($elem);
        return '({ ' . $ctype . ' __v = (' . $value . '); tphp_arr_push_raw(' . $arr . ', &__v); })';
    }

    private function genIndex(IndexExpr $e): string
    {
        $base = $this->genExpr($e->base);
        $idx = $e->index !== null ? $this->genExpr($e->index) : '0';
        $baseType = $e->base->type;

        if ($baseType === Type::I_STRING) {
            return 'tphp_str_char(' . $base . ', ' . $idx . ')';
        }
        $elem = $this->table->arrayElemOf($baseType);
        if ($elem === Type::I_INT) {
            return 'tphp_arr_get_int(' . $base . ', ' . $idx . ')';
        }
        if ($elem === Type::I_F64) {
            return 'tphp_arr_get_double(' . $base . ', ' . $idx . ')';
        }
        if ($elem === Type::I_FLOAT) {
            return 'tphp_arr_get_float(' . $base . ', ' . $idx . ')';
        }
        if ($elem === Type::I_BOOL) {
            return 'tphp_arr_get_bool(' . $base . ', ' . $idx . ')';
        }
        if ($elem === Type::I_STRING) {
            return 'tphp_arr_get_str(' . $base . ', ' . $idx . ')';
        }
        if ($this->table->isArray($elem)) {
            return 'tphp_arr_get_arr(' . $base . ', ' . $idx . ')';
        }
        if ($this->table->isClass($elem) && !$this->table->classByCode($elem)?->isStruct) {
            $struct = Names::classStruct($this->table->className($elem));
            return '((' . $struct . '*)tphp_arr_get_obj(' . $base . ', ' . $idx . '))';
        }
        // 其他标量（i8~u64 / f32/f64 之外的路径冗余兜底）：语句表达式读取
        $ctype = $this->elemCType($elem);
        return '({ ' . $ctype . ' __e; tphp_arr_get_raw(' . $base . ', ' . $idx . ', &__e); __e; })';
    }

    // ------------------------------------------------------------------ 运算

    /** instanceof：编译期折叠直出常量；否则判定 vtable 类型头（类沿祖先链、接口查 id 集）。 */
    private function genInstanceOf(InstanceOfExpr $e): string
    {
        if ($e->folded === true) {
            return 'true';
        }
        if ($e->folded === false) {
            return 'false';
        }
        $obj = $this->isFreshProducer($e->obj) && $this->isHeapType($e->obj->type)
            ? $this->rcHoist($e->obj)
            : $this->genExpr($e->obj);
        // 接口值是 TphpIface 胖指针：取 obj 字段（null 接口 → NULL → false）
        $ptr = $this->table->isInterface($e->obj->type) ? '(' . $obj . ').obj' : $obj;
        $iface = $this->table->ifaces[$e->class] ?? null;
        if ($iface !== null) {
            return 'tphp_instanceof_iface((void *)(' . $ptr . '), ' . $iface->code . ')';
        }
        $cls = $this->table->classes[$e->class] ?? null;
        if ($cls === null) {
            return 'false'; // Checker 已报错（<error> 兜底）
        }
        return 'tphp_instanceof_class((void *)(' . $ptr . '), ' . $cls->code . ')';
    }

    private function genBinary(BinaryExpr $e): string
    {
        $op = $e->op;
        $lt = $e->left->type;
        $rt = $e->right->type;
        // 新鲜堆值操作数入临时、语句尾释放：string 拼接/比较与 in 都只借用不消费，
        // 否则 (a+b)+c 链式与 f()+$x 的中间堆串泄漏（&&/|| 短路不在列——右侧不得先行求值）
        $rcOps = [
            TokenKind::Plus, TokenKind::EqEq, TokenKind::NotEq,
            TokenKind::Lt, TokenKind::Gt, TokenKind::LtEq, TokenKind::GtEq,
            TokenKind::KwIn, TokenKind::NotIn,
        ];
        $hoist = in_array($op, $rcOps, true);
        $l = ($hoist && $this->isFreshProducer($e->left) && $this->isHeapType($lt))
            ? $this->rcHoist($e->left)
            : $this->genExpr($e->left);
        // in/!in 容器是新鲜堆值产生式（如字面量数组）：hoist 入临时、语句尾释放，否则泄漏
        $r = ($hoist && $this->isFreshProducer($e->right) && $this->isHeapType($rt))
            ? $this->rcHoist($e->right)
            : $this->genExpr($e->right);

        switch ($op) {
            case TokenKind::Slash:
            case TokenKind::Percent:
                // 整数除法/取模：右值为 0（及 MIN / -1 组合）在 C 下是硬件异常/UB，插 panic 检查
                //（浮点走 IEEE 除零语义，不查）。右值为既非 0 又非 -1 的字面量时零开销直出。
                if ($this->table->isIntLike($lt) && $this->table->isIntLike($rt)) {
                    $guards = $this->intDivGuards($e->type, $op, $e->right, '__n', '__d');
                    if ($guards !== null) {
                        $ct = $this->cType($e->type);
                        $checks = $this->emitDivChecks($guards);
                        $needN = str_contains($checks, '__n');
                        return '({ ' . ($needN ? $ct . ' __n = (' . $ct . ')(' . $l . '); ' : '')
                            . $ct . ' __d = (' . $ct . ')(' . $r . '); ' . $checks
                            . ($needN ? '__n ' : '(' . $l . ') ')
                            . $this->opText($op) . ' __d; })';
                    }
                }
                return '((' . $l . ') ' . $this->opText($op) . ' (' . $r . '))';

            case TokenKind::EqEq:
                if ($this->table->isInterface($lt) || $this->table->isInterface($rt)) {
                    return $this->ifaceCompare($lt, $rt, $l, $r, $e);
                }
                $opt = $this->nullableValueVsNull($lt, $rt, $e, $l, $r);
                if ($opt !== null) {
                    return '(!(' . $opt . ').ok)'; // 值型 ?T == null：ok=false 即为 null
                }
                if ($lt === Type::I_STRING || $rt === Type::I_STRING) {
                    return 'tphp_str_eq(' . $l . ', ' . $r . ')';
                }
                // equality 不加整体外层括号（操作数括号保留）：消除 clang
                // -Wparentheses-equality 噪音（TODO P3）；unary/cast/链式等
                // 父上下文均自带括号，语义安全
                return '(' . $l . ') == (' . $r . ')';

            case TokenKind::NotEq:
                if ($this->table->isInterface($lt) || $this->table->isInterface($rt)) {
                    // ifaceCompare 已按 $e->op 生成 != ，不能再取反（否则双重否定）
                    return $this->ifaceCompare($lt, $rt, $l, $r, $e);
                }
                $opt = $this->nullableValueVsNull($lt, $rt, $e, $l, $r);
                if ($opt !== null) {
                    return '(bool)(' . $opt . ').ok'; // 值型 ?T != null：ok=true 即有值
                }
                if ($lt === Type::I_STRING || $rt === Type::I_STRING) {
                    return '(!tphp_str_eq(' . $l . ', ' . $r . '))';
                }
                return '(' . $l . ') != (' . $r . ')';

            case TokenKind::Lt:
            case TokenKind::Gt:
            case TokenKind::LtEq:
            case TokenKind::GtEq:
                if ($lt === Type::I_STRING && $rt === Type::I_STRING) {
                    $cmp = 'tphp_str_cmp(' . $l . ', ' . $r . ')';
                    return match ($op) {
                        TokenKind::Lt => '(' . $cmp . ' < 0)',
                        TokenKind::Gt => '(' . $cmp . ' > 0)',
                        TokenKind::LtEq => '(' . $cmp . ' <= 0)',
                        default => '(' . $cmp . ' >= 0)',
                    };
                }
                return '(' . $l . ' ' . $this->opText($op) . ' ' . $r . ')';

            case TokenKind::KwIn:
            case TokenKind::NotIn:
                // 成员判断（规范 16 章）：字符串按子串、数组按元素值
                $inner = $rt === Type::I_STRING
                    ? 'tphp_str_contains(' . $r . ', ' . $l . ')'
                    : $this->arrContainsCall($e, $l, $r);
                return $op === TokenKind::KwIn ? '(' . $inner . ')' : '(!' . $inner . ')';

            case TokenKind::DotDot:
                // Checker 已拦截（区间只能用于 for/match 模式），防御兜底
                return '(0 /* unreachable: .. */)';

            case TokenKind::Plus:
                if ($lt === Type::I_STRING && $rt === Type::I_STRING) {
                    return 'tphp_str_concat(' . $l . ', ' . $r . ')'; // string + string = 拼接（规范 06/16 章）
                }
                // fallthrough
            default:
                // 混合精度提升（u32+i32→i64、i32×f32→f32）：操作数按结果类型转型
                $ct = $this->cType($e->type);
                $lc = $lt !== $e->type ? '(' . $ct . ')(' . $l . ')' : '(' . $l . ')';
                $rc = $rt !== $e->type ? '(' . $ct . ')(' . $r . ')' : '(' . $r . ')';
                return '(' . $lc . ' ' . $this->opText($op) . ' ' . $rc . ')';
        }
    }

    /** 接口相等比较：比较 .obj 指针。 */
    private function ifaceCompare(int $lt, int $rt, string $l, string $r, BinaryExpr $e): string
    {
        $op = $e->op === TokenKind::EqEq ? '==' : '!=';
        // 一侧是 null 字面量（equality 不加整体外层括号，同 genBinary 注）
        if ($e->left instanceof NullLit) {
            return '(' . $r . ').obj ' . $op . ' NULL';
        }
        if ($e->right instanceof NullLit) {
            return '(' . $l . ').obj ' . $op . ' NULL';
        }
        return '(' . $l . ').obj ' . $op . ' (' . $r . ').obj';
    }

    /** in 成员判断的数组路径：按元素类型分发到 runtime contains 助手。 */
    private function arrContainsCall(BinaryExpr $e, string $l, string $r): string
    {
        $elem = $this->table->arrayElemOf($e->right->type);
        if ($elem === Type::I_INT) {
            return 'tphp_arr_contains_int(' . $r . ', (int32_t)(' . $l . '))';
        }
        if ($elem === Type::I_F64) {
            return 'tphp_arr_contains_double(' . $r . ', (double)(' . $l . '))';
        }
        if ($elem === Type::I_FLOAT) {
            return 'tphp_arr_contains_float(' . $r . ', (float)(' . $l . '))';
        }
        if ($elem === Type::I_BOOL) {
            return 'tphp_arr_contains_bool(' . $r . ', ' . $l . ')';
        }
        if ($elem === Type::I_STRING) {
            return 'tphp_arr_contains_str(' . $r . ', ' . $l . ')';
        }
        // 嵌套数组 / 类元素：按指针恒等
        return 'tphp_arr_contains_ptr(' . $r . ', (const void *)(' . $l . '))';
    }

    // ------------------------------------------------------------------ 错误处理（or）

    /** 传播错误：从当前函数返回（void 函数 return;，其余返回失败零值）。 */
    private function propagateReturn(): string
    {
        // 软 raise 即函数退出：语句级 hoist 与本帧作用域在此一并释放——
        // 内联 return 走不到语句尾/函数尾的释放行，用文本嵌进语句表达式
        $cleanup = [];
        foreach (array_reverse($this->rcStmtReleases) as [$rName, $rType]) {
            $cleanup[] = $this->rcUnrefText($rName, $rType) . ';';
        }
        $this->rcStmtReleases = []; // 已内联释放，语句尾不得重复
        for ($i = count($this->rcScopes) - 1; $i >= 0; $i--) {
            $cleanup[] = $this->rcCleanupScopeText($this->rcScopes[$i]);
        }
        $cleanupText = $cleanup === [] ? '' : implode(' ', $cleanup) . ' ';
        // 失败返回值用 blankValue（零值若分配——数组/带默认值的 struct——会被调用点
        // or 块的 re-raise/早退路径丢弃而泄漏；调用方按 err 标志判定失败，从不读该值）
        $ret = $this->table->isVoid($this->curRet) ? 'return;' : 'return ' . $this->blankValue($this->curRet) . ';';
        $leave = $this->curDepthGuard ? 'tphp_depth_leave(); ' : '';
        return $cleanupText . $leave . $ret;
    }

    /**
     * 包裹可能失败的调用（仅 !T 调用；规范 15 章）。
     *  - or 上下文：不传播（不 return），改为"已有挂起错误则跳过本次调用"——链式调用
     *    中任一环失败后以零值收尾，由外层 or 块统一处理。
     *  - 普通上下文：失败即就地 panic（「不写 or 时 panic 终止」，规范 15 章——无隐式传播）。
     */
    private function wrapFailable(string $callText, int $retType): string
    {
        if ($this->inOrContext) {
            if ($this->table->isVoid($retType)) {
                return '({ if (!tphp_err_has()) { ' . $callText . '; } })';
            }
            // 占位用 blankValue（不分配）：err 已挂起时短路返回占位值；
            // 调用成功/失败返回值则覆盖占位——零值若分配（数组/带默认值的 struct）会被覆盖泄漏
            return '({ ' . $this->cType($retType) . ' __ov = ' . $this->blankValue($retType)
                . '; if (!tphp_err_has()) { __ov = ' . $callText . '; } __ov; })';
        }
        if ($this->table->isVoid($retType)) {
            return '({ ' . $callText . '; if (tphp_err_has()) { String __em = tphp_err_take(); '
                . "tphp_panic_str(__em); } })";
        }
        return '({ ' . $this->cType($retType) . ' __r = ' . $callText
            . '; if (tphp_err_has()) { String __em = tphp_err_take(); tphp_panic_str(__em); } __r; })';
    }

    /**
     * 三元表达式：两分支按结果类型转换并**自有化**（借用分支经临时 incref，
     * fresh 分支直接转移所有权）。结果恒为自有堆值——与 isFreshProducer 的
     * TernaryExpr 判定一致；裸 C 三元会共享借用分支指针（数组实测双重释放）
     * 或对可空结果漏包装（?string 分支直接给 String 与 NULL → C 编译错）。
     */
    private function genTernary(TernaryExpr $e): string
    {
        $ret = $e->type;
        return '(' . $this->genExpr($e->cond) . ' ? '
            . $this->genValueAs($e->then, $ret) . ' : '
            . $this->genValueAs($e->else, $ret) . ')';
    }

    /**
     * 生成表达式并按目标类型转换（可空提升 / 接口包装 / 类上转型），
     * 堆结果统一自有化：fresh 产生式直接转移，否则先入临时再 incref。
     * 供三元分支、if/match/or 值分支等「结果变量类型可能比分支表达式宽」的
     * 位置统一使用（与 genAssign/genLocalDecl 的转换序列对齐）。
     */
    private function genValueAs(Expr $src, int $dstType): string
    {
        $text = $this->genExpr($src);
        if ($src instanceof NullLit) {
            if ($this->table->isNullable($dstType)) {
                return $this->nullableWrap($text, $dstType, $src);
            }
            if ($this->table->isInterface($dstType)) {
                return '(TphpIface){0}';
            }
            return $text;
        }
        if ($this->table->isNullable($dstType)) {
            $text = $this->nullableWrap($text, $dstType, $src);
        } elseif ($this->table->isInterface($dstType) && $this->table->isClass($src->type)) {
            $text = $this->genIfaceWrap($src, $text, $dstType);
        } elseif ($this->table->isClass($dstType) && $this->table->isClass($src->type)
            && $dstType !== $src->type) {
            $text = '(' . $this->cType($dstType) . ')(' . $text . ')';
        }
        if (!$this->isHeapType($dstType)) {
            return $text;
        }
        $fresh = $this->isFreshProducer($src) && $this->isHeapType($src->type);
        if (!$fresh && $this->table->isInterface($dstType) && $this->table->isClass($src->type)
            && ($this->table->classByCode($src->type)->isStruct ?? false)) {
            $fresh = true; // struct → 接口的装箱值本身就是自有堆值
        }
        if ($fresh) {
            return $text;
        }
        $tmp = $this->tmp('bv');
        return '({ ' . $this->cType($dstType) . ' ' . $tmp . ' = ' . $text . '; '
            . $this->rcRefText($tmp, $dstType) . '; ' . $tmp . '; })';
    }

    /**
     * 可空兜底（规范 15 章形式一）：左侧求值一次，
     * null → 执行块取兜底值；非 null → 解包（引用型移交指针 / 值型读 .v）。
     * 结果类型 = T（已收窄）；块以跳转终止时不产生值（左侧此时为 null，RC 中性）。
     */
    private function genOrNullExpr(OrExpr $e): string
    {
        $left = $e->call;
        $nType = $left->type;
        $elem = $this->table->nullableElemOf($nType);
        $ret = $e->type;
        // 主体文本先于缓冲交换生成（hoist 临时归当前语句层）
        $leftText = $this->genExpr($left);

        $savedBuf = $this->sections[$this->cur];
        $savedIndent = $this->indent;
        // 保存外层 hoist 释放表：左侧（如 pick()?->chain）的临时登记在块外，
        // 块内 rcStmtBegin 会清空它，不恢复则释放语句丢失 → 泄漏（与 genOrExpr 一致）
        $savedReleases = $this->rcStmtReleases;
        $this->sections[$this->cur] = '';
        $this->indent = 2;
        $this->rcScopeBegin('orblock');
        $rv = $this->tmp('or');
        $nv = $this->tmp('orn');
        // __r 预置零值（块以跳转终止时不赋值，作用域退出 unref 零值安全）
        $this->w($this->cType($ret) . ' ' . $rv . ' = ' . $this->zeroValue($ret) . ';');
        $this->rcDeclareLocal($rv, $ret);
        $this->w($this->cType($nType) . ' ' . $nv . ' = ' . $leftText . ';');
        // __n 不登记：成功路径所有权移交 __r；失败路径为 null/值副本（RC 中性）
        $isNull = $this->isRefLike($elem) ? $nv . ' == NULL' : '!(' . $nv . ').ok';
        $this->w('if (' . $isNull . ') {');
        $this->indent++;
        $bodyText = $this->captureValueBlock($e->block, $rv, $ret);
        $this->indent--;
        $this->w($bodyText);
        $this->w('} else {');
        $this->indent++;
        $unwrap = $this->isRefLike($elem) ? $nv : '(' . $nv . ').v';
        $fresh = $this->isFreshProducer($left);
        $this->w($this->rcAssignText($rv, $ret, $unwrap, $fresh) . ';');
        $this->indent--;
        $this->w('}');
        // 结果变量所有权移交块外（块尾 __r; 提取后归调用方）：不 take 则作用域
        // 退出 unref 先于取值 → 堆值悬垂（Linux 实测 maybe() or {} 读到已释放数组）
        $this->rcScopeTake($rv);
        $this->rcScopeEnd();
        $chainText = rtrim($this->sections[$this->cur], "\n");
        $this->sections[$this->cur] = $savedBuf;
        $this->indent = $savedIndent;
        $this->rcStmtReleases = $savedReleases;

        return "({\n" . $chainText . "\n" . $this->indentText() . '    ' . $rv . ";\n})";
    }

    /** f() or { ... } 降级：正常调用 → 错误时取走 err、执行块、按值上下文取块值。 */
    private function genOrExpr(OrExpr $e): string
    {
        // 形式一（?T，规范 15 章）：左侧为 null → 执行块，结果收窄为 T
        if ($this->table->isNullable($e->call->type)) {
            return $this->genOrNullExpr($e);
        }
        // 形式二（!T）：err 兜底
        $ret = $e->type;
        $valueNeeded = !$this->table->isVoid($ret);
        // 在 or 上下文中生成调用：此时不做错误传播，链中任一环失败都会短路
        // （wrapFailable / emitNullCheck 依据 inOrContext 切换行为）
        $savedOrCtx = $this->inOrContext;
        $this->inOrContext = true;
        $callText = $this->genExpr($e->call);
        $this->inOrContext = $savedOrCtx;

        // 结果变量用唯一临时名（rcAssignText 内部临时也叫 __r，避免与外层同名遮蔽）
        $rv = $this->tmp('or');

        // 生成块体：err 绑定 + 语句 + （值上下文）最后表达式赋给结果变量
        $savedBuf = $this->sections[$this->cur];
        $savedIndent = $this->indent;
        $this->sections[$this->cur] = '';
        $this->indent = 2;
        // or 块独立 RC 作用域 + 独立 hoist 释放表：块内临时值（如链式接收者）
        // 必须在**块内**释放，否则释放语句会落到块外，引用块内声明的变量（C 作用域错误）
        $this->rcScopeBegin('orblock');
        $savedReleases = $this->rcStmtReleases;
        $this->rcStmtReleases = [];
        $this->w('const String ERR = tphp_err_take();');
        // take 把全局持有的消息转到 ERR：登记作用域释放（堆串消息在块尾放掉）
        $this->rcDeclareLocal('ERR', Type::I_STRING);
        $stmts = $e->block;
        $last = $stmts !== [] ? $stmts[count($stmts) - 1] : null;
        foreach ($stmts as $stmt) {
            if ($valueNeeded && $stmt === $last && $stmt instanceof ExprStmt) {
                if ($stmt->expr instanceof \Tphp\Ast\expr\CallExpr && $stmt->expr->never) {
                    // error(...) 兜底尾：永不返回，直接生成 raise（不赋结果变量）
                    $this->w($this->genExpr($stmt->expr) . ';');
                    continue;
                }
                // 兜底值写入结果变量：经 rcAssignText 释放 call 错误路径带回的旧值
                //（!T 失败的零值可能持有堆分配，如数组；直接覆盖会泄漏），借用源补引用
                $rhs = $stmt->expr;
                // genValueAs：分支值按结果类型转换并自有化（异常兜底值可能是
                // 可空/子类/接口分支）；自有值不再补引用，直接转移
                $this->w($this->rcAssignText($rv, $ret, $this->genValueAs($rhs, $ret), $this->isHeapType($ret)) . ';');
            } else {
                $this->genStmt($stmt);
            }
        }
        // 先释放块内 hoist 临时，再收块内局部变量（两者都在块缓冲区内生成）
        foreach (array_reverse($this->rcStmtReleases) as [$rName, $rType]) {
            $this->rcUnrefStmt($rName, $rType);
        }
        $this->rcScopeEnd();
        $blockText = $this->sections[$this->cur];
        $this->sections[$this->cur] = $savedBuf;
        $this->indent = $savedIndent;
        $this->rcStmtReleases = $savedReleases;

        $lines = ['({'];
        if ($valueNeeded) {
            $lines[] = $this->indentText() . '    ' . $this->cType($ret) . ' ' . $rv . ';';
            $lines[] = $this->indentText() . '    ' . $rv . ' = ' . $callText . ';';
        } else {
            $lines[] = $this->indentText() . '    ' . $callText . ';';
        }
        $lines[] = $this->indentText() . '    if (tphp_err_has()) {';
        $lines[] = rtrim($blockText, "\n");
        $lines[] = $this->indentText() . '    }';
        if ($valueNeeded) {
            $lines[] = $this->indentText() . '    ' . $rv . ';';
        }
        $lines[] = $this->indentText() . '})';
        return implode("\n", $lines);
    }

    // ------------------------------------------------------------------ match / if 表达式 / for 表达式

    /**
     * match（规范 09 章）：主体求值一次入临时，if/else-if 链分发。
     * 值上下文（类型非 void）：各分支末表达式写入结果变量，链尾取值。
     *
     * 主体与模式条件文本先于缓冲交换生成（hoist 临时与释放须落在同一语句层）。
     */
    private function genMatch(MatchExpr $e): string
    {
        $subjT = $e->subject->type;
        $ret = $e->type;
        $valueNeeded = !$this->table->isVoid($ret) && $ret !== Type::NONE;
        $mv = $this->tmp('m');
        $rv = $valueNeeded ? $this->tmp('m') : null;

        // —— 换缓冲前：主体与全部模式条件文本（内嵌 hoist 临时归当前语句层管）——
        $subjText = $this->genExpr($e->subject);
        $condTexts = [];
        foreach ($e->arms as $arm) {
            $conds = [];
            $isElse = false;
            foreach ($arm->patterns as $p) {
                if ($p->kind === 'else') {
                    $isElse = true;
                    continue;
                }
                $conds[] = $this->genMatchPatternCond($p, $mv, $subjT);
            }
            $condTexts[] = ['isElse' => $isElse, 'conds' => $conds];
        }

        // —— 换缓冲：生成 if/else-if 链与分支体（结果变量声明在外层包装中）——
        $savedBuf = $this->sections[$this->cur];
        $savedIndent = $this->indent;
        // 分支体语句会 rcStmtBegin（清空 hoist 释放表）：保存外层临时释放（主体/条件
        // 文本预生成时登记的），块内临时各自在块内释放，结束后恢复外层表
        $savedReleases = $this->rcStmtReleases;
        $this->rcStmtReleases = [];
        $this->sections[$this->cur] = '';
        $this->indent = 2;
        $this->rcScopeBegin('match');
        $this->w($this->cType($subjT) . ' ' . $mv . ' = ' . $subjText . ';');
        $this->rcDeclareLocal($mv, $subjT);
        if ($this->isHeapType($subjT) && $this->isBorrowRead($e->subject)) {
            $this->rcRefStmt($mv, $subjT); // 借用初始化：临时需要自己的引用
        }

        $first = true;
        foreach ($e->arms as $i => $arm) {
            [$isElse, $conds] = [$condTexts[$i]['isElse'], $condTexts[$i]['conds']];
            if ($isElse && $conds === []) {
                $this->w('else {');
            } else {
                $this->w(($first ? 'if (' : 'else if (') . implode(' || ', $conds) . ') {');
            }
            $first = false;
            $this->indent++;
            $bodyText = $this->captureValueBlock($arm->body, $rv, $ret);
            $this->indent--;
            $this->w($bodyText);
            $this->w('}');
        }
        $this->rcScopeEnd();
        $this->rcStmtReleases = $savedReleases;
        $chainText = rtrim($this->sections[$this->cur], "\n");
        $this->sections[$this->cur] = $savedBuf;
        $this->indent = $savedIndent;

        $lines = ['({'];
        if ($rv !== null) {
            // 结果变量零值初始化：分支可能不走（unref/读取安全），与 for 表达式的约定一致
            $lines[] = $this->indentText() . '    ' . $this->cType($ret) . ' ' . $rv . ' = ' . $this->zeroValue($ret) . ';';
        }
        $lines[] = $chainText;
        if ($rv !== null) {
            $lines[] = $this->indentText() . '    ' . $rv . ';';
        }
        $lines[] = $this->indentText() . '})';
        return implode("\n", $lines);
    }

    /** 单个模式的判定条件（主体临时 $mv）。 */
    private function genMatchPatternCond(MatchPattern $p, string $mv, int $subjT): string
    {
        if ($p->kind === 'range') {
            $t = $p->type !== Type::NONE ? $p->type : Type::I_INT;
            $ct = $this->cType($t);
            $lo = '(' . $ct . ')(' . $this->genExpr($p->low) . ')';
            $hi = '(' . $ct . ')(' . $this->genExpr($p->high) . ')';
            if ($subjT === Type::I_STRING) {
                // 字符串主体：单字符 string 按首字符码比较（规范 09 章 $c = "t"）
                return '((' . $mv . '.length == 1 && (int32_t)(unsigned char)tphp_str_cref(&' . $mv . ')[0] >= '
                    . $lo . ' && (int32_t)(unsigned char)tphp_str_cref(&' . $mv . ')[0] <= ' . $hi . '))';
            }
            return '((' . $ct . ')(' . $mv . ') >= ' . $lo . ' && (' . $ct . ')(' . $mv . ') <= ' . $hi . ')';
        }
        if ($p->kind === 'class') {
            // 类名模式：instanceof 语义（主体可能是接口胖指针）
            $ptr = $this->table->isInterface($subjT) ? '(' . $mv . ').obj' : $mv;
            $iface = $this->table->ifaces[$p->class] ?? null;
            if ($iface !== null) {
                return 'tphp_instanceof_iface((void *)(' . $ptr . '), ' . $iface->code . ')';
            }
            $cls = $this->table->classes[$p->class] ?? null;
            if ($cls === null) {
                return 'false'; // Checker 已报错
            }
            return 'tphp_instanceof_class((void *)(' . $ptr . '), ' . $cls->code . ')';
        }
        // 字面 / 常量 / 枚举 case
        $lit = $p->lit;
        if ($lit instanceof NullLit) {
            // null 模式：引用型比指针；值型 ?T 看 ok 标志（equality 不加整体外层括号，同 genBinary）
            if ($this->table->isNullable($subjT) && !$this->isRefLike($this->table->nullableElemOf($subjT))) {
                return '!(' . $mv . ').ok';
            }
            return '(' . $mv . ') == NULL';
        }
        if ($lit instanceof StaticConst && $lit->isEnumCase) {
            // 枚举单例：指针恒等（genStaticConstName 惰性初始化后返回单例指针）
            return $mv . ' == ' . $this->genExpr($lit);
        }
        if ($lit->type === Type::I_STRING || $subjT === Type::I_STRING) {
            return 'tphp_str_eq(' . $mv . ', ' . $this->genExpr($lit) . ')';
        }
        return '(' . $mv . ') == (' . $this->genExpr($lit) . ')';
    }

    /**
     * if 表达式（规范 09 章）：两分支末表达式写入结果变量。
     * 条件文本先于缓冲交换生成（hoist 临时与释放须落在同一语句层）。
     */
    private function genIfExpr(IfExpr $e): string
    {
        $ret = $e->type;
        $valueNeeded = !$this->table->isVoid($ret) && $ret !== Type::NONE;
        $rv = $valueNeeded ? $this->tmp('if') : null;
        $condText = $this->genExpr($e->cond); // 先于换缓冲

        $savedBuf = $this->sections[$this->cur];
        $savedIndent = $this->indent;
        $savedReleases = $this->rcStmtReleases;
        $this->rcStmtReleases = [];
        $this->sections[$this->cur] = '';
        $this->indent = 2;
        $this->rcScopeBegin('ifexpr');
        $this->w('if (' . $condText . ') {');
        $this->indent++;
        $thenText = $this->captureValueBlock($e->then, $rv, $ret);
        $this->indent--;
        $this->w($thenText);
        $this->w('} else {');
        $this->indent++;
        $elseText = $e->else !== null ? $this->captureValueBlock($e->else, $rv, $ret) : '';
        $this->indent--;
        $this->w($elseText);
        $this->w('}');
        if ($rv !== null) {
            $this->w($rv . ';');
        }
        $this->rcScopeEnd();
        $this->rcStmtReleases = $savedReleases;
        $text = rtrim($this->sections[$this->cur], "\n");
        $this->sections[$this->cur] = $savedBuf;
        $this->indent = $savedIndent;

        $lines = ['({'];
        if ($rv !== null) {
            // 结果变量零值初始化：分支可能不走（unref/读取安全），与 for 表达式的约定一致
            $lines[] = $this->indentText() . '    ' . $this->cType($ret) . ' ' . $rv . ' = ' . $this->zeroValue($ret) . ';';
        }
        $lines[] = $text;
        $lines[] = $this->indentText() . '})';
        return implode("\n", $lines);
    }

    /**
     * for 表达式（规范 09 章）：结果变量初始化为零值，循环体末表达式逐次写入，
     * break/continue/自然退出统一取结果变量（循环未执行 = 零值）。
     *
     * 循环头部表达式（主体/区间两端）先于缓冲交换生成（hoist 临时归当前语句层），
     * 经 $pregenTexts 传给 genForIterate 消费。
     */
    private function genForExpr(ForExpr $e): string
    {
        $loop = $e->loop;
        $ret = $e->type;
        $fv = $this->tmp('for');

        // 循环头部表达式预生成（避免 hoist 临时跨缓冲）
        if ($loop->subject !== null) {
            $this->pregenSubject($loop->subject);
        }

        $savedBuf = $this->sections[$this->cur];
        $savedIndent = $this->indent;
        $savedReleases = $this->rcStmtReleases;
        $this->rcStmtReleases = [];
        $this->sections[$this->cur] = '';
        $this->indent = 2;
        $this->rcScopeBegin('forexpr');
        $this->w($this->cType($ret) . ' ' . $fv . ' = ' . $this->zeroValue($ret) . ';');
        $this->rcDeclareLocal($fv, $ret);

        // 末表达式改写为对结果变量的赋值（嵌套 for 表达式先保存外层上下文）
        $savedVar = $this->forExprVar;
        $savedTail = $this->forExprTail;
        $last = $loop->body !== [] ? $loop->body[count($loop->body) - 1] : null;
        $this->forExprVar = $fv;
        $this->forExprTail = $last instanceof ExprStmt ? $last : null;
        $this->genFor($loop);
        $this->forExprVar = $savedVar;
        $this->forExprTail = $savedTail;

        $this->w($fv . ';');
        // 结果变量所有权移交块外（与 genOrNullExpr 同因：take 后作用域退出不递减，
        // 否则堆值结果在 __for1; 取值后被 unref → 悬垂）
        $this->rcScopeTake($fv);
        $this->rcScopeEnd();
        $this->rcStmtReleases = $savedReleases;
        $bodyText = rtrim($this->sections[$this->cur], "\n");
        $this->sections[$this->cur] = $savedBuf;
        $this->indent = $savedIndent;

        return "({\n" . $bodyText . "\n})";
    }

    /** 预生成循环主体的表达式文本（genForIterate 按 spl_object_id 消费）。 */
    private function pregenSubject(Expr $subject): void
    {
        if ($subject instanceof \Tphp\Ast\expr\BinaryExpr && $subject->op === TokenKind::DotDot) {
            $this->pregenTexts[spl_object_id($subject->left)] = $this->genExpr($subject->left);
            $this->pregenTexts[spl_object_id($subject->right)] = $this->genExpr($subject->right);
            return;
        }
        $this->pregenTexts[spl_object_id($subject)] = $this->genExpr($subject);
    }

    /** 取预生成文本（无则现场生成），用后即删。 */
    private function subjectText(Expr $subject): string
    {
        $key = spl_object_id($subject);
        if (isset($this->pregenTexts[$key])) {
            $text = $this->pregenTexts[$key];
            unset($this->pregenTexts[$key]);
            return $text;
        }
        return $this->genExpr($subject);
    }

    /**
     * 在独立缓冲中生成语句块（含 RC 作用域）；$resultVar 非空时，
     * 末表达式语句改写为对结果变量的赋值（match/if 表达式分支取值）。
     * @param list<Stmt> $stmts
     */
    private function captureValueBlock(array $stmts, ?string $resultVar, int $resultType = Type::NONE): string
    {
        $savedBuf = $this->sections[$this->cur];
        $savedIndent = $this->indent;
        $savedReleases = $this->rcStmtReleases;
        $this->rcStmtReleases = [];
        $this->sections[$this->cur] = '';
        $this->indent = 1;
        $this->rcScopeBegin('block');
        $last = $stmts !== [] ? $stmts[count($stmts) - 1] : null;
        foreach ($stmts as $stmt) {
            if ($resultVar !== null && $stmt === $last && $stmt instanceof ExprStmt && !$stmt->tailReturn) {
                if ($stmt->expr instanceof \Tphp\Ast\expr\CallExpr && $stmt->expr->never) {
                    // error(...) 兜底尾：永不返回，直接生成 raise/panic（不赋结果变量）
                    $this->rcStmtBegin();
                    $this->w($this->genExpr($stmt->expr) . ';');
                    $this->rcStmtEnd();
                    continue;
                }
                // 末表达式 → 结果变量；rcStmtBegin/End 保证内嵌 hoist 临时在本块内释放
                $this->rcStmtBegin();
                $rhs = $this->genValueAs($stmt->expr, $resultType !== Type::NONE ? $resultType : $stmt->expr->type);
                $this->w($this->rcAssignText(
                    $resultVar,
                    $resultType !== Type::NONE ? $resultType : $stmt->expr->type,
                    $rhs,
                    $this->isHeapType($resultType !== Type::NONE ? $resultType : $stmt->expr->type),
                ) . ';');
                $this->rcStmtEnd();
            } else {
                $this->genStmt($stmt);
            }
        }
        $this->rcScopeEnd();
        $this->rcStmtReleases = $savedReleases;
        $out = rtrim($this->sections[$this->cur], "\n");
        $this->sections[$this->cur] = $savedBuf;
        $this->indent = $savedIndent;
        return $out;
    }

    private function opText(TokenKind $op): string
    {
        return match ($op) {
            TokenKind::Plus => '+',
            TokenKind::Minus => '-',
            TokenKind::Star => '*',
            TokenKind::Slash => '/',
            TokenKind::Percent => '%',
            TokenKind::Lt => '<',
            TokenKind::Gt => '>',
            TokenKind::LtEq => '<=',
            TokenKind::GtEq => '>=',
            TokenKind::EqEq => '==',
            TokenKind::NotEq => '!=',
            TokenKind::AndAnd => '&&',
            TokenKind::OrOr => '||',
            TokenKind::Inc => '++',
            TokenKind::Dec => '--',
            TokenKind::PlusEq => '+=',
            TokenKind::MinusEq => '-=',
            TokenKind::StarEq => '*=',
            TokenKind::SlashEq => '/=',
            TokenKind::PercentEq => '%=',
            default => '?',
        };
    }

    /** 整型溢出防护的边界信息（规范 16 章：++/-- 与复合赋值溢出 panic）；非整型返回 null。 */
    private function intLimits(int $type): ?array
    {
        return match ($type) {
            Type::I_I8 => ['ct' => 'int8_t', 'min' => 'INT8_MIN', 'max' => 'INT8_MAX', 'name' => 'i8', 'signed' => true],
            Type::I_I16 => ['ct' => 'int16_t', 'min' => 'INT16_MIN', 'max' => 'INT16_MAX', 'name' => 'i16', 'signed' => true],
            Type::I_I32 => ['ct' => 'int32_t', 'min' => 'INT32_MIN', 'max' => 'INT32_MAX', 'name' => 'i32', 'signed' => true],
            Type::I_I64 => ['ct' => 'int64_t', 'min' => 'INT64_MIN', 'max' => 'INT64_MAX', 'name' => 'i64', 'signed' => true],
            Type::I_U8 => ['ct' => 'uint8_t', 'min' => '0', 'max' => 'UINT8_MAX', 'name' => 'u8', 'signed' => false],
            Type::I_U16 => ['ct' => 'uint16_t', 'min' => '0', 'max' => 'UINT16_MAX', 'name' => 'u16', 'signed' => false],
            Type::I_U32 => ['ct' => 'uint32_t', 'min' => '0', 'max' => 'UINT32_MAX', 'name' => 'u32', 'signed' => false],
            Type::I_U64 => ['ct' => 'uint64_t', 'min' => '0', 'max' => 'UINT64_MAX', 'name' => 'u64', 'signed' => false],
            default => null,
        };
    }

    /**
     * 整数除法/取模的检查子句（#21）：除零 + MIN(/)% -1（C UB——仅 i32/i64，
     * 更窄类型经 C 整型提升在 int 域内相除无 UB）。$dividend/$divisor 为检查引用的
     * C 表达式（调用方保证已落临时/可重复读）。
     * 右值为既非 0 也非 -1 的字面量 → null（零开销直出）。
     *
     * @return list<array{string, string}>|null 检查子句列表：[条件表达式, panic 消息]
     */
    private function intDivGuards(int $resultType, TokenKind $op, ?Expr $right, string $dividend, string $divisor): ?array
    {
        $lit = $right instanceof IntLit ? $right->value : null;
        if ($lit !== null && $lit !== 0 && $lit !== -1) {
            return null;
        }
        $isDiv = in_array($op, [TokenKind::Slash, TokenKind::SlashEq], true);
        $opch = $isDiv ? '/' : '%';
        $guards = [[$divisor . ' == 0', $isDiv ? 'division by zero' : 'modulo by zero']];
        if (($resultType === Type::I_I32 || $resultType === Type::I_I64) && ($lit === null || $lit === -1)) {
            $name = $resultType === Type::I_I32 ? 'INT32' : 'INT64';
            $guards[] = ['(' . $dividend . ' == ' . $name . '_MIN && ' . $divisor . ' == -1)',
                'integer overflow: ' . $name . '_MIN ' . $opch . ' -1'];
        }
        return $guards;
    }

    /** 检查子句列表 → C if-panic 串。 @param list<array{string, string}> $guards [条件表达式, panic 消息] */
    private function emitDivChecks(array $guards): string
    {
        $out = '';
        foreach ($guards as [$cond, $msg]) {
            $out .= 'if (' . $cond . ') { tphp_panic("' . $msg . '"); } ';
        }
        return $out;
    }

    /**
     * 生成 `__r = checked(a <op> b)` 的 C 语句文本（含溢出检查），$rVar 已由调用方声明为
     * int64_t（有符号）/ uint64_t（无符号）。窄于 64 位的类型拓宽计算后做目标类型范围检查；
     * i64/u64 直接走专用检查助手（更窄类型在 64 位域内不可能溢出）。
     */
    private function checkedIntOpStmt(string $rVar, int $type, string $a, string $op, string $b): string
    {
        $lim = $this->intLimits($type);
        if ($type === Type::I_I64) {
            $fn = ['+' => 'tphp_add_i64', '-' => 'tphp_sub_i64', '*' => 'tphp_mul_i64'][$op];
            return $rVar . ' = ' . $fn . '(' . $a . ', ' . $b . ');';
        }
        if ($type === Type::I_U64) {
            $fn = ['+' => 'tphp_add_u64', '-' => 'tphp_sub_u64', '*' => 'tphp_mul_u64'][$op];
            return $rVar . ' = ' . $fn . '((uint64_t)(' . $a . '), (uint64_t)(' . $b . '));';
        }
        $wide = $lim['signed'] ? 'int64_t' : 'uint64_t';
        $stmt = $rVar . ' = (' . $wide . ')(' . $a . ') ' . $op . ' (' . $wide . ')(' . $b . ');';
        $cond = $lim['signed']
            ? '(' . $rVar . ' < ' . $lim['min'] . ' || ' . $rVar . ' > ' . $lim['max'] . ')'
            : '(' . $rVar . ' > ' . $lim['max'] . ')';
        return $stmt . ' if (' . $cond . ') { tphp_panic("integer overflow: value out of '
            . $lim['name'] . ' range"); }';
    }

    /** 复合赋值运算符 → 二元运算符字符（溢出防护计算用；/ % 走既有除零路径）。 */
    private function compoundOpChar(TokenKind $op): string
    {
        return match ($op) {
            TokenKind::PlusEq => '+',
            TokenKind::MinusEq => '-',
            default => '*',
        };
    }

    private function genUnary(UnaryExpr $e): string
    {
        if ($e->op === TokenKind::Inc || $e->op === TokenKind::Dec) {
            return '(' . $this->genIncDec($e->expr, $e->op, true) . ')';
        }
        // & 取地址（规范 18 章）：变量直接取址；数组元素取 data 基址（带越界检查）
        if ($e->op === TokenKind::Amp) {
            if ($e->expr instanceof IndexExpr) {
                return $this->genElemAddr($e->expr);
            }
            return '(&(' . $this->genExpr($e->expr) . '))';
        }
        // * 解引用（规范 18 章）
        if ($e->op === TokenKind::Star) {
            return '(*(' . $this->genExpr($e->expr) . '))';
        }
        $inner = $this->genExpr($e->expr);
        return match ($e->op) {
            TokenKind::Minus => '(-(' . $inner . '))',
            TokenKind::Plus => '(+(' . $inner . '))',
            TokenKind::Not => '(!(' . $inner . '))',
            TokenKind::Tilde => '(~(' . $inner . '))',
            default => '(' . $inner . ')',
        };
    }

    /** &$arr[i]：连续内存首地址语义（越界 panic，规范 18 章 §5）。 */
    private function genElemAddr(IndexExpr $e): string
    {
        $base = $this->genExpr($e->base);
        $idx = $this->genExpr($e->index);
        $elem = $this->table->arrayElemOf($e->base->type);
        $ct = $this->elemCType($elem);
        return '({ Array *__a = (' . $base . '); '
            . 'int32_t __i = (int32_t)(' . $idx . '); '
            . 'if (__i < 0 || __i >= __a->length) { tphp_panic("array index out of bounds"); } '
            . '((' . $ct . ' *)__a->data + __i); })';
    }

    /**
     * 自增自减：变量直接生成，数组元素走 get/set 对（带越界检查）；整型溢出 panic（规范 16 章）。
     * @param bool $drop 结果恒不使用（如 for 第三式）——省旧值读取与死值返回
     */
    private function genIncDec(Expr $target, TokenKind $op, bool $prefix, bool $drop = false): string
    {
        $delta = $op === TokenKind::Inc ? '+' : '-';

        if ($target instanceof IndexExpr) {
            $base = $this->genExpr($target->base);
            $idx = $this->genExpr($target->index);
            $elem = $this->table->arrayElemOf($target->base->type);
            if ($elem === Type::I_INT) {
                // i32 元素：拓宽计算 + 范围检查（C 下有符号溢出是 UB）
                return '({ int32_t __old = tphp_arr_get_int(' . $base . ', ' . $idx . '); '
                    . 'int64_t __r = (int64_t)__old ' . $delta . ' 1; '
                    . 'if (__r < INT32_MIN || __r > INT32_MAX) { tphp_panic("integer overflow: value out of i32 range"); } '
                    . 'tphp_arr_set_int(' . $base . ', ' . $idx . ', (int32_t)__r); '
                    . ($prefix ? '__r; })' : '__old; })');
            }
            $lim = $this->intLimits($elem);
            if ($lim !== null) {
                // 其余整型元素（raw 存储）：同样拓宽检查
                $decl = $lim['signed'] ? 'int64_t' : 'uint64_t';
                return '({ ' . $lim['ct'] . ' __old; tphp_arr_get_raw(' . $base . ', ' . $idx . ', &__old); '
                    . $decl . ' __r; '
                    . $this->checkedIntOpStmt('__r', $elem, '__old', $delta, '1') . ' '
                    . $lim['ct'] . ' __nv = (' . $lim['ct'] . ')__r; '
                    . 'tphp_arr_set_raw(' . $base . ', ' . $idx . ', &__nv); '
                    . ($prefix ? '__nv; })' : '__old; })');
            }
            // 非整型标量元素：raw 读取 + 写回
            $ctype = $this->elemCType($elem);
            $get = 'tphp_arr_get_raw(' . $base . ', ' . $idx . ', &__v)';
            if ($prefix) {
                return '({ ' . $ctype . ' __v; ' . $get . '; __v = __v' . ($delta === '+' ? ' + 1' : ' - 1') . '; '
                    . 'tphp_arr_set_raw(' . $base . ', ' . $idx . ', &__v); __v; })';
            }
            return '({ ' . $ctype . ' __v; ' . $get . '; ' . $ctype . ' __old = __v; '
                . '__v = __v' . ($delta === '+' ? ' + 1' : ' - 1') . '; tphp_arr_set_raw(' . $base . ', ' . $idx . ', &__v); __old; })';
        }

        $lv = $this->genLValue($target);
        $t = $target->type;
        $lim = $this->intLimits($t);
        if ($lim !== null) {
            // 整型 ±1 单点检查（incdec 恒为 ±1）：旧值恰为边界才 panic，否则
            // old±1 必在范围内——检查先于计算，无需 int64 拓宽 + 双区间比较
            //（原形态每迭代多 movsxd + 双比较，热循环 for(...; i++) 实测 +28%）。
            // 溢出 panic 语义不变（规范 16 章）：边界判定在计算前，无 C UB 窗口。
            $bound = $delta === '+' ? $lim['max'] : $lim['min'];
            $new = '__old ' . $delta . ' 1';
            $check = 'if (__old == ' . $bound . ') { tphp_panic("integer overflow: value out of '
                . $lim['name'] . ' range"); } ';
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $lv) === 1) {
                // 纯 C 局部变量：直接读写，免取址/解引用间接层
                $head = $lim['ct'] . ' __old = ' . $lv . '; ';
                $store = $lv . ' = ' . $new . '; ';
            } else {
                // 复杂 lvalue（引用盒解引用/属性…）：取址保证求值一次（多次
                // 求值会重复副作用）——间接层保留，仅检查形态收窄
                $head = $lim['ct'] . '* __ip = &(' . $lv . '); '
                    . $lim['ct'] . ' __old = *__ip; ';
                $store = '*__ip = ' . $new . '; ';
            }
            if ($drop) {
                return '({ ' . $head . $check . $store . '})';
            }
            // 结果：postfix 旧值 __old / prefix 新值 old±1（不重复求值 lvalue）
            return '({ ' . $head . $check . $store . ($prefix ? $new : '__old') . '; })';
        }
        $text = $this->opText($op);
        return $prefix ? '(' . $text . '(' . $lv . '))' : '((' . $lv . ')' . $text . ')';
    }

    /** 变量读取文本：闭包捕获重映射 → 引用盒子解引用 → 普通 C 局部。 */
    private function varReadText(VarExpr $e): string
    {
        $cap = $this->capLookup($e->name);
        if ($cap !== null) {
            $text = $cap;
        } elseif ($e->sym !== null && $this->isBoxedSym($e->sym)) {
            $text = '(*' . Names::localVar($e->name) . '_box)';
        } elseif ($e->sym !== null && $e->sym->byRef) {
            $text = '(*' . Names::localVar($e->name) . ')'; // 引用参数：C 侧是指针，读写都解引用
        } else {
            $text = Names::localVar($e->name);
        }
        // 可空值类型收窄（$x != null / 守卫子句后，规范 14 章）：C 变量是 tag 结构，零成本读 .v
        if ($e->sym !== null && $e->sym->narrowShadow
            && $this->table->isNullable($e->sym->cStorageType)
            && !$this->isRefLike($this->table->nullableElemOf($e->sym->cStorageType))) {
            return '(' . $text . '.v)';
        }
        // 接口胖指针收窄为具体类：C 变量实际是 TphpIface，零成本读取 .obj 并转回类指针
        if ($e->ifaceUnwrap) {
            return '((' . $this->cType($e->type) . ')((' . $text . ').obj))';
        }
        // 类/object 收窄为子类：C 变量静态类型较宽（父类指针 / 裸对象指针），零成本转型回具体类指针
        if ($e->narrowCast) {
            return '((' . $this->cType($e->type) . ')(' . $text . '))';
        }
        return $text;
    }

    /** $this：闭包内重映射为 env->self。 */
    private function genThis(ThisExpr $e): string
    {
        $cap = $this->capLookup('this');
        if ($cap !== null) {
            return $cap;
        }
        return 'self';
    }

    /** 生成可赋值的 C 左值文本。 */
    private function genLValue(Expr $e): string
    {
        if ($e instanceof VarExpr) {
            return $this->varReadText($e);
        }
        if ($e instanceof ThisExpr) {
            return 'self';
        }
        if ($e instanceof PropFetch) {
            return $this->genPropFetch($e);
        }
        if ($e instanceof StaticProp) {
            return $this->genStaticPropName($e);
        }
        if ($e instanceof IndexExpr) {
            return $this->genIndex($e);
        }
        // *p 解引用左值（规范 18 章）
        if ($e instanceof UnaryExpr && $e->op === TokenKind::Star) {
            return '(*(' . $this->genExpr($e->expr) . '))';
        }
        return $this->genExpr($e);
    }

    // ------------------------------------------------------------------ 赋值

    private function genAssign(AssignExpr $e): string
    {
        $target = $e->target;

        // 下标写的值是新鲜堆值 → 先入临时（容器 incref 借用，语句尾释放临时）
        $needsHoist = $target instanceof IndexExpr
            && $this->isFreshProducer($e->value) && $this->isHeapType($e->value->type);
        $value = $needsHoist ? $this->rcHoist($e->value) : $this->genExpr($e->value);

        // $a[] = v：追加写。push 是原地扩容（返回同一 Array*），回写为等价操作，
        // 不产生新引用——无需释放旧值（区别于普通赋值的 R4）
        if ($e->op === TokenKind::Eq && $target instanceof IndexExpr && $target->index === null) {
            $lv = $this->genLValue($target->base);
            $elem = $this->table->arrayElemOf($target->base->type);
            return $lv . ' = ' . $this->pushCall($lv, $elem, $value);
        }

        // $a[i] = v：普通下标写入（带越界检查；hoist 临时由语句尾统一释放）。
        // 只接 Eq——复合赋值（$a[i] += v）必须落到下方 genCompoundIndexAssign 的 get/set 对，
        // 否则运算符被静默丢弃、退化成 $a[i] = v
        if ($e->op === TokenKind::Eq && $target instanceof IndexExpr) {
            return $this->setElemCall($target, $value, $e->value);
        }

        // *p = v（规范 18 章）：Checker 已限 elem 为非引用类型 → 裸写
        // （标量/指针直写；string 无 RC、缓冲在 bump 池不回收）
        if ($target instanceof UnaryExpr && $target->op === TokenKind::Star && $e->op === TokenKind::Eq) {
            return '(*(' . $this->genExpr($target->expr) . ')) = ' . $value;
        }

        if ($e->op === TokenKind::Eq) {
            $lv = $this->genLValue($target);
            $refSrc = $value; // 借用源的原始文本（转型前）
            // 类类型的向上转型：显式 C 指针转型
            if ($this->table->isClass($e->type) && $this->table->isClass($e->value->type)
                && $e->type !== $e->value->type) {
                $value = '(' . $this->cType($e->type) . ')(' . $value . ')';
            }
            // 类/struct → 接口：包 itab 胖指针（struct 装箱是新鲜堆值，所有权移交目标；
            // 类包装只是借源对象，借用语义由下方 fresh=false 补引用）
            $ifaceWrapped = false;
            if ($this->needsIfaceWrap($e->value, $e->type)) {
                $value = $this->genIfaceWrap($e->value, $value, $e->type);
                $ifaceWrapped = $this->table->classByCode($e->value->type)->isStruct ?? false;
            }
            // fn 类型 / 接口 ← null 需要 zero 结构体而不是 NULL 指针
            if (($this->table->isFnType($e->type) || $this->table->isInterface($e->type))
                && $e->value instanceof NullLit) {
                return $lv . ' = ' . $this->zeroValue($e->type);
            }
            // ?T ← T / null：值类型 tag 结构回绕（引用型 ?T 同指针，无需包装）
            if ($this->table->isNullable($e->type)) {
                $value = $this->nullableWrap($value, $e->type, $e->value);
            }
            if (!$this->isHeapType($e->type)) {
                return $lv . ' = ' . $value;
            }
            $fresh = $ifaceWrapped || $this->isFreshProducer($e->value);
            // weak<T> 目标：委托 rcAssignText（hold/drop 定制形态——fresh 源 hold 后立即放强引用）
            if ($this->table->isWeak($e->type)) {
                return $this->rcAssignText($lv, $e->type, $value, $fresh);
            }
            $borrowed = !$fresh && ($e->value instanceof VarExpr || $e->value instanceof PropFetch
                || $e->value instanceof IndexExpr || $e->value instanceof StaticProp);
            // 简单变量 + 尚未声明（推断声明的降级路径）：语句表达式内声明
            // （捕获/盒子等重映射左值不走声明路径）
            if ($target instanceof VarExpr && $lv === Names::localVar($target->name)
                && $this->rcScopeFind($lv) === null) {
                $seq = '({ ' . $this->cType($e->type) . ' ' . $lv . ' = ' . $value . '; ';
                if ($borrowed) {
                    $seq .= $this->rcRefText($refSrc, $e->value->type) . '; ';
                }
                $seq .= $lv . '; })';
                return $seq;
            }
            // 堆目标（变量重赋值 / 字段 / 静态属性）：
            // 先求值入临时 → incref 借用源 → decref 旧值 → 赋值（self-assign 安全）
            $seq = '{ ' . $this->cType($e->type) . ' __r = ' . $value . '; ';
            if ($borrowed) {
                $seq .= $this->rcRefText($refSrc, $e->value->type) . '; ';
            }
            $seq .= $this->rcUnrefText($lv, $e->type) . '; ' . $lv . ' = __r; }';
            return $seq;
        }

        // 复合赋值
        if ($target instanceof IndexExpr) {
            return $this->genCompoundIndexAssign($e, $value);
        }
        $lv = $this->genLValue($target);
        $vt = $e->value->type;
        $tt = $e->type;
        switch ($e->op) {
            case TokenKind::SlashEq:
            case TokenKind::PercentEq:
                // 复合除/取模与 genBinary 的除零/溢出保护对称（#21）
                if ($tt === Type::I_INT && $vt === Type::I_INT) {
                    $guards = $this->intDivGuards($tt, $e->op, $e->value, $lv, '__d');
                    if ($guards !== null) {
                        $opch = $e->op === TokenKind::SlashEq ? '/' : '%';
                        return '({ int32_t __d = (' . $value . '); ' . $this->emitDivChecks($guards)
                            . $lv . ' ' . $opch . '= __d; })';
                    }
                }
                return $lv . ' ' . $this->opText($e->op) . ' ' . $value;
            default:
                // 整型复合赋值：溢出 panic（规范 16 章：不做隐式收窄、不静默回绕）
                $lim = $this->intLimits($tt);
                if ($lim !== null && in_array($e->op, [TokenKind::PlusEq, TokenKind::MinusEq, TokenKind::StarEq], true)) {
                    $decl = $lim['signed'] ? 'int64_t' : 'uint64_t';
                    return '({ ' . $lim['ct'] . '* __ap = &(' . $lv . '); ' . $decl . ' __r; '
                        . $this->checkedIntOpStmt('__r', $tt, '(*__ap)', $this->compoundOpChar($e->op), $value) . ' '
                        . '*__ap = (' . $lim['ct'] . ')__r; *__ap; })';
                }
                return $lv . ' ' . $this->opText($e->op) . ' ' . $value;
        }
    }

    /** 下标写入调用文本（带越界检查）。 */
    private function setElemCall(IndexExpr $target, string $value, ?Expr $valueExpr = null): string
    {
        $base = $this->genExpr($target->base);
        $idx = $this->genExpr($target->index);
        $elem = $this->table->arrayElemOf($target->base->type);
        if ($this->table->isNullable($elem)) {
            $value = $this->nullableWrap($value, $elem, $valueExpr);
        }
        if ($elem === Type::I_INT) {
            return 'tphp_arr_set_int(' . $base . ', ' . $idx . ', ' . $value . ')';
        }
        if ($elem === Type::I_F64) {
            return 'tphp_arr_set_double(' . $base . ', ' . $idx . ', ' . $value . ')';
        }
        if ($elem === Type::I_FLOAT) {
            return 'tphp_arr_set_float(' . $base . ', ' . $idx . ', ' . $value . ')';
        }
        if ($elem === Type::I_BOOL) {
            return 'tphp_arr_set_bool(' . $base . ', ' . $idx . ', ' . $value . ')';
        }
        if ($elem === Type::I_STRING) {
            return 'tphp_arr_set_str(' . $base . ', ' . $idx . ', ' . $value . ')';
        }
        if ($this->table->isArray($elem)) {
            return 'tphp_arr_set_arr(' . $base . ', ' . $idx . ', ' . $value . ')';
        }
        if ($this->table->isClass($elem) && !$this->table->classByCode($elem)?->isStruct) {
            return 'tphp_arr_set_obj(' . $base . ', ' . $idx . ', ' . $value . ')';
        }
        // 带堆字段的 struct 元素：新值字段级 incref（借用语义，数组持自己的引用）
        // + 释放被覆盖槽位的旧引用 + 裸写。先 incref 后 release：自赋值（$a[i] = $a[i]）安全
        $setHooks = $this->arrayElemRcHooks($elem);
        if ($setHooks !== null) {
            $setCt = $this->elemCType($elem);
            return '({ ' . $setCt . ' __wv = (' . $value . '); ' . $setHooks['ref'] . '(&__wv); '
                . 'tphp_arr_write_check(' . $base . '); tphp_arr_release_slot(' . $base . ', ' . $idx . '); '
                . 'tphp_arr_set_raw(' . $base . ', ' . $idx . ', &__wv); })';
        }
        // 其他标量元素：取地址写入
        $ctype = $this->elemCType($elem);
        return '({ ' . $ctype . ' __wv = (' . $value . '); tphp_arr_set_raw(' . $base . ', ' . $idx . ', &__wv); })';
    }

    /** 数组元素的复合赋值：get/set 对（保留越界检查）；整型溢出 panic（规范 16 章）。 */
    private function genCompoundIndexAssign(AssignExpr $e, string $value): string
    {
        /** @var IndexExpr $target 调用方保证：下标非空的数组元素（Checker 拒绝 $a[] 复合赋值） */
        $target = $e->target;
        $base = $this->genExpr($target->base);
        $idx = $this->genExpr($target->index);
        $elem = $this->table->arrayElemOf($target->base->type);
        $op = $e->op;
        // 复合运算符 → 算术运算符（opText 给出的是 "/=" 这类赋值符文本，不能当二元运算符用）
        $opch = match ($op) {
            TokenKind::SlashEq => '/',
            TokenKind::PercentEq => '%',
            default => $this->compoundOpChar($op), // + - *
        };
        $arithOp = $opch;

        if ($elem === Type::I_INT) {
            $get = 'tphp_arr_get_int(' . $base . ', ' . $idx . ')';
            if (($op === TokenKind::SlashEq || $op === TokenKind::PercentEq)) {
                // 复合除/取模零检查 + MIN/-1 溢出（#21）（下标元素；get 落临时避免二次求值）
                $guards = $this->intDivGuards($elem, $op, $e->value, '__n', '__d');
                if ($guards !== null) {
                    $next = '({ int32_t __n = ' . $get . '; int32_t __d = (' . $value . '); '
                        . $this->emitDivChecks($guards) . '__n ' . $opch . ' __d; })';
                } else {
                    $next = '((' . $get . ') ' . $opch . ' (' . $value . '))';
                }
            } elseif (in_array($op, [TokenKind::PlusEq, TokenKind::MinusEq, TokenKind::StarEq], true)) {
                $next = '({ int64_t __r = (int64_t)(' . $get . ') ' . $arithOp . ' (int64_t)(' . $value . '); '
                    . 'if (__r < INT32_MIN || __r > INT32_MAX) { tphp_panic("integer overflow: value out of i32 range"); } '
                    . '(int32_t)__r; })';
            } else {
                $next = '(' . $get . ' ' . $opch . ' (' . $value . '))';
            }
            return 'tphp_arr_set_int(' . $base . ', ' . $idx . ', ' . $next . ')';
        }

        if ($elem === Type::I_F64 || $elem === Type::I_FLOAT) {
            $fn = $elem === Type::I_F64 ? ['tphp_arr_get_double', 'tphp_arr_set_double'] : ['tphp_arr_get_float', 'tphp_arr_set_float'];
            $get = $fn[0] . '(' . $base . ', ' . $idx . ')';
            $next = '((' . $get . ') ' . $opch . ' (' . $value . '))';
            return $fn[1] . '(' . $base . ', ' . $idx . ', ' . $next . ')';
        }

        $lim = $this->intLimits($elem);
        if ($lim !== null && in_array($op, [TokenKind::PlusEq, TokenKind::MinusEq, TokenKind::StarEq], true)) {
            // 其余整型元素（raw 存储）：拓宽计算 + 范围检查
            $decl = $lim['signed'] ? 'int64_t' : 'uint64_t';
            $getR = '({ ' . $lim['ct'] . ' __v; tphp_arr_get_raw(' . $base . ', ' . $idx . ', &__v); __v; })';
            return '({ ' . $decl . ' __r; '
                . $this->checkedIntOpStmt('__r', $elem, $getR, $arithOp, $value) . ' '
                . $lim['ct'] . ' __nv = (' . $lim['ct'] . ')__r; '
                . 'tphp_arr_set_raw(' . $base . ', ' . $idx . ', &__nv); __nv; })';
        }

        // 其余标量元素：raw 读取 + 写回
        $ctype = $this->elemCType($elem);
        $get = '({ ' . $ctype . ' __v; tphp_arr_get_raw(' . $base . ', ' . $idx . ', &__v); __v; })';
        $next = '((' . $get . ') ' . $opch . ' (' . $value . '))';
        return '({ ' . $ctype . ' __nv = ' . $next . '; tphp_arr_set_raw(' . $base . ', ' . $idx . ', &__nv); })';
    }

    // ------------------------------------------------------------------ 调用

    private function genCall(CallExpr $e): string
    {
        // spawn/spawnInt/spawnStr 直传闭包字面量 = 任务专属 env（Threads.md
        // 使用须知）：不入全局链，trampoline 收尾释放——高频短命任务不累积。
        // 裸名调用解析为 CallExpr（Parser:623 resolveFunctionName 取 FQ 名），故
        // 置标必须在此（genInvoke 只覆盖 $f(...) 变量调用形态，到不了 spawn）。
        // readonly $args 不可间接修改，先读入局部再对闭包对象打标。
        if (in_array($e->name, ['Threads\spawn', 'Threads\spawnInt', 'Threads\spawnStr'], true)
            && isset($e->args[0]) && $e->args[0] instanceof ClosureExpr
        ) {
            $task = $e->args[0];
            $task->taskEnv = true;
        }
        // panic(msg)（规范 15 章）：断言——任何上下文都硬终止，**不走 error 的
        // 软 raise 路径**（!T 函数体内 error 可被 or 捕获，panic 永不）
        if ($e->never && $e->name === 'panic') {
            $pmsg = $this->genExpr($e->args[0]);
            return '({ String __pm = ' . $pmsg . '; tphp_panic_str(__pm); })';
        }
        // error(msg)（规范 15 章）：!T 函数体内 = 软 raise（err_set + 返回零值，可被
        // 调用点 or{} 捕获或就地 panic）；其余上下文 = 硬 panic 终止程序。
        if ($e->never) {
            if ($this->curFnMayPanic) {
                // 软 raise：err_set 持有自己的引用——新鲜消息入临时、语句尾放掉临时（否则堆串 rc2 泄漏）
                $msg = $this->isFreshProducer($e->args[0]) && $this->isHeapType($e->args[0]->type)
                    ? $this->rcHoist($e->args[0])
                    : $this->genExpr($e->args[0]);
                return '({ tphp_err_set(' . $msg . '); ' . $this->propagateReturn() . ' })';
            }
            $msg = $this->genExpr($e->args[0]);
            return '({ String __em = ' . $msg . '; tphp_panic_str(__em); })';
        }
        if ($e->isCtorCall) {
            // Point(...) ≡ new Point(...)（规范 17 章）
            return $this->genConstruction($this->table->classes[$e->class], $e->args);
        }
        if ($e->name === 'println' || $e->name === 'print') {
            // 规范 04 章：print 打印值；println 追加换行
            $arg = $this->isFreshProducer($e->args[0]) && $this->isHeapType($e->args[0]->type)
                ? $this->rcHoist($e->args[0])
                : $this->genExpr($e->args[0]);
            $echo = $this->echoStmt($arg, $e->args[0]->type);
            return $e->name === 'println'
                ? '({ ' . $echo . "; putchar('\\n'); })"
                : '({ ' . $echo . '; })';
        }
        if ($e->name === 'printf') {
            return $this->genPrintf($e);
        }
        if (in_array($e->name, ['strval', 'intval', 'floatval', 'boolval'], true)) {
            $x = $this->genExpr($e->args[0]);
            $tt = match ($e->name) {
                'strval' => Type::I_STRING,
                'intval' => Type::I_INT,
                'floatval' => Type::I_F64,
                default => Type::I_BOOL,
            };
            return $this->castValue($x, $e->args[0]->type, $tt);
        }
        if ($e->name === 'cStr') {
            // string → char* 借用（规范 18 章 §5）：字面量直出 .rodata；lvalue 取址
            $a = $e->args[0];
            if ($a instanceof \Tphp\Ast\expr\StrLit) {
                return '((const char *)' . $this->cLiteral($a->value) . ')';
            }
            if ($a instanceof VarExpr || $a instanceof PropFetch) {
                return 'tphp_str_cref(&(' . $this->genExpr($a) . '))';
            }
            // IndexExpr 等产生式是 rvalue（如 tphp_arr_get_str 返回值）——&rvalue 是
            // 非法 lvalue（gcc: "lvalue required as unary '&' operand"，tcc 宽松放过）。
            // hoist 到裸临时：按值浅拷贝无 RC 登记（数据由源容器持有），借用期内
            // 调用栈消费合法（18 章 §6 局部中转）；不入 rcStmtReleases——未 incref 不可 unref。
            $tmp = $this->tmp('cs');
            $this->w('String ' . $tmp . ' = ' . $this->genExpr($a) . ';');
            return 'tphp_str_cref(&' . $tmp . ')';
        }
        if ($e->name === 'strFromC') {
            if (count($e->args) === 2) {
                // 显式长度形式：二进制安全（保留嵌入 NUL，规范 18 章 §5）
                return 'tphp_str_from_c_len(' . $this->genExpr($e->args[0]) . ', (int32_t)('
                    . $this->genExpr($e->args[1]) . '))';
            }
            return 'tphp_str_from_c(' . $this->genExpr($e->args[0]) . ')';
        }
        if ($e->name === 'cAlloc') {
            // C 侧堆分配（规范 18 章 §5）：零初始化，进 mem-stats 泄漏统计
            return 'tphp_c_alloc((int64_t)(' . $this->genExpr($e->args[0]) . '))';
        }
        if ($e->name === 'cFree') {
            return 'tphp_c_free(' . $this->genExpr($e->args[0]) . ')';
        }

        $fn = $this->table->fns[$e->name] ?? null;
        if ($fn !== null && $fn->isExtern) {
            // extern C 调用（规范 18 章）：C 符号 = 去 C_ 前缀，原型由 #include 头文件提供；
            // 形参类型照传（cfun 形参的闭包实参需按签名发零 env 转发 thunk）
            $externTypes = array_map(fn ($p) => $p->type, $fn->params);
            $args = $this->genArgs($e->args, $externTypes);
            if ($e->autoCtxArg) {
                // cfun+ctx 自动配对（spec 18 §3 方向 A'）：末位 voidptr ctx 实参被省略——
                // 带捕获闭包 → 装箱 {fn,env} 作 ctx（fwd_ctx 回调时解箱转调）；零捕获 → NULL
                $lastCl = $e->args[count($e->args) - 1];
                $args .= ', ' . ($lastCl instanceof \Tphp\Ast\expr\ClosureExpr
                    ? $this->genCfunCtxArg($lastCl)
                    : '(void *)0'); // Checker 已保证为闭包；兜底空 ctx
            }
            return $fn->cName . '(' . $args . ')';
        }
        $paramTypes = $fn !== null && !$fn->isBuiltin
            ? array_map(fn ($p) => $p->type, $fn->params)
            : null;
        $args = $this->genArgs($this->padDefaultArgs($e->args, $fn), $paramTypes, $this->variadicOf($fn), $this->byRefOf($fn));
        $call = $this->fnName($e->name) . '(' . $args . ')';
        // 非 !T 调用不可能失败：零开销直调（规范 15 章失败只出现在签名上）
        if ($fn === null || !$fn->mayPanic) {
            return $call;
        }
        return $this->wrapFailable($call, $e->type);
    }

    /**
     * @param list<Expr> $args @param list<int>|null $paramTypes 形参类型（接口形参需要 itab 包装）
     * @param array{index: int, elem: int}|null $variadic 可变参数（规范 04 章）：index 起的尾参收集进 T[] 数组
     */
    private function genArgs(array $args, ?array $paramTypes = null, ?array $variadic = null, ?array $byRef = null): string
    {
        $texts = [];
        $vi = $variadic['index'] ?? -1;
        $n = count($args);
        foreach ($args as $i => $arg) {
            if ($vi >= 0 && $i >= $vi) {
                break; // 尾参统一收集为数组
            }
            // 引用实参（规范 16 章）：取可写存储地址，不做 hoist / 包装
            if ($byRef !== null && ($byRef[$i] ?? false)) {
                $texts[] = $this->refArgText($arg);
                continue;
            }
            // cfun 形参 + 闭包实参（规范 18 章 §3）：零捕获闭包 → 零 env 转发 thunk 取址；
            // 捕获闭包 → ctx 转发 thunk（cfunType 供生成 cfun 签名形参，末位 ctx 解箱）
            if ($paramTypes !== null && isset($paramTypes[$i])
                && $this->table->isCfunType($paramTypes[$i])
                && $arg instanceof \Tphp\Ast\expr\ClosureExpr) {
                $texts[] = $this->genClosureExpr($arg, cfunArg: true, cfunType: $paramTypes[$i]);
                continue;
            }
            // 新鲜堆值实参：先入临时（形参由被调方持有，语句尾释放临时）；
            // 数组字面量实参（含空 []）一律 hoist——其 genExpr 产物是自持语句表达式，
            // 裸内嵌无人释放（实测每实参泄漏一个 slot）；
            // 带堆字段的 struct 字面量经 isFreshProducer 同入 hoist（实参按值复制、
            // 被调方已 incref 字段，调用方这侧副本须在语句尾 unref 字段，否则字段 move 语义下泄漏）
            $argHoist = $arg instanceof \Tphp\Ast\expr\ArrayLit
                || ($this->isFreshProducer($arg) && $this->isHeapType($arg->type));
            // 可空形参的 hoist 临时按实参自身类型落（非空值），可空包装交给下方 nullableWrap
            // ——否则临时被声明成 tag 结构、用非空字面量初始化（?S 收 S{} / ?string 收拼接串）
            $override = $paramTypes[$i] ?? null;
            if ($override !== null && $this->table->isNullable($override)) {
                $override = null;
            }
            $text = $argHoist
                ? $this->rcHoist($arg, $override)
                : $this->genExpr($arg);
            if ($paramTypes !== null && isset($paramTypes[$i]) && $this->needsIfaceWrap($arg, $paramTypes[$i])) {
                $text = $this->genIfaceWrap($arg, $text, $paramTypes[$i]);
                // 装箱值是新鲜堆值：入临时、语句尾释放（调用方副本不再滞留）
                $iw = $this->tmp('iw');
                $this->w('TphpIface ' . $iw . ' = ' . $text . ';');
                $this->rcStmtReleases[] = [$iw, $paramTypes[$i]];
                $text = $iw;
            }
            if ($paramTypes !== null && isset($paramTypes[$i]) && $this->table->isNullable($paramTypes[$i])) {
                $text = $this->nullableWrap($text, $paramTypes[$i], $arg);
            }
            $texts[] = $text;
        }
        if ($vi >= 0) {
            $elem = $variadic['elem'];
            $flags = $this->table->arrayElemFlags($this->table->arrayOf($elem));
            $arrT = $this->tmp('va');
            // 收集数组作为独立语句注入（同 rcHoist 语义）：调用消费它，语句尾释放本份
            $this->w('Array* ' . $arrT . ' = tphp_arr_new((int32_t)sizeof(' . $this->elemCType($elem) . '), '
                . ($n - $vi) . ', ' . $flags . ');');
            $hookLines = $this->arrayElemHookStmts($arrT, $elem);
            if ($hookLines !== '') {
                foreach (explode("\n", rtrim($hookLines)) as $hl) {
                    $this->w($hl);
                }
            }
            for ($j = $vi; $j < $n; $j++) {
                $arg = $args[$j];
                $text = $this->isFreshProducer($arg) && $this->isHeapType($arg->type)
                    ? $this->rcHoist($arg)
                    : $this->genExpr($arg);
                $this->w($this->pushCall($arrT, $elem, $text, $arg) . ';');
            }
            $this->rcStmtReleases[] = [$arrT, $this->table->arrayOf($elem)];
            $texts[] = $arrT;
        }
        return implode(', ', $texts);
    }

    /** 可变参数信息（index = 形参位次，elem = 元素类型码）；无则 null。 */
    private function variadicOf(?FnSymbol $fn): ?array
    {
        if ($fn === null || $fn->isBuiltin) {
            return null;
        }
        foreach ($fn->params as $i => $p) {
            if ($p->isVariadic) {
                return ['index' => $i, 'elem' => $p->variadicElem];
            }
        }
        return null;
    }

    /** 引用形参位标记数组（genArgs 第4参）；无函数则 null。 */
    private function byRefOf(?FnSymbol $fn): ?array
    {
        if ($fn === null || $fn->isBuiltin) {
            return null;
        }
        return array_map(fn ($p) => (bool) $p->byRef, $fn->params);
    }

    /**
     * 引用实参取址（规范 16 章：实参必须是可写存储位置）。
     * 数组元素逐层做冻结检查——常量数组经引用别名修改在调用处即 panic（规范 07 章）。
     */
    private function refArgText(Expr $arg): string
    {
        if ($arg instanceof IndexExpr) {
            for ($c = $arg; $c instanceof IndexExpr; $c = $c->base) {
                $this->w('tphp_arr_write_check(' . $this->genExpr($c->base) . ');');
            }
            $base = $this->genExpr($arg->base);
            $idx = $this->genExpr($arg->index);
            $ptrT = $this->elemCType($this->table->arrayElemOf($arg->base->type));
            return '(' . $ptrT . '*)tphp_arr_elem_ptr(' . $base . ', ' . $idx . ')';
        }
        return '&' . $this->genLValue($arg);
    }

    /**
     * 调用点补齐缺省实参（参数默认值为标量/null 字面量，Checker 已校验实参个数合法）。
     * 默认值在调用方展开为普通实参（C 无默认参数机制）。
     */
    private function padDefaultArgs(array $args, ?FnSymbol $fn): array
    {
        if ($fn === null || $fn->isBuiltin) {
            return $args;
        }
        $n = count($args);
        foreach ($fn->params as $i => $p) {
            if ($p->isVariadic) {
                break;
            }
            if ($i >= $n && $p->hasDefault && $p->default !== null) {
                $args[] = $p->default;
            }
        }
        return $args;
    }

    private function genNew(NewExpr $e): string
    {
        $class = $this->table->classes[$e->class] ?? null;
        if ($class?->isStruct) {
            return $this->genConstruction($class, $e->args);
        }
        $ctor = $class?->findMethod('__construct');
        $call = Names::newHelper($e->class) . '('
            . $this->genArgs($this->padDefaultArgs($e->args, $ctor), $ctor !== null ? array_map(fn ($p) => $p->type, $ctor->params) : null, $this->variadicOf($ctor), $this->byRefOf($ctor)) . ')';
        if ($ctor !== null && $ctor->mayPanic) {
            return $this->wrapFailable($call, $e->type);
        }
        return $call;
    }

    /** struct 构造（规范 17 章）：零值初始化 + 用户构造器，值出栈；类的裸调用 Box(...) ≡ new Box(...)。 */
    private function genConstruction(ClassSymbol $class, array $args): string
    {
        if (!$class->isStruct) {
            // 规范 17 章的「Point(...) ≡ new Point(...)」仅限 struct 值语义；
            // 类的裸调用走堆构造（与 new 一致），否则会生成非法 C
            return $this->genNew(new NewExpr($class->name, $args));
        }
        $struct = Names::classStruct($class->name);
        $ctor = $class->findMethod('__construct');
        $args = $this->padDefaultArgs($args, $ctor);
        $paramTypes = $ctor !== null ? array_map(fn ($p) => $p->type, $ctor->params) : null;
        $argsText = $this->genArgs($args, $paramTypes, $this->variadicOf($ctor), $this->byRefOf($ctor));
        $ctorCall = $ctor !== null
            ? Names::method($class->name, '__construct') . '(&__s' . ($argsText !== '' ? ', ' . $argsText : '') . '); '
            : '';
        return '({ ' . $struct . ' __s = ' . $this->zeroValue($class->code) . '; ' . $ctorCall . '__s; })';
    }

    /** struct 字面量（规范 17 章）：C99 指定初始化器；未给出的字段取字段默认值，无默认值取零值。 */
    private function genStructLit(StructLit $e): string
    {
        $cls = $this->table->classByCode($e->type);
        $declared = [];
        foreach ($cls->props as $p) {
            if (!$p->isStatic) {
                $declared[] = $p;
            }
        }
        $map = [];
        foreach ($e->fields as $i => $f) {
            $prop = $f['name'] !== null ? $cls->findProp($f['name']) : $declared[$i];
            $map[$prop->name] = $f['value'];
        }
        $parts = [];
        foreach ($cls->props as $p) {
            if ($p->isStatic) {
                continue;
            }
            if (isset($map[$p->name])) {
                $arg = $map[$p->name];
                $moved = $this->isFreshProducer($arg) && $this->isHeapType($arg->type);
                $text = $moved
                    ? $this->rcHoist($arg, null, false)
                    : $this->genExpr($arg);
                if ($this->table->isNullable($p->type)) {
                    $text = $this->nullableWrap($text, $p->type, $arg);
                }
                // 借用源位拷贝进 struct = 新增持有者，与 rcAssignText 同规则补
                // incref（fresh 源已 move 不再 ref）。缺失 → 语句尾放掉源后字段
                // 悬垂 → 调用方 unref 字段 = 二次 free（Os\execute ProcessResult
                // 实证：页堆下 AV 于 tphp_str_unref、普通堆下退出期 heap corruption）
                if (!$moved && $this->isHeapType($p->type)) {
                    $text = '(' . $this->rcRefText($text, $p->type) . ', ' . $text . ')';
                }
                $parts[] = '.' . Names::localVar($p->name) . ' = ' . $text;
            } else {
                $z = $this->structFieldInit($p);
                $parts[] = '.' . Names::localVar($p->name) . ' = ' . ($z ?? '0');
            }
        }
        return '((' . $this->cType($e->type) . '){ ' . implode(', ', $parts) . ' })';
    }

    // ------------------------------------------------------------------ 成员访问

    /** 属性访问：类属性（C 指针无字段布局，Checker 已拒绝）。 */
    private function genPropFetch(PropFetch $e): string
    {
        // 接收者是新鲜堆值产生式（如 `(new User())->name`）：hoist 入临时，语句尾释放
        //（与 genMethodCall 同规则；缺失会导致临时对象泄漏，R30）
        $objText = $this->isFreshProducer($e->obj) && $this->isHeapType($e->obj->type)
            ? $this->rcHoist($e->obj)
            : $this->genExpr($e->obj);
        $ot = $e->obj->type;
        if ($this->table->isClass($ot) && $this->table->classByCode($ot)?->isStruct
            && !($e->obj instanceof ThisExpr)) {
            // struct 值接收者：字段用点访问（$this 在方法内是指针 self，仍用箭头）
            return $objText . '.' . Names::localVar($e->name);
        }

        $this->emitNullCheck($e->obj, $objText);
        return $objText . '->' . Names::localVar($e->name);
    }

    /**
     * 可空链成员访问 $obj?->field / $obj?->method()（规范 14 章）：
     * 接收者求值一次（临时持有引用），null → 整链短路为零值；非 null → 解包后走普通访问路径。
     * 结果 = ?T（合成非空接收者的内部节点，复用既有生成路径）。
     */
    private function genNullSafeMember(PropFetch|MethodCall $e): string
    {
        $recv = $e->obj;
        // 接收者文本先求值：新鲜堆值入临时（rcHoist，语句尾释放），借用读直出
        $recvText = $this->isFreshProducer($recv) && $this->isHeapType($recv->type)
            ? $this->rcHoist($recv)
            : $this->genExpr($recv);

        // weak<T> 接收者：不能先 weak_live 判活再裸解引用（并发下判活与使用之间存在 TOCTOU）；
        // 统一先 upgrade() 拿一份临时强引用，整个 ?-> 内部访问持强引用，正常/跳转出口统一释放
        $isWeakRecv = $this->table->isWeak($recv->type);
        $elemT = $isWeakRecv
            ? $this->table->weakElemOf($recv->type)
            : $this->table->nullableElemOf($recv->type);
        // 可空 struct（内联 tag，规范 17 章）：接收者读 .v，判空走 .ok
        $isOptStruct = !$isWeakRecv
            && $this->table->isNullable($recv->type)
            && $this->table->isClass($elemT)
            && ($this->table->classByCode($elemT)->isStruct ?? false);
        $o = $this->tmp('o');

        // 合成「非空接收者」的内部访问节点（Gen 消费 Checker 回填的 nullSafeInnerType）
        $fake = new VarExpr($isOptStruct ? $o . '.v' : $o);
        $fake->type = $elemT;
        $fake->pos = $e->pos;
        $fake->trustedNonNull = true; // 外层已判空，跳过内层冗余空检查
        $inner = $e instanceof PropFetch
            ? new PropFetch($fake, $e->name)
            : new MethodCall($fake, $e->name, $e->args);
        $inner->pos = $e->pos;
        $inner->type = $e->nullSafeInnerType;
        if ($isWeakRecv) {
            // 临时强引用登记进独立 RC 作用域：$inner 内嵌 or 块的 return/break/continue/goto
            // 以及软 raise 的 propagateReturn 都会把本临时纳入其内联清理文本
            $this->rcScopeBegin('weak-access');
            $this->rcDeclareLocal($o, $elemT);
        }
        $innerText = $this->genExpr($inner);
        $weakCleanup = '';
        if ($isWeakRecv) {
            $weakScope = array_pop($this->rcScopes);
            $weakCleanup = $this->rcCleanupScopeText($weakScope);
        }

        $resultT = $e->type;
        // 接口接收者：null = TphpIface.obj 为 NULL（胖指针值结构，不能与 NULL 整体比较）
        // weak 接收者：$o 已是 upgrade 后的强引用指针或 NULL，直接判 NULL
        $isNull = $this->table->isInterface($elemT)
            ? $o . '.obj == NULL'
            : ($isOptStruct ? '!(' . $o . ').ok' : $o . ' == NULL');
        $oDecl = $isWeakRecv
            ? $this->cType($elemT) . ' ' . $o . ' = (' . $this->cType($elemT) . ')tphp_weak_upgrade(' . $recvText . ');'
            : $this->cType($recv->type) . ' ' . $o . ' = ' . $recvText . ';';
        $lines = ['({', $this->indentText() . '    ' . $oDecl];

        if ($resultT === Type::NONE) {
            // void 方法：?-> 只做「非空才调用」的短路，无值
            $lines[] = $this->indentText() . '    if (' . $isNull . ') { }';
            $lines[] = $this->indentText() . '    else { ' . $innerText . '; }';
            if ($weakCleanup !== '') {
                $lines[] = $this->indentText() . '    ' . $weakCleanup;
                $lines[] = $this->indentText() . '    (void)0;';
            }
        } else {
            // 内部值 → 结果 ?T：值型非空成员回绕 {true, v}；引用型同指针透传
            // 注意：if/else 不能作语句表达式末项（GNU C 中其值为 void，赋给 ?T 非法），
            // 两分支写入临时 __v、末尾以 __v; 作值表达式（与 or{} 生成形态一致）
            $needWrap = !$this->isRefLike($inner->type) && !$this->table->isNullable($inner->type);
            // PropFetch 的堆字段是对象的借用：结果按自有语义交给消费方，先 incref
            // （tphp_object_ref/tphp_arr_ref 均 NULL 安全，可空字段直用）
            $refPart = '';
            if ($e instanceof PropFetch && $this->isHeapType($inner->type)) {
                $rt = $this->table->isNullable($inner->type) ? $this->table->nullableElemOf($inner->type) : $inner->type;
                $refPart = $this->rcRefText($innerText, $rt);
            }
            $v = $this->tmp('v');
            $lines[] = $this->indentText() . '    ' . $this->cType($resultT) . ' ' . $v . ';';
            $lines[] = $this->indentText() . '    if (' . $isNull . ') { ' . $v . ' = ' . $this->zeroValue($resultT) . '; }';
            $lines[] = $this->indentText() . '    else {';
            if ($needWrap) {
                $ct = $this->cType($inner->type);
                // refPart 是 void 调用：以逗号序列表达式衔接（值取末项），不能带分号混入表达式位
                $fieldText = ($refPart !== '' ? '(' . $refPart . ', ' . $innerText . ')' : $innerText);
                $lines[] = $this->indentText() . '        ' . $v . ' = ({ ' . $ct . ' __m = ' . $fieldText . '; ('
                    . $this->cType($resultT) . '){true, __m}; });';
            } elseif ($refPart !== '') {
                $lines[] = $this->indentText() . '        ' . $refPart . ';';
                $lines[] = $this->indentText() . '        ' . $v . ' = ' . $innerText . ';';
            } else {
                $lines[] = $this->indentText() . '        ' . $v . ' = ' . $innerText . ';';
            }
            $lines[] = $this->indentText() . '    }';
            if ($weakCleanup !== '') {
                $lines[] = $this->indentText() . '    ' . $weakCleanup;
            }
            $lines[] = $this->indentText() . '    ' . $v . ';';
        }
        $lines[] = $this->indentText() . '})';
        return implode("\n", $lines);
    }

    /** 基础表达式是简单变量/this 时，提前生成空指针检查行。 */
    private function emitNullCheck(Expr $base, string $baseText): void
    {
        if ($base instanceof VarExpr && $base->trustedNonNull) {
            return; // 合成变量（?-> 内部接收者等）：外层已保证非空
        }
        if ($this->table->isClass($base->type) && $this->table->classByCode($base->type)?->isStruct) {
            return; // struct 值不可能为 null
        }
        if ($base instanceof VarExpr || $base instanceof ThisExpr
            || $base instanceof PropFetch || $base instanceof MethodCall) {
            // or 上下文：链中间调用失败会使接收者为零值（NULL），此时不应 panic，
            // 而应让整个表达式短路、交由外层 or 块处理
            $cond = $this->inOrContext
                ? '!tphp_err_has() && !(' . $baseText . ')'
                : '!(' . $baseText . ')';
            $this->w('if (' . $cond . ') ' . $this->panicCall('member access on null object') . ';');
        }
    }

    private function genMethodCall(MethodCall $e): string
    {
        // ThreadPool::submit(字面量闭包) = 任务专属 env（Threads.md 使用须知
        // 同款，P3 接入方法调用形态——genInvoke 的 spawn* 置标只覆盖自由函数名）：
        // 池 worker 收尾 tphp_env_on_task_exit 回收，高频短命任务不累积到进程退出。
        // 判定收窄到 Threads\ThreadPool：用户同名类同名方法传字面量 → 不置标走
        // 全局链（atexit 回收，仅晚不漏）；变量实参（$f 共享）不置标同理。
        if ($e->name === 'submit'
            && isset($e->args[0]) && $e->args[0] instanceof ClosureExpr
            && $this->table->isClass($e->obj->type)
            && $this->table->classByCode($e->obj->type)?->name === 'Threads\ThreadPool'
        ) {
            $task = $e->args[0]; // readonly $args 不可间接修改：读入局部再打标
            $task->taskEnv = true;
        }
        // 接收者是新鲜堆值产生式（如链式 $c->a()->b() 的中间结果）：hoist 入临时，语句尾释放
        $objText = $this->isFreshProducer($e->obj) && $this->isHeapType($e->obj->type)
            ? $this->rcHoist($e->obj)
            : $this->genExpr($e->obj);
        $ot = $e->obj->type;

        // weak<T> 接收者唯一方法：upgrade()（判活取强引用，返回 ?T 同指针表示）
        if ($this->table->isWeak($ot)) {
            return 'tphp_weak_upgrade(' . $objText . ')';
        }

        // 内置方法（规范 08 数组 / 06 字符串章）
        if ($ot === Type::I_STRING) {
            return $this->genStringMethod($e, $objText);
        }
        if ($this->table->isArray($ot)) {
            return $this->genArrayMethod($e, $objText);
        }

        // 接口接收者：itab 分发
        if ($this->table->isInterface($ot)) {
            $iface = $this->table->interfaceByCode($ot);
            $sig = $iface->findMethod($e->name);
            $args = $this->genArgsSuffix($e->args, $sig !== null ? array_map(fn ($p) => $p->type, $sig->params) : null, $this->variadicOf($sig), $this->byRefOf($sig));
            if ($e->obj instanceof VarExpr || $e->obj instanceof ThisExpr) {
                // 合成接收者（?-> 内部节点）：外层已判空，跳过冗余 null 检查
                if (!($e->obj instanceof VarExpr && $e->obj->trustedNonNull)) {
                    $this->w('if (!(' . $objText . '.obj)) ' . $this->panicCall('method call on null interface') . ';');
                }
                $call = '((const ' . Names::itabType($iface->name) . ' *)(' . $objText . '.itab))->'
                    . $e->name . '((' . $objText . '.obj)' . $args . ')';
            } else {
                $call = '({ TphpIface __iv = ' . $objText . '; if (!__iv.obj) '
                    . $this->panicCall('method call on null interface') . '; ((const '
                    . Names::itabType($iface->name) . ' *)__iv.itab)->' . $e->name . '(__iv.obj' . $args . '); })';
            }
            if ($sig === null || !$sig->mayPanic) {
                return $call;
            }
            return $this->wrapFailable($call, $e->type);
        }

        $this->emitNullCheck($e->obj, $objText);

        $recv = $this->table->classByCode($e->obj->type);
        $fn = $recv->findMethod($e->name);
        if ($fn === null) {
            // 编译器生成成员：dump / clone（Checker 已校验，见 checkObjectBuiltinMethod）
            return $this->genObjectBuiltinMethod($e, $objText, $recv);
        }
        $owner = $fn->ownerClass;
        // struct 值接收者：静态派发，self 传指针（不做向上转型——struct 无继承）
        if ($recv->isStruct && !($e->obj instanceof VarExpr)
            && !($e->obj instanceof ThisExpr) && !($e->obj instanceof PropFetch)) {
            // 非左值接收者（下标元素/调用返回值）先入临时，保证可取地址
            $objText = $this->rcHoist($e->obj);
        }
        $selfArg = $recv->isStruct
            // 方法体内 $this 已是指针（含闭包捕获的 env->self），不取址
            ? ($e->obj instanceof ThisExpr ? $objText : '&(' . $objText . ')')
            : $this->castedSelf($objText, $recv, $owner);
        $args = $selfArg . $this->genArgsSuffix($this->padDefaultArgs($e->args, $fn),
            array_map(fn ($p) => $p->type, $fn->params), $this->variadicOf($fn), $this->byRefOf($fn));

        if ($this->isLeaf($recv)) {
            // 无子类：直接调用
            $call = Names::method($owner->name, $e->name) . '(' . $args . ')';
            if (!$fn->mayPanic) {
                return $call;
            }
            return $this->wrapFailable($call, $e->type);
        }
        // 经 vtable 分发
        $call = 'TPHP_VT(' . $objText . ', ' . Names::vtableType($recv->name) . ')->'
            . $e->name . '(' . $args . ')';
        if (!$fn->mayPanic) {
            return $call;
        }
        return $this->wrapFailable($call, $e->type);
    }

    private function castedSelf(string $objText, ClassSymbol $recv, ClassSymbol $owner): string
    {
        if ($recv->name === $owner->name) {
            return $objText;
        }
        return '(' . $this->cType($owner->code) . ')(' . $objText . ')';
    }

    private function genArgsSuffix(array $args, ?array $paramTypes = null, ?array $variadic = null, ?array $byRef = null): string
    {
        $texts = $this->genArgs($args, $paramTypes, $variadic, $byRef);
        return $texts !== '' ? ', ' . $texts : '';
    }

    private function isLeaf(ClassSymbol $class): bool
    {
        $key = $class->name;
        if (isset($this->leafCache[$key])) {
            return $this->leafCache[$key];
        }
        foreach ($this->table->classes as $c) {
            if ($c !== $class && $c->isSubclassOf($class)) {
                return $this->leafCache[$key] = false;
            }
        }
        return $this->leafCache[$key] = true;
    }

    /** self::/parent::/static::/类名 → 具体类。 */
    private function resolveClass(string $name): ?ClassSymbol
    {
        if ($name === 'self') {
            return $this->curClassSym;
        }
        if ($name === 'static') {
            return $this->curClassSym;
        }
        if ($name === 'parent') {
            return $this->curClassSym?->parent;
        }
        return $this->table->classes[$name] ?? null;
    }

    private function genStaticPropName(StaticProp $e): string
    {
        $class = $this->resolveClass($e->class);
        return Names::staticProp($class->name ?? $e->class, $e->name);
    }

    /** 类常量宏名（按声明类解析，self/parent 归属到声明处）。 */
    private function genStaticConstName(StaticConst $e): string
    {
        // 枚举 case：惰性初始化后返回单例指针（自持有，进程期存活）
        if ($e->isEnumCase) {
            $class = $this->resolveClass($e->class);
            $init = Names::method($class->name, '__enum_init');
            $ptr = 'tphp_e_' . Names::mangle($class->name) . '_' . $e->name;
            return '({ ' . $init . '(); ' . $ptr . '; })';
        }
        // static::：延迟静态绑定（规范 12 章）——按运行时类型链取运行时类的值
        if ($e->class === 'static') {
            return $this->genLsbConstName($e);
        }
        [$ownerName, $csym] = $this->staticConstOwner($this->resolveClass($e->class), $e->class, $e->name);
        return $this->constRefText($ownerName, $e->name, $csym);
    }

    /**
     * 类常量声明处：[声明类名, 常量符号]。
     * 接口名恒为接口值；类沿父链找，未声明则取继承实现的接口常量（规范 13 章）。
     *
     * @return array{string, ?ConstSymbol}
     */
    private function staticConstOwner(?ClassSymbol $recv, string $origName, string $constName): array
    {
        $iface = $this->table->ifaces[$origName] ?? null;
        if ($iface !== null) {
            return [$iface->name, $iface->findConst($constName)];
        }
        if ($recv !== null) {
            for ($c = $recv; $c !== null; $c = $c->parent) {
                if (isset($c->consts[$constName])) {
                    return [$c->name, $c->consts[$constName]];
                }
            }
            foreach ($this->classInterfaces($recv) as $ifc) {
                foreach ($ifc->extendsClosure() as $ancName => $anc) {
                    if (isset($anc->consts[$constName])) {
                        return [$ancName, $anc->consts[$constName]];
                    }
                }
            }
            return [$recv->name, null];
        }
        return [$origName, null];
    }

    /** 声明处 → C 访问文本：标量为宏，数组常量包惰性初始化。 */
    private function constRefText(string $ownerName, string $constName, ?ConstSymbol $csym): string
    {
        $ref = Names::classConstMacro($ownerName, $constName);
        if ($csym !== null && $this->table->isArray($csym->type)) {
            $ready = 'tphp_const_ready_' . Names::mangle($ownerName) . '_' . Names::mangle($constName);
            return '({ ' . $ready . '(); ' . $ref . '; })';
        }
        return $ref;
    }

    /**
     * static::CONST：运行时类 ∈ {当前类 ∪ 全部子类}；有子类覆盖（声明处不同）才生成分派器，
     * 否则与 self:: 等价直接取宏（struct/枚举不可继承 → 恒走此分支）。
     */
    private function genLsbConstName(StaticConst $e): string
    {
        $base = $this->curClassSym;
        if ($base === null) {
            return '0 /* unreachable */';
        }
        [$baseOwner, $baseCsym] = $this->staticConstOwner($base, $base->name, $e->name);
        $cases = []; // 类 id → [声明类名, 常量符号]
        foreach ($this->table->subclassesOf($base) as $d) {
            if ($d === $base) {
                continue;
            }
            $pair = $this->staticConstOwner($d, $d->name, $e->name);
            if ($pair[0] !== $baseOwner) {
                $cases[$d->code] = $pair;
            }
        }
        if ($cases === []) {
            return $this->constRefText($baseOwner, $e->name, $baseCsym);
        }
        return $this->emitLsbConstDispatcher($base, $e->name, $baseOwner, $baseCsym, $cases)
            . '(' . $this->lsbChainText() . ')';
    }

    /**
     * static::CONST 分派器：按 __lsb[0]（运行时类 id）取对应声明处的值。
     *
     * @param array<int, array{string, ?ConstSymbol}> $cases
     */
    private function emitLsbConstDispatcher(
        ClassSymbol $base,
        string $constName,
        string $baseOwner,
        ?ConstSymbol $baseCsym,
        array $cases,
    ): string {
        $name = 'tphp_lsbconst_' . Names::mangle($base->name) . '_' . Names::mangle($constName);
        if (isset($this->lsbEmitted[$name])) {
            return $name;
        }
        $this->lsbEmitted[$name] = true;
        $retC = $this->cType($baseCsym->type ?? Type::I_INT);
        $lines = [];
        foreach ($cases as $code => $pair) {
            $lines[] = '    case ' . $code . ': return ' . $this->constRefText($pair[0], $constName, $pair[1]) . ';';
        }
        $lines[] = '    default: return ' . $this->constRefText($baseOwner, $constName, $baseCsym) . ';';
        $params = 'const int32_t *__lsb';
        $this->sections['protos'] .= 'static ' . $retC . ' ' . $name . '(' . $params . ");\n";
        $this->sections['helpers'] .= 'static ' . $retC . ' ' . $name . '(' . $params . ")\n{\n    switch (__lsb[0]) {\n"
            . implode("\n", $lines) . "\n    }\n}\n\n";
        return $name;
    }

    /**
     * static:: 调用点/取值点的运行时类型链：
     * 静态方法取 __lsb 参数；实例方法取 self 对象 vt 头的链；struct 无对象头但不可继承 → 链恒为自身。
     */
    private function lsbChainText(): string
    {
        if ($this->curIsStatic) {
            return '__lsb';
        }
        $cls = $this->curClassSym;
        if ($cls !== null && $cls->isStruct) {
            return Names::typeChain($cls->name);
        }
        return '((TphpVTHead *)((TphpObjHead *)self)->vt)->chain';
    }

    private function genStaticCall(StaticCall $e): string
    {
        // Json 内建库（jsonTarget 由 Checker 标注）：无类符号，先于 resolveClass 拦截
        if ($e->jsonTarget !== null) {
            if ($e->method === 'decode') {
                return $this->wrapFailable($this->jsonDecodeCall($e), $e->type);
            }
            return $this->jsonEncodeCall($e);
        }
        $class = $this->resolveClass($e->class);
        if ($class === null) {
            return '0 /* unreachable */';
        }
        $fn = $class->findMethod($e->method);
        if ($fn === null) {
            return '0 /* unreachable */';
        }
        $owner = $fn->ownerClass;

        if ($fn->isCtor) {
            // parent::__construct(...) / self::__construct(...)
            $call = Names::method($owner->name, '__construct')
                . '((' . $this->cType($owner->code) . ')self' . $this->genArgsSuffix($this->padDefaultArgs($e->args, $fn), array_map(fn ($p) => $p->type, $fn->params), $this->variadicOf($fn), $this->byRefOf($fn)) . ')';
            if (!$fn->mayPanic) {
                return $call;
            }
            return $this->wrapFailable($call, Type::I_VOID);
        }
        $argList = $this->genArgs($this->padDefaultArgs($e->args, $fn), array_map(fn ($p) => $p->type, $fn->params), $this->variadicOf($fn), $this->byRefOf($fn));
        if ($e->class === 'static') {
            $call = $this->genLsbStaticCall($e, $class, $fn, $argList);
        } else {
            // 静态绑定：self/parent/类名的链编译期已知，static:: 在被调方法内按它解析
            $chain = $fn->usesLsb ? Names::typeChain($class->name) : null;
            $call = Names::method($owner->name, $e->method)
                . '(' . $this->appendLsbArg($argList, $chain) . ')';
        }
        if (!$fn->mayPanic) {
            return $call;
        }
        return $this->wrapFailable($call, $fn->ret);
    }

    /** 实参文本尾部追加延迟链（无实参时不补逗号）。 */
    private function appendLsbArg(string $argList, ?string $chain): string
    {
        if ($chain === null) {
            return $argList;
        }
        return $argList !== '' ? $argList . ', ' . $chain : $chain;
    }

    /**
     * static::method()：运行时类可能覆盖该方法 → 生成按类型链分派的转发器（规范 12 章）。
     * 无覆盖时与 self::method() 等价直接调用（目标用到 static:: 时仍需传链）。
     */
    private function genLsbStaticCall(StaticCall $e, ClassSymbol $base, FnSymbol $fn, string $argList): string
    {
        $chain = $this->lsbChainText();
        $cases = []; // 类 id → 覆盖实现
        foreach ($this->table->subclassesOf($base) as $d) {
            if ($d === $base) {
                continue;
            }
            $impl = $d->findMethod($e->method);
            if ($impl !== null && $impl->ownerClass !== $fn->ownerClass) {
                $cases[$d->code] = $impl;
            }
        }
        if ($cases === []) {
            return Names::method($fn->ownerClass->name, $e->method)
                . '(' . $this->appendLsbArg($argList, $fn->usesLsb ? $chain : null) . ')';
        }
        $disp = $this->emitLsbCallDispatcher($base, $e->method, $fn, $cases);
        return $disp . '(' . $this->appendLsbArg($argList, $chain) . ')';
    }

    /**
     * static::method() 分派器：按 __lsb[0]（运行时类 id）转发到最近声明处。
     *
     * @param array<int, FnSymbol> $cases
     */
    private function emitLsbCallDispatcher(ClassSymbol $base, string $method, FnSymbol $fn, array $cases): string
    {
        $name = 'tphp_lsbcall_' . Names::mangle($base->name) . '_' . $method;
        if (isset($this->lsbEmitted[$name])) {
            return $name;
        }
        $this->lsbEmitted[$name] = true;
        $params = [];
        $argNames = [];
        foreach ($fn->params as $p) {
            $params[] = $this->cType($p->type) . ($p->byRef ? '* ' : ' ') . Names::localVar($p->name);
            $argNames[] = Names::localVar($p->name);
        }
        $params[] = 'const int32_t *__lsb';
        $plist = implode(', ', $params);
        $lines = [];
        foreach ($cases as $code => $impl) {
            $lines[] = '    case ' . $code . ': return ' . $this->lsbForwardCall($impl, $argNames) . ';';
        }
        $lines[] = '    default: return ' . $this->lsbForwardCall($fn, $argNames) . ';';
        $retC = $this->cType($fn->ret);
        $this->sections['protos'] .= 'static ' . $retC . ' ' . $name . '(' . $plist . ");\n";
        $this->sections['helpers'] .= 'static ' . $retC . ' ' . $name . '(' . $plist . ")\n{\n    switch (__lsb[0]) {\n"
            . implode("\n", $lines) . "\n    }\n}\n\n";
        return $name;
    }

    /** 分派器分支：目标方法体内也用 static:: 时把链继续传下去。 */
    private function lsbForwardCall(FnSymbol $f, array $argNames): string
    {
        $args = $argNames;
        if ($f->usesLsb) {
            $args[] = '__lsb';
        }
        return Names::method($f->ownerClass->name, $f->name) . '(' . implode(', ', $args) . ')';
    }

    // ------------------------------------------------------------------ 强转

    private function genIfaceWrap(Expr $value, string $text, int $ifaceType): string
    {
        $class = $this->table->classByCode($value->type);
        $iface = $this->table->interfaceByCode($ifaceType);
        if ($class->isStruct) {
            // struct → 接口装箱（规范 17 章）：装箱类型 = 对象头 + 值体（整 struct 赋值会
            // 覆盖对象头，故只拷值体字段）；dtor 释放堆字段，instanceof 经装箱 vtable 判定
            $st = Names::classStruct($class->name);
            $m = Names::mangle($class->name);
            $dtor = $this->structNeedsRc($class) ? 'tphp_boxdtor_' . $m : 'NULL';
            $rc = $this->structNeedsRc($class)
                ? $this->structRcHelper($class, true) . '(&__bx->value); ' : '';
            return '({ ' . $st . ' __bv = (' . $text . '); '
                . 'tphp_box_' . $m . ' *__bx = (tphp_box_' . $m . '*)tphp_object_alloc(sizeof(tphp_box_'
                . $m . '), (void *)&tphp_vtbox_' . $m . ', ' . $dtor . '); '
                . '__bx->value = __bv; ' . $rc
                . '(TphpIface){ (void *)__bx, (const void *)&'
                . Names::itabInstance($class->name, $iface->name) . ' }; })';
        }
        return '(TphpIface){ (void *)(' . $text . '), (const void *)&'
            . Names::itabInstance($class->name, $iface->name) . ' }';
    }

    /** 类 → 接口赋值需要包 itab 胖指针。 */
    private function needsIfaceWrap(Expr $value, int $targetType): bool
    {
        return $this->table->isInterface($targetType) && $this->table->isClass($value->type);
    }

    /**
     * 具名函数适配 fn 类型形参（规范 04 章 apply(1, 2, sub)）：
     * 每个（函数 × 签名）生成一个全局 thunk，参数与返回按目标 fn 签名直传。
     */
    private function genNamedFnAdapter(NameExpr $e): string
    {
        $sig = $e->fnAdapter;
        $key = Names::mangle($e->name) . '_' . implode('_', $sig['params']) . '_' . $sig['ret'];
        $sym = 'tphp_fnadapter_' . $key;
        if (!isset($this->fnAdapterEmitted[$key])) {
            $this->fnAdapterEmitted[$key] = true;
            $paramsC = [];
            $argsC = [];
            foreach ($sig['params'] as $i => $pt) {
                $ct = $this->cType($pt);
                $paramsC[] = $ct . ' a' . $i;
                $argsC[] = 'a' . $i;
            }
            $paramsC[] = 'void* __env';
            $plist = implode(', ', $paramsC);
            $retC = $this->cType($sig['ret']);
            $call = Names::fn($e->name) . '(' . implode(', ', $argsC) . ')';
            $body = $sig['ret'] === Type::I_VOID ? $call . ';' : 'return (' . $retC . ')(' . $call . ');';
            $this->sections['protos'] .= 'static ' . $retC . ' ' . $sym . '(' . $plist . ");\n";
            $this->pendingClosures[] = 'static ' . $retC . ' ' . $sym . '(' . $plist . ")\n{\n    (void)__env;\n    " . $body . "\n}\n\n";
        }
        return '(Callable){ (void *)' . $sym . ', (void *)0 }';
    }

    /**
     * 值型 ?T 与 null 的比较：返回 tag 结构一侧的文本；不构成该形态返回 null。
     * （引用型 ?T 与 null 是普通指针比较，走默认通路。）
     */
    private function nullableValueVsNull(int $lt, int $rt, BinaryExpr $e, string $l, string $r): ?string
    {
        $nullSide = $lt === Type::I_NULL || $e->left instanceof NullLit;
        $nullSideR = $rt === Type::I_NULL || $e->right instanceof NullLit;
        if ($nullSide && !$nullSideR && $this->isNullableValue($rt)) {
            return $r;
        }
        if ($nullSideR && !$nullSide && $this->isNullableValue($lt)) {
            return $l;
        }
        return null;
    }

    /** 值型 ?T（tag 结构，非指针）。 */
    private function isNullableValue(int $code): bool
    {
        return $this->table->isNullable($code)
            && !$this->isRefLike($this->table->nullableElemOf($code));
    }

    private function genCast(CastExpr $e): string
    {
        return $this->castValue($this->genExpr($e->expr), $e->expr->type, $e->type);
    }

    /** 值转换（`(T)` 强转与 strval/intval/floatval/boolval 共用；超范围 panic）。 */
    private function castValue(string $src, int $st, int $tt): string
    {
        if ($tt === $st) {
            return '(' . $src . ')';
        }
        // 数据指针族互转（规范 18 章）：(int *)p 直接 C 指针强转
        if ($this->table->isBarePtr($tt) && $this->table->isBarePtr($st)) {
            return '(' . $this->cType($tt) . ')(' . $src . ')';
        }
        if ($tt === Type::I_STRING) {
            return $this->toStrExpr('(' . $src . ')', $st);
        }
        if ($tt === Type::I_BOOL) {
            if ($st === Type::I_STRING) {
                return '((' . $src . ').length != 0)';
            }
            return '((' . $src . ') != 0)';
        }
        if ($this->table->isIntLike($tt)) {
            // 整型转换：超范围 panic（规范 16 章）；浮点/字符串源先转 double 再查范围
            $cc = $this->table->cnames[$tt];
            if ($this->table->isFloatLike($st) || $st === Type::I_STRING) {
                $v = $st === Type::I_STRING ? 'tphp_str_to_double(' . $src . ')' : '(double)(' . $src . ')';
                return $this->castFromDouble($cc, $v);
            }
            $fn = match ($cc) {
                'int8_t' => 'tphp_cast_i8', 'int16_t' => 'tphp_cast_i16', 'int32_t' => 'tphp_cast_i32',
                'int64_t' => 'tphp_cast_i64', 'uint8_t' => 'tphp_cast_u8', 'uint16_t' => 'tphp_cast_u16',
                'uint32_t' => 'tphp_cast_u32', 'uint64_t' => 'tphp_cast_u64',
                default => 'tphp_cast_i32',
            };
            return $fn . '((int64_t)(' . $src . '))';
        }
        if ($this->table->isFloatLike($tt)) {
            return '((' . $this->cType($tt) . ')(' . $src . '))';
        }
        return '(' . $src . ')';
    }

    /** 浮点/字符串 → 整型：向零截断后范围检查（u64 需单独处理负值）。 */
    private function castFromDouble(string $cc, string $v): string
    {
        return match ($cc) {
            'int8_t' => 'tphp_cast_i8(tphp_cast_ifromf(' . $v . ', -128, 127))',
            'int16_t' => 'tphp_cast_i16(tphp_cast_ifromf(' . $v . ', -32768, 32767))',
            'int32_t' => 'tphp_cast_i32(tphp_cast_ifromf(' . $v . ', INT32_MIN, INT32_MAX))',
            'int64_t' => 'tphp_cast_ifromf(' . $v . ', INT64_MIN, INT64_MAX)',
            'uint8_t' => 'tphp_cast_u8(tphp_cast_ifromf(' . $v . ', 0, UINT8_MAX))',
            'uint16_t' => 'tphp_cast_u16(tphp_cast_ifromf(' . $v . ', 0, UINT16_MAX))',
            'uint32_t' => 'tphp_cast_u32(tphp_cast_ifromf(' . $v . ', 0, UINT32_MAX))',
            'uint64_t' => '(((' . $v . ') < 0.0) ? (tphp_panic("cast overflow: negative value cannot convert to u64"), (uint64_t)0) : tphp_cast_u64((int64_t)(' . $v . ')))',
            default => '(int64_t)(' . $v . ')',
        };
    }
}
