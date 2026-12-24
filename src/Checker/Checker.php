<?php

declare(strict_types=1);

namespace Tphp\Checker;

use Tphp\Ast\Expr;
use Tphp\Ast\expr\ClosureExpr;
use Tphp\Ast\expr\FloatLit;
use Tphp\Ast\expr\IntLit;
use Tphp\Ast\expr\NullLit;
use Tphp\Ast\expr\UnaryExpr;
use Tphp\Ast\File;
use Tphp\Ast\expr\PropFetch;
use Tphp\Ast\expr\TernaryExpr;
use Tphp\Ast\expr\ThisExpr;
use Tphp\Ast\expr\VarExpr;
use Tphp\Ast\TypeRef;
use Tphp\Errors\Errors;
use Tphp\Table\ClassSymbol;
use Tphp\Table\FnSymbol;
use Tphp\Table\InterfaceSymbol;
use Tphp\Table\Scope;
use Tphp\Table\Table;
use Tphp\Table\VarSymbol;
use Tphp\Token\Pos;
use Tphp\Token\TokenKind;
use Tphp\Type\Type;

/**
 * 语义检查与类型标注。
 *
 * 两遍式：第一遍收集全部顶层符号（类/方法/函数），第二遍检查函数体，
 * 把类型编码回填到每个表达式节点。Gen 只消费标注结果，不再推断。
 */
final class Checker
{
    use CheckDeclTrait;
    use CheckStmtTrait;
    use CheckExprTrait;
    use CheckBuiltinMethodTrait;

    private ?ClassSymbol $curClass = null;
    private ?FnSymbol $curFn = null;
    private Scope $scope;

    private int $loopDepth = 0;
    private int $switchDepth = 0;

    /** @var array<string, true> 当前函数体内全部 use (&$var) 捕获名（预扫描，盒子声明判定用） */
    private array $boxedNames = [];

    /** 闭包嵌套深度：>0 表示正在检查闭包体（引用捕获禁止）。 */
    private int $closureDepth = 0;

    /** @var list<array{auto: bool, scope: Scope, node: object, containerFn: ?FnSymbol}> 闭包体检查上下文栈 */
    private array $closureCtx = [];

    /** 闭包签名预流动遍：只传播签名数据（错误丢弃），正式检查在其后。 */
    public bool $sigOnly = false;

    /** @var array<string, int> 当前函数体内的标签 → 词法块深度（goto 同函数校验用） */
    private array $curLabels = [];

    /** @var list<array{name: string, depth: int, pos: ?Pos}> 当前函数内待校验的 goto */
    private array $pendingGotos = [];

    /** 词法块深度（goto 跳入更深块的禁入校验用）。 */
    private int $blockDepth = 0;

    /** match 模式检查上下文：反引号字符字面量仅 match 范围模式合法（规范 09 章）。 */
    public bool $patternCtx = false;

    /** @var \SplObjectStorage<ClosureExpr, FnSymbol> 闭包字面量 → FnSymbol（跨两遍记忆化：类型码由参数声明决定，幂等） */
    private \SplObjectStorage $closureFns;

    /** or 兜底块嵌套深度（块内 error(...) 是规范的「改为 panic」写法，不作缺 ! 提示）。 */
    private int $orBlockDepth = 0;

    public function __construct(
        private readonly Table $table,
        private readonly Errors $errors,
        /** 已加载的安装库 ns 目录（lib/ 相对路径，如 Json/Mylib）——内建库激活判定用（如 use Json;）。 */
        private readonly array $loadedLibNs = [],
        /** 编译期条件目标（条件 extern 声明求值，规范 18 章 §4）。 */
        private readonly string $targetOs = 'windows',
        private readonly string $targetArch = 'x86_64',
        private readonly string $targetCc = 'tcc',
    ) {
        $this->scope = new Scope();
        $this->closureFns = new \SplObjectStorage();
    }

    /** @param list<File> $files */
    public function check(array $files, string $entryPath, bool $noMain = false): void
    {
        // C_ 前缀保留给互操作（规范 18 章）：命名空间各段不得以 C_ 开头
        foreach ($files as $file) {
            foreach (explode('\\', $file->namespace) as $seg) {
                if ($seg !== '' && str_starts_with($seg, 'C_')) {
                    $this->error("namespace segments starting with C_ are reserved for C interop (spec 18)", new Pos($file->path, 1, 1));
                }
            }
        }
        $this->collectClasses($files);
        $this->collectInterfaces($files);
        $this->collectEnums($files);
        $this->collectConsts($files);
        $this->collectMembers($files);
        $this->collectFunctions($files);
        if (!$noMain) {
            // 库模式（--no-main）不生成 main()，不要求入口
            $this->validateEntry($entryPath);
        }
        // 类型级引用环检测：类表（collect*）已完整，先建图供 checkBodies 内赋值点查询
        $this->buildCycleGraph();
        // 规范 17 章：struct 按值互包含（含可空字段——内联 tag 不引入指针）＝无限大小
        $this->checkStructValueCycles();
        $this->checkBodies($files);
        // 调用图环检测：收敛深度保护标记（Gen 据此决定 enter/leave 插桩）
        $this->table->markDepthGuards();
    }

    // ------------------------------------------------------------------ 辅助

    private function error(string $msg, ?Pos $pos): void
    {
        if ($this->sigOnly) {
            return; // 签名预流动遍：诊断丢弃，正式检查会重现
        }
        $this->errors->add($msg, $pos ?? new Pos('<unknown>', 1, 1));
    }

