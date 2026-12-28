<?php

declare(strict_types=1);

namespace Tphp\Table;

use Tphp\Type\Type;

/**
 * 全局符号表。
 *
 * 持有全部类型信息：内置类型（i8~u64/f32/f64/bool/string/void/null）、
 * 派生类型实例（T[] / fn(...): R / ?T）、类与接口。
 * Checker 与 Gen 之间只传递 int 类型和这张表——没有任何平行的类型定义。
 */
final class Table
{
    /** @var array<int, TypeKind> 类型码 → 种类 */
    public array $kinds = [];

    /** @var array<int, string> 类型码 → C 类型名（数组为 Array，类为 tphp_class_X） */
    public array $cnames = [];

    /** @var array<string, int> 类型名 → 类型码（不含派生类型实例） */
    public array $byName = [];

    /** @var array<int, int> T[] 码 → 元素类型码 */
    public array $arrayElems = [];

    /** @var array<int, int> 指针类型（规范 18 章 &T）码 → 目标类型码 */
    public array $ptrElems = [];

    /** @var array<int, int> weak<T> 码 → 元素（类）类型码 */
    public array $weakElems = [];

    /** @var array<int, int> ?T 码 → 元素类型码 */
    public array $nullableElems = [];

    /** @var array<int, list<int>> fn 类型码 → 参数类型码 */
    public array $fnParams = [];

    /** @var array<int, int> fn 类型码 → 返回类型码 */
    public array $fnRets = [];

    /** @var list<int> cfun 类型码列表（Gen 输出 typedef：R (*name)(args)，规范 18 章） */
    public array $cfunTypes = [];

    /** @var array<string, ClassSymbol> 类名 → 符号 */
    public array $classes = [];

    /** @var array<string, InterfaceSymbol> 接口名 → 符号 */
    public array $ifaces = [];

    /** @var array<int, ClassSymbol> 类类型码 → 符号（O(1) 反查，addClass 唯一写入点） */
    private array $classesByCode = [];

    /** @var array<int, InterfaceSymbol> 接口类型码 → 符号（O(1) 反查，addInterface 唯一写入点） */
    private array $ifacesByCode = [];

    /** @var array<string, FnSymbol> 函数名 → 符号（含内置 len/dump） */
    public array $fns = [];

    /** @var array<string, ConstSymbol> 顶层常量名 → 符号（FQ 名） */
    public array $consts = [];

    /** 应用根（tphp.json 所在目录；无清单 = 入口目录，/ 归一）。
     *  TPHP_VENDOR 基准常量的编译期回退值（Builder 项目包解析后填入）。 */
    public string $projectRoot = '';

    /** @var array<string, string> 文件路径（File.path 原样）→ 包相对根（'vendor/<name>'）；
     *  应用/标准库文件不在表中（引用点按应用根解析，规范 07 章 TPHP_VENDOR）。 */
    public array $vendorRelByFile = [];

    /** @var array<string, string> 已占用的 C 符号名 → PHP 名（跨命名空间查重） */
    public array $cNames = [];

    /** 注册 C 符号名，冲突返回 false（由 Checker 报错）。 */
    public function registerCSymbol(string $cName, string $phpName): bool
    {
        if (isset($this->cNames[$cName])) {
            return false;
        }
        $this->cNames[$cName] = $phpName;
        return true;
    }

    private int $nextClass = Type::I_CLASS_BASE;
    private int $nextDerived = Type::I_DERIVED_BASE;

    /** @var array<int, int> T[] / ?T 实例缓存：元素码 → 实例码 */
    private array $arrCache = [];
    private array $nullableCache = [];

    /** @var array<int, int> 指针类型（规范 18 章 &T）实例缓存：目标码 → 实例码 */
    private array $ptrCache = [];

    /** @var array<int, int> weak<T> 实例缓存：元素码 → 实例码 */
    private array $weakCache = [];

    /** @var array<string, int> fn 类型实例缓存：签名键 → 实例码 */
    private array $fnCache = [];

