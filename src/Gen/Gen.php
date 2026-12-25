<?php

declare(strict_types=1);

namespace Tphp\Gen;

use Tphp\Ast\Expr;
use Tphp\Ast\expr\NullLit;
use Tphp\Ast\File;
use Tphp\Errors\Errors;
use Tphp\Table\ClassSymbol;
use Tphp\Table\FnSymbol;
use Tphp\Table\Table;
use Tphp\Table\TypeKind;
use Tphp\Type\Type;

/**
 * C 代码生成（gen/c 模块）。
 *
 * 只消费 Checker 标注好的 AST（节点上的 type 字段）与共享 Table，
 * 自身不做任何类型推断。输出按节分区（head/typedefs/globals/protos/
 * helpers/funcs/main），最终合并为单个 .c 文件。
 */
final class Gen
{
    use GenDeclTrait;
    use GenStmtTrait;
    use GenExprTrait;
    use GenRcTrait;
    use GenClosureTrait;
    use GenBuiltinMethodTrait;
    use GenJsonTrait;

    private const SECTION_ORDER = ['head', 'consts', 'typedefs', 'globals', 'protos', 'helpers', 'funcs', 'closures', 'main'];

    /** @var array<string, string> */
    private array $sections = [];

    private string $cur = 'head';
    private int $indent = 0;
    private int $tmpN = 0;
    private int $closureSeq = 0;

    /** 当前正在生成的函数所属文件（#line 指令用） */
    private string $curFile = '';

    /** @var array<string, int> 当前函数的标签 → RC 作用域深度（goto 跨作用域清理用） */
    private array $curLabelDepths = [];

    /** for 表达式结果变量与末表达式节点（循环体末表达式改写为对结果变量的赋值）。 */
    private ?string $forExprVar = null;
    private ?object $forExprTail = null;

    /** @var array<int, string> 循环头部表达式的预生成文本（spl_object_id → C 文本） */
    private array $pregenTexts = [];

    /** 存在数组常量（main 入口注册 atexit 清理用）。 */
    private bool $hasArrayConsts = false;

    /**
     * 静态属性运行期初始化（C 静态存储只接受常量初始化器：string 的 lit/empty、
     * 数组构建、struct 零值都是运行期调用）——init 语句在 main 开头执行；
     * 堆类型静态属性在退出时统一 unref（mem-stats leaks=0 断言依赖）。
     *
     * @var list<string>
     */
    private array $staticPropInits = [];

    /** @var list<array{string, int}> 需要退出清理的堆类型静态属性（全局名 → 类型码） */
    private array $staticHeapProps = [];

    /** 当前函数是否 !T（mayPanic）——error() 软 raise / 硬 panic 的分派依据。 */
    private bool $curFnMayPanic = false;

    /**
     * 静态属性初始化是否需要运行期执行（C 静态存储初始化器必须是常量表达式）：
     * string 的 lit/empty、数组构建、struct 零值（含 string 字段的 tphp_str_empty）都是
     * 运行期调用；标量字面量、NULL、指针、?标量 tag 的常量字面量可静态初始化。
     */
    private function staticPropNeedsRuntime(\Tphp\Table\VarSymbol $prop): bool
    {
        $t = $prop->type;
        if ($this->table->isString($t) || $this->table->isArray($t)) {
            return true;
        }
        if ($this->table->isClass($t)) {
            return $this->table->classByCode($t)->isStruct ?? false;
        }
        if ($this->table->isNullable($t)) {
            $elem = $this->table->nullableElemOf($t);
            if ($elem === Type::I_STRING) {
                return true; // {true, lit} / {false, empty} 都含运行期调用
            }
            if ($this->isRefLike($elem)) {
                return false; // ?class / ?array / 接口：NULL 常量
            }
            if ($this->table->isClass($elem)) {
                return true; // ?struct：tag 含 struct 值（零值含 tphp_str_empty）
            }
            // ?int/?bool/?f64：{true, 字面量} / {false} 均为常量
            return false;
        }
        return false;
    }

    public function __construct(
        private readonly Table $table,
        private readonly Errors $errors,
        private readonly bool $noMain = false,
        private readonly bool $memStats = false,
        private readonly array $includes = [], // 生效的 #include 原文（Builder 按目标平台求值后传入，规范 18 章）
        private readonly string $targetOs = 'windows', // 编译目标（#[export] 的 Windows dllexport 前缀用，规范 18 章 §7）
    ) {
        foreach (self::SECTION_ORDER as $section) {
            $this->sections[$section] = '';
        }
    }

