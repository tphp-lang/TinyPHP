<?php

declare(strict_types=1);

namespace Tphp\Gen;

use Tphp\Ast\Expr;
use Tphp\Ast\Stmt;
use Tphp\Ast\expr\AssignExpr;
use Tphp\Ast\expr\BinaryExpr;
use Tphp\Ast\expr\CallExpr;
use Tphp\Ast\expr\IndexExpr;
use Tphp\Ast\expr\PropFetch;
use Tphp\Ast\expr\StaticProp;
use Tphp\Ast\expr\VarExpr;
use Tphp\Ast\expr\NullLit;
use Tphp\Ast\expr\PostfixExpr;
use Tphp\Ast\expr\UnaryExpr;
use Tphp\Ast\stmt\BlockStmt;
use Tphp\Ast\stmt\BreakStmt;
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
use Tphp\Type\Type;

/** 语句生成。 */
trait GenStmtTrait
{
    private function genStmt(Stmt $s): void
    {
        $this->sourceLine($s->pos);
        $this->rcStmtBegin();

        if ($s instanceof ExprStmt) {
            if ($s->tailReturn) {
                // fn 块体末表达式隐式返回（规范 04 章）：与显式 return 同路径（所有权/清理一致）
                $this->genReturn(new \Tphp\Ast\stmt\ReturnStmt($s->expr));
                return;
            }
            if ($this->forExprVar !== null && $s === $this->forExprTail) {
                // for 表达式的循环体末表达式：改写为对结果变量的赋值（值 = 末表达式）
                $rhs = $this->genExpr($s->expr);
                $this->w($this->rcAssignText($this->forExprVar, $s->expr->type, $rhs, $this->isFreshProducer($s->expr)) . ';');
                $this->rcStmtEnd();
                return;
            }
            if ($s->expr instanceof AssignExpr) {
                $this->genAssignStmt($s->expr); // 顶层赋值：支持推断声明落 C
            } elseif ($this->isFreshProducer($s->expr) && $this->isHeapType($s->expr->type)) {
                // 语句位丢弃堆值产生式（如链式调用返回 self）：求值即持有，语句尾释放未转移的持有
                $this->rcHoist($s->expr);
            } else {
                // 语句位丢弃结果：(void) 前缀消除 clang -Wunused-value
                //（incdec 等语句表达式 `{ ...; __old; }` 结果未用；对函数调用无害）
                $this->w('(void)(' . $this->genExpr($s->expr) . ');');
            }
            $this->rcStmtEnd();
            return;
        }
        if ($s instanceof IfStmt) {
            $this->genIf($s);
            $this->rcStmtEnd();
            return;
        }
        if ($s instanceof ForStmt) {
            $this->genFor($s);
            $this->rcStmtEnd();
            return;
        }
        if ($s instanceof LabelStmt) {
            // 断言（#13）：collectLabels 预登记的深度必须与标签处的实际 RC 作用域深度一致——
            // 新增「块类构造」若只加 collectLabels 的 +1 而漏 rcScopeBegin（或反之），此处即失败
            $actual = count($this->rcScopes);
            $registered = $this->curLabelDepths[$s->name] ?? null;
            if ($registered !== null && $registered !== $actual) {
                $this->errors->add(
                    "internal: label '{$s->name}' scope depth mismatch (registered {$registered}, actual {$actual})"
                    . ' — a block construct is missing its rcScopeBegin mirror in collectLabels',
                    $s->pos,
                );
            }
            // 标签（规范 09 章）：`;` 兜底保证标签后总有语句（C99 标签不能位于块尾）
            $this->w(Names::label($s->name) . ': ;');
            $this->rcStmtEnd();
            return;
        }
        if ($s instanceof GotoStmt) {
            $this->genGoto($s);
            $this->rcStmtEnd();
            return;
        }
        if ($s instanceof BreakStmt) {
            $this->rcCleanupBreak();
            $this->w('break;');
            $this->rcStmtEnd();
            return;
        }
        if ($s instanceof ContinueStmt) {
            $this->rcCleanupContinue();
            $this->w('continue;');
            $this->rcStmtEnd();
            return;
        }
        if ($s instanceof ReturnStmt) {
            $this->genReturn($s);
            $this->rcStmtEnd();
            return;
        }
        if ($s instanceof BlockStmt) {
            $this->w('{');
            $this->indent++;
            $this->rcScopeBegin('block');
            $this->genStmtsRaw($s->stmts);
            $this->rcScopeEnd();
            $this->indent--;
            $this->w('}');
            $this->rcStmtEnd();
            return;
        }
        if ($s instanceof LocalConstStmt) {
            if ($this->table->isArray($s->varType) && $s->value instanceof \Tphp\Ast\expr\ArrayLit) {
                // 数组常量（局部）：普通局部落地 + RC 登记（退出释放）；只读由 frozen 保证
                $name = Names::localVar($s->name);
                $this->w($this->cType($s->varType) . ' ' . $name . ' = ' . $this->genExpr($s->value) . ';');
                $this->rcDeclareLocal($name, $s->varType);
                $this->w($name . '->frozen = 1;');
                $this->rcStmtEnd();
                return;
            }
            // 函数内常量：const <ctype> NAME = 字面量;
            $this->w('const ' . $this->cType($s->varType) . ' '
                . Names::localVar($s->name) . ' = ' . $this->genExpr($s->value) . ';');
            $this->rcStmtEnd();
            return;
        }
        if ($s instanceof LocalDecl) {
            $this->genLocalDecl($s);
            $this->rcStmtEnd();
            return;
        }
        $this->rcStmtEnd();
    }

