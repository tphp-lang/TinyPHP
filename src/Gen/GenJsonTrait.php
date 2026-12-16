<?php

declare(strict_types=1);

namespace Tphp\Gen;

use Tphp\Ast\expr\StaticCall;
use Tphp\Ast\expr\StrLit;
use Tphp\Table\ClassSymbol;
use Tphp\Table\VarSymbol;
use Tphp\Type\Type;

/**
 * Json 内建库单态发射（架构行为，见 doc/ops/compiler.md）。
 *
 * Checker 把 Json::decode / Json::encode 的 StaticCall.jsonTarget 标为目标/实参类型后，
 * 此处按类型码发射 chk/fill/fillc/decode/val/enc 助手（protos/helpers 节延迟发射、
 * 按类型码去重；嵌套类型先于本体发射，避免函数体互相嵌套）。直接调用 yyjson：
 * 头与 extern 声明面在 lib/Json.tp（#include 经指令透传进生成 C，-I lib/Json 与
 * yyjson.c 由安装库自动加载提供）。
 */
trait GenJsonTrait
{
    /** @var array<int, true> 已发射助手（按类型码去重；先置位防递归环） */
    private array $jsonEmitted = [];

    // ------------------------------------------------------------------ 调用点

    private function jsonDecodeCall(StaticCall $e): string
    {
        $t = $e->jsonTarget;
        $this->ensureJsonHelpers($t);
        $arg = $e->args[0];
        if ($arg instanceof StrLit) {
            // 字面量：.rodata 直取 + 编译期字节长度（零拷贝 parse 引用其字节）
            $bytes = '((const char *)' . $this->cLiteral($arg->value) . ')';
            $len = (string) strlen($arg->value);
        } else {
            $g = $this->genExpr($arg);
            $bytes = 'tphp_str_cref(&(' . $g . '))';
            $len = '(' . $g . ').length';
        }
        return 'tphp_json_decode_' . $t . '(' . $bytes . ', ' . $len . ')';
    }

    private function jsonEncodeCall(StaticCall $e): string
    {
        $t = $e->jsonTarget;
        $this->ensureJsonHelpers($t);
        $v = $this->genExpr($e->args[0]);
        $pretty = count($e->args) === 2 ? $this->genExpr($e->args[1]) : 'false';
        return 'tphp_json_enc_' . $t . '(' . $v . ', ' . $pretty . ')';
    }

    // ------------------------------------------------------------------ 助手发射

    private function ensureJsonHelpers(int $t): void
    {
        if (isset($this->jsonEmitted[$t])) {
            return;
        }
        $cls = $this->table->classByCode($t);
        if ($cls === null) {
            return; // Checker 已报错
        }
        $this->jsonEmitted[$t] = true; // 先置位：嵌套类型回环时跳过

        $isStruct = $cls->isStruct;
        $cT = $this->cType($t);
        $fields = $this->jsonFieldsOf($cls);
        $fillParam = $isStruct ? $cT . ' *self' : $cT . ' self';
        $valParam = $cT . ' v';

        // 1) proto 先行：protos 节整体先于 helpers 节，嵌套调用永远可见
        $protos = [
            'static bool tphp_json_chk_' . $t . '(yyjson_val *root)',
            'static void tphp_json_fill_' . $t . '(yyjson_val *root, ' . $fillParam . ')',
            'static ' . $cT . ' tphp_json_decode_' . $t . '(const char *b, int32_t len)',
            'static yyjson_mut_val *tphp_json_val_' . $t . '(yyjson_mut_doc *doc, ' . $valParam . ')',
            'static String tphp_json_enc_' . $t . '(' . $valParam . ', bool pretty)',
        ];
        if (!$isStruct) {
            $protos[] = 'static ' . $cT . ' tphp_json_fillc_' . $t . '(yyjson_val *root)';
        }
        foreach ($protos as $p) {
            $this->sections['protos'] .= $p . ";\n";
        }

        // 2) 嵌套 struct/class（字段、数组元素、可空内层）先发射完整函数体
        foreach ($this->jsonNestedTypes($fields) as $nt) {
            $this->ensureJsonHelpers($nt);
        }

        // 3) 本体（统一 w 发射：属性默认值里的表达式若产生临时，落在本函数体内）
        $savedCur = $this->cur;
        $savedIndent = $this->indent;
        $this->begin('helpers');
        $this->indent = 0;
        $this->emitJsonChk($t, $fields);
        $this->emitJsonFill($t, $cls, $isStruct, $fields, $fillParam);
        if (!$isStruct) {
            $this->emitJsonFillc($t, $cls, $cT);
        }
        $this->emitJsonDecode($t, $cls, $isStruct, $cT);
        $this->emitJsonVal($t, $cls, $isStruct, $fields, $valParam);
        $this->emitJsonEnc($t, $valParam);
        $this->w('');
        $this->cur = $savedCur;
        $this->indent = $savedIndent;
    }