    /** #[export] 函数的 C 声明前缀（Windows 目标 dllexport，ELF/Mach-O 默认导出）。 */
    private function exportPrefix(FnSymbol $fn): string
    {
        return ($fn->exportAs !== '' && $this->targetOs === 'windows') ? '__declspec(dllexport) ' : '';
    }

    /** @param list<File> $files */
    public function generate(array $files): string
    {
        $decls = $this->collectDecls($files);

        $this->emitHead();
        $this->emitConsts();
        $this->emitTypes($decls);
        $this->emitProtos($decls);
        $this->emitTaskEnvReleaseExport();
        $this->emitBodies($decls);
        $this->flushClosures(); // 嵌套闭包的 thunk/dtor 收集在 pendingClosures，此处统一落位
        if (!$this->noMain) {
            $this->emitMain();
            if ($this->memStats) {
                // 在 main 体开头插入统计开关
                $main = $this->sections['main'];
                $pos = strpos($main, "\n{");
                if ($pos !== false) {
                    // freestanding 无 atexit：开关照常，报告由 emitMain 在
                    // main 末尾直接调用（清理之后）
                    $inject = $this->targetOs === 'freestanding'
                        ? "    tphp_mem_stats_on = true;\n"
                        : "    tphp_mem_stats_on = true;\n    atexit(tphp_mem_report);\n";
                    $this->sections['main'] = substr($main, 0, $pos + 3) . $inject . substr($main, $pos + 3);
                }
            }
        }

        return implode('', array_map(
            fn (string $s) => $this->sections[$s],
            self::SECTION_ORDER,
        ));
    }

    // ------------------------------------------------------------------ 输出

    private function w(string $line): void
    {
        $this->sections[$this->cur] .= str_repeat('    ', max(0, $this->indent)) . $line . "\n";
    }

    private function begin(string $section): void
    {
        $this->cur = $section;
    }

    /**
     * 供独立编译的 Threads bridge.o 调用的任务 env 释放出口（非 static，全程序唯一）。
     * task env 在生成 C 中由 tphp_env_alloc_task 用 prelude.h 的 TPHP_ALLOC 分配，
     * 释放必须回到本 TU 调 tphp_env_on_task_exit（内部使用本 TU 的 TPHP_FREE），
     * 保证宿主注入自定义分配器时分配与释放严格同源。
     */
    private function emitTaskEnvReleaseExport(): void
    {
        $this->sections['protos'] .= "void tphp_task_env_release(void *env);\n";
        $this->sections['helpers'] .= "void tphp_task_env_release(void *env)\n{\n"
            . "    tphp_env_on_task_exit(env);\n}\n\n";
    }

    private function tmp(string $hint = 't'): string
    {
        return '__' . $hint . ($this->tmpN++);
    }

    /** 生成 #line 指令，把 C 报错映射回 PHP 源码。 */
    private function sourceLine(?object $pos): void
    {
        if ($pos === null || $this->curFile === '') {
            return;
        }
        $this->sections[$this->cur] .= '#line ' . $pos->line . ' "' . $this->curFile . "\"\n";
    }

    /** 全局函数的 C 符号名：默认 tphp_<name>；#[export("sym")] 导出为原样符号（规范 18 章）。 */
    private function fnName(string $phpName): string
    {
        $fn = $this->table->fns[$phpName] ?? null;
        if ($fn !== null && $fn->exportAs !== '') {
            return $fn->exportAs;
        }
        return Names::fn($phpName);
    }

    // ------------------------------------------------------------------ 类型 → C

    public function cType(int $code): string
    {
        if ($code === Type::NONE) {
            return 'void';
        }
        $kind = $this->table->kindOf($code);
        if ($kind === TypeKind::Nullable) {
            // ?T：引用类型 = 可空指针；值类型 = tag 结构（见计划第六节决策）
            $elem = $this->table->nullableElemOf($code);
            if ($this->isRefLike($elem)) {
                return $this->cType($elem); // 指针本体，null = NULL
            }
            return 'tphp_opt_' . $this->optTag($elem);
        }
        $name = $this->table->cnames[$code] ?? 'void';
        // 引用类型（数组/类/weak）在 C 中以指针表示；struct 是值类型（纯字段结构体）
        if ($kind === TypeKind::ArrayOf
            || $kind === TypeKind::WeakType
            || ($kind === TypeKind::ClassType && !$this->table->classByCode($code)?->isStruct)) {
            return $name . '*';
        }
        return $name;
    }

