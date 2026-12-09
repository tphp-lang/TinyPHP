<?php

declare(strict_types=1);

namespace Tphp\Checker;

use Tphp\Ast\Expr;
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
        // null 字面量 → ?T
        if ($src === Type::I_NULL) {
            return $t->isNullable($dst);
        }
        // weak<T>：weak←weak（同元素）、weak←T（提升为弱观察）、weak←null（空观察者）；
        // T←weak 禁止（须 upgrade）
        if ($t->isWeak($dst)) {
            if ($src === Type::I_NULL) {
                return true;
            }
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
        // 整数字面量按值域吸附：u16 $x = 300、i8 $y = -100（规范 03 章按值检查）
        $v = $this->intLiteralValue($src);
        if ($v !== null && $this->table->isIntLike($dst) && $this->intLiteralFits($v, $dst)) {
            return true;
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

    /** 在当前作用域写入收窄影子（同名真实声明存在时不写，避免遮蔽真实符号）。 */
    private function narrowVar(string $name, int $classCode, int $cStorageType, ?Pos $pos = null): void
    {
        $existing = $this->scope->vars[$name] ?? null;
        if ($existing !== null && !$existing->narrowShadow) {
            return;
        }
        $this->writeNarrow($name, $classCode, $cStorageType, $pos);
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
            $va = $this->intLiteralValue($ea);
            if ($va !== null && $this->intLiteralFits($va, $b)) {
                return $b;
            }
            $vb = $this->intLiteralValue($eb);
            if ($vb !== null && $this->intLiteralFits($vb, $a)) {
                return $a;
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
