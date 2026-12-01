<?php

declare(strict_types=1);

namespace Tphp\Checker;

use Tphp\Ast\Stmt;
use Tphp\Ast\expr\ArrayLit;
use Tphp\Ast\expr\BinaryExpr;
use Tphp\Ast\expr\ClosureExpr;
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
use Tphp\Table\ConstSymbol;
use Tphp\Table\Scope;
use Tphp\Table\VarSymbol;
use Tphp\Token\TokenKind;
use Tphp\Type\Type;

/** 语句检查：控制流合法性、条件必须 bool、局部变量声明。 */
trait CheckStmtTrait
{
    /** @param list<Stmt> $stmts */
    private function checkStmts(array $stmts): void
    {
        $afterError = false;
        foreach ($stmts as $stmt) {
            if ($afterError) {
                // 规范 15 章：error() 之后同一作用域内的代码不可达（每块只提示一次）
                $this->errors->warn('error() 之后的语句不可达', $stmt->pos);
                $afterError = false;
            }
            $this->checkStmt($stmt);
            $afterError = $stmt instanceof ExprStmt
                && $stmt->expr instanceof \Tphp\Ast\expr\CallExpr
                && $stmt->expr->never;
        }
    }

    /**
     * 函数体是否「所有路径必然 return / error()」（规范 14 章：非空返回类型必须有 return 值）。
     * 覆盖：末条 return/error、if-else 双分支均终止。break/continue 不终止函数。
     */
    private function bodyTerminates(array $stmts): bool
    {
        foreach ($stmts as $s) {
            if ($s instanceof ReturnStmt) {
                return true;
            }
            if ($s instanceof ExprStmt && $s->expr instanceof \Tphp\Ast\expr\CallExpr && $s->expr->never) {
                return true;
            }
            if ($s instanceof IfStmt && $s->else !== null
                && $this->bodyTerminates($s->then) && $this->bodyTerminates($s->else)) {
                return true;
            }
        }
        return false;
    }

    /**
     * 在新的子作用域中检查语句序列。
     * `$facts` 为该分支/循环体成立时的流敏感收窄事实，仅在子作用域内生效。
     *
     * @param list<Stmt> $stmts
     * @param list<array{name:string,class:int,cStorageType:int,pos:\Tphp\Token\Pos}> $facts
     */
    private function checkStmtsScoped(array $stmts, array $facts = []): void
    {
        $saved = $this->scope;
        $this->scope = new Scope($saved, $saved->fn);
        if ($facts !== []) {
            $this->applyFacts($facts);
        }
        $this->blockDepth++;
        $this->checkStmts($stmts);
        $this->blockDepth--;
        $this->scope = $saved;
    }