    /** 生成语句序列（不做 return 兜底）。 @param list<Stmt> $stmts */
    private function genStmtsRaw(array $stmts): void
    {
        foreach ($stmts as $stmt) {
            $this->genStmt($stmt);
        }
    }

    /**
     * 顶层赋值语句：支持推断声明的 C 落地（T name = value;）与链式赋值。
     */
    private function genAssignStmt(AssignExpr $e): void
    {
        if ($e->value instanceof AssignExpr) {
            $this->genAssignStmt($e->value); // 链式：先落地内层声明
        }
        $this->rcStmtBegin();
        $target = $e->target;
        if ($e->op === TokenKind::Eq && $target instanceof \Tphp\Ast\expr\VarExpr
            && $e->boxedDecl) {
            // 引用捕获变量的推断声明：落地为堆盒子，赋值经解引用（doc/guide/closure.md §3.5）
            $lv = Names::localVar($target->name);
            foreach ($this->genBoxDecl($target->name, $e->type) as $line) {
                $this->w($line);
            }
            $this->rcDeclareLocal($lv, $e->type, true);
            $this->w($this->rcAssignText('(*' . $lv . '_box)', $e->type, $this->genExpr($e->value), $this->isFreshProducer($e->value)) . ';');
            $this->rcStmtEnd();
            return;
        }
        if ($e->op === TokenKind::Eq && $target instanceof \Tphp\Ast\expr\VarExpr
            && !($target->sym !== null && $target->sym->byRef)
            && $this->rcScopeFind(Names::localVar($target->name)) === null) {
            // 推断声明的 C 落地（引用参数不是新声明：其 C 存储已由签名给出指针）
            $lv = Names::localVar($target->name);
            $ctype = $this->cType($e->type);
            $this->w($ctype . ' ' . $lv . ' = ' . $this->genExpr($e->value) . ';');
            $this->rcDeclareLocal($lv, $e->type);
            if ($this->isHeapType($e->type)
                && ($e->value instanceof \Tphp\Ast\expr\VarExpr || $e->value instanceof PropFetch
                    || $e->value instanceof IndexExpr || $e->value instanceof StaticProp)) {
                $this->rcRefStmt($lv, $e->type); // 借用初始化：变量需要自己的引用
            }
            $this->rcStmtEnd();
            return;
        }
        // (void) 前缀：复合赋值的语句表达式结果在语句位未用（clang -Wunused-value）
        $this->w('(void)(' . $this->genAssign($e) . ');');
        $this->rcStmtEnd();
    }