    /** 解析类型引用为类型码。 */
    private function resolveTypeRef(TypeRef $ref): int
    {
        // self 返回类型：方法声明的返回类型 = 声明类（: self 链式返回）
        if ($ref->name === 'self') {
            if ($this->curClass === null) {
                $this->error('self type can only be used in class method declarations', $ref->pos);
                return Type::NONE;
            }
            return $this->curClass->code;
        }
        if ($ref->name === 'fn' || $ref->name === 'cfun') {
            // fn(T, U): R / cfun(T, U): R 函数类型（cfun = 单字 C 函数指针，规范 18 章）
            $params = [];
            foreach ($ref->fnParams ?? [] as $p) {
                $pc = $this->resolveTypeRef($p);
                if ($pc === Type::NONE || $pc === Type::I_VOID) {
                    $this->error('parameter type of a function type is invalid (must not be void)', $p->pos);
                    return Type::NONE;
                }
                $params[] = $pc;
            }
            $ret = $ref->fnRet !== null ? $this->resolveTypeRef($ref->fnRet) : Type::I_VOID;
            if ($ret === Type::NONE) {
                return Type::NONE;
            }
            $code = $ref->name === 'cfun'
                ? $this->table->cfunTypeOf($params, $ret)
                : $this->table->fnTypeOf($params, $ret);
            return $ref->nullable ? $this->table->nullableOf($code) : $code;
        }
        if ($ref->name === 'array') {
            if ($ref->elem === null) {
                return Type::I_ARRAY;
            }
            $elem = $this->resolveTypeRef($ref->elem);
            if ($elem === Type::NONE || $elem === Type::I_VOID) {
                $this->error('element type of T[] is invalid', $ref->pos);
                return Type::NONE;
            }
            if ($this->table->isWeak($elem)) {
                $this->error('weak<T> cannot be an array element (store the weak observer in a class field or local variable)', $ref->pos);
                return Type::NONE;
            }
            $code = $this->table->arrayOf($elem);
            return $ref->nullable ? $this->table->nullableOf($code) : $code;
        }
        // &T 指针类型（规范 18 章）
        if ($ref->name === '&') {
            if ($ref->elem === null) {
                return Type::NONE;
            }
            $elem = $this->resolveTypeRef($ref->elem);
            if ($elem === Type::NONE || $elem === Type::I_VOID) {
                $this->error('pointer target type is invalid', $ref->pos);
                return Type::NONE;
            }
            if ($this->table->isNullable($elem)) {
                $this->error('pointer target cannot be a nullable type (?T is the nullable form: ?&T, spec 18)', $ref->pos);
                return Type::NONE;
            }
            $code = $this->table->ptrTo($elem);
            return $ref->nullable ? $this->table->nullableOf($code) : $code;
        }
        // weak<T> 弱引用：目标必须是具体类（第一期边界：接口/数组/内置不支持）
        if ($ref->name === 'weak') {
            if ($ref->elem === null) {
                return Type::NONE;
            }
            $elem = $this->resolveTypeRef($ref->elem);
            if ($elem === Type::NONE || $elem === Type::I_VOID) {
                $this->error('weak<T> target type is invalid', $ref->pos);
                return Type::NONE;
            }
            if (!$this->table->isClass($elem) || $this->table->classByCode($elem)?->isStruct) {
                $this->error('weak<T> target must be a class (struct/interface/array are not supported)', $ref->pos);
                return Type::NONE;
            }
            $code = $this->table->weakOf($elem);
            return $ref->nullable ? $this->table->nullableOf($code) : $code;
        }
        // C_ 前缀句柄类型（规范 18 章）：不透明，与 voidptr 同表示
        if (str_starts_with($ref->name, 'C_')) {
            $code = Type::I_CHANDLE;
            return $ref->nullable ? $this->table->nullableOf($code) : $code;
        }
        $code = $this->table->findNamed($ref->name);
        if ($code === null) {
            $class = $this->table->classes[$ref->name] ?? null;
            if ($class !== null) {
                $code = $class->code;
            } else {
                $iface = $this->table->ifaces[$ref->name] ?? null;
                if ($iface !== null) {
                    $code = $iface->code;
                }
            }
        }
        if ($code === null) {
            if ($ref->name !== '<error>') {
                $this->error("unknown type '{$ref->name}'", $ref->pos);
            }
            return Type::NONE;
        }
        if ($ref->nullable) {
            // ?void 解析层已报错，这里不再重复；?null 不存在（null 是字面量不是类型）
            if ($code === Type::I_VOID) {
                return Type::NONE;
            }
            if ($this->table->isWeak($code)) {
                $this->error('?weak<T> is invalid (weak observers are already null-on-death, just declare weak<T>)', $ref->pos);
                return Type::NONE;
            }
            return $this->table->nullableOf($code);
        }
        return $code;
    }

    /** 赋值/传参/返回的兼容性判定（规范 14 章赋值方向表 + 05 章数值域）。 */
    private function assignable(int $dst, int $src): bool
    {
        if ($dst === $src) {
            return true;
        }
        $t = $this->table;
        // null 字面量 → ?T；weak<T> 同样可收（弱观察者本身即"死即 null"语义：null = 空观察者，
        // 而 ?weak<T> 非法——不在此放行则空观察者无法表达，运行时 weak hold/drop/live 均 NULL 安全）
        if ($src === Type::I_NULL) {
            return $t->isNullable($dst) || $t->isWeak($dst);
        }
        // weak<T>：weak←weak（同元素）、weak←T（提升为弱观察）；
        // T←weak 禁止（须 upgrade）
        if ($t->isWeak($dst)) {
            if ($t->isWeak($src)) {
                return $t->weakElemOf($dst) === $t->weakElemOf($src)
                    || $this->isSubclassElem($t, $t->weakElemOf($src), $t->weakElemOf($dst));
            }
            if ($t->isClass($src)) {
                return $t->weakElemOf($dst) === $src || $this->isSubclassElem($t, $src, $t->weakElemOf($dst));
            }
            return false;
        }
        if ($t->isWeak($src)) {
            return false; // T ← weak<T>：必须显式 upgrade() 判活取强引用（规范 14 章）
        }
        // 指针族（voidptr / C_ 句柄 / &T）表示相同，互赋免转换（规范 18 章：
        // C 侧 void* 参数与 T* 实参本就隐式互通）
        $dn = $t->nullableElemOf($dst);
        $sn = $t->nullableElemOf($src);
        $db = $dn !== Type::NONE ? $dn : $dst;
        $sb = $sn !== Type::NONE ? $sn : $src;
        if ($t->isBarePtr($db) && $t->isBarePtr($sb)) {
            return true;
        }
        $dstN = $t->nullableElemOf($dst);
        $srcN = $t->nullableElemOf($src);
        // ?X ← ?Y：元素间兼容即可（含 ?X ← ?X 同码提前返回）
        if ($dstN !== Type::NONE && $srcN !== Type::NONE) {
            return $this->assignable($dstN, $srcN);
        }
        // ?X ← X：自动提升（T 的值 → ?T 变量）
        if ($dstN !== Type::NONE) {
            return $this->assignable($dstN, $src);
        }
        // X ← ?Y 禁止：必须先判空收窄（规范 14 章）
        if ($srcN !== Type::NONE) {
            return false;
        }
        // 空数组字面量可赋给任何 T[]
        if ($src === Type::I_ARRAY && $t->isArray($dst)) {
            return true;
        }
        // 数值：源值域 ⊆ 目标值域（整数→浮点视为可容纳）
        if ($t->isNumeric($dst) && $t->isNumeric($src)) {
            return $this->narrowableNumeric($dst, $src);
        }
        // fn / cfun 类型：签名完全一致（不变型）
        if (($t->isFnType($dst) && $t->isFnType($src))
            || ($t->isCfunType($dst) && $t->isCfunType($src))) {
            return $t->fnSigEqual($dst, $src);
        }
        if ($t->isClass($dst) && $t->isClass($src)) {
            $sc = $t->classByCode($src);
            return $sc !== null && $sc->isSubclassOf($t->classByCode($dst));
        }
        // 类 → 其实现的接口；接口 → 其父接口
        if ($t->isInterface($dst)) {
            $di = $t->interfaceByCode($dst);
            if ($t->isClass($src)) {
                $sc = $t->classByCode($src);
                if ($sc === null) {
                    return false;
                }
                if ($sc->isStruct) {
                    // struct → 接口装箱（规范 17 章）：implements 静态可判
                    return $di !== null && $this->classImplements($sc, $di);
                }
                return $di !== null && $this->classImplements($sc, $di);
            }
            if ($t->isInterface($src)) {
                $si = $t->interfaceByCode($src);
                return $si !== null && $di !== null && $si->isSubinterfaceOf($di);
            }
        }
        return false;
    }

