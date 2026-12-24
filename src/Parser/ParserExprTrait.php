<?php

declare(strict_types=1);

namespace Tphp\Parser;

use Tphp\Ast\Expr;
use Tphp\Ast\Stmt;
use Tphp\Ast\stmt\ReturnStmt;
use Tphp\Ast\expr\ArrayLit;
use Tphp\Ast\expr\AssignExpr;
use Tphp\Ast\expr\BinaryExpr;
use Tphp\Ast\expr\BoolLit;
use Tphp\Ast\expr\CallExpr;
use Tphp\Ast\expr\CastExpr;
use Tphp\Ast\expr\CharLit;
use Tphp\Ast\expr\ClosureExpr;
use Tphp\Ast\expr\FloatLit;
use Tphp\Ast\expr\IfExpr;
use Tphp\Ast\expr\IndexExpr;
use Tphp\Ast\expr\InstanceOfExpr;
use Tphp\Ast\expr\IntLit;
use Tphp\Ast\expr\InterpStr;
use Tphp\Ast\expr\InvokeExpr;
use Tphp\Ast\expr\MatchArm;
use Tphp\Ast\expr\MatchExpr;
use Tphp\Ast\expr\MatchPattern;
use Tphp\Ast\expr\MethodCall;
use Tphp\Ast\expr\NameExpr;
use Tphp\Ast\expr\NewExpr;
use Tphp\Ast\expr\StructLit;
use Tphp\Ast\expr\NullLit;
use Tphp\Ast\expr\OrExpr;
use Tphp\Ast\expr\PlaceholderExpr;
use Tphp\Ast\expr\PostfixExpr;
use Tphp\Ast\expr\PropFetch;
use Tphp\Ast\expr\StaticCall;
use Tphp\Ast\expr\StaticConst;
use Tphp\Ast\expr\StaticProp;
use Tphp\Ast\expr\StrLit;
use Tphp\Ast\expr\TernaryExpr;
use Tphp\Ast\expr\ThisExpr;
use Tphp\Ast\expr\UnaryExpr;
use Tphp\Ast\expr\VarExpr;
use Tphp\Ast\expr\ForExpr;
use Tphp\Token\Pos;
use Tphp\Token\Token;
use Tphp\Token\TokenKind;

/**
 * 表达式解析（优先级爬升，规范 16 章 14 级优先级表）。
 *
 * 优先级从低到高：
 *   赋值(14) → 管道 |>(12) / or(13) → 三元(11) → ||(10) → &&(9)
 *   → == !=(8) → < > <= >= in !in(7) → + -(5) → * / %(4)
 *   → 前缀一元(2) → 后缀(1)
 * 已移除的运算符（位运算 / ** / . 拼接 / ?:）在出现处报错并给替代提示。
 */
trait ParserExprTrait
{
    private const ASSIGN_OPS = [
        TokenKind::Eq, TokenKind::PlusEq, TokenKind::MinusEq, TokenKind::StarEq,
        TokenKind::SlashEq, TokenKind::PercentEq, TokenKind::PowEq, TokenKind::DotEq,
        TokenKind::AmpEq, TokenKind::PipeEq, TokenKind::CaretEq, TokenKind::ShlEq,
        TokenKind::ShrEq,
    ];

    /** 规范 16 章未定义的复合赋值：出现即报错（保留在 ASSIGN_OPS 中以便定位与恢复）。 */
    private function rejectAssignMsg(TokenKind $kind): ?string
    {
        return match ($kind) {
            TokenKind::PowEq => '**= power assignment (spec 16: use a stdlib function)',
            TokenKind::DotEq => '.= string concatenation (spec 16: use + for string concatenation)',
            TokenKind::AmpEq => '&= bitwise assignment (spec 16: not yet introduced, use a stdlib function)',
            TokenKind::PipeEq => '|= bitwise assignment (spec 16: not yet introduced, use a stdlib function)',
            TokenKind::CaretEq => '^= bitwise assignment (spec 16: not yet introduced, use a stdlib function)',
            TokenKind::ShlEq => '<<= shift assignment (spec 16: not yet introduced)',
            TokenKind::ShrEq => '>>= shift assignment (spec 16: not yet introduced)',
            default => null,
        };
    }

    /** 管道右值解析深度：>0 时调用参数中的 ## 是占位符。 */
    private int $pipeRhsDepth = 0;

    public function parseExpr(): Expr
    {
        return $this->parseAssign();
    }

    private function parseAssign(): Expr
    {
        $left = $this->parsePipe();
        $kind = $this->peekKind();
        if (in_array($kind, self::ASSIGN_OPS, true)) {
            $rej = $this->rejectAssignMsg($kind);
            if ($rej !== null) {
                $this->errHere('unsupported ' . $rej);
                $this->next();
                $value = $this->parseAssign(); // 错误恢复：继续按赋值解析右值
                return $this->at(new AssignExpr(TokenKind::Eq, $left, $value), $left->pos);
            }
            $this->next();
            $this->checkAssignTarget($left);
            $value = $this->parseAssign(); // 右结合
            return $this->at(new AssignExpr($kind, $left, $value), $left->pos);
        }
        return $left;
    }

    private function checkAssignTarget(Expr $e): void
    {
        if (!$e instanceof VarExpr && !$e instanceof IndexExpr
            && !$e instanceof PropFetch && !$e instanceof StaticProp
            && !($e instanceof UnaryExpr && $e->op === TokenKind::Star)) {
            $this->errHere('assignment target must be a variable, array element, or property');
        }
    }