    private function genLocalDecl(LocalDecl $s): void
    {
        $type = $s->varType;
        $name = Names::localVar($s->name);
        if ($s->boxed) {
            // 引用捕获变量：存储提升为堆盒子（doc/guide/closure.md §3.5）
            foreach ($this->genBoxDecl($s->name, $type) as $line) {
                $this->w($line);
            }
            $this->rcDeclareLocal($name, $type, true);
            if ($s->init !== null) {
                $this->w($this->rcAssignText('(*' . $name . '_box)', $type, $this->genExpr($s->init), $this->isFreshProducer($s->init)) . ';');
            }
            return;
        }
        // weak<T> 声明：先零值再走 rcAssignText（weak 赋值形态——fresh 源 hold 后立即放强引用）
        if ($this->table->isWeak($type) && $s->init !== null) {
            $this->w($this->cType($type) . ' ' . $name . ' = ' . $this->zeroValue($type) . ';');
            $this->rcDeclareLocal($name, $type);
            $this->w($this->rcAssignText($name, $type, $this->genExpr($s->init), $this->isFreshProducer($s->init)) . ';');
            return;
        }
        $init = $s->init !== null ? $this->genExpr($s->init) : $this->zeroValue($type);
        // 类类型的向上转型：显式 C 指针转型
        if ($s->init !== null && $this->table->isClass($type)
            && $this->table->isClass($s->init->type) && $type !== $s->init->type) {
            $init = '(' . $this->cType($type) . ')(' . $init . ')';
        }
        // ?T 声明初始化：T 提升 / null 直出（值类型 tag 结构回绕；引用型同指针）
        if ($s->init !== null && $this->table->isNullable($type)) {
            $init = $this->nullableWrap($init, $type, $s->init);
        }
        // 接口声明：null → {0}；类实例 → 包 itab 胖指针
        if ($this->table->isInterface($type)) {
            if ($s->init === null || $s->init instanceof NullLit) {
                $init = '{0}';
            } elseif ($this->table->isClass($s->init->type)) {
                $init = $this->genIfaceWrap($s->init, $init, $type);
            }
        }
        $name = Names::localVar($s->name);
        $this->w($this->cType($type) . ' ' . $name . ' = ' . $init . ';');
        // 堆类型登记进 RC 作用域；借用初始化（变量/字段读）需要自己的引用
        //（struct→接口装箱的初始化是新鲜装箱值，所有权已移交变量，不再补引用；
        // 类→接口包装借用源对象，照常补引用）
        $this->rcDeclareLocal($name, $type);
        $freshBox = $this->table->isInterface($type)
            && $this->table->isClass($s->init?->type ?? 0)
            && ($this->table->classByCode($s->init->type)?->isStruct ?? false);
        if ($s->init !== null && $this->isHeapType($type)
            && !$freshBox
            && ($s->init instanceof \Tphp\Ast\expr\VarExpr || $s->init instanceof PropFetch
                || $s->init instanceof IndexExpr || $s->init instanceof StaticProp)) {
            $this->rcRefStmt($name, $type);
        }
    }

    /** return：所有权转移 / 借用 incref / 全作用域清理。 */
    /** 当前函数有深度保护时输出 leave（调用图环检测收敛后的条件插桩）。 */
    private function condDepthLeave(): void
    {
        if ($this->curDepthGuard) {
            $this->w('tphp_depth_leave();');
        }
    }