    /** 隐式数值赋值：整数族按位宽与符号收纳，浮点只放宽。 */
    private function narrowableNumeric(int $dst, int $src): bool
    {
        $t = $this->table;
        if ($t->isFloatLike($dst)) {
            return true; // 整数/浮点 → 更宽浮点（f32 ← 整数与 f32；f64 ← 一切数值）
        }
        if ($t->isFloatLike($src)) {
            return false; // 浮点 → 整数必须显式 (T)
        }
        $bitsDst = self::INT_BITS[$dst];
        $bitsSrc = self::INT_BITS[$src];
        $signedDst = $dst <= Type::I_I64;
        $signedSrc = $src <= Type::I_I64;
        if ($signedDst === $signedSrc) {
            return $bitsDst >= $bitsSrc;
        }
        // 无符号 → 有符号：有符号位宽必须严格大于（u8→i16 ✓；u8→i8 ✗；u32→i64 ✓）
        return $signedDst && $bitsDst > $bitsSrc;
    }

    /** 各整型的位宽（符号由是否 ≤ I_I64 判定）。 */
    private const INT_BITS = [
        Type::I_I8 => 8, Type::I_I16 => 16, Type::I_I32 => 32, Type::I_I64 => 64,
        Type::I_U8 => 8, Type::I_U16 => 16, Type::I_U32 => 32, Type::I_U64 => 64,
    ];

    /** 表达式侧的兼容性判定：字面量按编译期取值豁免（无误差传播）。 */
    private function assignableExpr(int $dst, Expr $src): bool
    {
        // error(...) 永不返回（规范 15 章），可与任何类型兼容（or 块尾 / 赋值右侧）
        if ($src instanceof \Tphp\Ast\expr\CallExpr && $src->never) {
            return true;
        }
        if ($this->assignable($dst, $src->type)) {
            return true;
        }
        if ($dst === Type::I_F32 && $src->type === Type::I_F64 && $this->isFloatLiteral($src)) {
            return true; // f64 浮点字面量 → f32（编译期取值）
        }
        // 整数字面量按值域吸附：u16 $x = 300、i8 $y = -100（规范 03 章按值检查）；
        // 文本判定优先（u64 段 PHP int 装不下，饱和值会误判），hex/非字面量回退 intLiteralValue 路径
        $litFit = $this->intLiteralTextFits($src, $dst);
        if ($litFit === true) {
            return true;
        }
        if ($litFit === null) {
            $v = $this->intLiteralValue($src);
            if ($v !== null && $this->table->isIntLike($dst) && $this->intLiteralFits($v, $dst)) {
                return true;
            }
        }
        return false;
    }

    /** 浮点字面量（含两个分支均为浮点字面量的三元表达式）。 */
    private function isFloatLiteral(Expr $e): bool
    {
        if ($e instanceof FloatLit) {
            return true;
        }
        return $e instanceof TernaryExpr && $e->then instanceof FloatLit && $e->else instanceof FloatLit;
    }

    /** f64 → f32 收窄被拒绝时的提示。 */
    private function narrowHint(int $dst, int $src): string
    {
        return $dst === Type::I_F32 && $src === Type::I_F64
            ? '(f64 → f32 loses precision, an explicit (f32) cast is required)'
            : '';
    }

    /** null/可空值赋给非空类型被拒绝时的提示（规范 14 章赋值方向表）。 */
    private function nullAssignHint(int $dst, Expr $value): string
    {
        $dn = $this->table->displayName($dst);
        if ($value instanceof NullLit && !$this->table->isNullable($dst)) {
            return '(null cannot be assigned to ' . $dn . ', declare it as ?' . $dn . ')';
        }
        if ($this->table->isNullable($value->type) && !$this->table->isNullable($dst)) {
            return '(nullable value must be null-checked and narrowed before assignment to ' . $dn . ')';
        }
        return '';
    }

    /** return 处 null/可空值被非空签名拒绝时的提示（规范 14 章）：指路 ?T 或判空收窄。 */
    private function returnNullHint(int $dst, Expr $value): string
    {
        if ($this->table->isNullable($dst)) {
            return '';
        }
        $dn = $this->table->displayName($dst);
        if ($value instanceof NullLit) {
            return ' (null is only a valid result of a ?' . $dn . ' function; declare the return type as ?'
                . $dn . ' or return a concrete value, spec 14)';
        }
        if ($this->table->isNullable($value->type)) {
            return ' (the value is ' . $this->table->displayName($value->type)
                . ': null-check and narrow it before return, or declare the return type as ?' . $dn . ', spec 14)';
        }
        return '';
    }

    /** 直接自引用（$o->f = $o / $this->f = $this）必然形成引用循环，给出告警。 */
    private function warnSelfCycle(Expr $target, Expr $value): void
    {
        if (!$target instanceof PropFetch) {
            return;
        }
        $obj = $target->obj;
        if ($obj instanceof VarExpr && $value instanceof VarExpr && $obj->name === $value->name) {
            $this->errors->warn(
                "field assignment creates a self-referencing cycle (\${$value->name}->{$target->name} = \${$value->name}): "
                . 'reference counting cannot reclaim cyclic references, the object will leak (see doc/guide/memory.md)',
                $value->pos,
            );
        } elseif ($obj instanceof ThisExpr && $value instanceof ThisExpr) {
            $this->errors->warn(
                "field assignment creates a self-referencing cycle (\$this->{$target->name} = \$this): "
                . 'reference counting cannot reclaim cyclic references, the object will leak (see doc/guide/memory.md)',
                $value->pos,
            );
        }
    }