    /**
     * 管道：x |> f(a) → f(x, a)，左结合可链式。
     * 纯解析期脱糖：把左操作数插入右侧调用首参，语义与直接调用完全一致
     * （Checker / Gen 无感知，类型检查、or 错误传播、引用计数自动继承）。
     * or 兜底（优先级 13，低于管道）：expr or { ... } —— 只能紧跟整个表达式
     * （可能失败的表达式：调用/方法/静态/new/可空值），嵌在二元表达式中部 → 编译错误（规范 15 章）。
     */
    private function parsePipe(): Expr
    {
        $left = $this->parseTernary();
        while ($this->match(TokenKind::PipeRight)) {
            $this->pipeRhsDepth++;
            $rhs = $this->parseTernary();
            $this->pipeRhsDepth--;
            $left = $this->at($this->pipeInto($rhs, $left), $left->pos);
        }
        if ($this->is(TokenKind::KwOr) && $this->peekKindAt(1) === TokenKind::Lbrace) {
            if (!$this->orAttachable($left)) {
                $this->errHere('or cannot appear in the middle of an expression; wrap the entire or expression in parentheses (spec 15)');
            }
            $this->next(); // or
            $block = $this->parseBracedBlock(true); // 块体末分号可省（or { 0 } 形态，规范 15 章）
            $left = $this->at(new OrExpr($left, $block), $left->pos);
            // or 块之后不能再接成员访问（规范 15 章形式三）
            $nxt = $this->peekKind();
            if ($nxt === TokenKind::Arrow || $nxt === TokenKind::QuestionArrow
                || $nxt === TokenKind::DoubleColon) {
                $this->errHere('-> or :: cannot follow an or block (or is a fallback, not a pass-through; use ?-> to continue a nullable chain, spec 15)');
                $this->next();
            }
        }
        return $left;
    }

    /** or 左侧必须是「可能失败的表达式」的句法形态：调用/成员访问/下标/new/裸名，或完整三元
     *（规范 16 章：`$a ? $b : $c or { $d }` 解析为 `(三元) or`，or 在表达式末位即合法）。 */
    private function orAttachable(Expr $e): bool
    {
        return $e instanceof CallExpr || $e instanceof MethodCall || $e instanceof StaticCall
            || $e instanceof NewExpr || $e instanceof InvokeExpr || $e instanceof VarExpr
            || $e instanceof PropFetch || $e instanceof IndexExpr || $e instanceof TernaryExpr;
    }

    /** 把管道左值插入右侧调用首参；右侧必须是调用形式（or 块先解包再回包）。 */
    private function pipeInto(Expr $rhs, Expr $piped): Expr
    {
        if ($rhs instanceof OrExpr) {
            return new OrExpr($this->pipeInto($rhs->call, $piped), $rhs->block);
        }
        if ($rhs instanceof CallExpr) {
            return new CallExpr($rhs->name, $this->pipeFill($rhs->args, $piped));
        }
        if ($rhs instanceof MethodCall && $this->isSimpleReceiver($rhs->obj)) {
            return new MethodCall($rhs->obj, $rhs->name, $this->pipeFill($rhs->args, $piped));
        }
        if ($rhs instanceof StaticCall) {
            return new StaticCall($rhs->class, $rhs->method, $this->pipeFill($rhs->args, $piped));
        }
        if ($rhs instanceof InvokeExpr && $rhs->callee instanceof VarExpr) {
            return new InvokeExpr($rhs->callee, $this->pipeFill($rhs->args, $piped));
        }
        if ($rhs instanceof ClosureExpr) {
            return new InvokeExpr($rhs, [$piped]); // x |> (fn...) = 以 x 调用闭包
        }
        $this->errHere('the right side of |> must be a function call, method call, or static call');
        return $rhs;
    }

    /** 管道实参填充：## 占位符处插入左值（仅一次）；无占位符时默认插入首参。 */
    private function pipeFill(array $args, Expr $piped): array
    {
        $out = [];
        $filled = false;
        foreach ($args as $a) {
            if ($a instanceof PlaceholderExpr) {
                if ($filled) {
                    $this->errHere('placeholder ## may appear only once in a single pipe');
                }
                $out[] = $piped;
                $filled = true;
            } else {
                $out[] = $a;
            }
        }
        if (!$filled) {
            array_unshift($out, $piped);
        }
        return $out;
    }

    /** 管道方法接收者不得嵌套调用，避免管道值被求值两次。 */
    private function isSimpleReceiver(Expr $e): bool
    {
        return $e instanceof VarExpr || $e instanceof ThisExpr || $e instanceof StaticProp
            || ($e instanceof PropFetch && $this->isSimpleReceiver($e->obj));
    }

    private function parseTernary(): Expr
    {
        $cond = $this->parseBinary(1);
        if ($this->match(TokenKind::Question)) {
            if ($this->is(TokenKind::Colon)) {
                // ?: 省略中段（规范 16 章不支持的运算符）：报错并按完整三元恢复
                $this->errHere('?: ternary with omitted middle is not supported (write full ? :, spec 16)');
                $this->next(); // :
                return $this->parseTernary();
            }
            $then = $this->parseTernary();
            $this->expect(TokenKind::Colon, "':'");
            $else = $this->parseTernary();
            return $this->at(new TernaryExpr($cond, $then, $else), $cond->pos);
        }
        return $cond;
    }

    private function binPrec(TokenKind $kind): int
    {
        // 数字越大绑定越紧；对应规范 16 章级别：||10 < &&9 < ==8 < 比较7 < +−5 < * / %4
        // 位运算（| ^ & << >>）、. 拼接、** 已移除——出现处由 parseBinary 报错
        return match ($kind) {
            TokenKind::OrOr => 1,
            TokenKind::AndAnd => 2,
            TokenKind::EqEq, TokenKind::NotEq => 6,
            TokenKind::Lt, TokenKind::Gt, TokenKind::LtEq, TokenKind::GtEq,
            TokenKind::KwIn, TokenKind::NotIn => 7, // 成员判断与比较同级（规范 16 章优先级 7）
            TokenKind::Plus, TokenKind::Minus => 9,
            TokenKind::Star, TokenKind::Slash, TokenKind::Percent => 10,
            TokenKind::KwInstanceof => 11, // 高于乘除、低于前缀一元（PHP 优先级）
            default => 0,
        };
    }