    /** 实例字段（含继承，基类优先——与 C 结构体平铺顺序一致）；跳过静态属性。 @return list<VarSymbol> */
    private function jsonFieldsOf(ClassSymbol $cls): array
    {
        $chain = [];
        for ($c = $cls; $c !== null; $c = $c->parent) {
            array_unshift($chain, $c);
        }
        $out = [];
        foreach ($chain as $c) {
            foreach ($c->props as $prop) {
                if (!$prop->isStatic) {
                    $out[] = $prop;
                }
            }
        }
        return $out;
    }

    /** 字段类型中需要独立助手的 struct/class 类型码（去重）。 @return list<int> */
    private function jsonNestedTypes(array $fields): array
    {
        $out = [];
        foreach ($fields as $f) {
            $t = $f->type;
            while ($this->table->isNullable($t) || $this->table->isArray($t)) {
                $t = $this->table->isNullable($t)
                    ? $this->table->nullableElemOf($t)
                    : $this->table->arrayElemOf($t);
            }
            if ($this->table->isClass($t) && !isset($out[$t])) {
                $out[$t] = true;
            }
        }
        return array_keys($out);
    }

    // ------------------------------------------------------------------ chk（零分配校验）

    private function emitJsonChk(int $t, array $fields): void
    {
        $this->w('static bool tphp_json_chk_' . $t . '(yyjson_val *root)');
        $this->w('{');
        $this->indent = 1;
        $this->w('char __jb[256];');
        $this->w('if (!yyjson_is_obj(root)) {');
        $this->indent++;
        $this->w('snprintf(__jb, sizeof(__jb), "expected object, got %s", ' . $this->jsonGotName('root') . ');');
        $this->w('String __em = tphp_str_from_c(__jb); tphp_err_set(__em); tphp_str_unref(__em);');
        $this->w('return false;');
        $this->indent--;
        $this->w('}');
        foreach ($fields as $f) {
            $fv = $this->tmp('fv');
            $this->w('yyjson_val *' . $fv . ' = yyjson_obj_get(root, ' . $this->cLiteral($f->name) . ');');
            if (!$f->hasDefault) {
                // 缺失且无默认值 → 编译期已知的运行时映射错误（规范映射规则）
                $this->w('if (!' . $fv . ') { String __em = tphp_str_from_c('
                    . $this->cLiteral('missing required field ' . $f->name) . '); tphp_err_set(__em); tphp_str_unref(__em); return false; }');
            }
            $this->w('if (' . $fv . ') {');
            $this->indent++;
            $this->jsonChkValue($f->type, $fv, $f->name);
            $this->indent--;
            $this->w('}');
        }
        $this->w('return true;');
        $this->indent = 0;
        $this->w('}');
        $this->w('');
    }