    // ------------------------------------------------------------------ 类型级引用环检测
    //
    // 纯编译期、零运行时（TODO 2026-12-12 方案 + 继承/接口展开规则）：
    // 类表构建字段类型图 → Tarjan SCC → 赋值点对「接收者类型 ↔ 右值类型」
    // 互相可达时告警。规则：?T 仍是强边（可空不断环）、weak<T> 不入边、
    // T[] 取元素、字段类型展开到其子类/实现类（存入的可能是子类实例）、
    // 子类出边含祖先字段。是 warning 不是 error——类型可达 ≠ 运行时必然成环
    // （控制流可能单向、赋值后可断开），硬禁会误伤合法代码。

    /** @var array<int, array<int, string>> 类型码 → [目标类型码 → 字段名]（BFS 环路径文案用） */
    private array $cyEdges = [];

    /** @var array<int, int> 类型码 → SCC id */
    private array $cyScc = [];

    /** @var array<int, int> SCC id → 成员数 */
    private array $cySccSize = [];

    /** @var array<int, bool> SCC id → 是否含自环（A 字段类型为 A） */
    private array $cySelfLoop = [];

    /** @var array<int, array<int, true>> 接口类型码 → 实现类码集（字段接口展开 + 可能类集查询用） */
    private array $cyImplOf = [];

    /** @var array<int, int> Tarjan：类型码 → 搜索序号 */
    private array $cyIdx = [];

    /** @var array<int, int> Tarjan：类型码 → lowlink */
    private array $cyLow = [];

    /** @var array<int, bool> Tarjan：类型码是否在栈上 */
    private array $cyOnStack = [];

    /** @var list<int> Tarjan：SCC 栈 */
    private array $cyStack = [];

    private int $cyN = 0;

    private bool $cyReady = false;

    /**
     * 规范 17 章：struct 按值包含自身 / 互相包含（含可空字段——?T 内联 tag 不引入指针）
     * = 无限大小，编译错误。数组字段是堆指针（元素布局运行期决定），不构成按值边；
     * 类字段是引用，同样不入图。
     */
    private function checkStructValueCycles(): void
    {
        $state = []; // code => 0 未访 / 1 在栈 / 2 完成
        $reported = [];
        $visit = function (int $code) use (&$visit, &$state, &$reported): void {
            $state[$code] = 1;
            $cls = $this->table->classByCode($code);
            if ($cls === null) {
                $state[$code] = 2;
                return;
            }
            foreach ($cls->props as $prop) {
                if ($prop->isStatic) {
                    continue;
                }
                $t = $prop->type;
                if ($this->table->isNullable($t)) {
                    $t = $this->table->nullableElemOf($t);
                }
                if (!$this->table->isClass($t)) {
                    continue;
                }
                $dep = $this->table->classByCode($t);
                if ($dep === null || !$dep->isStruct) {
                    continue;
                }
                if (($state[$t] ?? 0) === 1) {
                    $key = $t . ':' . $prop->name . ':' . $prop->pos?->line;
                    if (!isset($reported[$key])) {
                        $reported[$key] = true;
                        if ($t === $code) {
                            $this->error(
                                "struct field \${$prop->name} cannot contain its own type by value"
                                . ' (nullable ?T is an inline tag, still infinite size, spec 17)',
                                $prop->pos,
                            );
                        } else {
                            $this->error(
                                "struct '{$cls->name}' and struct '{$dep->name}' contain each other by value"
                                . ' (indirect recursion has infinite size, spec 17)',
                                $prop->pos,
                            );
                        }
                    }
                    continue;
                }
                if (($state[$t] ?? 0) === 0) {
                    $visit($t);
                }
            }
            $state[$code] = 2;
        };
        foreach ($this->table->classes as $cls) {
            if ($cls->isStruct && ($state[$cls->code] ?? 0) === 0) {
                $visit($cls->code);
            }
        }
    }

    /** 类表完整后建图（check() 在 checkBodies 前调用；sigOnly 双遍幂等——每遍重置）。 */
    private function buildCycleGraph(): void
    {
        $this->cyEdges = [];
        $this->cyScc = [];
        $this->cySccSize = [];
        $this->cySelfLoop = [];
        $this->cyIdx = [];
        $this->cyLow = [];
        $this->cyOnStack = [];
        $this->cyStack = [];
        $this->cyN = 0;
        $this->cyReady = false;

        $classes = $this->table->classes;

        // 接口 → 实现类反查：实现类沿继承链的全部 implements，接口取 extendsClosure
        $impl = [];
        foreach ($classes as $cls) {
            if ($cls->isEnum) {
                continue;
            }
            for ($c = $cls; $c !== null; $c = $c->parent) {
                foreach ($c->implements as $iface) {
                    foreach ($iface->extendsClosure() as $ic) {
                        $impl[$ic->code][$cls->code] = true;
                    }
                }
            }
        }
        $this->cyImplOf = $impl;

        // 字段边：每个类沿继承链收集全部字段（子类出边含祖先字段）
        foreach ($classes as $cls) {
            if ($cls->isEnum) {
                continue;
            }
            for ($c = $cls; $c !== null; $c = $c->parent) {
                foreach ($c->props as $prop) {
                    $this->cycleAddEdges($cls->code, $prop->type, $prop->name, $classes, $impl);
                }
            }
        }

        // Tarjan SCC
        foreach ($classes as $cls) {
            if (!$cls->isEnum && !isset($this->cyIdx[$cls->code])) {
                $this->cycleTarjan($cls->code);
            }
        }
        foreach ($this->cyEdges as $from => $tos) {
            if (isset($tos[$from])) {
                $s = $this->cyScc[$from] ?? null;
                if ($s !== null) {
                    $this->cySelfLoop[$s] = true;
                }
            }
        }
        $this->cyReady = true;
    }

