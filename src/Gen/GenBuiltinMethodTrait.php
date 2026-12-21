<?php

declare(strict_types=1);

namespace Tphp\Gen;

use Tphp\Ast\Expr;
use Tphp\Ast\expr\CallExpr;
use Tphp\Ast\expr\ClosureExpr;
use Tphp\Ast\expr\NameExpr;
use Tphp\Ast\expr\PropFetch;
use Tphp\Ast\expr\MethodCall;
use Tphp\Type\Type;

/**
 * 内置方法生成（规范 08 数组 / 06 字符串章）。
 *
 * 约定：
 * - 数组接收者先求值一次入临时（可能含下标访问等不可重复求值的形态）；
 * - 返回新数组的方法结果为自有值（与 isFreshProducer 的 MethodCall 语义一致）；
 * - get/min/max/find 的堆元素**返回前 incref**（借用读转自有，配合 fresh 语义）；
 *   pop/removeAt 是所有权转出（数组侧不 unref），二者都天然满足 fresh。
 */
trait GenBuiltinMethodTrait
{
    /** 已生成的数组打印助手（arrayTypeCode → 函数名）。 @var array<int, string> */
    private array $arrPrintHelpers = [];

    /** 已生成的对象 dump/clone 助手（classCode → 函数名）。 @var array<int, string> */
    private array $objDumpHelpers = [];
    private array $objCloneHelpers = [];
    /** 已生成的数组 dump 字符串助手。 @var array<int, string> */
    private array $dumpArrHelpers = [];

    // -------------------------------------------------- 对象 dump / clone（规范 12/17 章）

    /** `$obj->dump()` / `$obj->clone()`（Checker 已校验；枚举不提供 → 不可达）。 */
    private function genObjectBuiltinMethod(MethodCall $e, string $recv, \Tphp\Table\ClassSymbol $cls): string
    {
        if ($cls->isEnum) {
            return '0 /* unreachable: enum builtin method */';
        }
        $isClone = $e->name === 'clone';
        if ($cls->isStruct) {
            // struct 是值：方法体内的 $this 已是指针；变量/属性左值取址；其余入临时
            if ($e->obj instanceof \Tphp\Ast\expr\ThisExpr) {
                $ptr = 'self';
            } elseif ($e->obj instanceof \Tphp\Ast\expr\VarExpr || $e->obj instanceof PropFetch
                || $e->obj instanceof \Tphp\Ast\expr\StaticProp) {
                $ptr = '&(' . $this->genLValue($e->obj) . ')';
            } else {
                $ptr = '&(' . $this->rcHoist($e->obj) . ')';
            }
            return ($isClone ? $this->cloneStructHelper($cls) : $this->dumpStructHelper($cls))
                . '(' . $ptr . ($isClone ? '' : ', ' . $this->dumpDepth($e)) . ')';
        }
        if ($isClone) {
            return $this->cloneClassHelper($cls) . '(' . $recv . ')';
        }
        return $this->dumpClassHelper($cls) . '(' . $recv . ', ' . $this->dumpDepth($e) . ')';
    }

    private function dumpDepth(MethodCall $e): string
    {
        return count($e->args) > 0 ? $this->genExpr($e->args[0]) : '1';
    }

    /** 实例字段（父类在前，逐层自上而下——规范 12 章 dump 字段顺序）。 @return list<\Tphp\Table\VarSymbol> */
    private function instanceProps(\Tphp\Table\ClassSymbol $cls): array
    {
        $chain = [];
        for ($c = $cls; $c !== null; $c = $c->parent) {
            array_unshift($chain, $c);
        }
        $out = [];
        foreach ($chain as $c) {
            foreach ($c->props as $p) {
                if (!$p->isStatic) {
                    $out[] = $p;
                }
            }
        }
        return $out;
    }

    /** 字段值 → dump 字符串表达式（$path 求值多次仅限纯字段读取）。 */
    private function dumpVal(string $path, int $type, string $depth): string
    {
        if ($this->table->isNullable($type)) {
            $elem = $this->table->nullableElemOf($type);
            if ($this->isRefLike($elem)) {
                return $this->dumpVal($path, $elem, $depth); // 引用型 ?T 同指针，NULL 走对象分支
            }
            $n = $this->tmp('dv');
            $ct = $this->cType($type);
            return '({ ' . $ct . ' ' . $n . ' = ' . $path . '; ' . $n . '.ok ? '
                . $this->dumpVal($n . '.v', $elem, $depth) . ' : tphp_str_lit("null", 4); })';
        }
        if ($this->table->isString($type) || $this->table->isBool($type)
            || $this->table->isIntLike($type) || $this->table->isFloatLike($type)) {
            return $this->scalarDump($path, $type);
        }
        if ($this->table->isArray($type)) {
            return $this->dumpArrStrHelper($type) . '(' . $path . ', ' . $depth . ')';
        }
        if ($this->table->isClass($type)) {
            $cls = $this->table->classByCode($type);
            if ($cls === null) {
                return 'tphp_str_lit("?", 1)';
            }
            if ($cls->isEnum) {
                return $this->enumNameStr($path, $cls);
            }
            if ($cls->isStruct) {
                return $this->dumpStructHelper($cls) . '(&(' . $path . '), ' . $depth . ')';
            }
            $d = $this->dumpClassHelper($cls);
            $raw = $cls->name . '{...}';
            $lit = $this->cEscape($raw);
            // 深度 1 = 仅顶层展开：字段中的嵌套对象需 depth ≥ 2 才展开（规范 12 章默认深度 1）
            return '((' . $path . ') ? (' . $depth . ' > 1 ? ' . $d . '((' . $this->cType($type) . ')(' . $path
                . '), ' . $depth . ' - 1) : tphp_str_lit("' . $lit . '", ' . strlen($raw) . ')) : tphp_str_lit("null", 4))';
        }
        if ($this->table->isInterface($type)) {
            // 接口字段 v1：打运行时类名（深度展开需动态分发，暂不展开）
            return '((' . $path . ').obj ? tphp_str_from_cstr(tphp_type_name((void *)(' . $path . ').obj)) : tphp_str_lit("null", 4))';
        }
        if ($this->table->isFnType($type)) {
            return 'tphp_str_lit("fn", 2)';
        }
        return 'tphp_str_lit("?", 1)';
    }

    /** 标量 → dump 字符串（字符串带双引号转义，规范 12 章）。 */
    private function scalarDump(string $path, int $type): string
    {
        if ($this->table->isString($type)) {
            return 'tphp_str_quoted(' . $path . ')';
        }
        return $this->toStrExpr($path, $type);
    }