    /** 单值类型校验（失败：置 err 并 return false）；$label 为空串表示无字段前缀。 */
    private function jsonChkValue(int $type, string $v, string $label): void
    {
        $prefix = $label !== '' ? 'field ' . $label . ': ' : '';
        if ($this->table->isNullable($type)) {
            $this->w('if (!yyjson_is_null(' . $v . ')) {');
            $this->indent++;
            $this->jsonChkValue($this->table->nullableElemOf($type), $v, $label);
            $this->indent--;
            $this->w('}');
            return;
        }
        if ($this->table->isArray($type)) {
            $elem = $this->table->arrayElemOf($type);
            $this->w('if (!yyjson_is_arr(' . $v . ')) {');
            $this->indent++;
            $this->jsonErrSnprintf($prefix . 'expected ' . $this->table->displayName($type) . ', got %s', $v);
            $this->w('return false;');
            $this->indent--;
            $this->w('}');
            $n = $this->tmp('jn');
            $i = $this->tmp('ji');
            $e = $this->tmp('je');
            $this->w('size_t ' . $n . ' = yyjson_arr_size(' . $v . ');');
            $this->w('for (size_t ' . $i . ' = 0; ' . $i . ' < ' . $n . '; ' . $i . '++) {');
            $this->indent++;
            $this->w('yyjson_val *' . $e . ' = yyjson_arr_get(' . $v . ', ' . $i . ');');
            // 元素沿用字段标签（映射规则示例：field ver: expected int, got string）
            $this->jsonChkValue($elem, $e, $label);
            $this->indent--;
            $this->w('}');
            return;
        }
        if ($this->table->isClass($type)) {
            $this->w('if (!yyjson_is_obj(' . $v . ')) {');
            $this->indent++;
            $this->jsonErrSnprintf($prefix . 'expected ' . $this->table->displayName($type) . ', got %s', $v);
            $this->w('return false;');
            $this->indent--;
            $this->w('}');
            $this->w('if (!tphp_json_chk_' . $type . '(' . $v . ')) { return false; }');
            return;
        }
        if ($this->table->isString($type)) {
            $this->jsonChkScalar($v, $prefix, 'yyjson_is_str(', 'string');
            return;
        }
        if ($this->table->isBool($type)) {
            $this->jsonChkScalar($v, $prefix, 'yyjson_is_bool(', 'bool');
            return;
        }
        if ($this->table->isIntLike($type)) {
            $this->jsonChkScalar($v, $prefix, 'yyjson_is_int(', $this->table->displayName($type));
            $lim = $this->intLimits($type);
            if ($lim !== null) {
                $s = $this->tmp('js');
                $this->w('int64_t ' . $s . ' = yyjson_get_sint(' . $v . ');');
                $this->w('if (' . $s . ' < (int64_t)(' . $lim['min'] . ') || ' . $s . ' > (int64_t)(' . $lim['max'] . ')) {');
                $this->indent++;
                $this->w('String __em = tphp_str_from_c('
                    . $this->cLiteral($prefix . 'value out of range for ' . $lim['name']) . '); tphp_err_set(__em); tphp_str_unref(__em);');
                $this->w('return false;');
                $this->indent--;
                $this->w('}');
            }
            return;
        }
        if ($this->table->isFloatLike($type)) {
            // JSON 整数与小数都可入 f64/f32（yyjson_get_num 统一取值）
            $this->jsonChkScalar($v, $prefix, 'yyjson_is_num(', $this->table->displayName($type));
        }
    }

    private function jsonChkScalar(string $v, string $prefix, string $condPrefix, string $expected): void
    {
        $this->w('if (!' . $condPrefix . $v . ')) {');
        $this->indent++;
        $this->jsonErrSnprintf($prefix . 'expected ' . $expected . ', got %s', $v);
        $this->w('return false;');
        $this->indent--;
        $this->w('}');
    }

    /** snprintf 组「…got <类型名>」消息并置 err（fresh 消息置完随即放掉——err_set 持有自己的引用）。 */
    private function jsonErrSnprintf(string $fmt, string $v): void
    {
        $this->w('snprintf(__jb, sizeof(__jb), ' . $this->cLiteral($fmt) . ', ' . $this->jsonGotName($v) . ');');
        $this->w('String __em = tphp_str_from_c(__jb); tphp_err_set(__em); tphp_str_unref(__em);');
    }

    /** JSON 值的类型名（错误消息 got 用）。 */
    private function jsonGotName(string $v): string
    {
        return '(yyjson_is_obj(' . $v . ') ? "object" : yyjson_is_arr(' . $v . ') ? "array"'
            . ' : yyjson_is_str(' . $v . ') ? "string" : yyjson_is_bool(' . $v . ') ? "bool"'
            . ' : yyjson_is_null(' . $v . ') ? "null" : "number")';
    }

    // ------------------------------------------------------------------ fill（不可失败填充）