    /** 按字段声明类型加边（剥 ?T / T[]，weak 不入图，接口/子类展开）。 */
    private function cycleAddEdges(int $from, int $type, string $field, array $classes, array $impl): void
    {
        $t = $type;
        for (;;) {
            if ($this->table->isWeak($t)) {
                return; // weak<T> 不计数——无强边
            }
            if ($this->table->isNullable($t)) {
                $t = $this->table->nullableElemOf($t);
                continue;
            }
            if ($this->table->isArray($t)) {
                $t = $this->table->arrayElemOf($t);
                continue;
            }
            break;
        }
        if ($this->table->isInterface($t)) {
            foreach (array_keys($impl[$t] ?? []) as $icode) {
                $this->cycleEdge($from, $icode, $field);
            }
            return;
        }
        $cls = $this->table->classByCode($t);
        if ($cls === null || $cls->isEnum) {
            return; // 裸值 / 枚举无字段存储
        }
        $this->cycleEdge($from, $t, $field);
        if ($cls->isStruct) {
            return; // struct 无子类
        }
        foreach ($classes as $sub) {
            if ($sub->code !== $t && !$sub->isEnum && $sub->isSubclassOf($cls)) {
                // 存入的可能是子类实例——其新增字段也被间接持有
                $this->cycleEdge($from, $sub->code, $field);
            }
        }
    }

    private function cycleEdge(int $from, int $to, string $field): void
    {
        $this->cyEdges[$from][$to] ??= $field; // 保留首条边（BFS 文案取其字段名）
    }

    private function cycleTarjan(int $v): void
    {
        $this->cyIdx[$v] = $this->cyLow[$v] = $this->cyN++;
        $this->cyStack[] = $v;
        $this->cyOnStack[$v] = true;
        foreach ($this->cyEdges[$v] ?? [] as $w => $_) {
            if (!isset($this->cyIdx[$w])) {
                $this->cycleTarjan($w);
                $this->cyLow[$v] = min($this->cyLow[$v], $this->cyLow[$w]);
            } elseif ($this->cyOnStack[$w] ?? false) {
                $this->cyLow[$v] = min($this->cyLow[$v], $this->cyIdx[$w]);
            }
        }
        if ($this->cyLow[$v] === $this->cyIdx[$v]) {
            $members = [];
            do {
                $w = array_pop($this->cyStack);
                $this->cyOnStack[$w] = false;
                $members[] = $w;
            } while ($w !== $v);
            $id = count($this->cySccSize);
            $this->cySccSize[$id] = count($members);
            foreach ($members as $m) {
                $this->cyScc[$m] = $id;
            }
        }
    }

    /** 类型码 → 运行时可能的类码集（剥壳后：类∪子类 / 接口→实现类；无强引用返回空）。 */
    private function cyclePossible(int $type): array
    {
        $t = $type;
        for (;;) {
            if ($this->table->isWeak($t)) {
                return [];
            }
            if ($this->table->isNullable($t)) {
                $t = $this->table->nullableElemOf($t);
                continue;
            }
            if ($this->table->isArray($t)) {
                $t = $this->table->arrayElemOf($t);
                continue;
            }
            break;
        }
        if ($this->table->isInterface($t)) {
            return array_map('intval', array_keys($this->cyImplOf[$t] ?? []));
        }
        $cls = $this->table->classByCode($t);
        if ($cls === null || $cls->isEnum) {
            return [];
        }
        $out = [];
        foreach ($this->table->classes as $sub) {
            if (!$sub->isEnum && $sub->isSubclassOf($cls)) {
                $out[] = $sub->code;
            }
        }
        return $out;
    }

    /**
     * 赋值点告警：接收者类型与右值类型在类型图上互相可达 → 可能形成引用环。
     * 与 warnSelfCycle 互补：自引用（同变量/双 this）由其负责，本规则查不同变量。
     */
    private function warnCycle(Expr $target, Expr $value, int $vt, int $targetType): void
    {
        if ($this->sigOnly || !$this->cyReady || !$target instanceof PropFetch) {
            return; // 签名静默遍不产出诊断；图未就绪/非字段赋值不查
        }
        $obj = $target->obj;
        if (($obj instanceof VarExpr && $value instanceof VarExpr && $obj->name === $value->name)
            || ($obj instanceof ThisExpr && $value instanceof ThisExpr)) {
            return; // 与 warnSelfCycle 重叠——由其负责
        }
        // 接收者限简单变量 / $this（链式接收者 $a->b->c = 保守跳过，见 memory.md 边界）
        if ($obj instanceof VarExpr) {
            $sym = $this->scope->find($obj->name);
            if ($sym === null) {
                return;
            }
            $rt = $sym->type;
        } elseif ($obj instanceof ThisExpr) {
            if ($this->curClass === null) {
                return;
            }
            $rt = $this->curClass->code;
        } else {
            return;
        }
        if ($this->table->isWeak($targetType)) {
            return; // weak 字段写入不产生强引用——不查
        }
        foreach ($this->cyclePossible($rt) as $r) {
            foreach ($this->cyclePossible($vt) as $v) {
                $s = $this->cyScc[$r] ?? -1;
                if ($s < 0 || $s !== ($this->cyScc[$v] ?? -2)) {
                    continue;
                }
                if (($this->cySccSize[$s] ?? 0) <= 1 && !($this->cySelfLoop[$s] ?? false)) {
                    continue; // 单成员且无自环——无环
                }
                $this->errors->warn(
                    'field assignment may create a reference cycle (' . $this->cyclePath($r, $v) . '): '
                    . 'reference counting cannot reclaim cyclic references — use weak<T> to break the cycle '
                    . '(spec 14; see doc/guide/memory.md)',
                    $value->pos,
                );
                return; // 每个赋值点最多一条
            }
        }
    }

    /** 环路径文案：r →…→ v →…→ r（"A --f--> B --g--> A"）。 */
    private function cyclePath(int $r, int $v): string
    {
        $segs = [];
        $p1 = $this->cycleBfs($r, $v);
        if ($p1 === null) {
            return $this->table->displayName($r);
        }
        foreach ($p1 as $e) {
            $segs[] = $this->table->displayName($e[0]) . ' --' . $e[2] . '--> ' . $this->table->displayName($e[1]);
        }
        if ($r !== $v) {
            $p2 = $this->cycleBfs($v, $r);
            if ($p2 !== null) {
                foreach ($p2 as $e) {
                    $segs[] = $this->table->displayName($e[0]) . ' --' . $e[2] . '--> ' . $this->table->displayName($e[1]);
                }
            }
        }
        return implode(' ', $segs);
    }

    /**
     * BFS 求 s → t 的最短边路径（list<[from, to, field]>）。
     * s === t 时求非平凡环（先走一步再回到 s）。
     */
    private function cycleBfs(int $s, int $t): ?array
    {
        if ($s === $t) {
            foreach ($this->cyEdges[$s] ?? [] as $n => $f) {
                $p = $this->cycleBfs2($n, $s);
                if ($p !== null) {
                    return array_merge([[$s, $n, $f]], $p);
                }
            }
            return null;
        }
        return $this->cycleBfs2($s, $t);
    }