    /** 引用语义（可空后仍是同一指针）：单一判定在 Table::isRefLike，此为宿主委托。 */
    public function isRefLike(int $code): bool
    {
        return $this->table->isRefLike($code);
    }

    /** ?T 值类型 tag 结构的类型后缀（如 int32_t / String）。 */
    private function optTag(int $elem): string
    {
        return str_replace([' ', '*'], ['_', 'p'], $this->table->cnames[$elem] ?? 'void');
    }

    /** 可空引用型去包装：?T → T（下游按元素种类的指针/胖指针通路处理）。 */
    public function derefNullable(int $code): int
    {
        if ($this->table->isNullable($code) && $this->table->isRefLike($this->table->nullableElemOf($code))) {
            return $this->table->nullableElemOf($code);
        }
        return $code;
    }

    /**
     * 带堆字段 struct 元素的 RC 钩子（Array.elem_dtor/elem_ref 的编译期助手）：
     * 数组按值存 struct，元素字段级引用计数随数组生命周期统一管理。
     * 非此类元素返回 null（运行时 flags 分支接管）。
     *
     * @return array{dtor: string, ref: string}|null
     */
    private function arrayElemRcHooks(int $elem): ?array
    {
        if (!$this->table->isClass($elem)) {
            return null;
        }
        $cls = $this->table->classByCode($elem);
        if ($cls === null || !$cls->isStruct || !$this->structNeedsRc($cls)) {
            return null;
        }
        return ['dtor' => $this->structRcHelper($cls, false), 'ref' => $this->structRcHelper($cls, true)];
    }

    /** 新数组的钩子赋值语句（跟在 tphp_arr_new 之后；无钩子返回 ''）。 */
    private function arrayElemHookStmts(string $arrVar, int $elem): string
    {
        $hooks = $this->arrayElemRcHooks($elem);
        if ($hooks === null) {
            return '';
        }
        return $arrVar . '->elem_dtor = (void (*)(void *))' . $hooks['dtor'] . ";\n"
            . $arrVar . '->elem_ref = (void (*)(void *))' . $hooks['ref'] . ";\n";
    }

    /** 新数组的钩子赋值行（w() 语句形态；无钩子不输出）。 */
    private function emitArrayElemHooks(string $arrVar, int $elem): void
    {
        $lines = $this->arrayElemHookStmts($arrVar, $elem);
        if ($lines === '') {
            return;
        }
        foreach (explode("\n", rtrim($lines)) as $line) {
            $this->w($line);
        }
    }

    /**
     * struct 字段初始化表达式（规范 17 章「默认值优先、零值兜底」）：
     * 字段有默认值取默认值（与 class 字段默认值语义对齐），无默认值走 trivialZero。
     * 返回 null = 平凡字段（标量/指针）由 C 零初始化器自动置零，不必写进初始化器。
     */
    private function structFieldInit(\Tphp\Table\VarSymbol $prop): ?string
    {
        if ($prop->hasDefault && $prop->default !== null) {
            $init = $this->genExpr($prop->default);
            // 可空值类型（?string 等 tag 结构）：字面量包成 {ok, v}——裸值不能直接进 tag 结构
            if ($this->table->isNullable($prop->type)) {
                $init = $this->nullableWrap($init, $prop->type, $prop->default);
            }
            return $init;
        }
        return $this->trivialZero($prop->type);
    }

    /**
     * struct 初始化表达式（字段逐项写进 C99 指定初始化器）。
     * withDefaults=true：字段有默认值取默认值、无默认值取零值（规范 17 章）；
     * withDefaults=false：纯零值（不套默认值）——JSON decode 入口打底用，
     * 字段默认值由 fill 的 emitPropDefaults 统一写入（避免两次写默认值泄漏数组默认值）。
     */
    private function structInitValue(ClassSymbol $class, int $code, bool $withDefaults): string
    {
        $parts = [];
        foreach ($class->props as $prop) {
            if ($prop->isStatic) {
                continue;
            }
            $z = $withDefaults ? $this->structFieldInit($prop) : $this->trivialZero($prop->type, false);
            if ($z !== null) {
                $parts[] = '.' . Names::localVar($prop->name) . ' = ' . $z;
            }
        }
        return '((' . ($this->table->cnames[$code] ?? 'void') . '){ ' . implode(', ', $parts) . ' })';
    }