    private function emitJsonFill(int $t, ClassSymbol $cls, bool $isStruct, array $fields, string $fillParam): void
    {
        $this->w('static void tphp_json_fill_' . $t . '(yyjson_val *root, ' . $fillParam . ')');
        $this->w('{');
        $this->indent = 1;
        // 属性默认值打底（含继承；param 名 self 复用 emitPropDefaults）：JSON 缺失字段保留默认，
        // 缺失且无默认值已被 chk 拦截——fill 只覆盖 JSON 存在的字段。
        // struct decode 入口用纯零值（structInitValue(..., withDefaults=false)）打底，
        // 默认值统一由此处写入——避免 zeroValue 已写默认再被覆盖导致数组默认值泄漏。
        $savedReleases = $this->rcStmtReleases;
        $this->rcStmtReleases = [];
        $this->emitPropDefaults($cls);
        foreach ($this->rcStmtReleases as [$rName, $rType]) {
            $this->rcUnrefStmt($rName, $rType);
        }
        $this->rcStmtReleases = $savedReleases;
        foreach ($fields as $f) {
            $fv = $this->tmp('fv');
            $this->w('yyjson_val *' . $fv . ' = yyjson_obj_get(root, ' . $this->cLiteral($f->name) . ');');
            $this->w('if (' . $fv . ') {');
            $this->indent++;
            $this->jsonFillValue($f->type, $fv, 'self->' . Names::localVar($f->name));
            $this->indent--;
            $this->w('}');
        }
        $this->indent = 0;
        $this->w('}');
        $this->w('');
    }

    /** class 目标：alloc（与 genNewHelper 同款 vtable/dtor，不调 ctor）+ fill。 */
    private function emitJsonFillc(int $t, ClassSymbol $cls, string $cT): void
    {
        $heap = $this->heapFieldsOf($cls);
        $dtor = ($heap !== [] || isset($cls->methods['__destruct']))
            ? Names::method($cls->name, '__dtor')
            : 'NULL';
        $this->w('static ' . $cT . ' tphp_json_fillc_' . $t . '(yyjson_val *root)');
        $this->w('{');
        $this->indent = 1;
        $this->w($cT . ' self = (' . $cT . ')tphp_object_alloc(sizeof(' . Names::classStruct($cls->name) . '), '
            . '(void *)&' . Names::vtableInstance($cls->name) . ', ' . $dtor . ');');
        $this->w('tphp_json_fill_' . $t . '(root, self);');
        $this->w('return self;');
        $this->indent = 0;
        $this->w('}');
        $this->w('');
    }

    /** 单值填充（写入 $dest，chk 已保证类型与范围）。 */
    private function jsonFillValue(int $type, string $v, string $dest): void
    {
        if ($this->table->isNullable($type)) {
            $elem = $this->table->nullableElemOf($type);
            $this->w('if (yyjson_is_null(' . $v . ')) {');
            $this->indent++;
            $this->jsonReleaseDest($type, $dest);
            $this->w($dest . ' = ' . $this->zeroValue($type) . ';');
            $this->indent--;
            $this->w('} else {');
            $this->indent++;
            if ($this->isRefLike($elem)) {
                $this->jsonFillValue($elem, $v, $dest); // 可空指针族：直接写目标
            } else {
                $this->w($dest . '.ok = true;');
                $this->jsonFillValue($elem, $v, $dest . '.v');
            }
            $this->indent--;
            $this->w('}');
            return;
        }
        if ($this->table->isArray($type)) {
            $elem = $this->table->arrayElemOf($type);
            $n = $this->tmp('fa');
            $i = $this->tmp('fi');
            // 前缀避开 __fp16——clang 把 __fp16 当 ARM 半精度浮点类型关键字
            $a = $this->tmp('farr');
            $e = $this->tmp('fe');
            $this->w('size_t ' . $n . ' = yyjson_arr_size(' . $v . ');');
            $this->w('Array *' . $a . ' = tphp_arr_new((int32_t)sizeof(' . $this->elemCType($elem) . '), (int32_t)'
                . $n . ', ' . $this->table->arrayElemFlags($type) . ');');
            $this->emitArrayElemHooks($a, $elem);
            $this->w('for (size_t ' . $i . ' = 0; ' . $i . ' < ' . $n . '; ' . $i . '++) {');
            $this->indent++;
            $this->w('yyjson_val *' . $e . ' = yyjson_arr_get(' . $v . ', ' . $i . ');');
            $this->jsonPushElem($elem, $a, $e);
            $this->indent--;
            $this->w('}');
            // 覆盖前释放旧值：字段默认数组（emitPropDefaults/zeroValue 打底产生的堆持有）被 JSON 覆盖时须 unref
            $this->jsonReleaseDest($type, $dest);
            $this->w($dest . ' = ' . $a . ';');
            return;
        }
        if ($this->table->isClass($type)) {
            if ($this->table->classByCode($type)?->isStruct) {
                $this->w('tphp_json_fill_' . $type . '(' . $v . ', &(' . $dest . '));');
            } else {
                $this->w($dest . ' = tphp_json_fillc_' . $type . '(' . $v . ');');
            }
            return;
        }
        if ($this->table->isString($type)) {
            $this->w($dest . ' = tphp_str_copy(yyjson_get_str(' . $v . '), (int32_t)yyjson_get_len(' . $v . '));');
            return;
        }
        if ($this->table->isBool($type)) {
            $this->w($dest . ' = yyjson_get_bool(' . $v . ');');
            return;
        }
        if ($this->table->isIntLike($type)) {
            $this->w($dest . ' = (' . $this->cType($type) . ')yyjson_get_sint(' . $v . ');');
            return;
        }
        if ($this->table->isFloatLike($type)) {
            $cast = $type === Type::I_FLOAT ? '(float)' : '';
            $this->w($dest . ' = ' . $cast . 'yyjson_get_num(' . $v . ');');
        }
    }

