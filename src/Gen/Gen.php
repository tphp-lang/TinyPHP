<?php

declare(strict_types=1);

namespace Tphp\Gen;

use Tphp\Ast\Expr;
use Tphp\Ast\expr\NullLit;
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

    /** 当前函数是否 !T（mayPanic）——error() 软 raise / 硬 panic 的分派依据。 */
    private bool $curFnMayPanic = false;

    public function __construct(
        private readonly Table $table,
        private readonly Errors $errors,
        private readonly bool $noMain = false,
        private readonly bool $memStats = false,
        private readonly array $includes = [], // 生效的 #include 原文（Builder 按目标平台求值后传入，规范 18 章）
        private readonly string $targetOs = 'windows', // 编译期条件目标（$if 活分支选择，规范 18 章 §4）
        private readonly string $targetArch = 'x86_64',
        private readonly string $targetCc = 'tcc',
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
        $this->emitBodies($decls);
        $this->flushClosures(); // 嵌套闭包的 thunk/dtor 收集在 pendingClosures，此处统一落位
        if (!$this->noMain) {
            $this->emitMain();
            if ($this->memStats) {
                // 在 main 体开头插入统计开关
                $main = $this->sections['main'];
                $pos = strpos($main, "\n{");
                if ($pos !== false) {
                    $inject = "    tphp_mem_stats_on = true;\n    atexit(tphp_mem_report);\n";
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

    /** 引用语义（可空后仍是同一指针）：数组 / 类 / 接口 / fn 类型 / 指针族（voidptr、C_ 句柄、&T、cfun）/ weak。 */
    private function isRefLike(int $code): bool
    {
        if ($this->table->isBarePtr($code) || $this->table->isCfunType($code) || $this->table->isWeak($code)) {
            return true; // 裸指针/函数指针/弱引用族：?T = 同一指针（NULL 判别），无 tag 结构
        }
        $kind = $this->table->kindOf($code);
        return $kind === TypeKind::ArrayOf || $kind === TypeKind::ClassType
            || $kind === TypeKind::InterfaceType || $kind === TypeKind::FnType;
    }

    /** ?T 值类型 tag 结构的类型后缀（如 int32_t / String）。 */
    private function optTag(int $elem): string
    {
        return str_replace([' ', '*'], ['_', 'p'], $this->table->cnames[$elem] ?? 'void');
    }

    /** 可空引用型去包装：?T → T（下游按元素种类的指针/胖指针通路处理）。 */
    public function derefNullable(int $code): int
    {
        if ($this->table->isNullable($code) && $this->isRefLike($this->table->nullableElemOf($code))) {
            return $this->table->nullableElemOf($code);
        }
        return $code;
    }

    /** struct 零值中需要显式初始化的字段返回零表达式；平凡字段（标量/指针）返回 null 自动零。 */
    private function trivialZero(int $type): ?string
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
        if ($this->table->isClass($type) && $this->table->classByCode($type)?->isStruct) {
            return $this->zeroValue($type);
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
            // 规范 05 章：T[] 默认空数组
            $elem = $this->table->arrayElemOf($code);
            $flags = $this->table->arrayElemFlags($code);
            return 'tphp_arr_new((int32_t)sizeof(' . $this->elemCType($elem) . '), 0, ' . $flags . ')';
        }
        if ($this->table->isClass($code)) {
            $class = $this->table->classByCode($code);
            if ($class?->isStruct) {
                // struct 零值：非平凡字段逐个给默认（String 需 tphp_str_empty；标量/指针自动零）
                $parts = [];
                foreach ($class->props as $prop) {
                    if ($prop->isStatic) {
                        continue;
                    }
                    $z = $this->trivialZero($prop->type);
                    if ($z !== null) {
                        $parts[] = '.' . Names::localVar($prop->name) . ' = ' . $z;
                    }
                }
                return '((' . ($this->table->cnames[$code] ?? 'void') . '){ ' . implode(', ', $parts) . ' })';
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