    private function genReturn(ReturnStmt $s): void
    {
        if ($s->expr === null) {
            $this->rcCleanupReturn();
            $this->condDepthLeave();
            $this->w('return;');
            $this->lastReturned = true;
            return;
        }
        $text = $this->genExpr($s->expr);
        // 返回接口（含 ?Iface）：类实例包 itab 胖指针；null → (TphpIface){0}
        // 接口在 C 是值结构（null = obj 为 NULL），不能以指针形态返回 NULL/{0}
        $curElem = $this->table->isNullable($this->curRet)
            ? $this->table->nullableElemOf($this->curRet)
            : $this->curRet;
        if ($this->table->isInterface($curElem)) {
            if ($s->expr instanceof NullLit) {
                $text = '(TphpIface){0}';
            } elseif ($this->table->isClass($s->expr->type)) {
                $text = $this->genIfaceWrap($s->expr, $text, $curElem);
            }
        }
        // 返回 ?T：值类型 tag 回绕（引用型同指针；引用型 null → NULL 直出）
        $wrapped = false;
        if ($this->table->isNullable($this->curRet)) {
            $wrappedText = $this->nullableWrap($text, $this->curRet, $s->expr);
            $wrapped = $wrappedText !== $text; // 值类型可空：文本已包成 tag
            $text = $wrappedText;
        }
        $heap = $this->isHeapType($s->expr->type);
        if ($heap && $s->expr instanceof \Tphp\Ast\expr\VarExpr) {
            // 返回局部变量：所有权转移给调用方（作用域清理跳过）
            $this->rcScopeTake(Names::localVar($s->expr->name));
        } elseif ($heap && !($s->expr instanceof NullLit)
            && ($s->expr instanceof PropFetch || $s->expr instanceof IndexExpr
                || $s->expr instanceof StaticProp)) {
            // 返回借用（字段/元素/静态属性）：调用方需要自己的引用；
            // 文本已按返回类型包装（?string 等）→ incref 函数按返回类型选（否则
            // tphp_str_ref 会吃到 tphp_opt_String tag）
            $this->rcRefStmt($text, $wrapped ? $this->curRet : $s->expr->type);
        } elseif ($heap && $s->expr instanceof \Tphp\Ast\expr\ThisExpr) {
            // 返回 $this（: self 链式）：借用 incref——调用方持有自己的引用
            $this->rcRefStmt($text, $wrapped ? $this->curRet : $s->expr->type);
        }
        // 顺序很关键：**先求值返回表达式**，再做本帧清理。
        // 返回表达式可能"读"局部堆变量（如 return implode("", $parts)），
        // 若先 rcCleanupReturn() 会释放它 → 读到已释放内存（段错误）。
        // 顺带：递归调用发生在求值处，本帧深度必须仍在计数，故 leave 也放在求值之后。
        $this->w($this->cType($this->curRet) . ' __rv = ' . $text . ';');
        // 注意：struct 字面量字段的 hoist 是 move 进返回值的（flushable=false，03_struct 实证），
        // 不在此刷新；但 return 短路语句流——构造/调用实参的 hoist 临时（被被调方 incref）
        // 其释放语句若留在 return 之后即不可达（Http 用例实测每实参泄漏一个数组），
        // 故 flushable=true 的临时必须在 return __rv 之前补释放。
        foreach (array_reverse($this->rcStmtReleases) as [$rName, $rType, $rFlush]) {
            if ($rFlush) {
                $this->rcUnrefStmt($rName, $rType);
            }
        }
        $this->rcStmtReleases = [];
        $this->rcCleanupReturn();
        $this->condDepthLeave();
        $this->w('return __rv;');
        $this->lastReturned = true;
    }

    // ------------------------------------------------------------------ if / else-if 链

    private function genIf(IfStmt $s): void
    {
        $text = $this->buildIf($s, '');
        foreach (explode("\n", rtrim($text, "\n")) as $line) {
            $this->w($line);
        }
    }

    private function buildIf(IfStmt $s, string $prefix): string
    {
        $out = $prefix . 'if (' . $this->genExpr($s->cond) . ") {\n";
        $out .= $this->captureBlock($s->then);
        if ($s->else === null) {
            return $out . "}\n";
        }
        if (count($s->else) === 1 && $s->else[0] instanceof IfStmt) {
            return $out . $this->buildIf($s->else[0], '} else '); // else-if 链
        }
        return $out . "} else {\n" . $this->captureBlock($s->else) . "}\n";
    }

    /** 在独立缓冲中生成语句块（相对缩进 1，含 RC 作用域）。 @param list<Stmt> $stmts */
    private function captureBlock(array $stmts): string
    {
        $savedBuf = $this->sections[$this->cur];
        $savedIndent = $this->indent;
        $this->sections[$this->cur] = '';
        $this->indent = 1;
        $this->rcScopeBegin('block');
        $this->genStmtsRaw($stmts);
        $this->rcScopeEnd();
        $out = $this->sections[$this->cur];
        $this->sections[$this->cur] = $savedBuf;
        $this->indent = $savedIndent;
        return $out;
    }

    // ------------------------------------------------------------------ for / foreach