    /**
     * JSON 覆盖目标槽前释放旧值持有的堆引用：数组默认值打底后字段被 JSON 覆盖，
     * 旧数组必须 unref 否则泄漏（槽未打底为 NULL 时 unref 是 no-op）。
     */
    private function jsonReleaseDest(int $type, string $dest): void
    {
        if ($this->table->isNullable($type)) {
            $type = $this->table->nullableElemOf($type);
        }
        if ($this->table->isArray($type)) {
            $this->w('tphp_arr_unref(' . $dest . ');');
        }
    }

    /** 数组元素入容器（可空元素与堆元素手工管理容器引用）。 */
    private function jsonPushElem(int $elem, string $a, string $e): void
    {
        if ($this->table->isNullable($elem)) {
            $inner = $this->table->nullableElemOf($elem);
            $ct = $this->cType($elem);
            if ($this->isRefLike($inner)) {
                // ?class / ?array：null → 入 NULL；非 null → 构建 + 容器 ref + 释放临时
                $np = $this->tmp('np');
                $this->w('if (yyjson_is_null(' . $e . ')) {');
                $this->indent++;
                $this->w($ct . ' ' . $np . ' = NULL;');
                $this->w('tphp_arr_push_raw(' . $a . ', &' . $np . ');');
                $this->indent--;
                $this->w('} else {');
                $this->indent++;
                $this->w($ct . ' ' . $np . ' = ' . $this->jsonBuildExpr($inner, $e) . ';');
                if ($this->table->isArray($inner)) {
                    $this->w('tphp_arr_push_arr(' . $a . ', ' . $np . '); tphp_arr_unref(' . $np . ');');
                } else {
                    $this->w('tphp_arr_push_obj(' . $a . ', ' . $np . '); tphp_object_unref(' . $np . ');');
                }
                $this->indent--;
                $this->w('}');
                return;
            }
            // ?值类型（?int/?string/?struct）：tag 入容器
            $np = $this->tmp('np');
            $this->w($ct . ' ' . $np . ';');
            $this->w('if (yyjson_is_null(' . $e . ')) {');
            $this->indent++;
            $this->w($np . '.ok = false;');
            $this->indent--;
            $this->w('} else {');
            $this->indent++;
            $this->w($np . '.ok = true;');
            $this->jsonFillValue($inner, $e, $np . '.v');
            $this->indent--;
            $this->w('}');
            $this->w('tphp_arr_push_raw(' . $a . ', &' . $np . ');');
            return;
        }
        if ($this->table->isClass($elem)) {
            if ($this->table->classByCode($elem)?->isStruct) {
                $sv = $this->tmp('sv');
                $ct = $this->cType($elem);
                // 纯零打底（默认值由紧随其后的 fill 的 emitPropDefaults 写入，不重复打底）
                $this->w($ct . ' ' . $sv . ' = ' . $this->structInitValue($this->table->classByCode($elem), $elem, false) . ';');
                $this->w('tphp_json_fill_' . $elem . '(' . $e . ', &' . $sv . ');');
                // push 走借用语义（数组补字段级 incref），随后放掉临时本份（与 push_str 同型）
                $pushHooks = $this->arrayElemRcHooks($elem);
                if ($pushHooks !== null) {
                    $this->w($pushHooks['ref'] . '(&' . $sv . ');');
                }
                $this->w('tphp_arr_push_raw(' . $a . ', &' . $sv . ');');
                if ($pushHooks !== null) {
                    $this->w($pushHooks['dtor'] . '(&' . $sv . ');');
                }
            } else {
                $sv = $this->tmp('sv');
                $ct = $this->cType($elem);
                $this->w($ct . ' ' . $sv . ' = tphp_json_fillc_' . $elem . '(' . $e . ');');
                $this->w('tphp_arr_push_obj(' . $a . ', ' . $sv . '); tphp_object_unref(' . $sv . ');');
            }
            return;
        }
        if ($this->table->isArray($elem)) {
            $sv = $this->tmp('sv');
            $this->w('Array *' . $sv . ' = NULL;');
            $this->jsonFillValue($elem, $e, $sv);
            $this->w('tphp_arr_push_arr(' . $a . ', ' . $sv . '); tphp_arr_unref(' . $sv . ');');
            return;
        }
        if ($elem === Type::I_STRING) {
            // 堆串引用计数（R4）：push_str 让数组持自己的引用，fresh 临时随后放掉——
            // 与 Gen 的 hoist → push → unref 形态一致（SSO/字面量免计，长串 slot 计数）
            $sv = $this->tmp('ss');
            $this->w('String ' . $sv . ' = ' . $this->jsonScalarRead($elem, $e) . ';');
            $this->w('tphp_arr_push_str(' . $a . ', ' . $sv . '); tphp_str_unref(' . $sv . ');');
            return;
        }
        // 其余标量无 RC：pushCall 分发
        $this->w($this->pushCall($a, $elem, $this->jsonScalarRead($elem, $e), null) . ';');
    }