    /** 枚举值 → `枚举名::成员名`（指针比较链；NULL → null，规范 11 章）。 */
    private function enumNameStr(string $path, \Tphp\Table\ClassSymbol $cls): string
    {
        $v = $this->tmp('en');
        $ct = $this->cType($cls->code);
        $chain = 'tphp_str_lit("?", 1)';
        foreach (array_reverse($cls->enumCases) as $c) {
            $ptr = 'tphp_e_' . Names::mangle($cls->name) . '_' . $c['name'];
            $raw = $cls->name . '::' . $c['name'];
            $lit = $this->cEscape($raw);
            $chain = '(' . $v . ' == ' . $ptr . ' ? tphp_str_lit("' . $lit . '", ' . strlen($raw) . ') : ' . $chain . ')';
        }
        return '({ ' . $ct . ' ' . $v . ' = ' . $path . '; ' . $v . ' == NULL ? tphp_str_lit("null", 4) : ' . $chain . '; })';
    }

    /** 对象 dump 助手（规范 12 章格式：`类名{字段: 值, ...}`，深度截断 `类名{...}`）。 */
    private function dumpClassHelper(\Tphp\Table\ClassSymbol $cls): string
    {
        if (isset($this->objDumpHelpers[$cls->code])) {
            return $this->objDumpHelpers[$cls->code];
        }
        $name = 'tphp_dumpcls_' . Names::mangle($cls->name);
        $this->objDumpHelpers[$cls->code] = $name;
        $ct = $this->cType($cls->code);
        $this->sections['protos'] .= 'static String ' . $name . '(' . $ct . ' o, int32_t depth);' . "\n";
        $lines = [
            'static String ' . $name . '(' . $ct . ' o, int32_t depth)',
            '{',
            '    if (!o) { return tphp_str_lit("null", 4); }',
            '    String s = tphp_str_lit("' . $this->cEscape($cls->name) . '{", ' . (strlen($cls->name) + 1) . ');',
            '    int32_t __f = 1;',
        ];
        foreach ($this->instanceProps($cls) as $p) {
            $lines[] = '    if (!__f) { tphp_str_append(&s, tphp_str_lit(", ", 2)); } __f = 0;';
            $lines[] = '    tphp_str_append(&s, tphp_str_lit("' . $p->name . ': ", ' . (strlen($p->name) + 2) . '));';
            $lines[] = '    tphp_str_append(&s, ' . $this->dumpVal('o->' . Names::localVar($p->name), $p->type, 'depth') . ');';
        }
        $lines[] = '    tphp_str_append(&s, tphp_str_lit("}", 1));';
        $lines[] = '    return s;';
        $lines[] = '}';
        $this->sections['helpers'] .= implode("\n", $lines) . "\n\n";
        return $name;
    }

    /** struct dump（规范 17 章：自身层级始终展开，深度只约束嵌套对象）。 */
    private function dumpStructHelper(\Tphp\Table\ClassSymbol $cls): string
    {
        if (isset($this->objDumpHelpers[$cls->code])) {
            return $this->objDumpHelpers[$cls->code];
        }
        $name = 'tphp_dumpcls_' . Names::mangle($cls->name);
        $this->objDumpHelpers[$cls->code] = $name;
        $ct = $this->cType($cls->code);
        $this->sections['protos'] .= 'static String ' . $name . '(' . $ct . ' *o, int32_t depth);' . "\n";
        $lines = [
            'static String ' . $name . '(' . $ct . ' *o, int32_t depth)',
            '{',
            '    String s = tphp_str_lit("' . $this->cEscape($cls->name) . '{", ' . (strlen($cls->name) + 1) . ');',
            '    int32_t __f = 1;',
        ];
        foreach ($this->instanceProps($cls) as $p) {
            $lines[] = '    if (!__f) { tphp_str_append(&s, tphp_str_lit(", ", 2)); } __f = 0;';
            $lines[] = '    tphp_str_append(&s, tphp_str_lit("' . $p->name . ': ", ' . (strlen($p->name) + 2) . '));';
            $lines[] = '    tphp_str_append(&s, ' . $this->dumpVal('o->' . Names::localVar($p->name), $p->type, 'depth') . ');';
        }
        $lines[] = '    tphp_str_append(&s, tphp_str_lit("}", 1));';
        $lines[] = '    return s;';
        $lines[] = '}';
        $this->sections['helpers'] .= implode("\n", $lines) . "\n\n";
        return $name;
    }

    /** 数组 → dump 字符串（`[a, b]`，字符串双引号；对象按深度展开/截断）。 */
    private function dumpArrStrHelper(int $arrT): string
    {
        if (isset($this->dumpArrHelpers[$arrT])) {
            return $this->dumpArrHelpers[$arrT];
        }
        $name = 'tphp_dumparr_' . $arrT;
        $this->dumpArrHelpers[$arrT] = $name;
        $this->sections['protos'] .= 'static String ' . $name . '(Array *a, int32_t depth);' . "\n";
        $elem = $this->table->arrayElemOf($arrT);
        $lines = [
            'static String ' . $name . '(Array *a, int32_t depth)',
            '{',
            '    if (!a) { return tphp_str_lit("null", 4); }',
            '    String s = tphp_str_lit("[", 1);',
            '    for (int32_t i = 0; i < a->length; i++) {',
            '        if (i > 0) { tphp_str_append(&s, tphp_str_lit(", ", 2)); }',
            '        tphp_str_append(&s, ' . $this->dumpVal($this->bmGet('a', 'i', $elem), $elem, 'depth') . ');',
            '    }',
            '    tphp_str_append(&s, tphp_str_lit("]", 1));',
            '    return s;',
            '}',
        ];
        $this->sections['helpers'] .= implode("\n", $lines) . "\n\n";
        return $name;
    }

    /** 类 clone（规范 08 章语义：数组字段深拷贝、对象字段共享并 incref）。 */
    private function cloneClassHelper(\Tphp\Table\ClassSymbol $cls): string
    {
        if (isset($this->objCloneHelpers[$cls->code])) {
            return $this->objCloneHelpers[$cls->code];
        }
        $name = 'tphp_clonecls_' . Names::mangle($cls->name);
        $this->objCloneHelpers[$cls->code] = $name;
        $ct = $this->cType($cls->code);
        $this->sections['protos'] .= 'static ' . $ct . ' ' . $name . '(' . $ct . ' o);' . "\n";
        $lines = [
            'static ' . $ct . ' ' . $name . '(' . $ct . ' o)',
            '{',
            '    if (!o) { return NULL; }',
            '    ' . $ct . ' r = (' . $ct . ')tphp_object_alloc(sizeof(' . Names::classStruct($cls->name) . '), o->vt, o->dtor);',
        ];
        foreach ($this->instanceProps($cls) as $p) {
            $f = Names::localVar($p->name);
            $t = $p->type;
            $lines[] = '    ' . $this->cloneFieldStmt('r', 'o', $f, $t);
        }
        $lines[] = '    return r;';
        $lines[] = '}';
        $this->sections['helpers'] .= implode("\n", $lines) . "\n\n";
        return $name;
    }