    private function genFor(ForStmt $s): void
    {
        if ($s->subject !== null) {
            $this->genForIterate($s);
            return;
        }
        $init = '';
        if ($s->init instanceof LocalDecl) {
            $type = $s->init->varType;
            $init = $this->cType($type) . ' ' . Names::localVar($s->init->name)
                . ' = ' . ($s->init->init !== null ? $this->genExpr($s->init->init) : $this->zeroValue($type));
        } elseif ($s->init instanceof ExprStmt) {
            // init 位结果未用（clang -Wunused-value）：(void) 前缀
            $init = '(void)(' . $this->genExpr($s->init->expr) . ')';
        }
        $cond = $s->cond !== null ? $this->genExpr($s->cond) : '';
        // post 位结果未用（clang -Wunused-value）：(void) 前缀；C 的 for 第三式允许 void 表达式。
        // incdec 走 drop 形态——省旧值读取与死值返回（热循环 for(...; i++) 每迭代少一条 load）
        $post = '';
        if ($s->post !== null) {
            $p = $s->post;
            if ($p instanceof PostfixExpr && in_array($p->op, [TokenKind::Inc, TokenKind::Dec], true)) {
                $post = '(void)(' . $this->genIncDec($p->expr, $p->op, false, true) . ')';
            } elseif ($p instanceof UnaryExpr && in_array($p->op, [TokenKind::Inc, TokenKind::Dec], true)) {
                $post = '(void)(' . $this->genIncDec($p->expr, $p->op, true, true) . ')';
            } else {
                $post = '(void)(' . $this->genExpr($p) . ')';
            }
        }
        $this->w('for (' . $init . '; ' . $cond . '; ' . $post . ') {');
        $this->indent++;
        $this->rcScopeBegin('loop');
        if ($s->init instanceof LocalDecl) {
            // 循环局部声明的变量也在本作用域登记（数组元素等堆类型退出时释放）
            $this->rcDeclareLocal(Names::localVar($s->init->name), $s->init->varType);
        }
        $this->genStmtsRaw($s->body);
        $this->rcScopeEnd();
        $this->indent--;
        $this->w('}');
    }

    /**
     * for 迭代式（规范 09 章）：数组迭代与范围迭代。
     * 主体只求值一次；循环变量持有元素副本自己的引用（借用 incref，作用域退出释放）。
     */
    private function genForIterate(ForStmt $s): void
    {
        $subject = $s->subject;
        $valName = Names::localVar((string) $s->valName);
        $keyName = $s->keyName !== null ? Names::localVar($s->keyName) : null;

        // 范围迭代：for (0..4 as $i) —— 闭区间 [low, high]，两端只求值一次
        if ($subject instanceof BinaryExpr && $subject->op === TokenKind::DotDot) {
            $t = $subject->type;
            $ct = $this->cType($t);
            $lo = $this->tmp('lo');
            $hi = $this->tmp('hi');
            $iv = $this->tmp('i');
            $this->sourceLine($s->pos);
            // 两端文本先于开块生成：内嵌 hoist 临时与释放落在同一语句层
            $loText = $this->subjectText($subject->left);
            $hiText = $this->subjectText($subject->right);
            $this->w('{');
            $this->indent++;
            $this->rcScopeBegin('block');
            $this->w($ct . ' ' . $lo . ' = (' . $ct . ')(' . $loText . ');');
            $this->w($ct . ' ' . $hi . ' = (' . $ct . ')(' . $hiText . ');');
            // 上限到达类型最大值时，末次迭代后的 i++ 会回绕（C UB）：入口即 panic（#15）。
            // hi == max 时 lo <= hi 恒真（循环必执行到末次迭代），无条件 panic 是精确的。
            $lim = $this->intLimits($t);
            if ($lim !== null) {
                $this->w('if (' . $hi . ' == ' . $lim['max'] . ') { tphp_panic("range overflow: upper bound is the maximum of its type"); }');
            }
            $this->w('for (' . $ct . ' ' . $iv . ' = ' . $lo . '; ' . $iv . ' <= ' . $hi . '; ' . $iv . '++) {');
            $this->indent++;
            $this->rcScopeBegin('loop');
            $this->w($ct . ' ' . $valName . ' = ' . $iv . ';');
            $this->genStmtsRaw($s->body);
            $this->rcScopeEnd();
            $this->indent--;
            $this->w('}');
            $this->rcScopeEnd();
            $this->indent--;
            $this->w('}');
            return;
        }

        // 数组迭代：for ($arr as [$k =>] $v)
        $arrT = $subject->type;
        $at = $this->tmp('arr');
        $it = $this->tmp('i');
        $this->sourceLine($s->pos);
        // 主体文本先于开块生成：内嵌 hoist 临时与释放落在同一语句层
        $subjText = $this->subjectText($subject);
        $this->w('{');
        $this->indent++;
        $this->rcScopeBegin('block');
        // 遍历数组临时：借用初始化（变量/字段/元素读）需要自己的引用
        $this->w($this->cType($arrT) . ' ' . $at . ' = ' . $subjText . ';');
        $this->rcDeclareLocal($at, $arrT);
        if ($this->isHeapType($arrT)
            && ($subject instanceof VarExpr || $subject instanceof PropFetch || $subject instanceof IndexExpr
                || $subject instanceof StaticProp)) {
            $this->rcRefStmt($at, $arrT);
        }
        $this->w('for (int32_t ' . $it . ' = 0; ' . $it . ' < ' . $at . '->length; ' . $it . '++) {');
        $this->indent++;
        $this->rcScopeBegin('loop');
        if ($keyName !== null) {
            $this->w('int32_t ' . $keyName . ' = ' . $it . ';');
        }
        $elem = $this->table->arrayElemOf($arrT);
        // 元素绑定：值变量持有自己的引用（get 返回借用）
        $bind = $this->elemBindCode($elem, $valName, $at, $it);
        foreach (explode("\n", $bind) as $line) {
            $this->w($line);
        }
        $this->rcDeclareLocal($valName, $elem);
        $this->rcElemRefStmt($valName, $elem);
        $this->genStmtsRaw($s->body);
        $this->rcScopeEnd();
        $this->indent--;
        $this->w('}');
        $this->rcScopeEnd();
        $this->indent--;
        $this->w('}');
    }