    private function checkStmt(Stmt $s): void
    {
        if ($s instanceof ExprStmt) {
            $this->checkExpr($s->expr);
            return;
        }

        if ($s instanceof IfStmt) {
            $this->requireBool($s->cond, 'if 条件');
            // then 分支：条件为真 ⇒ 条件中的 instanceof 事实成立，仅在该子作用域内生效
            $this->checkStmtsScoped($s->then, $this->narrowFacts($s->cond));
            // else 分支：条件为假不产生正向收窄
            if ($s->else !== null) {
                $this->checkStmtsScoped($s->else);
            }
            // 守卫子句：if (!($x instanceof C)) { return/throw/...; } ⇒ 其后 $x 收窄为 C
            $neg = $this->negativeNarrowFact($s->cond);
            if ($neg !== null && $this->alwaysTerminates($s->then)) {
                $this->writeNarrow($neg['name'], $neg['class'], $neg['cStorageType'], $neg['pos']);
            }
            return;
        }

        if ($s instanceof ForStmt) {
            $saved = $this->scope;
            $this->scope = new Scope($saved, $saved->fn);
            if ($s->subject !== null) {
                $this->checkForSubject($s);
            } else {
                if ($s->init !== null) {
                    $this->checkStmt($s->init);
                }
                if ($s->cond !== null) {
                    $this->requireBool($s->cond, 'for 条件');
                }
                if ($s->post !== null) {
                    $this->checkExpr($s->post);
                }
                // init/post 已检查完毕；条件为真才进入循环体 ⇒ 条件中的 instanceof 事实应用到体内
                if ($s->cond !== null) {
                    $this->applyFacts($this->narrowFacts($s->cond));
                }
            }
            $this->loopDepth++;
            $this->blockDepth++;
            $this->checkStmts($s->body);
            $this->blockDepth--;
            $this->loopDepth--;
            $this->scope = $saved;
            return;
        }

        if ($s instanceof LabelStmt) {
            if (isset($this->curLabels[$s->name])) {
                $this->error("标签 '{$s->name}' 在函数内重复定义", $s->pos);
            } else {
                $this->curLabels[$s->name] = $this->blockDepth;
            }
            return;
        }

        if ($s instanceof GotoStmt) {
            // 前向 goto 的目标可能尚未出现：先收集，函数体检查完统一校验（validateGotos）
            $this->pendingGotos[] = ['name' => $s->name, 'depth' => $this->blockDepth, 'pos' => $s->pos];
            return;
        }

        if ($s instanceof BreakStmt) {
            if ($this->loopDepth === 0 && $this->switchDepth === 0) {
                $this->error('break 只能出现在循环或 switch 中', $s->pos);
            }
            return;
        }

        if ($s instanceof ContinueStmt) {
            if ($this->loopDepth === 0) {
                $this->error('continue 只能出现在循环中', $s->pos);
            }
            return;
        }

        if ($s instanceof ReturnStmt) {
            $fnRet = $this->curFn?->ret ?? Type::I_VOID;
            if ($fnRet === Type::NONE) {
                // 箭头闭包返回类型推断（省略 : T 时取 return 表达式类型）
                if ($s->expr === null) {
                    $this->error('箭头闭包必须 return 一个值', $s->pos);
                    return;
                }
                $this->curFn->ret = $this->checkExpr($s->expr);
                return;
            }
            $ret = $fnRet;
            if ($s->expr === null) {
                if (!$this->table->isVoid($ret)) {
                    $this->error(
                        $this->curFn === null
                            ? 'return 不能出现在函数外'
                            : "函数必须返回 {$this->table->displayName($ret)} 类型的值",
                        $s->pos,
                    );
                }
                return;
            }
            if ($this->table->isVoid($ret)) {
                $this->error('void 函数不能返回值', $s->pos);
                $this->checkExpr($s->expr);
                return;
            }
            $t = $this->checkExpr($s->expr);
            if (!$this->assignableExpr($ret, $s->expr)) {
                $this->error(
                    '返回类型不匹配：期望 ' . $this->table->displayName($ret)
                    . '，得到 ' . $this->table->displayName($t) . $this->narrowHint($ret, $t),
                    $s->expr->pos,
                );
            }
            return;
        }

        if ($s instanceof BlockStmt) {
            $this->checkStmtsScoped($s->stmts);
            return;
        }

        if ($s instanceof LocalConstStmt) {
            // 规范 07 章：常量名首字母必须大写（文件级/函数级通用）
            $first = mb_substr($s->name, 0, 1);
            if (mb_strtolower($first) === $first && mb_strtoupper($first) !== $first) {
                $this->error("常量 '{$s->name}' 首字母必须大写（首字母小写的标识符按变量处理）", $s->pos);
                return;
            }
            $type = $s->typeRef !== null ? $this->resolveTypeRef($s->typeRef) : Type::NONE;
            if ($type !== Type::NONE && !$this->table->isScalar($type) && !$this->table->isArray($type)) {
                $this->error('常量类型必须是标量或数组（对象不是常量的合法类型，命名对象集合请用枚举）', $s->pos);
                return;
            }
            if ($type === Type::NONE) {
                if ($s->value instanceof ArrayLit) {
                    // 数组常量：按字面量推断元素类型（空数组需显式类型）
                    $type = $this->inferArrayConstType($s->value);
                    if ($type === Type::NONE) {
                        if ($s->value->items === []) {
                            $this->error('空数组常量必须用 : 显式声明元素类型（如 const EMPTY:int[] = []）', $s->value->pos);
                        }
                        $s->varType = Type::NONE;
                        return;
                    }
                } else {
                    $type = $this->inferLiteralType($s->value);
                    if (!$this->table->isScalar($type)) {
                        $this->error('常量值必须是标量字面量', $s->value->pos);
                        return;
                    }
                }
            }
            if (!$this->literalMatchesType($s->value, $type)) {
                $this->error(
                    "常量值类型与 {$this->table->displayName($type)} 不匹配",
                    $s->value->pos,
                );
            }
            if ($this->scope->findLocal($s->name) !== null || $this->scope->findConst($s->name) !== null) {
                $this->error("常量 '{$s->name}' 在同一作用域重复声明", $s->pos);
                return;
            }
            $s->varType = $type;
            $this->scope->consts[$s->name] = new ConstSymbol($s->name, $type, $s->value, pos: $s->pos);
            return;
        }

        if ($s instanceof LocalDecl) {
            if ($s->typeRef === null) {
                // var $x = expr（无类型）：按值推断（规范 03 章无类型有值）
                if ($s->init === null) {
                    $this->error("变量 '\${$s->name}' 必须给出值或用 : 声明类型", $s->pos);
                    $s->varType = Type::NONE;
                    return;
                }
                $vt = $this->checkExpr($s->init);
                if ($vt === Type::NONE || $vt === Type::I_ARRAY) {
                    $s->varType = Type::NONE;
                    return; // 值检查已报错 / 空数组无上下文
                }
                $vs = new VarSymbol($s->name, $vt, $s->pos);
                if ($s->init instanceof ClosureExpr) {
                    $vs->closureFn = $this->closureFns[$s->init] ?? null;
                }
                if (isset($this->boxedNames[$s->name])) {
                    $vs->boxed = true;
                    $s->boxed = true;
                }
                $this->scope->vars[$s->name] = $vs;
                $s->varType = $vt;
                return;
            }
            $type = $this->resolveTypeRef($s->typeRef);
            $s->varType = $type;
            if ($this->table->isVoid($type)) {
                $this->error('变量类型不能是 void', $s->typeRef->pos);
            }
            if ($this->scope->findLocal($s->name) !== null) {
                $this->error("变量 '\${$s->name}' 在同一作用域重复声明", $s->pos);
            }
            if ($s->init === null
                && ($this->table->isClass($type) || $this->table->isInterface($type))
                && !$this->table->classByCode($type)?->isStruct) {
                // 规范 12/13 章：对象/接口没有默认值，必须初始化（可空语义请写 ?T；struct 有零值豁免）
                $this->error(
                    $this->table->displayName($type) . ' 类型变量必须初始化'
                    . '（对象/接口没有默认值；可能为空请声明为 ?' . $this->table->displayName($type) . '）',
                    $s->pos,
                );
            }
            if ($s->init !== null) {
                if ($s->init instanceof ArrayLit && $this->table->isArray($type)) {
                    // 数组字面量借目标元素类型做上下文检查
                    if (!$this->checkArrayLitAgainst($s->init, $this->table->arrayElemOf($type))) {
                        $s->init->type = $type;
                    }
                } else {
                    $t = $this->checkExpr($s->init);
                    if (!$this->assignableExpr($type, $s->init)) {
                        $this->error(
                            '初始化类型不匹配：期望 ' . $this->table->displayName($type)
                            . '，得到 ' . $this->table->displayName($t)
                            . $this->narrowHint($type, $t) . $this->nullAssignHint($type, $s->init),
                            $s->init->pos,
                        );
                    }
                }
            }
            $vs = new VarSymbol($s->name, $type, $s->pos);
            if ($s->init instanceof ClosureExpr) {
                $vs->closureFn = $this->closureFns[$s->init] ?? null;
            }
            if (isset($this->boxedNames[$s->name])) {
                $vs->boxed = true;
                $s->boxed = true;
            }
            $this->scope->vars[$s->name] = $vs;
            return;
        }
    }