    /** struct clone（自身值拷贝 + 字段级处理）。 */
    private function cloneStructHelper(\Tphp\Table\ClassSymbol $cls): string
    {
        if (isset($this->objCloneHelpers[$cls->code])) {
            return $this->objCloneHelpers[$cls->code];
        }
        $name = 'tphp_clonecls_' . Names::mangle($cls->name);
        $this->objCloneHelpers[$cls->code] = $name;
        $ct = $this->cType($cls->code);
        $this->sections['protos'] .= 'static ' . $ct . ' ' . $name . '(const ' . $ct . ' *o);' . "\n";
        $lines = [
            'static ' . $ct . ' ' . $name . '(const ' . $ct . ' *o)',
            '{',
            '    ' . $ct . ' __c = *o;',
        ];
        foreach ($this->instanceProps($cls) as $p) {
            $f = Names::localVar($p->name);
            $t = $p->type;
            $et = $this->table->isNullable($t) ? $this->table->nullableElemOf($t) : $t;
            $nullable = $this->table->isNullable($t);
            if ($this->table->isArray($et)) {
                // 数组字段深拷贝（可空数组为指针，NULL 直通）
                $lines[] = $nullable
                    ? '    __c.' . $f . ' = o->' . $f . ' ? tphp_arr_clone(o->' . $f . ') : NULL;'
                    : '    __c.' . $f . ' = tphp_arr_clone(o->' . $f . ');';
            } elseif ($et === Type::I_STRING) {
                // string 堆串共享 + incref（__c = *o 位拷贝已共享 slot，补副本持有）
                $lines[] = $nullable
                    ? '    tphp_opt_str_ref(__c.' . $f . ');'
                    : '    tphp_str_ref(__c.' . $f . ');';
            } elseif ($this->table->isClass($et)) {
                $sub = $this->table->classByCode($et);
                if ($sub !== null && $sub->isStruct && !$nullable) {
                    $lines[] = '    __c.' . $f . ' = ' . $this->cloneStructHelper($sub) . '(&o->' . $f . ');';
                } else {
                    $lines[] = '    tphp_object_ref(__c.' . $f . ');'; // 对象/枚举共享 + incref（NULL 安全）
                }
            } elseif ($this->table->isInterface($et)) {
                $lines[] = '    tphp_object_ref(__c.' . $f . '.obj);';
            }
            // 标量 / string / ?T 值结构：*o 已拷贝
        }
        $lines[] = '    return __c;';
        $lines[] = '}';
        $this->sections['helpers'] .= implode("\n", $lines) . "\n\n";
        return $name;
    }

    /** 单字段 clone 语句（类 clone 用；$dst/$src 为对象指针变量名）。 */
    private function cloneFieldStmt(string $dst, string $src, string $f, int $t): string
    {
        $et = $this->table->isNullable($t) ? $this->table->nullableElemOf($t) : $t;
        $nullable = $this->table->isNullable($t);
        if ($et === Type::I_STRING) {
            // string 堆串共享 + incref（位拷贝共享 slot，副本需要自己的持有）
            return $nullable
                ? $dst . '->' . $f . ' = ' . $src . '->' . $f . '; tphp_opt_str_ref(' . $dst . '->' . $f . ');'
                : $dst . '->' . $f . ' = ' . $src . '->' . $f . '; tphp_str_ref(' . $dst . '->' . $f . ');';
        }
        if ($this->table->isArray($et)) {
            if ($nullable) {
                return $dst . '->' . $f . ' = ' . $src . '->' . $f
                    . ' ? tphp_arr_clone(' . $src . '->' . $f . ') : NULL;';
            }
            return $dst . '->' . $f . ' = tphp_arr_clone(' . $src . '->' . $f . ');';
        }
        if ($this->table->isClass($et)) {
            $sub = $this->table->classByCode($et);
            if ($sub !== null && $sub->isStruct && !$nullable) {
                return $dst . '->' . $f . ' = ' . $this->cloneStructHelper($sub) . '(&' . $src . '->' . $f . ');';
            }
            // 对象/枚举（含可空）：共享 + incref（tphp_object_ref NULL 安全）
            return $dst . '->' . $f . ' = ' . $src . '->' . $f . '; tphp_object_ref(' . $dst . '->' . $f . ');';
        }
        if ($this->table->isInterface($et)) {
            return $dst . '->' . $f . ' = ' . $src . '->' . $f . '; tphp_object_ref(' . $dst . '->' . $f . '.obj);';
        }
        return $dst . '->' . $f . ' = ' . $src . '->' . $f . ';'; // 标量 / string / ?T 值结构 / fn
    }

    // ------------------------------------------------------------ 打印（print/println）

    /** 单值打印表达式（echoStmt 的非标量分支：数组 / ?T / null / 具体类）。 */
    private function genEchoValue(string $text, int $type): string
    {
        if ($type === Type::I_NULL) {
            return 'printf("null")';
        }
        if ($this->table->isNullable($type)) {
            $elem = $this->table->nullableElemOf($type);
            $ct = $this->cType($type);
            if ($this->isRefLike($elem)) {
                return '({ ' . $ct . ' __n = ' . $text . '; if (__n != NULL) { '
                    . $this->genEchoValue('__n', $elem) . '; } else { printf("null"); } })';
            }
            return '({ ' . $ct . ' __n = ' . $text . '; if (__n.ok) { '
                . $this->genEchoValue('__n.v', $elem) . '; } else { printf("null"); } })';
        }
        if ($this->table->isArray($type)) {
            return $this->genArrayPrintHelper($type) . '(' . $text . ')';
        }
        if ($this->table->isInterface($type)) {
            // 接口值：运行时真实类名（规范 04 章）
            return '({ TphpIface __iv = ' . $text . '; if (__iv.obj) { fputs(tphp_type_name((void *)__iv.obj), stdout); }'
                . ' else { printf("null"); } })';
        }
        if ($this->table->isClass($type)) {
            $cls = $this->table->classByCode($type);
            if ($cls !== null && $cls->isEnum) {
                // 枚举：`枚举名::成员名`（规范 11 章）
                $v = $this->tmp('en');
                return '({ ' . $this->cType($type) . ' ' . $v . ' = ' . $text . '; tphp_echo_str('
                    . $this->enumNameStr($v, $cls) . '); })';
            }
            $raw = $cls?->name ?? '?';
            return 'tphp_echo_str(tphp_str_lit("' . $this->cEscape($raw) . '", ' . strlen($raw) . '))';
        }
        return $this->echoStmt($text, $type);
    }

    /**
     * 数组打印助手（规范 04 章格式表：`[元素, ...]`，元素按本表递归展开）。
     * 嵌套数组助手先于本体写入 helpers 节（无前向声明依赖）。
     */
    private function genArrayPrintHelper(int $arrT): string
    {
        if (isset($this->arrPrintHelpers[$arrT])) {
            return $this->arrPrintHelpers[$arrT];
        }
        $name = 'tphp_print_arr_' . $arrT;
        $this->arrPrintHelpers[$arrT] = $name;
        $this->sections['protos'] .= 'static void ' . $name . "(Array *a);\n";
        $elem = $this->table->arrayElemOf($arrT);
        $body = 'static void ' . $name . "(Array *a)\n{\n"
            . "    printf(\"[\");\n"
            . "    for (int32_t i = 0; i < a->length; i++) {\n"
            . "        if (i > 0) printf(\", \");\n"
            . '        ' . $this->genEchoValue($this->bmGet('a', 'i', $elem), $elem) . ";\n"
            . "    }\n"
            . "    printf(\"]\");\n}\n\n";
        $this->sections['helpers'] .= $body;
        return $name;
    }