    /**
     * @param string $useDir 入口文件所在目录（TPHP_USE，规范 07 章）；
     *                       空则回退编译时工作目录
     */
    public function __construct(
        private readonly string $useDir = '',
        private readonly string $targetOs = 'windows',
        private readonly string $targetArch = 'x86_64',
    )
    {
        foreach (Type::BUILTIN_NAMES as $code => $name) {
            $this->registerBuiltin($code, $name);
        }
        // 语言别名（规范 05 章）：i32/f32 与 int/float 是同一类型码的两种写法
        foreach (Type::ALIAS_NAMES as $name => $code) {
            $this->byName[$name] = $code;
        }
        $this->cnames[Type::I_STRING] = 'String';
        $this->cnames[Type::I_ARRAY] = 'Array';
        $this->cnames[Type::I_NULL] = 'void*'; // null 类型 = C 空指针

        // 内置极小函数集（名单唯一来源 Builtins::FUNCTIONS，规范 04 章 + 18 章：
        // 不可重定义、不可作值传递、无需导入；error/panic 由 checkCall 单独处理为永不返回）
        foreach (Builtins::FUNCTIONS as $b) {
            if (in_array($b, ['error', 'panic'], true)) {
                continue; // 由 checkCall 按名特判为永不返回（无符号）
            }
            $this->fns[$b] = new FnSymbol($b, isBuiltin: true);
        }
        // 预定义常量（规范 07 章）；版本号唯一来源见 main.php 的 TPHP_VERSION
        $this->consts['TPHP_VERSION'] = new ConstSymbol(
            'TPHP_VERSION',
            Type::I_STRING,
            new \Tphp\Ast\expr\StrLit(\TPHP_VERSION),
        );
        // 路径常量：编译期取宿主真实值（Gen 会为 TPHP_USE/TPHP_ROOT/TPHP_LIB 生成
        // 运行期取值包装——exe 所在目录 / 环境变量 TPHP，编译期字面量仅作回退，
        // 详见 runtime tphp_string.h 与规范 07 章）；显示按宿主原生写法
        $hostSep = DIRECTORY_SEPARATOR;
        $root = str_replace('/', $hostSep, \Tphp\Install\Paths::root());
        $use = str_replace('/', $hostSep, $this->useDir !== '' ? $this->useDir : (getcwd() ?: '.'));
        $this->consts['TPHP_ROOT'] = new ConstSymbol(
            'TPHP_ROOT',
            Type::I_STRING,
            new \Tphp\Ast\expr\StrLit($root),
        );
        $this->consts['TPHP_LIB'] = new ConstSymbol(
            'TPHP_LIB',
            Type::I_STRING,
            new \Tphp\Ast\expr\StrLit($root . $hostSep . 'lib'),
        );
        $this->consts['TPHP_USE'] = new ConstSymbol(
            'TPHP_USE',
            Type::I_STRING,
            new \Tphp\Ast\expr\StrLit($use),
        );
        // 路径分隔符：跟随编译目标平台——POSIX 为 /、Windows 为 \
        // （不能取 DIRECTORY_SEPARATOR：那是编译器宿主的分隔符，
        //  交叉编译会把宿主的 \ 固化进 POSIX 产物，运行期路径拼接全部失配）
        $targetSep = $this->targetOs === 'windows' ? '\\' : '/';
        $this->consts['PATH_SEP'] = new ConstSymbol(
            'PATH_SEP',
            Type::I_STRING,
            new \Tphp\Ast\expr\StrLit($targetSep),
        );
        // 编译目标平台/架构（规范 07 章）：值取 CLI -os/-arch（交叉编译随目标一致），
        // os 标准库（lib/Os 的 userOs/userArch）以此为单一数据源——库内零 C 代码
        $this->consts['TPHP_OS'] = new ConstSymbol(
            'TPHP_OS',
            Type::I_STRING,
            new \Tphp\Ast\expr\StrLit($this->targetOs),
        );
        $this->consts['TPHP_ARCH'] = new ConstSymbol(
            'TPHP_ARCH',
            Type::I_STRING,
            new \Tphp\Ast\expr\StrLit($this->targetArch),
        );
    }