    /** 规范 16 章已移除的二元运算符 → 报错文案（含替代写法提示）。 */
    private function rejectBinaryMsg(TokenKind $kind): ?string
    {
        return match ($kind) {
            TokenKind::Pipe => 'bitwise | is not supported (spec 16: not yet introduced, use a stdlib function)',
            TokenKind::Caret => 'bitwise ^ is not supported (spec 16: not yet introduced, use a stdlib function)',
            TokenKind::Amp => 'bitwise & is not supported (spec 16: not yet introduced, use a stdlib function; a lone & takes a reference)',
            TokenKind::Shl => 'bitwise << is not supported (spec 16: not yet introduced)',
            TokenKind::Shr => 'bitwise >> is not supported (spec 16: not yet introduced)',
            TokenKind::Dot => '. string concatenation is not supported (spec 16: use + for string concatenation)',
            TokenKind::Pow => '** power operator is not supported (spec 16: use a stdlib function)',
            default => null,
        };
    }

    private function parseBinary(int $minPrec): Expr
    {
        $left = $this->parseUnary();
        while (true) {
            // 左操作数后出现 `...`：表达式中把 `...` 当区间运算符误用
            // （规范 16 章易错点表：`0...n` 三个点不是区间）。
            // `f(...)` 一等可调用 / 可变参数前缀不经过此路径（前者 Ellipsis 在表达式起始位由 parsePostfix 处理，后者在参数表）。
            if ($this->peekKind() === TokenKind::Ellipsis) {
                $this->errHere('three dots is not a range (range is ..)');
                $this->next();
                continue;
            }
            // 已移除的运算符：报错并吞掉右操作数保持解析同步
            $rej = $this->rejectBinaryMsg($this->peekKind());
            if ($rej !== null) {
                $this->errHere($rej);
                $this->next();
                $this->parseUnary();
                continue;
            }
            // `!in` 成员判断：`!` 紧跟 `in` 组合为二元运算（优先级同比较，规范 16 章）；
            // 仅在比较级可用（minPrec > 7 时不得抢占更紧的上下文，如 `$a + $b !in $c`）
            if ($this->peekKind() === TokenKind::Not && $this->peekKindAt(1) === TokenKind::KwIn
                && $minPrec <= 7) {
                $this->next();
                $this->next();
                $right = $this->parseBinary(8);
                $left = $this->at(new BinaryExpr(TokenKind::NotIn, $left, $right), $left->pos);
                continue;
            }
            // `..` 区间不是普通表达式运算符：parseBinary 在此静默止步，
            // 由 for 范围 / match 范围模式显式消费；其他位置的悬空 `..`
            // 由调用方（语句层/实参表）给出明确报错
            $prec = $this->binPrec($this->peekKind());
            if ($prec === 0 || $prec < $minPrec) {
                return $left;
            }
            $op = $this->next()->kind;
            if ($op === TokenKind::KwInstanceof) {
                // 右侧是类型名而非表达式（$x instanceof $var 动态类名不支持）
                $left = $this->parseInstanceofRhs($left);
                continue;
            }
            $right = $this->parseBinary($prec + 1);
            $left = $this->at(new BinaryExpr($op, $left, $right), $left->pos);
        }
    }

    /** instanceof 右侧：类名 / 接口名（含 \ 限定与前导 \）。 */
    private function parseInstanceofRhs(Expr $left): Expr
    {
        if ($this->is(TokenKind::Var)) {
            $t = $this->peek();
            $this->errHere('the right side of instanceof must be a class or interface name (dynamic class names are not supported; AOT has no runtime type-table lookup)');
            $this->next();
            return $this->at(new InstanceOfExpr($left, '<error>'), $t->pos);
        }
        $nameTok = $this->expect(TokenKind::Ident, 'class or interface name');
        $name = $nameTok->lit;
        while ($this->is(TokenKind::Backslash)) {
            $this->next();
            $name .= '\\' . $this->expect(TokenKind::Ident, 'name')->lit;
        }
        return $this->at(new InstanceOfExpr($left, $this->resolveClassName($name)), $nameTok->pos);
    }

    private function parseUnary(): Expr
    {
        $kind = $this->peekKind();
        if ($kind === TokenKind::Amp) {
            // & 取地址（规范 18 章）：只许局部变量与数组元素（$var / $var[...]）
            $t = $this->next();
            $operand = $this->parseUnary();
            if (!($operand instanceof VarExpr) && !($operand instanceof IndexExpr)) {
                $this->errors->add('cannot take the address of this expression; only local variables and array elements are addressable (spec 18)', $t->pos);
            } elseif ($operand instanceof IndexExpr) {
                $base = $operand->base;
                while ($base instanceof IndexExpr) {
                    $base = $base->base;
                }
                if (!($base instanceof VarExpr)) {
                    $this->errors->add('cannot take the address of this expression; only local variables and array elements are addressable (spec 18)', $t->pos);
                }
            }
            return $this->at(new UnaryExpr(TokenKind::Amp, $operand), $t->pos);
        }
        if ($kind === TokenKind::Star) {
            // * 解引用（规范 18 章，表达式起始位；二元位仍是乘法）
            $t = $this->next();
            $operand = $this->parseUnary();
            return $this->at(new UnaryExpr(TokenKind::Star, $operand), $t->pos);
        }
        if (in_array($kind, [TokenKind::Minus, TokenKind::Plus, TokenKind::Not,
            TokenKind::Tilde, TokenKind::Inc, TokenKind::Dec], true)) {
            $t = $this->next();
            $operand = $this->parseUnary();
            return $this->at(new UnaryExpr($kind, $operand), $t->pos);
        }
        return $this->parsePostfix();
    }