    /**
     * for 迭代主体（规范 09 章）：数组迭代 / 范围迭代。
     * 循环变量在循环作用域内声明；引用捕获与可空元素随阶段 8 一并开放。
     */
    private function checkForSubject(ForStmt $s): void
    {
        $subject = $s->subject;

        // 范围迭代：for (low..high as $i)，闭区间含 high
        if ($subject instanceof BinaryExpr && $subject->op === TokenKind::DotDot) {
            $lt = $this->checkExpr($subject->left);
            $rt = $this->checkExpr($subject->right);
            if (!$this->table->isIntLike($lt) || !$this->table->isIntLike($rt)) {
                $this->error(
                    '范围区间的 low 与 high 必须同为整数类型（得到 '
                    . $this->table->displayName($lt) . ' 与 ' . $this->table->displayName($rt) . '）',
                    $subject->pos,
                );
                return;
            }
            $t = $this->promoteInts($lt, $rt);
            if ($t === Type::NONE) {
                $this->error('i64 与 u64 的值域没有共同整型，区间两端需显式强转到同一类型', $subject->pos);
                return;
            }
            $subject->type = $t;
            $this->declareLoopVar($s->valName, $t, $s->pos, $s);
            return;
        }

        // 数组迭代：for ($arr as [$k =>] $v)
        $at = $this->checkExpr($subject);
        if (!$this->table->isArray($at)) {
            $this->error(
                'for 迭代主体必须是数组（得到 ' . $this->table->displayName($at)
                . '；范围循环写 low..high as $i）',
                $subject->pos,
            );
            return;
        }
        if ($s->keyName !== null) {
            if ($s->keyName === $s->valName) {
                $this->error("循环变量 \${$s->keyName} 键与值不能同名", $s->pos);
            }
            $this->declareLoopVar($s->keyName, Type::I_INT, $s->pos, $s); // 下标恒为 int（规范 09 章）
        }
        $elem = $this->table->arrayElemOf($at);
        if ($this->table->isNullable($elem)) {
            $this->error('for 遍历可空元素数组暂不支持（?T 元素语义随阶段 8 内置方法一起落地）', $subject->pos);
            return;
        }
        $cls = $this->table->isClass($elem) ? $this->table->classByCode($elem) : null;
        if ($cls !== null && $cls->isStruct && $this->structHasHeapFields($cls)) {
            // 与 tasks.md 挂账一致：含堆字段 struct 数组的释放语义随阶段 8/9
            $this->error('for 遍历含堆字段 struct 元素的数组暂不支持（随阶段 8 一起落地）', $subject->pos);
            return;
        }
        $this->declareLoopVar($s->valName, $elem, $s->pos, $s);
    }