    private function registerBuiltin(int $code, string $name): void
    {
        $this->kinds[$code] = isset(Type::INT_TYPES[$code])
            ? TypeKind::IntType
            : (isset(Type::FLOAT_TYPES[$code]) ? TypeKind::FloatType : TypeKind::Builtin);
        $this->byName[$name] = $code;
        $this->cnames[$code] = match ($code) {
            Type::I_I8 => 'int8_t',
            Type::I_I16 => 'int16_t',
            Type::I_I32 => 'int32_t',
            Type::I_I64 => 'int64_t',
            Type::I_U8 => 'uint8_t',
            Type::I_U16 => 'uint16_t',
            Type::I_U32 => 'uint32_t',
            Type::I_U64 => 'uint64_t',
            Type::I_F32 => 'float',
            Type::I_F64 => 'double',
            Type::I_BOOL => 'bool',
            Type::I_VOID => 'void',
            Type::I_VOIDPTR => 'void*',
            Type::I_CHANDLE => 'void*',
            default => $name,
        };
    }

    // ------------------------------------------------------------- 类型操作

    /** 按名字解析内置类型（不含类与派生类型实例）。 */
    public function findNamed(string $name): ?int
    {
        return $this->byName[$name] ?? null;
    }

    /** 取出（或注册）T[] 类型码，同一元素类型只注册一次。 */
    public function arrayOf(int $elem): int
    {
        if ($elem === Type::NONE) {
            return Type::I_ARRAY;
        }
        if (isset($this->arrCache[$elem])) {
            return $this->arrCache[$elem];
        }
        $code = $this->nextDerived++;
        $this->kinds[$code] = TypeKind::ArrayOf;
        $this->cnames[$code] = 'Array';
        $this->arrayElems[$code] = $elem;
        $this->arrCache[$elem] = $code;
        return $code;
    }

    public function arrayElemOf(int $code): int
    {
        return $this->arrayElems[$code] ?? Type::NONE;
    }

    /** 取出（或注册）&T 指针类型码（规范 18 章：C 的 T *）。 */
    public function ptrTo(int $target): int
    {
        if ($target === Type::NONE) {
            return Type::NONE;
        }
        if (isset($this->ptrCache[$target])) {
            return $this->ptrCache[$target];
        }
        $code = $this->nextDerived++;
        $this->kinds[$code] = TypeKind::PtrType;
        $this->cnames[$code] = ($this->cnames[$target] ?? 'void') . '*';
        $this->ptrElems[$code] = $target;
        $this->ptrCache[$target] = $code;
        return $code;
    }

    public function ptrElemOf(int $code): int
    {
        return $this->ptrElems[$code] ?? Type::NONE;
    }

    /** 取出（或注册）weak<T> 弱引用类型码（C 表示 = T 指针，weak_count 钉壳）。 */
    public function weakOf(int $elem): int
    {
        if (isset($this->weakCache[$elem])) {
            return $this->weakCache[$elem];
        }
        $code = $this->nextDerived++;
        $this->kinds[$code] = TypeKind::WeakType;
        // cnames 存裸类名（与 ClassType 一致）：cType() 统一加 '*'，避免双指针
        $this->cnames[$code] = $this->cnames[$elem];
        $this->weakElems[$code] = $elem;
        $this->weakCache[$elem] = $code;
        return $code;
    }

    public function weakElemOf(int $code): int
    {
        return $this->weakElems[$code] ?? Type::NONE;
    }

    public function isWeak(int $code): bool
    {
        return $this->kindOf($code) === TypeKind::WeakType;
    }

    public function isPtr(int $code): bool
    {
        return $this->kindOf($code) === TypeKind::PtrType;
    }

    /** 指针/句柄（不参与引用计数的裸指针族）：voidptr、C_ 句柄、&T。 */
    public function isBarePtr(int $code): bool
    {
        return $code === Type::I_VOIDPTR || $code === Type::I_CHANDLE || $this->isPtr($code);
    }