    // ------------------------------------------------------------ printf

    /** printf（规范 04 章）：按实参类型重写转换符（i64→lld、u32→u 等），%s 走 cref。 */
    private function genPrintf(CallExpr $e): string
    {
        /** @var \Tphp\Ast\expr\StrLit $fmtNode Checker 已保证首参为字符串字面量 */
        $fmtNode = $e->args[0];
        $fmt = $fmtNode->value; // 转义已处理
        $out = '';
        $args = [];
        $decls = [];
        $ai = 1;
        $n = strlen($fmt);
        for ($i = 0; $i < $n; $i++) {
            $ch = $fmt[$i];
            if ($ch !== '%') {
                $out .= $this->cEscape($ch);
                continue;
            }
            if ($i + 1 >= $n) {
                $out .= '%';
                break;
            }
            $j = $i + 1;
            while ($j < $n && strpos('-+ #0', $fmt[$j]) !== false) {
                $j++;
            }
            while ($j < $n && ctype_digit($fmt[$j])) {
                $j++;
            }
            if ($j < $n && $fmt[$j] === '.') {
                $j++;
                while ($j < $n && ctype_digit($fmt[$j])) {
                    $j++;
                }
            }
            if ($j >= $n) {
                $out .= '%';
                break;
            }
            $conv = $fmt[$j];
            $prefix = '%' . substr($fmt, $i + 1, $j - $i - 1); // % + 标志/宽度/精度
            if ($conv === '%') {
                $out .= '%%';
                $i = $j;
                continue;
            }
            $argNode = $e->args[$ai] ?? null;
            $ai++;
            $x = $argNode !== null ? $this->genExpr($argNode) : '0';
            $cn = $argNode !== null ? ($this->table->cnames[$argNode->type] ?? 'int32_t') : 'int32_t';
            switch ($conv) {
                case 'd':
                    if ($cn === 'int64_t') {
                        $out .= $prefix . 'lld';
                        $args[] = '(long long)(' . $x . ')';
                    } elseif ($cn === 'uint64_t') {
                        $out .= $prefix . 'llu';
                        $args[] = '(unsigned long long)(' . $x . ')';
                    } elseif ($cn === 'uint8_t' || $cn === 'uint16_t' || $cn === 'uint32_t') {
                        $out .= $prefix . 'u';
                        $args[] = '(unsigned int)(' . $x . ')';
                    } else {
                        $out .= $prefix . 'd';
                        $args[] = '(int)(' . $x . ')';
                    }
                    break;
                case 'x':
                case 'X':
                case 'o':
                    if ($cn === 'int64_t' || $cn === 'uint64_t') {
                        $out .= $prefix . 'll' . $conv;
                        $args[] = '(unsigned long long)(' . $x . ')';
                    } else {
                        $out .= $prefix . $conv;
                        $args[] = '(unsigned int)(' . $x . ')';
                    }
                    break;
                case 'c':
                    $out .= $prefix . 'c';
                    $args[] = '(int)(' . $x . ')';
                    break;
                case 's':
                    $out .= $prefix . 's';
                    // %s 实参先入局部（String 是值类型，cref 指向的存储须活到 printf 返回）
                    $sv = $this->tmp('ps');
                    $decls[] = 'String ' . $sv . ' = ' . $x;
                    $args[] = 'tphp_str_cref(&' . $sv . ')';
                    break;
                default: // f / e
                    $out .= $prefix . $conv;
                    $args[] = '(double)(' . $x . ')';
                    break;
            }
            $i = $j;
        }
        // 返回值是表达式文本（不带分号）：语句位由 ExprStmt 统一补 `(void)(...)` 与 `;`
        $call = 'printf("' . $out . '"' . ($args !== [] ? ', ' . implode(', ', $args) : '') . ')';
        if ($decls !== []) {
            return '({ ' . implode('; ', $decls) . '; ' . $call . '; })';
        }
        return $call;
    }

    /** 格式串字面量 → C 字符串字面量转义。 */
    private function cEscape(string $s): string
    {
        return str_replace(
            ["\\", '"', "\n", "\r", "\t"],
            ['\\\\', '\\"', '\\n', '\\r', '\\t'],
            $s,
        );
    }

    // ------------------------------------------------------------ 回调

    /** 回调签名：闭包字面量 sig / 具名函数适配器 / fn 类型变量。 */
    private function cbSig(Expr $cb): array
    {
        if ($cb instanceof ClosureExpr && $cb->sig !== null) {
            return $cb->sig;
        }
        if ($cb instanceof NameExpr && $cb->fnAdapter !== null) {
            return ['ret' => $cb->fnAdapter['ret'], 'params' => $cb->fnAdapter['params']];
        }
        $t = $cb->type;
        return ['ret' => $this->table->fnRetOf($t), 'params' => $this->table->fnParamsOf($t)];
    }

    /** 把回调求值进临时 Callable（创建一次、循环内复用），返回临时名。 */
    private function cbHoist(Expr $cb): string
    {
        $c = $this->tmp('cb');
        $this->w('Callable ' . $c . ' = ' . $this->genExpr($cb) . ';');
        return $c;
    }

    /** 回调调用表达式：`((ret(*)(params, void*))cal.fn)(args, cal.env)`。 */
    private function cbInvoke(Expr $cb, string $cal, string $argsText): string
    {
        $sig = $this->cbSig($cb);
        $retC = $this->cType($sig['ret']);
        $ps = array_map(fn (int $t) => $this->cType($t), $sig['params']);
        $fptr = $retC . ' (*)(' . implode(', ', $ps) . ', void*)';
        return '((' . $fptr . ')' . $cal . '.fn)(' . $argsText . ', ' . $cal . '.env)';
    }

    // ------------------------------------------------------------ 元素访问

    /** 元素读取表达式（与 genIndex 同一分发表）。 */
    private function bmGet(string $a, string $i, int $elem): string
    {
        if ($elem === Type::I_INT) {
            return 'tphp_arr_get_int(' . $a . ', ' . $i . ')';
        }
        if ($elem === Type::I_F64) {
            return 'tphp_arr_get_double(' . $a . ', ' . $i . ')';
        }
        if ($elem === Type::I_FLOAT) {
            return 'tphp_arr_get_float(' . $a . ', ' . $i . ')';
        }
        if ($elem === Type::I_BOOL) {
            return 'tphp_arr_get_bool(' . $a . ', ' . $i . ')';
        }
        if ($elem === Type::I_STRING) {
            return 'tphp_arr_get_str(' . $a . ', ' . $i . ')';
        }
        if ($this->table->isArray($elem)) {
            return 'tphp_arr_get_arr(' . $a . ', ' . $i . ')';
        }
        if ($this->table->isClass($elem) && !$this->table->classByCode($elem)?->isStruct) {
            $struct = \Tphp\Gen\Names::classStruct($this->table->className($elem));
            return '((' . $struct . '*)tphp_arr_get_obj(' . $a . ', ' . $i . '))';
        }
        $ctype = $this->elemCType($elem);
        return '({ ' . $ctype . ' __e; tphp_arr_get_raw(' . $a . ', ' . $i . ', &__e); __e; })';
    }