    private function parsePostfix(): Expr
    {
        $e = $this->parsePrimary();
        while (true) {
            $kind = $this->peekKind();
            if ($kind === TokenKind::Lbracket) {
                $this->next();
                $index = null;
                if (!$this->is(TokenKind::Rbracket)) {
                    $index = $this->parseExpr();
                }
                $this->expect(TokenKind::Rbracket, "']'");
                $e = $this->at(new IndexExpr($e, $index), $e->pos);
                continue;
            }
            if ($kind === TokenKind::Arrow || $kind === TokenKind::QuestionArrow) {
                $this->next();
                $nullSafe = $kind === TokenKind::QuestionArrow;
                $name = $this->expect(TokenKind::Ident, 'property or method name')->lit;
                if ($this->match(TokenKind::Lparen)) {
                    $args = $this->parseArgs();
                    $e = $this->at(new MethodCall($e, $name, $args, $nullSafe), $e->pos);
                } else {
                    $e = $this->at(new PropFetch($e, $name, $nullSafe), $e->pos);
                }
                continue;
            }
            if ($kind === TokenKind::Inc || $kind === TokenKind::Dec) {
                $this->next();
                $e = $this->at(new PostfixExpr($kind, $e), $e->pos);
                continue;
            }
            // 调用/构造可带错误处理块：or 兜底挂接在 parsePipe（优先级 13，规范 15/16 章）
            if ($kind === TokenKind::Lparen && $e instanceof NameExpr) {
                $this->next();
                $args = $this->parseArgs();
                $e = $this->at(new CallExpr($e->name, $args), $e->pos);
                continue;
            }
            // struct 字面量（规范 17 章）：Point{x: 1.0, y: 2.0} / Point{1.0, 2.0}
            if ($kind === TokenKind::Lbrace && $e instanceof NameExpr) {
                $this->next();
                $e = $this->at($this->parseStructLitRest($e->name, $e->pos), $e->pos);
                continue;
            }
            // $f(args)：fn 类型变量调用
            if ($kind === TokenKind::Lparen && $e instanceof VarExpr) {
                $this->next();
                $args = $this->parseArgs();
                $e = $this->at(new InvokeExpr($e, $args), $e->pos);
                continue;
            }
            if ($kind === TokenKind::DoubleColon && $e instanceof NameExpr) {
                $this->next();
                $e = $this->parseStaticAccess($e->name, $e->pos);
                continue;
            }
            return $e;
        }
    }

    /** struct 字面量体（'{' 已消费）：name: expr, ... / expr, ... → '}'。 */
    private function parseStructLitRest(string $class, ?Pos $pos): StructLit
    {
        $fields = [];
        if (!$this->is(TokenKind::Rbrace)) {
            while (true) {
                $name = null;
                if ($this->peekKind() === TokenKind::Ident && $this->peekKindAt(1) === TokenKind::Colon) {
                    $name = $this->next()->lit;
                    $this->next(); // :
                }
                $fields[] = ['name' => $name, 'value' => $this->parseExpr()];
                if (!$this->match(TokenKind::Comma)) {
                    break;
                }
            }
        }
        $this->expect(TokenKind::Rbrace, "'}'");
        return new StructLit($class, $fields);
    }

    /** 闭包：function (params) [use ($a, &$b)] [: T] { body }。 */
    private function parseClosure(): ClosureExpr
    {
        $pos = $this->peek()->pos;
        $this->expect(TokenKind::KwFunction, "'function'");
        $params = $this->parseParamList();
        $this->rejectClosureRefParams($params);
        $captures = [];
        if ($this->match(TokenKind::KwUse)) {
            $this->expect(TokenKind::Lparen, "'('");
            if (!$this->is(TokenKind::Rparen)) {
                do {
                    $byRef = $this->match(TokenKind::Amp);
                    $name = substr($this->expect(TokenKind::Var, 'captured variable name')->lit, 1);
                    $captures[] = ['name' => $name, 'byRef' => $byRef];
                } while ($this->match(TokenKind::Comma));
            }
            $this->expect(TokenKind::Rparen, "')'");
        }
        $ret = $this->match(TokenKind::Colon) ? $this->parseReturnType() : null;
        $body = $this->parseBracedBlock();
        return $this->at(new ClosureExpr($params, $ret, $body, $captures), $pos);
    }

    /** 箭头闭包：fn (params) [: T] => expr | { body }（自动按值捕获自由变量）。 */
    private function parseArrowFn(): ClosureExpr
    {
        $pos = $this->peek()->pos;
        $this->expect(TokenKind::KwFn, "'fn'");
        $params = $this->parseParamList();
        $this->rejectClosureRefParams($params);
        $ret = $this->match(TokenKind::Colon) ? $this->parseReturnType() : null;
        $this->expect(TokenKind::FatArrow, "'=>'");
        if ($this->is(TokenKind::Lbrace)) {
            $body = $this->parseBracedBlock(true); // fn 块体：末表达式即返回值，分号可省（规范 04 章）
            return $this->at(new ClosureExpr($params, $ret, $body, [], true), $pos);
        }
        $expr = $this->parseTernary();
        $rs = new ReturnStmt($expr);
        $rs->pos = $expr->pos;
        return $this->at(new ClosureExpr($params, $ret, [$rs], [], true), $pos);
    }