    /** 标量从 JSON 值读出的 C 表达式（chk 已保证类型/范围）。 */
    private function jsonScalarRead(int $type, string $v): string
    {
        if ($this->table->isString($type)) {
            return 'tphp_str_copy(yyjson_get_str(' . $v . '), (int32_t)yyjson_get_len(' . $v . '))';
        }
        if ($this->table->isBool($type)) {
            return 'yyjson_get_bool(' . $v . ')';
        }
        if ($this->table->isIntLike($type)) {
            return '(' . $this->cType($type) . ')yyjson_get_sint(' . $v . ')';
        }
        return ($type === Type::I_FLOAT ? '(float)' : '') . 'yyjson_get_num(' . $v . ')';
    }

    /** 非可空堆值的构建表达式（fillc / 数组构建）。 */
    private function jsonBuildExpr(int $type, string $v): string
    {
        if ($this->table->isArray($type)) {
            $tmp = $this->tmp('ba');
            $stmts = 'Array *' . $tmp . ' = NULL; ' . $this->jsonFillArrayInto($type, $v, $tmp);
            return '({ ' . $stmts . ' ' . $tmp . '; })';
        }
        return 'tphp_json_fillc_' . $type . '(' . $v . ')';
    }

    /** 数组构建为单表达式（jsonBuildExpr 用）。 */
    private function jsonFillArrayInto(int $type, string $v, string $dest): string
    {
        $savedCur = $this->cur;
        $savedIndent = $this->indent;
        $buf = $this->sections[$this->cur];
        $this->sections[$this->cur] = '';
        $this->indent = 0;
        $this->jsonFillValue($type, $v, $dest);
        $text = trim($this->sections[$this->cur]);
        $this->sections[$this->cur] = $buf;
        $this->cur = $savedCur;
        $this->indent = $savedIndent;
        return $text;
    }

    // ------------------------------------------------------------------ decode