    /** 元素写入表达式（与 setElemCall 同一分发；用于 sort/sortBy 移位）。 */
    private function bmSet(string $a, string $i, int $elem, string $v): string
    {
        if ($elem === Type::I_INT) {
            return 'tphp_arr_set_int(' . $a . ', ' . $i . ', ' . $v . ')';
        }
        if ($elem === Type::I_F64) {
            return 'tphp_arr_set_double(' . $a . ', ' . $i . ', ' . $v . ')';
        }
        if ($elem === Type::I_FLOAT) {
            return 'tphp_arr_set_float(' . $a . ', ' . $i . ', ' . $v . ')';
        }
        if ($elem === Type::I_BOOL) {
            return 'tphp_arr_set_bool(' . $a . ', ' . $i . ', ' . $v . ')';
        }
        if ($elem === Type::I_STRING) {
            return 'tphp_arr_set_str(' . $a . ', ' . $i . ', ' . $v . ')';
        }
        if ($this->table->isArray($elem)) {
            return 'tphp_arr_set_arr(' . $a . ', ' . $i . ', ' . $v . ')';
        }
        if ($this->table->isClass($elem) && !$this->table->classByCode($elem)?->isStruct) {
            return 'tphp_arr_set_obj(' . $a . ', ' . $i . ', ' . $v . ')';
        }
        // 带堆字段的 struct 元素：新值 incref（借用语义）+ 释放被覆盖槽位 + 裸写
        // （先 incref 后 release：排序移位时源槽与目标槽自交换安全）
        $setHooks = $this->arrayElemRcHooks($elem);
        if ($setHooks !== null) {
            $setCt = $this->elemCType($elem);
            return '({ ' . $setCt . ' __wv = (' . $v . '); ' . $setHooks['ref'] . '(&__wv); '
                . 'tphp_arr_write_check(' . $a . '); tphp_arr_release_slot(' . $a . ', ' . $i . '); '
                . 'tphp_arr_set_raw(' . $a . ', ' . $i . ', &__wv); })';
        }
        $ctype = $this->elemCType($elem);
        return '({ ' . $ctype . ' __wv = (' . $v . '); tphp_arr_set_raw(' . $a . ', ' . $i . ', &__wv); })';
    }

    /** 元素相等表达式（contains/indexOf/count；Checker 已排除 nullable/interface/struct 元素）。 */
    private function bmEq(string $x, string $y, int $elem): string
    {
        if ($this->table->isString($elem)) {
            return 'tphp_str_eq(' . $x . ', ' . $y . ')';
        }
        return '(' . $x . ') == (' . $y . ')'; // 数值/bool/数组/对象按值或指针恒等（equality 不加整体外层括号，消除 clang -Wparentheses-equality）
    }

    /** 堆元素读取 → 自有引用（get/min/max/find 的借用转自有）。 */
    private function bmOwned(string $text, int $elem): string
    {
        if (!$this->isHeapType($elem)) {
            return $text;
        }
        return $this->rcRefText($text, $this->derefNullable($elem)) . ', ' . $text;
    }

    /**
     * 构造 ?T 结果（带存在性判断）：$cond 为真时取 $getText 并按需 incref。
     * @return string 语句表达式文本
     */
    private function bmOptResult(MethodCall $e, string $idxVar, string $get, int $elem): string
    {
        $optT = $e->type; // ?T
        $zero = $this->zeroValue($optT);
        if ($this->isRefLike($this->table->nullableElemOf($optT))) {
            // 引用型 ?T：同指针，NULL 即 null
            $ct = $this->cType($optT);
            return '({ ' . $ct . ' __r = ' . $zero . '; if (' . $idxVar . ') { __r = ' . $get . '; '
                . $this->rcRefText('__r', $this->derefNullable($elem)) . '; } __r; })';
        }
        // 值型 ?T：tag 结构
        $ct = $this->cType($optT);
        $body = '({ ' . $ct . ' __r = ' . $zero . '; if (' . $idxVar . ') { __r.ok = true; __r.v = ' . $get . '; ';
        if ($this->isHeapType($elem)) {
            $body .= $this->rcRefText('__r.v', $this->derefNullable($elem)) . '; ';
        }
        return $body . '} __r; })';
    }

    // ------------------------------------------------------------ 字符串方法

    private function genStringMethod(MethodCall $e, string $recv): string
    {
        // 实参统一经 hoistFreshArg：内置助手一律借用实参（不 incref 也不代放），
        // fresh 堆实参须 hoist 入临时、语句尾释放创建者本份（与 genArgs 同约定）
        $arg = fn (int $i): string => $this->hoistFreshArg($e->args[$i]);
        $n = count($e->args);
        switch ($e->name) {
            case 'length':
                return '(' . $recv . ').length';
            case 'charLength':
                return 'tphp_str_charlength(' . $recv . ')';
            case 'isEmpty':
                return '((' . $recv . ').length == 0)';
            case 'contains':
                return 'tphp_str_contains(' . $recv . ', ' . $arg(0) . ')';
            case 'startsWith':
                return 'tphp_str_startswith(' . $recv . ', ' . $arg(0) . ')';
            case 'endsWith':
                return 'tphp_str_endswith(' . $recv . ', ' . $arg(0) . ')';
            case 'indexOf':
                return 'tphp_opt_i32(tphp_str_indexof(' . $recv . ', ' . $arg(0) . '))';
            case 'lastIndexOf':
                return 'tphp_opt_i32(tphp_str_lastindexof(' . $recv . ', ' . $arg(0) . '))';
            case 'charAt':
                return 'tphp_str_char(' . $recv . ', ' . $arg(0) . ')';
            case 'byteAt':
                return 'tphp_str_byteat(' . $recv . ', ' . $arg(0) . ')';
            case 'substr':
                return 'tphp_str_substr_chars(' . $recv . ', ' . $arg(0) . ', ' . $arg(1) . ')';
            case 'substrBytes':
                return 'tphp_str_substr_bytes(' . $recv . ', ' . $arg(0) . ', ' . $arg(1) . ')';
            case 'slice':
                if ($n === 1 || $e->args[1] instanceof \Tphp\Ast\expr\NullLit) {
                    return 'tphp_str_slice_chars(' . $recv . ', ' . $arg(0) . ', false, 0)';
                }
                if (!$this->table->isNullable($e->args[1]->type)) {
                    // 实参是普通 int：end 有效
                    return 'tphp_str_slice_chars(' . $recv . ', ' . $arg(0) . ', true, ' . $arg(1) . ')';
                }
                // ?int 第二参是 tag 结构：入临时后按 ok/v 拆（避免实参重复求值）
                $t = $this->tmp('sl');
                return '({ tphp_opt_int32_t ' . $t . ' = ' . $arg(1) . '; tphp_str_slice_chars('
                    . $recv . ', ' . $arg(0) . ', ' . $t . '.ok, ' . $t . '.v); })';
            case 'split':
                return 'tphp_str_split(' . $recv . ', ' . $arg(0) . ')';
            case 'chars':
                return 'tphp_str_chars(' . $recv . ')';
            case 'lines':
                return 'tphp_str_lines(' . $recv . ')';
            case 'trim':
                return 'tphp_str_trim_side(' . $recv . ', true, true)';
            case 'trimStart':
                return 'tphp_str_trim_side(' . $recv . ', true, false)';
            case 'trimEnd':
                return 'tphp_str_trim_side(' . $recv . ', false, true)';
            case 'toUpper':
                return 'tphp_str_case(' . $recv . ', true)';
            case 'toLower':
                return 'tphp_str_case(' . $recv . ', false)';
            case 'replace':
                return 'tphp_str_replace(' . $recv . ', ' . $arg(0) . ', ' . $arg(1) . ')';
            case 'repeat':
                return 'tphp_str_repeat(' . $recv . ', ' . $arg(0) . ')';
            case 'padStart':
                return 'tphp_str_pad(' . $recv . ', ' . $arg(0) . ', ' . $arg(1) . ', true)';
            case 'padEnd':
                return 'tphp_str_pad(' . $recv . ', ' . $arg(0) . ', ' . $arg(1) . ', false)';
            default:
                return '0 /* unreachable: string method */';
        }
    }