    /** 闭包参数不支持引用：fn 类型签名（规范 04 章 fn(T): U）无法表达 &，按规范未定义处理。 */
    private function rejectClosureRefParams(array $params): void
    {
        foreach ($params as $p) {
            if ($p->byRef) {
                $this->errHere('closure parameters do not support references (fn type signatures cannot express &; undefined in spec 04/16)');
                return;
            }
        }
    }

    private function parseStaticAccess(string $class, ?Pos $pos): Expr
    {
        if ($this->peekKind() === TokenKind::Var) {
            $name = substr($this->next()->lit, 1);
            return $this->at(new StaticProp($class, $name), $pos);
        }
        $name = $this->expect(TokenKind::Ident, 'constant name / static property $name / method name')->lit;
        if ($this->match(TokenKind::Lparen)) {
            $args = $this->parseArgs();
            return $this->at(new StaticCall($class, $name, $args), $pos);
        }
        // 类常量：ClassName::NAME / self::NAME / parent::NAME
        return $this->at(new StaticConst($class, $name), $pos);
    }

    /** @return list<object> */
    private function parseArgs(): array
    {
        $args = [];
        if (!$this->is(TokenKind::Rparen)) {
            while (true) {
                if ($this->is(TokenKind::HashHash)) {
                    $t = $this->next();
                    if ($this->pipeRhsDepth === 0) {
                        $this->errHere('placeholder ## may only be used in call arguments on the right side of pipe |>');
                    }
                    if (!$this->is(TokenKind::Comma) && !$this->is(TokenKind::Rparen)) {
                        $this->errHere('placeholder ## must be followed by "," or ")"');
                    }
                    $args[] = $this->at(new PlaceholderExpr(), $t->pos);
                } else {
                    $args[] = $this->parseExpr();
                    $this->rejectDanglingRange();
                }
                if (!$this->match(TokenKind::Comma)) {
                    break;
                }
            }
        }
        $this->expect(TokenKind::Rparen, "')'");
        return $args;
    }

    /** 实参后悬空的 `..`（区间只能在 for/match 中使用，规范 16 章）。 */
    private function rejectDanglingRange(): void
    {
        if ($this->is(TokenKind::DotDot)) {
            $this->errHere('range .. may only be used in for range loops and match range patterns (spec 16)');
            $this->next();
        }
    }

    private function parsePrimary(): Expr
    {
        $t = $this->peek();
        switch ($t->kind) {
            case TokenKind::IntLit:
                $this->next();
                [$text, $value] = $this->normalizeInt($t->lit, $t->pos);
                return $this->at(new IntLit($text, $value), $t->pos);
            case TokenKind::FloatLit:
                $this->next();
                return $this->at(new FloatLit($t->lit, (float) $t->lit), $t->pos);
            case TokenKind::StrLit:
                $this->next();
                return $this->at(new StrLit($this->resolveSingleQuoted($t->lit)), $t->pos);
            case TokenKind::RawStrLit:
                $this->next();
                // heredoc 原文（规范 06 章 rule 4：不解释内嵌变量与转义符号）
                return $this->at(new StrLit($t->lit), $t->pos);
            case TokenKind::DStrLit:
                $this->next();
                return $this->parseInterpolated($t);
            case TokenKind::KwTrue:
                $this->next();
                return $this->at(new BoolLit(true), $t->pos);
            case TokenKind::KwFalse:
                $this->next();
                return $this->at(new BoolLit(false), $t->pos);
            case TokenKind::KwNull:
                $this->next();
                return $this->at(new NullLit(), $t->pos);
            case TokenKind::Var:
                $this->next();
                return $this->at(new VarExpr(substr($t->lit, 1)), $t->pos);
            case TokenKind::KwThis:
                $this->next();
                return $this->at(new ThisExpr(), $t->pos);
            case TokenKind::KwFunction:
                return $this->parseClosure();
            case TokenKind::KwFn:
                return $this->parseArrowFn();
            case TokenKind::KwIf:
                // if 表达式（规范 09 章）：值上下文，语句层 if 由 parseStmt 直接承接
                return $this->parseIfExpr();
            case TokenKind::KwMatch:
                // match 表达式（规范 09 章）；语句式经 ExprStmt 承载
                return $this->parseMatch();
            case TokenKind::KwFor:
                // for 表达式（规范 09 章）：值 = 循环体末表达式
                return $this->at(new ForExpr($this->parseFor()), $t->pos);
            case TokenKind::BacktickChar:
                // 反引号字符字面量 → 字符码 int（仅 match 范围模式合法，Checker 校验）
                $this->next();
                return $this->at(new CharLit(ord($t->lit)), $t->pos);
            case TokenKind::Ident:
                $this->next();
                // 限定名：Lib\Calc / \Lib\Calc（类引用 / FQ 函数调用 / FQ 常量）
                if ($this->is(TokenKind::Backslash)) {
                    $name = $t->lit;
                    while ($this->is(TokenKind::Backslash)) {
                        $this->next();
                        $name .= '\\' . $this->expect(TokenKind::Ident, 'name')->lit;
                    }
                    return $this->at(new NameExpr($name), $t->pos);
                }
                // 裸名按后续 Token 判定用途：调用 / 类静态访问 / 常量引用
                $nxt = $this->peekKind();
                if ($nxt === TokenKind::Lparen) {
                    return $this->at(new NameExpr($this->resolveFunctionName($t->lit)), $t->pos);
                }
                if ($nxt === TokenKind::DoubleColon) {
                    return $this->at(new NameExpr($this->resolveClassName($t->lit)), $t->pos);
                }
                return $this->at(new NameExpr($this->resolveConstName($t->lit)), $t->pos);
            case TokenKind::KwSelf:
            case TokenKind::KwParent:
            case TokenKind::KwStatic:
                $this->next();
                // 只为 self::/parent::/static:: 服务；裸关键字由 Checker 报错
                return $this->at(new NameExpr(match ($t->kind) {
                    TokenKind::KwSelf => 'self',
                    TokenKind::KwParent => 'parent',
                    default => 'static',
                }), $t->pos);
            case TokenKind::KwNew:
                $this->next();
                if ($this->is(TokenKind::KwClass)) {
                    // 匿名类 `new class {...}` 规范无（阶段 9 删除，#11）：报错并吞掉类体恢复
                    $this->next();
                    $this->errHere("anonymous class is not part of the language (spec 12): declare a named class and instantiate it");
                    while (!$this->is(TokenKind::Eof)) {
                        if ($this->is(TokenKind::Lbrace)) {
                            $depth = 0;
                            do {
                                if ($this->is(TokenKind::Lbrace)) {
                                    $depth++;
                                } elseif ($this->is(TokenKind::Rbrace)) {
                                    $depth--;
                                }
                                $this->next();
                            } while ($depth > 0 && !$this->is(TokenKind::Eof));
                            break;
                        }
                        $this->next();
                    }
                    return $this->at(new NullLit(), $t->pos); // 错误恢复占位值
                }
                $class = $this->resolveClassName($this->parseQualifiedName());
                $this->expect(TokenKind::Lparen, "'('");
                $args = $this->parseArgs();
                return $this->at(new NewExpr($class, $args), $t->pos);
            case TokenKind::Lbracket:
                return $this->parseArrayLit();
            case TokenKind::Lparen:
                if ($this->peekIsCast()) {
                    $this->next(); // (
                    $target = $this->parseTypeRef();
                    $this->expect(TokenKind::Rparen, "')'");
                    $operand = $this->parseUnary();
                    return $this->at(new CastExpr($target, $operand), $t->pos);
                }
                $this->next();
                $e = $this->parseExpr();
                $this->expect(TokenKind::Rparen, "')'");
                return $e;
            default:
                // 悬空的 `..`（表达式起点）：区间运算符只能在 for 范围与 match 范围模式中显式消费
                if ($t->kind === TokenKind::DotDot) {
                    $this->errHere('range .. may only be used in for range loops and match range patterns (spec 16)');
                    $this->next();
                    return $this->at(new NullLit(), $t->pos);
                }
                $this->errHere('unexpected token, expected expression');
                $this->next();
                return $this->at(new NullLit(), $t->pos);
        }
    }