    private function emitJsonDecode(int $t, ClassSymbol $cls, bool $isStruct, string $cT): void
    {
        $this->w('static ' . $cT . ' tphp_json_decode_' . $t . '(const char *b, int32_t len)');
        $this->w('{');
        $this->indent = 1;
        // struct 打底用纯零值（不套字段默认值）：默认值由 fill 的 emitPropDefaults 写入
        //（若此处先写默认数组、fill 再覆盖 → 旧数组无人释放而泄漏）
        $this->w($cT . ' out = ' . ($isStruct ? $this->structInitValue($cls, $t, false) : 'NULL') . ';');
        $this->w('yyjson_read_err __je;');
        $this->w('yyjson_doc *__jd = yyjson_read_opts((char *)b, (size_t)len, 0, NULL, &__je);');
        $this->w('if (!__jd) {');
        $this->indent++;
        $this->w('char __jb[256];');
        $this->w('snprintf(__jb, sizeof(__jb), "Json::decode failed: %s", __je.msg ? __je.msg : "unknown error");');
        $this->w('String __em = tphp_str_from_c(__jb); tphp_err_set(__em); tphp_str_unref(__em);');
        $this->w('return out;');
        $this->indent--;
        $this->w('}');
        $this->w('yyjson_val *__jr = yyjson_doc_get_root(__jd);');
        $this->w('if (!tphp_json_chk_' . $t . '(__jr)) { yyjson_doc_free(__jd); return out; }');
        if ($isStruct) {
            $this->w('tphp_json_fill_' . $t . '(__jr, &out);');
        } else {
            $this->w('out = tphp_json_fillc_' . $t . '(__jr);');
        }
        $this->w('yyjson_doc_free(__jd);');
        $this->w('return out;');
        $this->indent = 0;
        $this->w('}');
        $this->w('');
    }

    // ------------------------------------------------------------------ encode（val/enc）

    private function emitJsonVal(int $t, ClassSymbol $cls, bool $isStruct, array $fields, string $valParam): void
    {
        $arrow = $isStruct ? '.' : '->';
        $this->w('static yyjson_mut_val *tphp_json_val_' . $t . '(yyjson_mut_doc *doc, ' . $valParam . ')');
        $this->w('{');
        $this->indent = 1;
        if (!$isStruct) {
            $this->w('if (!v) { tphp_panic("cannot encode a null object"); }');
        }
        $this->w('yyjson_mut_val *obj = yyjson_mut_obj(doc);');
        foreach ($fields as $f) {
            $val = $this->jsonValExpr($f->type, 'v' . $arrow . Names::localVar($f->name));
            $this->w('yyjson_mut_obj_add_val(doc, obj, ' . $this->cLiteral($f->name) . ', ' . $val . ');');
        }
        $this->w('return obj;');
        $this->indent = 0;
        $this->w('}');
        $this->w('');
    }

    private function emitJsonEnc(int $t, string $valParam): void
    {
        $this->w('static String tphp_json_enc_' . $t . '(' . $valParam . ', bool pretty)');
        $this->w('{');
        $this->indent = 1;
        $this->w('yyjson_mut_doc *doc = yyjson_mut_doc_new(NULL);');
        $this->w('yyjson_mut_doc_set_root(doc, tphp_json_val_' . $t . '(doc, v));');
        $this->w('size_t __wl = 0;');
        $this->w('char *__wp = yyjson_mut_write(doc, pretty ? YYJSON_WRITE_PRETTY : 0, &__wl);');
        $this->w('if (!__wp) { yyjson_mut_doc_free(doc); tphp_panic("json encode failed"); }');
        $this->w('String __ws = tphp_str_copy(__wp, (int32_t)__wl);');
        $this->w('free(__wp);');
        $this->w('yyjson_mut_doc_free(doc);');
        $this->w('return __ws;');
        $this->indent = 0;
        $this->w('}');
        $this->w('');
    }

    /** 单值 → yyjson_mut_val* 表达式（key/值借用安全：key 为字面量、值拷贝进 doc）。 */
    private function jsonValExpr(int $type, string $v): string
    {
        if ($this->table->isNullable($type)) {
            $elem = $this->table->nullableElemOf($type);
            if ($this->isRefLike($elem)) {
                // 可空指针族（?class/?array）：NULL 判别
                $inner = $this->jsonValExpr($elem, $v);
                return '(' . $v . ' ? (' . $inner . ') : yyjson_mut_null(doc))';
            }
            // 值类型 tag（?int/?string/?struct）：.ok 判别、.v 取值
            $inner = $this->jsonValExpr($elem, $v . '.v');
            return '(' . $v . '.ok ? (' . $inner . ') : yyjson_mut_null(doc))';
        }
        if ($this->table->isClass($type)) {
            return 'tphp_json_val_' . $type . '(doc, ' . $v . ')';
        }
        if ($this->table->isArray($type)) {
            $elem = $this->table->arrayElemOf($type);
            $av = $this->tmp('va');
            $ai = $this->tmp('vi');
            $ae = $this->tmp('ve');
            return '({ yyjson_mut_val *' . $av . ' = yyjson_mut_arr(doc); '
                . 'for (int32_t ' . $ai . ' = 0; ' . $ai . ' < (' . $v . ')->length; ' . $ai . '++) { '
                . 'yyjson_mut_val *' . $ae . ' = ' . $this->jsonArrElemVal($elem, $v, $ai) . '; '
                . 'yyjson_mut_arr_add_val(' . $av . ', ' . $ae . '); } '
                . $av . '; })';
        }
        if ($this->table->isString($type)) {
            // strncpy 拷入 doc：字段/元素字符串的生命周期与 doc 解耦（含内嵌 NUL）
            return 'yyjson_mut_strncpy(doc, tphp_str_cref(&(' . $v . ')), (size_t)(' . $v . ').length)';
        }
        if ($this->table->isBool($type)) {
            return 'yyjson_mut_bool(doc, ' . $v . ')';
        }
        if ($this->table->isIntLike($type)) {
            return 'yyjson_mut_int(doc, (int64_t)(' . $v . '))';
        }
        return 'yyjson_mut_real(doc, (double)(' . $v . '))';
    }