    // ------------------------------------------------------------ 数组方法

    private function genArrayMethod(MethodCall $e, string $recv): string
    {
        $arrT = $e->obj->type;
        $elem = $this->table->arrayElemOf($arrT);
        $I = Type::I_INT;
        // 接收者求值一次入临时（循环/多次引用；借用指针无需登记释放）
        $a = $this->tmp('am');
        $this->w('Array* ' . $a . ' = ' . $recv . ';');
        // 实参统一经 hoistFreshArg：push/pushAll/insert 助手 incref 自持引用，其余助手
        // 借用——fresh 堆实参均须 hoist 入临时、语句尾释放创建者本份（与 genArgs 同约定）
        $arg = fn (int $i): string => $this->hoistFreshArg($e->args[$i]);
        $n = count($e->args);
        $len = '(' . $a . ')->length';

        switch ($e->name) {
            case 'length':
                return $len;
            case 'capacity':
                return '(' . $a . ')->capacity';
            case 'isEmpty':
                return '(' . $len . ' == 0)';
            case 'reserve':
                return 'tphp_arr_reserve(' . $a . ', ' . $arg(0) . ')';
            case 'clear':
                return 'tphp_arr_clear(' . $a . ')';
            case 'clone':
                return 'tphp_arr_clone(' . $a . ')';

            case 'push':
                // 接口装箱路径（needsIfaceWrap）自带 iw 登记（内部已释放 fresh 本份），
                // 闭包 hoist 会双重释放 → 此路径回退直出；其余路径（str/arr/obj incref、
                // 裸接口 ref）统一走闭包 hoist
                $wrapPath = $this->table->isInterface($elem) && $this->needsIfaceWrap($e->args[0], $elem);
                return $this->pushCall($a, $elem, $wrapPath ? $this->genExpr($e->args[0]) : $arg(0), $e->args[0]);
            case 'pushAll':
                return 'tphp_arr_push_all(' . $a . ', ' . $arg(0) . ')';

            case 'pop':
                $this->w('tphp_arr_write_check(' . $a . ');');
                $get = $this->bmGet($a, '(' . $len . ' - 1)', $elem);
                $cond = '(' . $len . ' > 0)';
                $ct = $this->cType($e->type);
                // 元素所有权随弹出移出（move-out）：槽位引用转移给结果，不做 incref、
                // 也不释放槽位（length-- 后该槽位不再归属数组，push 会覆盖重写）
                $body = '({ ' . $ct . ' __r = ' . $this->zeroValue($e->type) . '; '
                    . 'if (' . $cond . ') { ';
                if ($this->isRefLike($this->table->nullableElemOf($e->type))) {
                    $body .= '__r = ' . $get . '; ';
                } else {
                    $body .= '__r.ok = true; __r.v = ' . $get . '; ';
                }
                return $body . $a . '->length--; } __r; })';

            case 'insert':
                $v = $this->tmp('iv');
                $ct = $this->elemCType($elem);
                // tphp_arr_insert 对 ARRAY/OBJECT/STR 元素 incref 自持引用（闭包 hoist 已
                // 覆盖）；IFACE 元素助手无 incref 分支，fresh 直出维持现状（借用/泄漏原状，
                // hoist 反致悬垂）
                $vt = $this->table->isInterface($elem) ? $this->genExpr($e->args[1]) : $arg(1);
                return '({ ' . $ct . ' ' . $v . ' = ' . $vt . '; tphp_arr_insert(' . $a . ', '
                    . $arg(0) . ', &' . $v . '); })';

            case 'removeAt':
                $get = $this->bmGet($a, $arg(0), $elem);
                return '({ ' . $this->elemCType($elem) . ' __r = ' . $get . '; tphp_arr_remove_at('
                    . $a . ', ' . $arg(0) . '); __r; })';

            case 'get':
                $i = $this->tmp('ix');
                $this->w('int32_t ' . $i . ' = ' . $arg(0) . ';');
                $cond = '(' . $i . ' >= 0 && ' . $i . ' < ' . $len . ')';
                return $this->bmOptResult($e, $cond, $this->bmGet($a, $i, $elem), $elem);

            case 'indexOf':
            case 'lastIndexOf':
                $v = $this->tmp('q');
                $this->w($this->elemCType($elem) . ' ' . $v . ' = ' . $arg(0) . ';');
                $step = $e->name === 'indexOf' ? 'i++' : 'i--';
                $start = $e->name === 'indexOf' ? '0' : '(' . $len . ' - 1)';
                $loop = $e->name === 'indexOf' ? 'i < ' . $len : 'i >= 0';
                return '({ int32_t __r = -1; for (int32_t i = ' . $start . '; ' . $loop . '; ' . $step . ') { '
                    . 'if (' . $this->bmEq($this->bmGet($a, 'i', $elem), $v, $elem) . ') { __r = i; break; } } '
                    . 'tphp_opt_i32(__r); })';

            case 'contains':
                $v = $this->tmp('q');
                $this->w($this->elemCType($elem) . ' ' . $v . ' = ' . $arg(0) . ';');
                return '({ bool __r = false; for (int32_t i = 0; i < ' . $len . '; i++) { '
                    . 'if (' . $this->bmEq($this->bmGet($a, 'i', $elem), $v, $elem) . ') { __r = true; break; } } __r; })';

            case 'count':
                $v = $this->tmp('q');
                $this->w($this->elemCType($elem) . ' ' . $v . ' = ' . $arg(0) . ';');
                return '({ int32_t __r = 0; for (int32_t i = 0; i < ' . $len . '; i++) { '
                    . 'if (' . $this->bmEq($this->bmGet($a, 'i', $elem), $v, $elem) . ') { __r++; } } __r; })';

            case 'slice':
                $s = $this->tmp('sl');
                $this->w('int32_t ' . $s . ' = ' . $arg(0) . ';');
                $endV = $this->tmp('se');
                if ($n === 1 || $e->args[1] instanceof \Tphp\Ast\expr\NullLit) {
                    $this->w('int32_t ' . $endV . ' = ' . $len . ';');
                } elseif (!$this->table->isNullable($e->args[1]->type)) {
                    $this->w('int32_t ' . $endV . ' = ' . $arg(1) . ';');
                } else {
                    $ot = $this->tmp('slo');
                    $this->w('tphp_opt_int32_t ' . $ot . ' = ' . $arg(1) . ';');
                    $this->w('int32_t ' . $endV . ' = ' . $ot . '.ok ? ' . $ot . '.v : ' . $len . ';');
                }
                $this->w('if (' . $s . ' < 0) { ' . $s . ' = 0; }');
                $this->w('if (' . $endV . ' > ' . $len . ') { ' . $endV . ' = ' . $len . '; }');
                $r = $this->tmp('rs');
                $this->w('Array* ' . $r . ' = tphp_arr_new((int32_t)sizeof(' . $this->elemCType($elem) . '), '
                    . ($len . ' > 4 ? ' . $len . ' : 4') . ', ' . $this->table->arrayElemFlags($arrT) . ');');
                $this->emitArrayElemHooks($r, $elem);
                $this->w('for (int32_t i = ' . $s . '; i < ' . $endV . '; i++) { tphp_arr_push_elem(' . $r . ', ' . $a . ', i); }');
                return $r;

            case 'concat':
                $r = $this->tmp('rc');
                $this->w('Array* ' . $r . ' = tphp_arr_clone(' . $a . ');');
                $this->w('tphp_arr_push_all(' . $r . ', ' . $arg(0) . ');');
                return $r;

            case 'reverse':
                $r = $this->tmp('rv');
                $this->w('Array* ' . $r . ' = tphp_arr_new((int32_t)sizeof(' . $this->elemCType($elem) . '), '
                    . ($len . ' > 4 ? ' . $len . ' : 4') . ', ' . $this->table->arrayElemFlags($arrT) . ');');
                $this->emitArrayElemHooks($r, $elem);
                $this->w('for (int32_t i = ' . $len . ' - 1; i >= 0; i--) { tphp_arr_push_elem(' . $r . ', ' . $a . ', i); }');
                return $r;

            case 'sort':
            case 'sortBy':
                return $this->genArraySort($e, $a, $arrT, $elem, $len);

            case 'join':
                // 累加器经 append（放掉 part 所有权）：sep 与 string 元素是借用，
                // 用序列表达式先 incref 提升；标量转换结果（str_of_*）是 owned 直入
                $sep = $this->tmp('jp');
                $this->w('String ' . $sep . ' = ' . $arg(0) . ';');
                $j = $this->tmp('j');
                $this->w('String ' . $j . ' = tphp_str_empty();');
                $elemText = $this->bmGet($a, 'i', $elem);
                $elemArg = $elem === Type::I_STRING
                    ? '(tphp_str_ref(' . $elemText . '), ' . $elemText . ')'
                    : $this->toStrExpr($elemText, $elem);
                $this->w('for (int32_t i = 0; i < ' . $len . '; i++) { '
                    . 'if (i > 0) { tphp_str_append(&' . $j . ', (tphp_str_ref(' . $sep . '), ' . $sep . ')); } '
                    . 'tphp_str_append(&' . $j . ', ' . $elemArg . '); }');
                return $j;

            case 'sum':
                $ct = $this->elemCType($elem);
                return '({ ' . $ct . ' __s = (' . $ct . ')0; for (int32_t i = 0; i < ' . $len . '; i++) { '
                    . '__s = (' . $ct . ')(__s + ' . $this->bmGet($a, 'i', $elem) . '); } __s; })';

            case 'min':
            case 'max':
                $op = $e->name === 'min' ? '<' : '>';
                $ct = $this->elemCType($elem);
                $v = $this->tmp('mm');
                $body = '({ ' . $this->cType($e->type) . ' __r = ' . $this->zeroValue($e->type) . '; '
                    . 'if (' . $len . ' > 0) { '
                    . $ct . ' ' . $v . ' = ' . $this->bmGet($a, '0', $elem) . '; '
                    . 'for (int32_t i = 1; i < ' . $len . '; i++) { '
                    . $ct . ' __c = ' . $this->bmGet($a, 'i', $elem) . '; '
                    . 'if (__c ' . $op . ' ' . $v . ') { ' . $v . ' = __c; } } ';
                if ($this->isRefLike($this->table->nullableElemOf($e->type))) {
                    $body .= '__r = ' . $v . '; ' . $this->rcRefText('__r', $this->derefNullable($elem)) . '; ';
                } else {
                    $body .= '__r.ok = true; __r.v = ' . $v . '; ';
                    if ($this->isHeapType($elem)) {
                        $body .= $this->rcRefText('__r.v', $this->derefNullable($elem)) . '; ';
                    }
                }
                return $body . '} __r; })';

            case 'map':
            case 'filter':
            case 'reduce':
            case 'any':
            case 'all':
            case 'find':
            case 'findIndex':
                return $this->genArrayCallbackMethod($e, $a, $arrT, $elem, $len);

            default:
                return '0 /* unreachable: array method */';
        }
    }