    /**
     * 逃逸禁令（规范 18 §6）范围的「借用型」裸指针——与 isBarePtr 的区别：
     * C_ 不透明句柄（I_CHANDLE）的内存归 C 侧管理（create/destroy），不随 TP
     * 作用域失效，允许存储进属性/字段、作为返回值与闭包捕获；真借用
     * （&T、voidptr、cStr 结果）仍禁止逃出局部作用域。可空形态按内层判定。
     */
    public function isBorrowedPtr(int $code): bool
    {
        if ($this->isNullable($code)) {
            $code = $this->nullableElemOf($code);
        }
        return $code !== Type::I_CHANDLE
            && ($code === Type::I_VOIDPTR || $this->isPtr($code));
    }

    /**
     * 引用语义（可空后仍是同一指针）：数组 / 类 / 接口 / fn / 指针族 / weak（规范 14 章 ?T 表示）。
     * struct 是值类型：可空形式是内联 tag（{ ok, v }），不算引用型（规范 17 章）。
     */
    public function isRefLike(int $code): bool
    {
        if ($this->isBarePtr($code) || $this->isCfunType($code) || $this->isWeak($code)) {
            return true; // 裸指针/函数指针/弱引用族：?T = 同一指针（NULL 判别），无 tag 结构
        }
        $kind = $this->kindOf($code);
        if ($kind === TypeKind::ClassType) {
            return !($this->classByCode($code)->isStruct ?? false);
        }
        return $kind === TypeKind::ArrayOf
            || $kind === TypeKind::InterfaceType || $kind === TypeKind::FnType;
    }

    /**
     * 堆类型判定（引用计数插桩的单一事实来源，Gen 插桩侧经此判定）：
     * ?string / string / weak<T> / 数组 / 接口 / 类；struct 仅含堆字段时
     * （structNeedsRc）。fn 类型（Callable）是值结构，按值拷贝，不走引用计数。
     */
    public function isHeapType(int $code): bool
    {
        if ($this->isNullable($code)) {
            $elem = $this->nullableElemOf($code);
            if ($elem === Type::I_STRING) {
                return true; // ?string 是值型 tag（{ok, v}）：堆串计数挂在 v 的 slot 头
            }
            if ($this->isRefLike($elem) || ($this->isClass($elem) && $this->classByCode($elem)?->isStruct)) {
                $code = $elem; // 可空引用型 / ?struct（内联 tag，字段级计数同 struct 本体）
            }
        }
        if ($code === Type::I_STRING) {
            return true; // string：堆串 slot 头计数（SSO/字面量运行时免计，插桩无害）
        }
        if ($this->isWeak($code) || $this->isArray($code) || $this->isInterface($code)) {
            return true;
        }
        if ($this->isClass($code)) {
            $class = $this->classByCode($code);
            if ($class === null) {
                return false;
            }
            // struct 是值类型：仅含堆字段（数组/接口/类/嵌套 struct）时需要字段级引用计数
            return $class->isStruct ? $this->structNeedsRc($class) : true;
        }
        return false;
    }

    /** struct 是否含需要引用计数的堆字段（数组/接口/类/string/weak/含堆字段的嵌套 struct）。 */
    public function structNeedsRc(ClassSymbol $class): bool
    {
        foreach ($class->props as $prop) {
            if (!$prop->isStatic && $this->isHeapType($prop->type)) {
                return true;
            }
        }
        return false;
    }

    /** 取出（或注册）?T 类型码。引用类型 = 可空指针；值类型 = tag 结构。 */
    public function nullableOf(int $elem): int
    {
        // ??T 非法（规范 14 章）：对可空类型再次可空 = 原类型（幂等折叠）
        if (isset($this->kinds[$elem]) && $this->kinds[$elem] === TypeKind::Nullable) {
            return $elem;
        }
        if (isset($this->nullableCache[$elem])) {
            return $this->nullableCache[$elem];
        }
        $code = $this->nextDerived++;
        $this->kinds[$code] = TypeKind::Nullable;
        $this->nullableElems[$code] = $elem;
        $this->nullableCache[$elem] = $code;
        return $code;
    }