    /** '(' 之后是不是强转类型（规范 16 章：数值 / string / bool，无类与数组）。 */
    private function peekIsCast(): bool
    {
        $nxt = $this->peekKindAt(1);
        // (&T) 指针强转（规范 18 章）：& + 单 token 类型 + )
        if ($nxt === TokenKind::Amp) {
            return $this->peekKindAt(2)->isTypeStart() && $this->peekKindAt(3) === TokenKind::Rparen;
        }
        return in_array($nxt, [TokenKind::KwInt, TokenKind::KwFloat, TokenKind::KwI8,
            TokenKind::KwI16, TokenKind::KwI32, TokenKind::KwI64, TokenKind::KwU8,
            TokenKind::KwU16, TokenKind::KwU32, TokenKind::KwU64, TokenKind::KwF32,
            TokenKind::KwF64, TokenKind::KwBool, TokenKind::KwString,
            TokenKind::KwVoidptr], true); // (voidptr)$p 同为指针强转（规范 18 章）
    }

    // ------------------------------------------------------- match / if 表达式

    /**
     * match（规范 09 章）：match (subject) { pattern[, pattern...] => body, ... }。
     * 分支体可选花括号：`{ 语句 }` 或裸表达式；else 分支兜底；允许尾逗号。
     */
    private function parseMatch(): MatchExpr
    {
        $this->expect(TokenKind::KwMatch, "'match'");
        $this->expect(TokenKind::Lparen, "'('");
        $subject = $this->parseExpr();
        $this->expect(TokenKind::Rparen, "')'");
        $this->expect(TokenKind::Lbrace, "'{'");

        $arms = [];
        $elseSeen = false;
        $elseArm = null;
        while (!$this->is(TokenKind::Rbrace) && !$this->is(TokenKind::Eof)) {
            $armPos = $this->peek()->pos;
            $patterns = [];
            while (true) {
                if ($this->match(TokenKind::KwElse)) {
                    $patterns[] = $this->at(new MatchPattern('else'), $armPos);
                    break;
                }
                $patterns[] = $this->parseMatchPattern();
                if (!$this->match(TokenKind::Comma)) {
                    break;
                }
            }
            $this->expect(TokenKind::FatArrow, "'=>'");
            if ($this->is(TokenKind::Lbrace)) {
                // 块体：普通语句；末分号可省（规范 09 章 `{ println("Windows") }`）
                $body = $this->parseBracedBlock(true);
            } else {
                // 裸表达式形式（规范 09 章："也可以不加花括号"）
                $expr = $this->parseExpr();
                $body = [$this->at(new \Tphp\Ast\stmt\ExprStmt($expr), $expr->pos)];
            }
            $arm = new MatchArm($patterns, $body);
            $arm->pos = $armPos;
            $arms[] = $arm;
            foreach ($patterns as $p) {
                if ($p->kind === 'else') {
                    if ($elseSeen) {
                        $this->errHere('match may have only one else branch');
                    }
                    if (count($patterns) > 1) {
                        $this->errHere('else cannot be combined with other patterns in the same branch (else is a standalone fallback branch)');
                    }
                    $elseSeen = true;
                    $elseArm = $arm;
                }
            }
            if (!$this->match(TokenKind::Comma)) {
                break;
            }
        }
        if ($elseArm !== null && $arms[count($arms) - 1] !== $elseArm) {
            $this->errors->add('the else branch of match must be the last branch', $elseArm->pos);
        }
        $this->expect(TokenKind::Rbrace, "'}'");
        return $this->at(new MatchExpr($subject, $arms), $subject->pos);
    }