    /** sort / sortBy：克隆后原地插入排序（元素限标量/字符串——Checker 已校验可比较）。 */
    private function genArraySort(MethodCall $e, string $a, int $arrT, int $elem, string $len): string
    {
        $ct = $this->elemCType($elem);
        $r = $this->tmp('sr');
        $this->w('Array* ' . $r . ' = tphp_arr_clone(' . $a . ');');
        $isStr = $this->table->isString($elem);
        if ($e->name === 'sortBy') {
            $k = $this->tmp('ky');
            $cb = $this->cbHoist($e->args[0]);
            $this->w('Array* ' . $k . ' = tphp_arr_new((int32_t)sizeof(int32_t), '
                . ($len . ' > 4 ? ' . $len . ' : 4') . ', TPHP_ELEM_RAW);');
            $this->w('for (int32_t i = 0; i < ' . $len . '; i++) { ' . $k . ' = tphp_arr_push_int(' . $k . ', '
                . $this->cbInvoke($e->args[0], $cb, $this->bmGet($r, 'i', $elem)) . '); }');
            $keyAt = fn (string $idx): string => 'tphp_arr_get_int(' . $k . ', ' . $idx . ')';
            $keySet = fn (string $idx, string $v): string => 'tphp_arr_set_int(' . $k . ', ' . $idx . ', ' . $v . ')';
        } else {
            $k = null;
            $keyAt = fn (string $idx): string => $this->bmGet($r, $idx, $elem);
            $keySet = null;
        }
        // 插入排序：键与元素同步移位（元素先存 __ev，避免移位覆盖）。
        // __ev 是槽位借用的字节副本：堆元素（堆串/带堆字段 struct）须持自己的引用，
        // 否则移位覆盖释放源槽后 __ev 悬垂（写入即 UAF）
        $evRef = '';
        $evUnref = '';
        if ($isStr) {
            $evRef = 'tphp_str_ref(__ev); ';
            $evUnref = 'tphp_str_unref(__ev); ';
        } else {
            $evHooks = $this->arrayElemRcHooks($elem);
            if ($evHooks !== null) {
                $evRef = $evHooks['ref'] . '(&__ev); ';
                $evUnref = $evHooks['dtor'] . '(&__ev); ';
            }
        }
        $this->w('for (int32_t i = 1; i < ' . $len . '; i++) {');
        $this->w('    int32_t __ik = ' . $keyAt('i') . ';');
        $this->w('    ' . $ct . ' __ev = ' . $this->bmGet($r, 'i', $elem) . '; ' . $evRef);
        $this->w('    int32_t __j = i - 1;');
        $cmp = $isStr && $e->name !== 'sortBy'
            ? '(tphp_str_cmp(' . $keyAt('__j') . ', __ev) > 0)'
            : '(' . $keyAt('__j') . ' > __ik)';
        $this->w('    while (__j >= 0 && ' . $cmp . ') {');
        if ($keySet !== null) {
            $this->w('        ' . $keySet('__j + 1', $keyAt('__j')) . ';');
        }
        $this->w('        ' . $this->bmSet($r, '__j + 1', $elem, $this->bmGet($r, '__j', $elem)) . ';');
        $this->w('        __j--;');
        $this->w('    }');
        if ($keySet !== null) {
            $this->w('    ' . $keySet('__j + 1', '__ik') . ';');
        }
        $this->w('    ' . $this->bmSet($r, '__j + 1', $elem, '__ev') . '; ' . $evUnref);
        $this->w('}');
        if ($k !== null) {
            $this->rcStmtReleases[] = [$k, $this->table->arrayOf(Type::I_INT)];
        }
        return $r;
    }