    public function nullableElemOf(int $code): int
    {
        return $this->nullableElems[$code] ?? Type::NONE;
    }

    /** 取出（或注册）fn(T, U): R 函数类型码。 */
    public function fnTypeOf(array $params, int $ret): int
    {
        $key = 'fn(' . implode(',', $params) . '):' . $ret;
        if (isset($this->fnCache[$key])) {
            return $this->fnCache[$key];
        }
        $code = $this->nextDerived++;
        $this->kinds[$code] = TypeKind::FnType;
        $this->cnames[$code] = 'Callable'; // 运行时统一两字段结构（fn 指针 + env）
        $this->fnParams[$code] = $params;
        $this->fnRets[$code] = $ret;
        $this->fnCache[$key] = $code;
        return $code;
    }

    /** 取出（或注册）cfun(T): R 单字 C 函数指针类型码（规范 18 章）。
     *  参数/返回存储与 fn 类型同构（fnSigEqual 复用）；cnames = Gen 侧 typedef 名。 */
    public function cfunTypeOf(array $params, int $ret): int
    {
        $key = 'cfun(' . implode(',', $params) . '):' . $ret;
        if (isset($this->fnCache[$key])) {
            return $this->fnCache[$key];
        }
        $code = $this->nextDerived++;
        $this->kinds[$code] = TypeKind::CfunType;
        $this->cnames[$code] = 'tphp_cfn_' . $code;
        $this->fnParams[$code] = $params;
        $this->fnRets[$code] = $ret;
        $this->fnCache[$key] = $code;
        $this->cfunTypes[] = $code;
        return $code;
    }

    public function fnParamsOf(int $code): array
    {
        return $this->fnParams[$code] ?? [];
    }

    public function fnRetOf(int $code): int
    {
        return $this->fnRets[$code] ?? Type::NONE;
    }

    /** fn 类型签名是否完全一致（参数逐一同型 + 返回同型；fn 类型不变型）。 */
    public function fnSigEqual(int $a, int $b): bool
    {
        if ($a === $b) {
            return true;
        }
        $pa = $this->fnParamsOf($a);
        $pb = $this->fnParamsOf($b);
        if (count($pa) !== count($pb) || $this->fnRetOf($a) !== $this->fnRetOf($b)) {
            return false;
        }
        foreach ($pa as $i => $p) {
            if ($p !== $pb[$i]) {
                return false;
            }
        }
        return true;
    }

    // ------------------------------------------------------------- 分类判定

    public function kindOf(int $code): TypeKind
    {
        return $this->kinds[$code] ?? TypeKind::Builtin;
    }

    public function isIntLike(int $code): bool
    {
        return $this->kindOf($code) === TypeKind::IntType;
    }

    public function isFloatLike(int $code): bool
    {
        return $this->kindOf($code) === TypeKind::FloatType;
    }

    public function isNumeric(int $code): bool
    {
        return $this->isIntLike($code) || $this->isFloatLike($code);
    }

    /** 标量：可隐式转字符串的值（echo / 插值）。 */
    public function isScalar(int $code): bool
    {
        return $this->isNumeric($code) || $code === Type::I_BOOL || $code === Type::I_STRING;
    }

    public function isString(int $code): bool
    {
        return $code === Type::I_STRING;
    }

    public function isBool(int $code): bool
    {
        return $code === Type::I_BOOL;
    }

    public function isVoid(int $code): bool
    {
        return $code === Type::I_VOID;
    }

    public function isArray(int $code): bool
    {
        return $this->kindOf($code) === TypeKind::ArrayOf;
    }

    public function isClass(int $code): bool
    {
        return $this->kindOf($code) === TypeKind::ClassType;
    }

    public function isNullable(int $code): bool
    {
        return $this->kindOf($code) === TypeKind::Nullable;
    }

    public function isFnType(int $code): bool
    {
        return $this->kindOf($code) === TypeKind::FnType;
    }