    /**
     * match 分支模式（规范 09 章）：字面/常量/类名/范围。
     * 范围模式：low..high（反引号字符字面量或整型表达式，闭区间含两端）。
     * 裸 Ident 的「类名模式 vs 常量模式」歧义由 Checker 按名字解析结果判定。
     */
    private function parseMatchPattern(): MatchPattern
    {
        $t = $this->peek();
        $first = $this->parseExpr(); // 遇 .. 静默止步（区间由这里显式消费）
        if ($this->is(TokenKind::DotDot)) {
            $this->next();
            $second = $this->parseExpr();
            return $this->at(new MatchPattern('range', low: $first, high: $second), $t->pos);
        }
        return $this->at(new MatchPattern('lit', lit: $first), $t->pos);
    }

    /**
     * if 表达式（规范 09 章）：if (cond) { ...末表达式 } else { ...末表达式 }。
     * 值上下文必须有 else；else if / elseif 链脱糖为 else 块内的嵌套 if 表达式。
     * 分支块允许裸尾表达式（规范 09 章 `{ "even" }` 与 `{ println("x"); 42; }` 两种形态）。
     */
    private function parseIfExpr(): IfExpr
    {
        $this->expect(TokenKind::KwIf, "'if'");
        [$cond, $then, $else] = $this->parseIfExprHead();
        if ($else === null) {
            $this->errHere('if expression must have an else branch (no implicit fallback in value context)');
        }
        return $this->at(new IfExpr($cond, $then, $else), $cond->pos);
    }

    /** if 表达式的条件与分支体；else if / elseif 链在此递归脱糖。 @return array{Expr, list<Stmt>, ?list<Stmt>} */
    private function parseIfExprHead(): array
    {
        $this->expect(TokenKind::Lparen, "'('");
        $cond = $this->parseExpr();
        $this->expect(TokenKind::Rparen, "')'");
        $then = $this->parseBracedBlock(true);

        $else = null;
        if ($this->is(TokenKind::KwElseIf)
            || ($this->is(TokenKind::KwElse) && $this->peekKindAt(1) === TokenKind::KwIf)) {
            if ($this->is(TokenKind::KwElseIf)) {
                $this->next();
            } else {
                $this->next(); // else
                $this->next(); // if
            }
            [$c2, $t2, $e2] = $this->parseIfExprHead();
            $nested = $this->at(new IfExpr($c2, $t2, $e2), $c2->pos);
            $else = [$this->at(new \Tphp\Ast\stmt\ExprStmt($nested), $nested->pos)];
        } elseif ($this->match(TokenKind::KwElse)) {
            $else = $this->parseBracedBlock(true);
        }
        return [$cond, $then, $else];
    }

    private function parseArrayLit(): Expr
    {
        $start = $this->expect(TokenKind::Lbracket, "'['")->pos;
        $items = [];
        if (!$this->is(TokenKind::Rbracket)) {
            while (true) {
                $items[] = $this->parseExpr();
                if (!$this->match(TokenKind::Comma)) {
                    break;
                }
            }
        }
        $this->expect(TokenKind::Rbracket, "']'");
        return $this->at(new ArrayLit($items), $start);
    }

    // ------------------------------------------------------- 字面量与字符串

    /**
     * 归一化整数字面量：hex 保持原样（C 兼容），二进制/八进制转十进制，十进制剥前导零。
     *
     * 值域门禁：u64 是最宽整数类型，任何上下文都无法容纳超过其上限的值。
     * PHP int 只有 63 位精度，(int) 转换会静默饱和（9223372036854775808 → i64max），
     * 所以超界判定必须用数字串比较（IntLit::decGt），不能用 (int) 后的值。
     * bindec/octdec 对 >2^53 的返回浮点、(int) 再饱和——0b/0o 也必须手工换算。
     *
     * @return array{string, int} [进入 C 的字面文本, PHP 侧近似值（超 i64max 时饱和，仅诊断用）]
     */
    private function normalizeInt(string $lit, Pos $pos): array
    {
        $low = strtolower($lit);
        if (str_starts_with($low, '0x')) {
            // hex 保持原样进 C：超 u64 的十六进制字面量由 C 编译器按 C 规则报错
            return [strtolower($lit), (int) hexdec(substr($lit, 2))];
        }
        if (str_starts_with($low, '0b')) {
            $dec = $this->binStrToDec(substr($low, 2));
        } elseif (str_starts_with($low, '0o')) {
            $dec = $this->octStrToDec(substr($low, 2));
        } else {
            // 剥前导零：C 把 010 当八进制（010 = 8），本语言语义是十进制（见 (int) 值），
            // 文本透传会让 Gen 生成八进制字面量——必须归一化
            $dec = ltrim($low, '0');
            if ($dec === '') {
                $dec = '0';
            }
        }
        if ($dec !== '0' && IntLit::decGt($dec, '18446744073709551615')) {
            $this->errors->add('integer literal exceeds the u64 range (max 18446744073709551615)', $pos);
        }
        // 饱和值仅作诊断用（值域真伪由 Checker 按文本判定）；
        // 超过 i64max 的数字串不能直接 (int)——PHP 8 对 float-string 会发 Warning
        $v = IntLit::decGt($dec, '9223372036854775807') ? PHP_INT_MAX : (int) $dec;
        return [$dec, $v];
    }

    /** 二进制数字串 → 精确十进制串（逐位 dec*2+bit）。 */
    private function binStrToDec(string $bits): string
    {
        $dec = '0';
        $n = strlen($bits);
        for ($i = 0; $i < $n; $i++) {
            $dec = $this->decMulAdd($dec, 2, $bits[$i] === '1' ? 1 : 0);
        }
        return $dec;
    }