    /** s !== t 的 BFS（前驱回溯得正向边序列）。 */
    private function cycleBfs2(int $s, int $t): ?array
    {
        $prev = [];
        $seen = [$s => true];
        $queue = [$s];
        while ($queue !== []) {
            $cur = array_shift($queue);
            if ($cur === $t) {
                $path = [];
                $node = $t;
                while ($node !== $s) {
                    [$pf, $f] = $prev[$node];
                    $path[] = [$pf, $node, $f];
                    $node = $pf;
                }
                return array_reverse($path);
            }
            foreach ($this->cyEdges[$cur] ?? [] as $n => $f) {
                if (isset($seen[$n])) {
                    continue;
                }
                $seen[$n] = true;
                $prev[$n] = [$cur, $f];
                $queue[] = $n;
            }
        }
        return null;
    }

    /** 类沿继承链是否实现某接口。 */
    private function classImplements(ClassSymbol $class, InterfaceSymbol $iface): bool
    {
        foreach ($this->requiredInterfaces($class) as $name => $required) {
            if ($name === $iface->name) {
                return true;
            }
        }
        return false;
    }

    /**
     * 流敏感收窄：给定变量的静态类型与 `instanceof C` 中的具体类 code，
     * 返回收窄后的具体类 code；不构成合法收窄时返回 null。
     *
     * 硬边界：只能收窄回具体类。
     *  - 类 K → K 自身或 K 的子类（实例集合的子集，无需运行期判定）
     *  - 接口 I → 实现 I 的具体类（C 变量为接口胖指针，读取需 .obj 解包）
     *  - 目标为接口：不做（class×interface → itab 需运行期查表，违反零运行时）
     */
    private function refinedClass(int $staticType, int $classCode): ?int
    {
        $target = $this->table->classByCode($classCode);
        if ($target === null) {
            return null; // 目标不是具体类（如接口）→ 不收窄
        }
        if ($this->table->isClass($staticType)) {
            $sc = $this->table->classByCode($staticType);
            return $sc !== null && $target->isSubclassOf($sc) ? $classCode : null;
        }
        if ($this->table->isInterface($staticType)) {
            $iface = $this->table->interfaceByCode($staticType);
            return $iface !== null && $this->classImplements($target, $iface) ? $classCode : null;
        }
        return null;
    }

    /** 无条件写入收窄影子（覆盖当前作用域同名符号），返回被覆盖的旧符号。
     *  `$cStorageType` 记录该名字 C 变量的实际存储类型（原始静态类型），供 Gen 零成本转型。 */
    private function writeNarrow(string $name, int $classCode, int $cStorageType, ?Pos $pos = null): ?VarSymbol
    {
        $old = $this->scope->vars[$name] ?? null;
        $sym = new VarSymbol($name, $classCode, $pos);
        $sym->narrowShadow = true;
        $sym->ifaceCValue = $this->table->isInterface($cStorageType);
        $sym->cStorageType = $cStorageType;
        // 影子叠加在真实符号/外层影子之上：继承与存储布局相关的标记，避免丢失盒子/闭包信息
        if ($old !== null) {
            $sym->boxed = $old->boxed;
            $sym->byRef = $old->byRef;
            $sym->isCapture = $old->isCapture;
            $sym->closureFn = $old->closureFn;
        }
        $this->scope->vars[$name] = $sym;
        return $old;
    }

    /** 移除当前作用域的同名收窄影子（该名字为影子时才移除）。 */
    private function clearNarrowShadow(string $name): void
    {
        $existing = $this->scope->vars[$name] ?? null;
        if ($existing !== null && $existing->narrowShadow) {
            unset($this->scope->vars[$name]);
        }
    }

    /** == != 的可比较性（规范 16 章：数值混合提升、string 字节序、可空仅对 null）。 */
    private function comparable(int $a, int $b): bool
    {
        $t = $this->table;
        if ($t->isNumeric($a) && $t->isNumeric($b)) {
            return true;
        }
        if ($a === $b) {
            return true;
        }
        if ($t->isNullable($a) || $t->isNullable($b)) {
            // 可空值只能与 null 字面量比较（== null / != null）
            $other = $t->isNullable($a) ? $b : $a;
            return $other === Type::I_NULL;
        }
        if ($a === Type::I_NULL || $b === Type::I_NULL) {
            return false; // 非可空类型与 null 比较无意义（null 只能赋给 ?T）
        }
        if ($t->isClass($a) && $t->isClass($b)) {
            $ca = $t->classByCode($a);
            $cb = $t->classByCode($b);
            return $ca !== null && $cb !== null
                && ($ca->isSubclassOf($cb) || $cb->isSubclassOf($ca));
        }
        if ($t->isInterface($a) && $t->isInterface($b)) {
            if ($a === $b) {
                return true;
            }
            // 子接口/父接口变量可比较：同一对象可经两种接口类型持有（生成代码按 .obj 指针比较）
            $ia = $t->interfaceByCode($a);
            $ib = $t->interfaceByCode($b);
            return ($ib !== null && $ib->isSubinterfaceOf($ia))
                || ($ia !== null && $ia->isSubinterfaceOf($ib));
        }
        return false;
    }

    /** < > <= >= 的可比较性（比 == 更严格）。 */
    private function orderable(int $a, int $b): bool
    {
        $t = $this->table;
        if ($t->isNumeric($a) && $t->isNumeric($b)) {
            return true;
        }
        return $a === Type::I_STRING && $b === Type::I_STRING;
    }

    /**
     * 数值运算的结果类型；不可组合返回 NONE。
     * 规范 16 章：混合运算提升到范围更宽/精度更高的类型；u32×i32→i64（有符号优先）。
     */
    private function numericPromote(int $a, int $b): int
    {
        if ($a === $b) {
            return $a;
        }
        $t = $this->table;
        $intA = $t->isIntLike($a);
        $intB = $t->isIntLike($b);
        if ($intA && $intB) {
            return $this->promoteInts($a, $b);
        }
        if ($intA !== $intB) {
            // 整数加入浮点侧的精度（规范表：i32+f32→f32、i64+f64→f64）
            return $intA ? $b : $a;
        }
        return Type::I_F64; // f32 × f64 → f64（f32×f32 / f64×f64 同码已提前返回）
    }