    /** struct 零值中需要显式初始化的字段返回零表达式；平凡字段（标量/指针）返回 null 自动零。 */
    private function trivialZero(int $type, bool $withDefaults = true): ?string
    {
        if ($this->table->isString($type)) {
            return 'tphp_str_empty()';
        }
        if ($this->table->isNullable($type) && !$this->isRefLike($this->table->nullableElemOf($type))) {
            $elem = $this->table->nullableElemOf($type);
            if ($this->table->isString($elem)) {
                return '(tphp_opt_String){false, tphp_str_empty()}';
            }
            return '(tphp_opt_' . $this->optTag($elem) . '){false}';
        }
        if ($this->table->isClass($type)) {
            $cls = $this->table->classByCode($type);
            if ($cls?->isStruct) {
                return $this->structInitValue($cls, $type, $withDefaults);
            }
        }
        return null;
    }

    /** ?T 赋值回绕：T → {true, v}；null → {false}；?T 同型 / 引用型直接透传。 */
    private function nullableWrap(string $value, int $dstNullable, ?Expr $src): string
    {
        $elem = $this->table->nullableElemOf($dstNullable);
        if ($this->isRefLike($elem)) {
            if ($src instanceof NullLit && $this->table->isInterface($elem)) {
                return '(TphpIface){0}'; // 接口是值结构：null = obj 为 NULL
            }
            return $value; // 可空指针，null = NULL
        }
        $tag = 'tphp_opt_' . $this->optTag($elem);
        if ($src instanceof NullLit) {
            return '(' . $tag . '){false}';
        }
        if ($src !== null && $this->table->isNullable($src->type)) {
            return $value; // ?T → ?T 同型拷贝
        }
        return '(' . $tag . '){true, ' . $value . '}';
    }

    /** 数组元素的 C 类型（不带指针）。 */
    public function elemCType(int $elemCode): string
    {
        return $this->cType($elemCode);
    }

    /**
     * 标量类型在 echo / 插值场景下的转换表达式。
     * 调用前保证类型为标量（Checker 已校验）。
     */
    private function toStrExpr(string $text, int $type): string
    {
        if ($type === Type::I_STRING) {
            return $text;
        }
        if ($type === Type::I_BOOL) {
            return 'tphp_str_of_bool(' . $text . ')';
        }
        if ($type === Type::I_F64) {
            return 'tphp_str_of_double(' . $text . ')';
        }
        if ($type === Type::I_F32) {
            return 'tphp_str_of_float((double)(' . $text . '))';
        }
        if ($this->table->isIntLike($type)) {
            $c = $this->table->cnames[$type];
            if ($c === 'uint8_t' || $c === 'uint16_t' || $c === 'uint32_t') {
                return 'tphp_str_of_ulong((unsigned long long)(uint64_t)(' . $text . '))';
            }
            if ($c === 'uint64_t') {
                return 'tphp_str_of_ulong((unsigned long long)(' . $text . '))';
            }
            if ($c === 'int64_t') {
                return 'tphp_str_of_long((long long)(' . $text . '))';
            }
            return 'tphp_str_of_int((int32_t)(' . $text . '))';
        }
        return 'tphp_str_of_int((int32_t)(' . $text . '))';
    }

    private function echoStmt(string $text, int $type): string
    {
        if ($type === Type::I_NULL) {
            return 'printf("null")';
        }
        if ($this->table->isNullable($type) || $this->table->isArray($type)
            || $this->table->isClass($type) || $this->table->isInterface($type)) {
            // ?T / 数组 / 对象（规范 04 章 print 格式表）
            return $this->genEchoValue($text, $type);
        }
        if ($type === Type::I_STRING) {
            return 'tphp_echo_str(' . $text . ')';
        }
        if ($type === Type::I_BOOL) {
            return 'tphp_echo_bool(' . $text . ')';
        }
        if ($type === Type::I_F64) {
            return 'tphp_echo_double(' . $text . ')';
        }
        if ($type === Type::I_F32) {
            return 'tphp_echo_float(' . $text . ')';
        }
        if ($this->table->isIntLike($type)) {
            $c = $this->table->cnames[$type];
            if ($c === 'uint64_t') {
                return $this->printfExpr('%llu', '(unsigned long long)(' . $text . ')');
            }
            if ($c === 'uint8_t' || $c === 'uint16_t' || $c === 'uint32_t') {
                return $this->printfExpr('%u', '(unsigned int)(' . $text . ')');
            }
            if ($c === 'int64_t') {
                return $this->printfExpr('%lld', '(long long)(' . $text . ')');
            }
            return 'tphp_echo_int(' . $text . ')';
        }
        return 'tphp_echo_int((int32_t)(' . $text . '))';
    }