    public function isCfunType(int $code): bool
    {
        return $this->kindOf($code) === TypeKind::CfunType;
    }

    /** 引用类型：堆引用语义（赋值共享）。可空性由 ?T 包装表达，与本判定无关。 */
    public function isRefType(int $code): bool
    {
        return $this->isArray($code)
            || $this->isClass($code)
            || $this->isInterface($code)
            || $this->isFnType($code);
    }

    public function className(int $code): string
    {
        return ($this->classesByCode[$code] ?? null)?->name ?? '';
    }

    /** 分配一个类类型码。 */
    public function allocClassCode(): int
    {
        return $this->nextClass++;
    }

    /** 注册类符号到类型表（struct 同走此路径；C 结构体名同前缀，值语义由 cType 区分）。 */
    public function addClass(ClassSymbol $class): void
    {
        $this->classes[$class->name] = $class;
        $this->classesByCode[$class->code] = $class;
        $this->kinds[$class->code] = TypeKind::ClassType;
        $this->cnames[$class->code] = 'tphp_class_' . Type::mangleName($class->name);
        $this->byName[$class->name] = $class->code;
    }

    /** 分配接口类型码并注册接口符号。 */
    public function addInterface(InterfaceSymbol $iface): void
    {
        $this->ifaces[$iface->name] = $iface;
        $this->ifacesByCode[$iface->code] = $iface;
        $this->kinds[$iface->code] = TypeKind::InterfaceType;
        $this->cnames[$iface->code] = 'TphpIface';
        $this->byName[$iface->name] = $iface->code;
    }

    public function isInterface(int $code): bool
    {
        return $this->kindOf($code) === TypeKind::InterfaceType;
    }

    public function interfaceByCode(int $code): ?InterfaceSymbol
    {
        return $this->ifacesByCode[$code] ?? null;
    }

    public function classByCode(int $code): ?ClassSymbol
    {
        return $this->classesByCode[$code] ?? null;
    }

    /** 数组元素种类：0=裸值 1=嵌套数组 2=对象 3=接口胖指针 4=String 值结构（供运行时释放逻辑用）。 */
    public function arrayElemFlags(int $code): int
    {
        $elem = $this->arrayElemOf($code);
        if ($elem === Type::I_STRING) {
            return 4; // TPHP_ELEM_STR：堆串按 slot 头计数
        }
        if ($this->isArray($elem)) {
            return 1;
        }
        if ($this->isClass($elem)) {
            // struct 元素按裸值存储（字段级引用计数属后续阶段）
            if ($this->classByCode($elem)?->isStruct) {
                return 0;
            }
            return 2;
        }
        if ($this->isNullable($elem)) {
            // ?T 元素：引用型（数组/类/接口）与 T 同类；值型（int/string 等）为裸值
            $inner = $this->nullableElemOf($elem);
            if ($this->isArray($inner)) {
                return 1;
            }
            if ($this->isClass($inner)) {
                return 2;
            }
            if ($this->isInterface($inner)) {
                return 3;
            }
            return 0;
        }
        if ($this->isInterface($elem)) {
            return 3;
        }
        return 0;
    }

    /** 语言中的类型名（用于错误信息与 dump）。 */
    public function displayName(int $code): string
    {
        if ($code === Type::NONE) {
            return '<unknown>';
        }
        if ($this->isClass($code)) {
            $c = $this->classesByCode[$code] ?? null;
            if ($c !== null && $c->displayName !== null) {
                return $c->displayName;
            }
        }
        if ($this->isInterface($code)) {
            return ($this->ifacesByCode[$code] ?? null)?->name
                ?? (Type::BUILTIN_NAMES[$code] ?? '<unknown>');
        }
        if ($this->isArray($code)) {
            return $this->displayName($this->arrayElemOf($code)) . '[]';
        }
        if ($this->isPtr($code)) {
            return '&' . $this->displayName($this->ptrElemOf($code));
        }
        if ($this->isWeak($code)) {
            return 'weak<' . $this->displayName($this->weakElemOf($code)) . '>';
        }
        if ($this->isNullable($code)) {
            return '?' . $this->displayName($this->nullableElemOf($code));
        }
        if ($this->isFnType($code) || $this->isCfunType($code)) {
            $ps = array_map(fn ($p) => $this->displayName($p), $this->fnParamsOf($code));
            $kw = $this->isCfunType($code) ? 'cfun' : 'fn';
            return $kw . '(' . implode(', ', $ps) . '): ' . $this->displayName($this->fnRetOf($code));
        }
        if ($this->isClass($code)) {
            return $this->className($code);
        }
        return Type::BUILTIN_NAMES[$code] ?? '<unknown>';
    }