    /** struct 是否含需要引用计数的堆字段（与 Gen 侧 structNeedsRc 同判定，Checker 独立实现）。 */
    private function structHasHeapFields(\Tphp\Table\ClassSymbol $class): bool
    {
        foreach ($class->props as $prop) {
            if (!$prop->isStatic && $this->isHeapTypeCode($prop->type)) {
                return true;
            }
        }
        return false;
    }

    /** 堆类型判定（数组/接口/类；struct 递归看字段）。 */
    private function isHeapTypeCode(int $code): bool
    {
        if ($this->table->isArray($code) || $this->table->isInterface($code)) {
            return true;
        }
        if ($this->table->isClass($code)) {
            $c = $this->table->classByCode($code);
            if ($c === null) {
                return false;
            }
            return $c->isStruct ? $this->structHasHeapFields($c) : true;
        }
        return false;
    }

    /** 在循环作用域声明循环变量；引用捕获（盒子提升）与循环副本语义冲突，直接报错。 */
    private function declareLoopVar(string $name, int $type, ?\Tphp\Token\Pos $pos, ForStmt $s): void
    {
        if (isset($this->boxedNames[$name])) {
            $this->error(
                "for 循环变量 \${$name} 不支持引用捕获（循环变量是副本，见规范 09 章；"
                . '需要就地修改请按下标访问）',
                $pos,
            );
        }
        $this->scope->vars[$name] = new VarSymbol($name, $type, $pos);
    }

    private function requireBool(object $expr, string $what): void
    {
        $t = $this->checkExpr($expr);
        if (!$this->table->isBool($t)) {
            $this->error(
                "{$what}必须是 bool（得到 " . $this->table->displayName($t) . '）',
                $expr->pos,
            );
        }
    }
}