    private function printfExpr(string $fmt, string $arg): string
    {
        return 'printf("' . $fmt . '", ' . $arg . ')';
    }

    /**
     * 占位零值（不分配堆、不套用 struct 字段默认值）：只用于「随后必然被覆盖或被丢弃」
     * 的占位初始化（如 or 上下文的短路返回值 `__ov`），避免零值分配后被覆盖泄漏。
     * 与 zeroValue 的差别：数组返回 NULL（零值语义的空数组需分配）、struct 用纯零初始化；
     * 其余类型与 zeroValue 相同（string 的空串 SSO/lit 本就不分配）。
     */
    private function blankValue(int $code): string
    {
        if ($this->table->isArray($code)) {
            return 'NULL';
        }
        if ($this->table->isClass($code)) {
            $class = $this->table->classByCode($code);
            if ($class?->isStruct) {
                return $this->structInitValue($class, $code, false);
            }
            return 'NULL';
        }
        return $this->zeroValue($code);
    }

    /** 零值表达式（未初始化变量 / 兜底 return）。 */
    private function zeroValue(int $code): string
    {
        if ($this->table->isBool($code)) {
            return 'false';
        }
        if ($this->table->isString($code)) {
            return 'tphp_str_empty()';
        }
        $kind = $this->table->kindOf($code);
        if ($kind === TypeKind::Nullable) {
            $elem = $this->table->nullableElemOf($code);
            if ($this->table->isInterface($elem)) {
                return '(TphpIface){0}'; // 接口是值结构：null = obj 为 NULL
            }
            if ($this->isRefLike($elem)) {
                return 'NULL'; // 可空指针
            }
            return '(tphp_opt_' . $this->optTag($elem) . '){false}'; // ?T 默认 null
        }
        if ($this->table->isArray($code)) {
            // 规范 05 章：T[] 默认空数组（带堆字段 struct 元素：挂字段级 RC 钩子）
            $elem = $this->table->arrayElemOf($code);
            $flags = $this->table->arrayElemFlags($code);
            $new = 'tphp_arr_new((int32_t)sizeof(' . $this->elemCType($elem) . '), 0, ' . $flags . ')';
            $hooks = $this->arrayElemHookStmts('__z', $elem);
            if ($hooks === '') {
                return $new;
            }
            return '({ Array* __z = ' . $new . "; " . str_replace("\n", '', $hooks) . '__z; })';
        }
        if ($this->table->isClass($code)) {
            $class = $this->table->classByCode($code);
            if ($class?->isStruct) {
                // struct 初始化值：字段有默认值取默认值、无默认值取零值
                return $this->structInitValue($class, $code, true);
            }
            return 'NULL';
        }
        if ($kind === TypeKind::FnType) {
            return '(Callable){0}';
        }
        if ($kind === TypeKind::CfunType) {
            return 'NULL'; // 单字 C 函数指针零值（规范 18 章）
        }
        if ($kind === TypeKind::WeakType) {
            return 'NULL'; // weak 零值 = 空观察者（引用型指针）
        }
        if ($this->table->isInterface($code)) {
            return '(TphpIface){0}'; // 接口是值结构（不能以指针 NULL 初始化）
        }
        if ($code === Type::I_NULL) {
            return 'NULL';
        }
        if ($this->table->isFloatLike($code)) {
            return '0';
        }
        return '0';
    }

    /** C 字符串字面量转义（不可打印字节用八进制）。 */
    private function cLiteral(string $bytes): string
    {
        $out = '"';
        $len = strlen($bytes);
        for ($i = 0; $i < $len; $i++) {
            $c = $bytes[$i];
            $o = ord($c);
            $out .= match (true) {
                $c === '\\' => '\\\\',
                $c === '"' => '\\"',
                $c === "\n" => '\\n',
                $c === "\r" => '\\r',
                $c === "\t" => '\\t',
                $o < 0x20 || $o > 0x7E => sprintf('\\%03o', $o),
                default => $c,
            };
        }
        return $out . '"';
    }

    private function strLitExpr(string $bytes): string
    {
        return 'tphp_str_lit(' . $this->cLiteral($bytes) . ', ' . strlen($bytes) . ')';
    }
}