    /* ------------------------------------------------- 调用图（深度保护收窄） */

    /** @var array<string, array<string, true>> 调用边：caller 符号 id → callee 符号 id 集合 */
    public array $callEdges = [];

    /** 符号的调用图节点 id（对象 id 保证同名方法/多个闭包互不混叠）。 */
    public function symbolId(FnSymbol $fn): string
    {
        return ($fn->ownerClass !== null ? $fn->ownerClass->name . '::' : '')
            . $fn->name . '#' . spl_object_id($fn);
    }

    public function addCallEdge(string $caller, string $callee): void
    {
        $this->callEdges[$caller][$callee] = true;
    }

    /** 类及其全部子类（沿 parent 链向上匹配）。 @return list<ClassSymbol> */
    public function subclassesOf(ClassSymbol $c): array
    {
        $out = [];
        foreach ($this->classes as $k) {
            for ($p = $k; $p !== null; $p = $p->parent) {
                if ($p->name === $c->name) {
                    $out[] = $k;
                    break;
                }
            }
        }
        return $out;
    }

    /** 实现了某接口的全部类（含经父类继承实现）。 @return list<ClassSymbol> */
    public function implsOf(InterfaceSymbol $iface): array
    {
        $out = [];
        foreach ($this->classes as $c) {
            for ($p = $c; $p !== null; $p = $p->parent) {
                if (isset($this->classImplements($p)[$iface->name])) {
                    $out[] = $c;
                    break;
                }
            }
        }
        return $out;
    }

    /** @return array<string, InterfaceSymbol> 类直接+继承实现的接口（供 implsOf 复用）。 */
    private function classImplements(ClassSymbol $c): array
    {
        $out = [];
        foreach ($c->implements as $iface) {
            foreach ($iface->extendsClosure() as $name => $ancestor) {
                $out[$name] = $ancestor;
            }
        }
        return $out;
    }

    /**
     * 环检测：只给"自可达"（调用能回到自己）的函数保留深度保护，
     * 其余函数（叶子/纯调用链）的 enter/leave 插桩在 Gen 侧省略。
     * 保守方向：方法动态分发按类+全部子类的最近实现收集边；经闭包等
     * 不可静态分析的调用（经闭包间接执行）由 Checker 置 forceDepthGuard（见 CheckExprTrait）。
     */
    public function markDepthGuards(): void
    {
        foreach ($this->fns as $fn) {
            if ($fn->isBuiltin) {
                continue;
            }
            $fn->needsDepthGuard = $fn->forceDepthGuard || $this->selfReachable($this->symbolId($fn));
        }
        foreach ($this->classes as $class) {
            foreach ($class->methods as $method) {
                $id = $this->symbolId($method);
                $method->needsDepthGuard = $method->forceDepthGuard || $this->selfReachable($id);
            }
        }
    }

    private function selfReachable(string $start): bool
    {
        $seen = [];
        $stack = array_keys($this->callEdges[$start] ?? []);
        while ($stack !== []) {
            $cur = array_pop($stack);
            if ($cur === $start) {
                return true;
            }
            if (isset($seen[$cur])) {
                continue;
            }
            $seen[$cur] = true;
            foreach (array_keys($this->callEdges[$cur] ?? []) as $next) {
                if (!isset($seen[$next])) {
                    $stack[] = $next;
                }
            }
        }
        return false;
    }
}