    /** 整族混合提升：值域并集的最小容纳类型；同位宽异号取更宽有符号（规范 u32×i32→i64）。 */
    private function promoteInts(int $a, int $b): int
    {
        $bitsA = self::INT_BITS[$a];
        $bitsB = self::INT_BITS[$b];
        $signedA = $a <= Type::I_I64;
        $signedB = $b <= Type::I_I64;
        if ($signedA === $signedB) {
            return $bitsA >= $bitsB ? $a : $b;
        }
        $signed = $signedA ? $a : $b;
        $unsigned = $signedA ? $b : $a;
        $bitsS = $signedA ? $bitsA : $bitsB;
        $bitsU = $signedA ? $bitsB : $bitsA;
        if ($bitsS > $bitsU) {
            return $signed; // 有符号侧值域已覆盖无符号侧
        }
        // 同位宽异号：并集含负值与无符号上界 → 上一级有符号
        return match ($signed) {
            Type::I_I8 => Type::I_I16,
            Type::I_I16 => Type::I_I32,
            Type::I_I32 => Type::I_I64,
            default => Type::NONE, // i64 × u64：无整型可容纳并集 → 需显式强转
        };
    }

    /** 二元数值运算的提升（字面量感知）：u8 + 1 → u8（复合赋值不做隐式收窄的前提）。 */
    private function numericPromoteExpr(int $a, Expr $ea, int $b, Expr $eb): int
    {
        if ($this->table->isIntLike($a) && $this->table->isIntLike($b)) {
            // 文本判定优先（u64 段 PHP int 装不下），hex/非字面量回退 intLiteralValue 路径
            $fa = $this->intLiteralTextFits($ea, $b);
            if ($fa === true) {
                return $b;
            }
            $fb = $this->intLiteralTextFits($eb, $a);
            if ($fb === true) {
                return $a;
            }
            if ($fa === null || $fb === null) {
                $va = $this->intLiteralValue($ea);
                if ($va !== null && $this->intLiteralFits($va, $b)) {
                    return $b;
                }
                $vb = $this->intLiteralValue($eb);
                if ($vb !== null && $this->intLiteralFits($vb, $a)) {
                    return $a;
                }
            }
        }
        if ($this->table->isFloatLike($a) && $this->table->isFloatLike($b)) {
            // 浮点字面量吸附：f32 与 1.5（f64 字面量）运算仍为 f32
            if ($a === Type::I_F32 && $this->isFloatLiteral($eb)) {
                return $a;
            }
            if ($b === Type::I_F32 && $this->isFloatLiteral($ea)) {
                return $b;
            }
        }
        return $this->numericPromote($a, $b);
    }

    /** 整数字面量取值（解一层正负号）；非字面量返回 null。 */
    private function intLiteralValue(Expr $e): ?int
    {
        if ($e instanceof IntLit) {
            return $e->value;
        }
        if ($e instanceof UnaryExpr && $e->op === TokenKind::Minus && $e->expr instanceof IntLit) {
            return -$e->expr->value;
        }
        return null;
    }

    /** 整数字面量是否落在目标整型的值域内。 */
    private function intLiteralFits(int $v, int $type): bool
    {
        return match ($type) {
            Type::I_I8 => $v >= -128 && $v <= 127,
            Type::I_I16 => $v >= -32768 && $v <= 32767,
            Type::I_I32 => $v >= -2147483648 && $v <= 2147483647,
            Type::I_I64 => $v >= -(2 ** 63) && $v <= 2 ** 63 - 1,
            Type::I_U8 => $v >= 0 && $v <= 255,
            Type::I_U16 => $v >= 0 && $v <= 65535,
            Type::I_U32 => $v >= 0 && $v <= 4294967295,
            Type::I_U64 => $v >= 0 && ((float) $v <= 18446744073709551615.0), // >2^63 字面量以浮点比较
            default => false,
        };
    }

    /** 十进制整数字面量的数字串（剥前导零，'' = 值为 0）；hex（0x 前缀全串含字母）返回 null。 */
    private function decLitDigits(IntLit $e): ?string
    {
        $t = strtolower($e->text);
        // 全串必须是纯数字：0x7e 的首字符 '0' 也是数字，不能只查首字符
        if ($t === '' || !ctype_digit($t)) {
            return null;
        }
        return ltrim($t, '0');
    }

    /**
     * 十进制整数字面量的按值分型（规范 05 章：int=i32 别名）。
     * 字面量本体无符号，按文本值域吸附到能容纳的最小类型：
     * ≤i32max → int(i32)；≤i64max → i64；≤u64max → u64。
     * hex 走 C 兼容语义（normalizeInt 原样透传），保持 I_INT。
     */
    private function intLitBandType(IntLit $e): int
    {
        $d = $this->decLitDigits($e);
        if ($d === null || $d === '') {
            return Type::I_INT;
        }
        if (IntLit::decGt($d, '9223372036854775807')) {
            return Type::I_U64;
        }
        if (IntLit::decGt($d, '2147483647')) {
            return Type::I_I64;
        }
        return Type::I_INT;
    }

    /**
     * -IntLit 负字面量按值归型（字面量本体无符号，负号在此归型）：
     * -2147483648 → int(i32)、-9223372036854775808 → i64（均为合法边界值）；
     * 低于 i64min 无任何整型可容纳 → 专属报错后返回 i64（抑制级联错误）。
     * 返回 null = 非十进制字面量（hex 走 C 兼容语义，按正数分型处理）。
     */
    private function negDecLitType(IntLit $inner, Pos $pos): ?int
    {
        $d = $this->decLitDigits($inner);
        if ($d === null) {
            return null;
        }
        if ($d === '') {
            return Type::I_INT;
        }
        if (IntLit::decGt($d, '9223372036854775808')) {
            $this->error('negative integer literal is below the i64 range (min -9223372036854775808)', $pos);
            return Type::I_I64;
        }
        if ($d === '9223372036854775808' || IntLit::decGt($d, '2147483648')) {
            return Type::I_I64;
        }
        return Type::I_INT;
    }