    /** map/filter/reduce/any/all/find/findIndex（回调类）。 */
    private function genArrayCallbackMethod(MethodCall $e, string $a, int $arrT, int $elem, string $len): string
    {
        $cb = $this->cbHoist($e->args[0]);
        $invoke = fn (string $argText): string => $this->cbInvoke($e->args[0], $cb, $argText);
        switch ($e->name) {
            case 'map':
                $sig = $this->cbSig($e->args[0]);
                $u = $sig['ret'];
                $r = $this->tmp('mp');
                $this->w('Array* ' . $r . ' = tphp_arr_new((int32_t)sizeof(' . $this->elemCType($u) . '), '
                    . ($len . ' > 4 ? ' . $len . ' : 4') . ', ' . $this->table->arrayElemFlags($this->table->arrayOf($u)) . ');');
                $this->emitArrayElemHooks($r, $u);
                $uct = $this->elemCType($u);
                $this->w('for (int32_t i = 0; i < ' . $len . '; i++) {');
                $this->w('    ' . $uct . ' __t = ' . $invoke($this->bmGet($a, 'i', $elem)) . ';');
                $this->w('    ' . $r . ' = ' . $this->pushCall($r, $u, '__t') . ';');
                if ($this->isHeapType($u)) {
                    $this->w('    ' . $this->rcUnrefText('__t', $u) . ';');
                }
                $this->w('}');
                return $r;

            case 'filter':
                $r = $this->tmp('ft');
                $this->w('Array* ' . $r . ' = tphp_arr_new((int32_t)sizeof(' . $this->elemCType($elem) . '), '
                    . ($len . ' > 4 ? ' . $len . ' : 4') . ', ' . $this->table->arrayElemFlags($arrT) . ');');
                $this->emitArrayElemHooks($r, $elem);
                $this->w('for (int32_t i = 0; i < ' . $len . '; i++) {');
                $this->w('    if (' . $invoke($this->bmGet($a, 'i', $elem)) . ') { tphp_arr_push_elem(' . $r . ', ' . $a . ', i); }');
                $this->w('}');
                return $r;

            case 'reduce':
                $sig = $this->cbSig($e->args[0]);
                $u = $sig['ret'];
                $uct = $this->elemCType($u);
                $acc = $this->tmp('ac');
                $this->w($uct . ' ' . $acc . ' = ' . $this->genExpr($e->args[1]) . ';');
                $this->w('for (int32_t i = 0; i < ' . $len . '; i++) {');
                $this->w('    ' . $uct . ' __nv = ' . $invoke($acc . ', ' . $this->bmGet($a, 'i', $elem)) . ';');
                if ($this->isHeapType($u)) {
                    $this->w('    ' . $this->rcUnrefText($acc, $u) . ';');
                }
                $this->w('    ' . $acc . ' = __nv;');
                $this->w('}');
                return $acc;

            case 'any':
            case 'all':
                $init = $e->name === 'any' ? 'false' : 'true';
                $hit = $e->name === 'any' ? 'true' : 'false';
                $r = $this->tmp('an');
                $this->w('bool ' . $r . ' = ' . $init . ';');
                $this->w('for (int32_t i = 0; i < ' . $len . '; i++) {');
                $this->w('    if (' . $invoke($this->bmGet($a, 'i', $elem)) . ' == ' . $hit . ') { ' . $r . ' = ' . $hit . '; break; }');
                $this->w('}');
                return $r;

            case 'find':
                $i = $this->tmp('fi');
                $this->w('int32_t ' . $i . ' = -1;');
                $this->w('for (int32_t i = 0; i < ' . $len . '; i++) {');
                $this->w('    if (' . $invoke($this->bmGet($a, 'i', $elem)) . ') { ' . $i . ' = i; break; }');
                $this->w('}');
                $cond = '(' . $i . ' >= 0)';
                return $this->bmOptResult($e, $cond, $this->bmGet($a, $i, $elem), $elem);

            case 'findIndex':
                $i = $this->tmp('fi');
                $this->w('int32_t ' . $i . ' = -1;');
                $this->w('for (int32_t i = 0; i < ' . $len . '; i++) {');
                $this->w('    if (' . $invoke($this->bmGet($a, 'i', $elem)) . ') { ' . $i . ' = i; break; }');
                $this->w('}');
                return 'tphp_opt_i32(' . $i . ')';
        }
        return '0 /* unreachable: callback method */';
    }
}