    /**
     * goto（规范 09 章）：跳转前清理被离开作用域的堆变量。
     * 标签深度由 collectLabels 预登记；Checker 已禁止跳入更深的块。
     */
    private function genGoto(GotoStmt $s): void
    {
        $target = $this->curLabelDepths[$s->name] ?? 1;
        $cur = count($this->rcScopes);
        for ($i = $cur - 1; $i >= $target; $i--) {
            $this->rcCleanupScope($this->rcScopes[$i]);
        }
        $this->w('goto ' . Names::label($s->name) . ';');
    }

    private function panicCall(string $msg): string
    {
        return 'tphp_panic("' . addcslashes($msg, '"\\') . '")';
    }

    /** foreach 值变量绑定语句。 */
    private function elemBindCode(int $elem, string $val, string $arr, string $i): string
    {
        if ($elem === Type::I_INT) {
            return 'int32_t ' . $val . ' = tphp_arr_get_int(' . $arr . ', ' . $i . ');';
        }
        if ($elem === Type::I_F64) {
            return 'double ' . $val . ' = tphp_arr_get_double(' . $arr . ', ' . $i . ');';
        }
        if ($elem === Type::I_FLOAT) {
            return 'float ' . $val . ' = tphp_arr_get_float(' . $arr . ', ' . $i . ');';
        }
        if ($elem === Type::I_BOOL) {
            return 'bool ' . $val . ' = tphp_arr_get_bool(' . $arr . ', ' . $i . ');';
        }
        if ($elem === Type::I_STRING) {
            return 'String ' . $val . ' = tphp_arr_get_str(' . $arr . ', ' . $i . ');';
        }
        if ($this->table->isArray($elem)) {
            return 'Array* ' . $val . ' = tphp_arr_get_arr(' . $arr . ', ' . $i . ');';
        }
        if ($this->table->isClass($elem) && !$this->table->classByCode($elem)?->isStruct) {
            $struct = Names::classStruct($this->table->className($elem));
            return $struct . '* ' . $val . ' = (' . $struct . '*)tphp_arr_get_obj(' . $arr . ', ' . $i . ');';
        }
        // struct 元素（含带堆字段 struct）：按值读入（借字段引用，rcElemRefStmt 补 incref）
        $ctype = $this->elemCType($elem);
        return $ctype . ' ' . $val . ";\n"
            . $this->indentText() . 'tphp_arr_get_raw(' . $arr . ', ' . $i . ', &' . $val . ');';
    }

    private function indentText(): string
    {
        return str_repeat('    ', max(0, $this->indent));
    }
}