    /**
     * 整数字面量 → 目标整型的按值判定（规范 03 章按值检查）。
     * 十进制用数字串比较——u64 段（>i64max）PHP int 装不下，(int) 饱和会误判；
     * hex 走 C 兼容语义返回 null（回退 intLiteralValue 路径）。
     * 返回 null = 无法文本判定（非字面量/hex/目标非整型）。
     */
    private function intLiteralTextFits(Expr $e, int $dst): ?bool
    {
        if (!$this->table->isIntLike($dst)) {
            return null;
        }
        $neg = false;
        $inner = $e;
        while ($inner instanceof UnaryExpr && in_array($inner->op, [TokenKind::Minus, TokenKind::Plus, TokenKind::Tilde], true)) {
            if ($inner->op === TokenKind::Minus) {
                $neg = !$neg;
            }
            $inner = $inner->expr;
        }
        if (!($inner instanceof IntLit)) {
            return null;
        }
        $d = $this->decLitDigits($inner);
        if ($d === null) {
            return null;
        }
        if ($d === '') {
            $d = '0';
        }
        if (!$neg) {
            return match ($dst) {
                Type::I_I8 => !IntLit::decGt($d, '127'),
                Type::I_I16 => !IntLit::decGt($d, '32767'),
                Type::I_I32 => !IntLit::decGt($d, '2147483647'),
                Type::I_I64 => !IntLit::decGt($d, '9223372036854775807'),
                Type::I_U8 => !IntLit::decGt($d, '255'),
                Type::I_U16 => !IntLit::decGt($d, '65535'),
                Type::I_U32 => !IntLit::decGt($d, '4294967295'),
                Type::I_U64 => !IntLit::decGt($d, '18446744073709551615'),
                default => false,
            };
        }
        // 负数：|v| ≤ 2^63 时 PHP int 可精确表示（含 -2^63 = i64min 本身）
        if ($d === '0') {
            return true;
        }
        if (IntLit::decGt($d, '9223372036854775808')) {
            return false;
        }
        if ($d === '9223372036854775808') {
            return $dst === Type::I_I64;
        }
        return $this->intLiteralFits(-((int) $d), $dst);
    }

    /** 三元/数组元素统合的公共类型。 */
    private function commonType(int $a, int $b): int
    {
        if ($a === $b) {
            return $a;
        }
        $t = $this->table;
        if ($t->isNumeric($a) && $t->isNumeric($b)) {
            return $this->numericPromote($a, $b);
        }
        // 可空统合：null / ?X / X → ?X
        $na = $t->nullableElemOf($a);
        $nb = $t->nullableElemOf($b);
        if ($na !== Type::NONE || $nb !== Type::NONE || $a === Type::I_NULL || $b === Type::I_NULL) {
            $elemA = $na !== Type::NONE ? $na : ($a === Type::I_NULL ? Type::NONE : $a);
            $elemB = $nb !== Type::NONE ? $nb : ($b === Type::I_NULL ? Type::NONE : $b);
            if ($elemA === Type::NONE && $elemB === Type::NONE) {
                return Type::I_NULL;
            }
            if ($elemA === Type::NONE) {
                $elemA = $elemB;
            } elseif ($elemB !== Type::NONE && !$this->assignable($elemA, $elemB)) {
                return Type::NONE; // 元素类型不统一
            }
            if ($elemA === Type::I_VOID) {
                return Type::NONE;
            }
            return $t->nullableOf($elemA);
        }
        if ($t->isClass($a) && $t->isClass($b)) {
            $ca = $t->classByCode($a);
            $cb = $t->classByCode($b);
            if ($ca !== null && $cb !== null && $cb->isSubclassOf($ca)) {
                return $a;
            }
            if ($ca !== null && $cb !== null && $ca->isSubclassOf($cb)) {
                return $b;
            }
        }
        // 类与接口统合为接口；子接口统合为父接口
        if ($t->isInterface($a) || $t->isInterface($b)) {
            if ($t->isClass($a) && $t->isInterface($b)
                && $this->classImplements($t->classByCode($a), $t->interfaceByCode($b))) {
                return $b;
            }
            if ($t->isInterface($a) && $t->isClass($b)
                && $this->classImplements($t->classByCode($b), $t->interfaceByCode($a))) {
                return $a;
            }
            if ($t->isInterface($a) && $t->isInterface($b)) {
                $ia = $t->interfaceByCode($a);
                $ib = $t->interfaceByCode($b);
                if ($ib !== null && $ib->isSubinterfaceOf($ia)) {
                    return $a;
                }
                if ($ia !== null && $ia->isSubinterfaceOf($ib)) {
                    return $b;
                }
            }
        }
        return Type::NONE;
    }

    /** 显式强转允许矩阵（规范 16 章支持的目标类型 + 18 章指针族互转）。 */
    private function allowedCast(int $dst, int $src): bool
    {
        if ($dst === $src) {
            return true;
        }
        $t = $this->table;
        // 数据指针族互转（规范 18 章：(int *)p 习惯用法；? 源须先判空收窄）
        if ($t->isBarePtr($dst) && $t->isBarePtr($src)) {
            return true;
        }
        if ($t->isIntLike($dst)) {
            return $t->isNumeric($src) || $src === Type::I_BOOL || $src === Type::I_STRING;
        }
        if ($t->isFloatLike($dst)) {
            return $t->isNumeric($src) || $src === Type::I_BOOL || $src === Type::I_STRING;
        }
        if ($dst === Type::I_STRING) {
            return $t->isScalar($src);
        }
        if ($dst === Type::I_BOOL) {
            return $t->isNumeric($src) || $src === Type::I_STRING;
        }
        return false;
    }

    private function canAccess(ClassSymbol $owner, string $vis): bool
    {
        return match ($vis) {
            'public' => true,
            'private' => $this->curClass === $owner,
            default => $this->curClass !== null
                && ($this->curClass === $owner || $this->curClass->isSubclassOf($owner)),
        };
    }

    /** weak 目标是否为子类兼容（子类实例可赋给基类 weak 观察者）。 */
    private function isSubclassElem(Table $t, int $src, int $dst): bool
    {
        $sc = $t->classByCode($src);
        $dc = $t->classByCode($dst);
        return $sc !== null && $dc !== null && $sc->isSubclassOf($dc);
    }

    /**
     * ?-> 接收者校验（规范 14 章）：必须是非空类型上的可空链——接收者本身须可空。
     * 可空具体类与可空接口（?Iface）均允许：接口 ?-> 方法调用经 itab 分发（#2）；
     * weak<T> 视同可空（死观察者 = null 语义）；接口属性不经接口值访问
     * （契约语义），在 resolveProp 内单独报错。
     */
    private function requireNullSafeReceiver(Expr $obj, int $recvType): void
    {
        if (!$this->table->isNullable($recvType) && !$this->table->isWeak($recvType)) {
            $this->error(
                'receiver of ?-> must be a nullable type ('
                . $this->table->displayName($recvType) . ' is not nullable, just use ->)',
                $obj->pos,
            );
        }
    }
}