    /** 八进制数字串 → 精确十进制串（逐位 dec*8+digit）。 */
    private function octStrToDec(string $digits): string
    {
        $dec = '0';
        $n = strlen($digits);
        for ($i = 0; $i < $n; $i++) {
            $dec = $this->decMulAdd($dec, 8, (int) $digits[$i]);
        }
        return $dec;
    }

    /** 十进制串 × mul + add（schoolbook 逐位进位；mul ≤ 16，add < mul）。 */
    private function decMulAdd(string $dec, int $mul, int $add): string
    {
        $out = '';
        $carry = $add;
        for ($i = strlen($dec) - 1; $i >= 0; $i--) {
            $v = ((int) $dec[$i]) * $mul + $carry;
            $out .= (string) ($v % 10);
            $carry = intdiv($v, 10);
        }
        while ($carry > 0) {
            $out .= (string) ($carry % 10);
            $carry = intdiv($carry, 10);
        }
        // $out 是逆序数字；rtrim 去掉数值前导零后反转
        $rev = rtrim($out, '0');
        return $rev === '' ? '0' : strrev($rev);
    }

    private function resolveSingleQuoted(string $s): string
    {
        $out = '';
        $i = 0;
        $n = strlen($s);
        while ($i < $n) {
            $c = $s[$i];
            if ($c === '\\' && $i + 1 < $n && ($s[$i + 1] === "'" || $s[$i + 1] === '\\')) {
                $out .= $s[$i + 1];
                $i += 2;
                continue;
            }
            $out .= $c;
            $i++;
        }
        return $out;
    }

    /** 解析 $s[$i] 处的反斜杠转义（双引号串），原地推进 $i。 */
    private function resolveEscape(string $s, int &$i): string
    {
        $c = $s[$i + 1] ?? '';
        switch ($c) {
            case 'n': $i += 2; return "\n";
            case 'r': $i += 2; return "\r";
            case 't': $i += 2; return "\t";
            case 'v': $i += 2; return "\v";
            case 'f': $i += 2; return "\f";
            case '0': $i += 2; return "\0";
            case '\\': $i += 2; return '\\';
            case '"': $i += 2; return '"';
            case '$': $i += 2; return '$';
            case '{': $i += 2; return '{'; // 字面 {（规范 06 章：`\{` 转义）
            case '\'': $i += 2; return '\''; // 单引号（规范 06 章转义表：`\'` → `'`）
            default: $i += 1; return '\\'; // 未知转义保留反斜杠（PHP 行为）
        }
    }

    private function parseInterpolated(Token $t): Expr
    {
        $raw = $t->lit;
        // 引用捕获的闭包写入 PHPStan 不可见——声明处强制元素类型（否则
        // $buf 推断为字面量 ''、$parts 推断为 array{}，下游比较/类型检查全误报）
        /** @var list<string|Expr> $parts */
        $parts = [];
        /** @var string $buf */
        $buf = '';
        $i = 0;
        $n = strlen($raw);
        $flush = static function () use (&$parts, &$buf): void {
            if ($buf !== '') {
                $parts[] = $buf;
                $buf = '';
            }
        };

        while ($i < $n) {
            $c = $raw[$i];
            if ($c === '\\') {
                $buf .= $this->resolveEscape($raw, $i);
                continue;
            }
            if ($c === '$' && $i + 1 < $n && $this->isIdentStart($raw[$i + 1])) {
                $j = $i + 1;
                while ($j < $n && $this->isIdentChar($raw[$j])) {
                    $j++;
                }
                $name = substr($raw, $i + 1, $j - $i - 1);
                $flush();
                if ($name === 'this') {
                    $this->errors->add('$this cannot be interpolated bare; use {$this->prop}', $t->pos);
                } else {
                    $parts[] = $this->at(new VarExpr($name), $t->pos);
                }
                $i = $j;
                continue;
            }
            if ($c === '{' && ($raw[$i + 1] ?? '') === '$') {
                [$inner, $next] = $this->extractBraced($raw, $i);
                $flush();
                $parts[] = $this->parseSubExpr($inner, $t->pos);
                $i = $next;
                continue;
            }
            $buf .= $c;
            $i++;
        }
        $flush();

        if ($parts === []) {
            return $this->at(new StrLit(''), $t->pos);
        }
        // 全部是字面片段（无插值）→ 折叠为普通字符串字面量
        $allLiteral = true;
        foreach ($parts as $part) {
            if (!is_string($part)) {
                $allLiteral = false;
                break;
            }
        }
        if ($allLiteral) {
            return $this->at(new StrLit(implode('', $parts)), $t->pos);
        }
        return $this->at(new InterpStr($parts), $t->pos);
    }

    /** 提取 {$...} 的花括号内容，返回 [内容, 结束偏移]。 */
    private function extractBraced(string $raw, int $start): array
    {
        $depth = 0;
        $i = $start;
        $n = strlen($raw);
        while ($i < $n) {
            $c = $raw[$i];
            if ($c === "'" || $c === '"') {
                $q = $c;
                $i++;
                while ($i < $n && $raw[$i] !== $q) {
                    if ($raw[$i] === '\\') {
                        $i++;
                    }
                    $i++;
                }
                $i++;
                continue;
            }
            if ($c === '{') {
                $depth++;
            } elseif ($c === '}') {
                $depth--;
                if ($depth === 0) {
                    return [substr($raw, $start + 1, $i - $start - 1), $i + 1];
                }
            }
            $i++;
        }
        $this->errors->add('interpolation {$...} is missing closing }', $this->peek()->pos);
        return ['', $n];
    }
}