    /** 数组元素 → yyjson_mut_val* 表达式（读取借用源数组，无需 RC）。 */
    private function jsonArrElemVal(int $elem, string $arr, string $idx): string
    {
        if ($this->table->isNullable($elem)) {
            $inner = $this->table->nullableElemOf($elem);
            $np = $this->tmp('rv');
            $ct = $this->cType($elem);
            if ($this->isRefLike($inner)) {
                return '({ ' . $ct . ' ' . $np . '; tphp_arr_get_raw(' . $arr . ', ' . $idx . ', &' . $np . '); '
                    . $np . ' ? (' . $this->jsonValExpr($inner, $np) . ') : yyjson_mut_null(doc); })';
            }
            return '({ ' . $ct . ' ' . $np . '; tphp_arr_get_raw(' . $arr . ', ' . $idx . ', &' . $np . '); '
                . $np . '.ok ? (' . $this->jsonValExpr($inner, $np . '.v') . ') : yyjson_mut_null(doc); })';
        }
        if ($this->table->isString($elem)) {
            $s = $this->tmp('rs');
            return '({ String ' . $s . ' = tphp_arr_get_str(' . $arr . ', ' . $idx . '); '
                . 'yyjson_mut_strncpy(doc, tphp_str_cref(&' . $s . '), (size_t)' . $s . '.length); })';
        }
        if ($this->table->isClass($elem)) {
            if ($this->table->classByCode($elem)?->isStruct) {
                $s = $this->tmp('rs');
                return '({ ' . $this->cType($elem) . ' ' . $s . '; tphp_arr_get_raw(' . $arr . ', ' . $idx . ', &'
                    . $s . '); tphp_json_val_' . $elem . '(doc, ' . $s . '); })';
            }
            $p = $this->tmp('rp');
            return '({ ' . $this->cType($elem) . ' ' . $p . '; tphp_arr_get_raw(' . $arr . ', ' . $idx . ', &'
                . $p . '); tphp_json_val_' . $elem . '(doc, ' . $p . '); })';
        }
        if ($this->table->isArray($elem)) {
            $p = $this->tmp('rp');
            return '({ Array *' . $p . '; tphp_arr_get_raw(' . $arr . ', ' . $idx . ', &' . $p . '); '
                . $this->jsonValExpr($elem, $p) . '; })';
        }
        return $this->jsonValExpr($elem, $this->jsonArrScalarRead($elem, $arr, $idx));
    }

    /** 标量元素读取（镜像 genIndex 分发）。 */
    private function jsonArrScalarRead(int $elem, string $arr, string $idx): string
    {
        if ($elem === Type::I_INT) {
            return 'tphp_arr_get_int(' . $arr . ', ' . $idx . ')';
        }
        if ($elem === Type::I_F64) {
            return 'tphp_arr_get_double(' . $arr . ', ' . $idx . ')';
        }
        if ($elem === Type::I_FLOAT) {
            return 'tphp_arr_get_float(' . $arr . ', ' . $idx . ')';
        }
        if ($elem === Type::I_BOOL) {
            return 'tphp_arr_get_bool(' . $arr . ', ' . $idx . ')';
        }
        $ct = $this->elemCType($elem);
        return '({ ' . $ct . ' __e; tphp_arr_get_raw(' . $arr . ', ' . $idx . ', &__e); __e; })';
    }
}
