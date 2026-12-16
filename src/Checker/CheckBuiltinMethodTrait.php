<?php

declare(strict_types=1);

namespace Tphp\Checker;

use Tphp\Ast\Expr;
use Tphp\Ast\expr\CallExpr;
use Tphp\Ast\expr\MethodCall;
use Tphp\Ast\expr\NameExpr;
use Tphp\Ast\expr\StrLit;
use Tphp\Type\Type;

/**
 * 内置方法（规范 08 数组 / 06 字符串章）：
 * 数组与字符串的方法表校验。checkBuiltinMethod 返回 null = 非已知内置方法
 * （交回原路径报「类型不能调用方法」）。
 */
trait CheckBuiltinMethodTrait
{
    // ---------------------------------------------------- 对象编译器生成成员

    /**
     * 类/struct 的编译器生成成员（规范 12/17 章）：dump(depth) / clone。
     * 枚举不提供（规范 11 章）→ 返回 null 走原路径报错。
     */
    private function checkObjectBuiltinMethod(MethodCall $e, \Tphp\Table\ClassSymbol $cls): ?int
    {
        if ($cls->isEnum) {
            return null;
        }
        switch ($e->name) {
            case 'dump':
                if (count($e->args) > 1) {
                    $this->error('dump() takes at most one depth argument (spec 12: dump(int $depth = 1))', $e->pos);
                }
                if (isset($e->args[0])) {
                    $at = $this->checkExpr($e->args[0]);
                    if (!$this->table->isIntLike($at)) {
                        $this->error('dump() depth parameter must be int (got ' . $this->table->displayName($at) . ')', $e->args[0]->pos);
                    }
                }
                return Type::I_STRING;
            case 'clone':
                if (count($e->args) !== 0) {
                    $this->error('clone() takes no arguments', $e->pos);
                    foreach ($e->args as $a) {
                        $this->checkExpr($a);
                    }
                }
                return $cls->code;
            default:
                return null;
        }
    }

    // ------------------------------------------------------------ 内置函数

    /** printf（规范 04 章）：格式串编译期校验——字面量、转换符集合、实参个数与类型。 */
    private function checkPrintf(CallExpr $e): int
    {
        if (count($e->args) < 1) {
            $this->error('printf() requires a format string argument', $e->pos);
            return Type::I_VOID;
        }
        $fmtArg = $e->args[0];
        $this->checkExpr($fmtArg);
        if (!$fmtArg instanceof StrLit) {
            $this->error('printf() format string must be a string literal (compile-time check, spec 04)', $fmtArg->pos);
            foreach (array_slice($e->args, 1) as $a) {
                $this->checkExpr($a);
            }
            return Type::I_VOID;
        }
        $specs = $this->printfSpecs($fmtArg->value, $e->pos);
        $rest = array_slice($e->args, 1);
        if (count($rest) < count($specs)) {
            $this->error('printf() fewer arguments than conversion specifiers (need ' . count($specs) . ', got ' . count($rest) . ')', $e->pos);
        }
        foreach ($specs as $i => $conv) {
            if (!isset($rest[$i])) {
                continue;
            }
            $at = $this->checkExpr($rest[$i]);
            $ok = match ($conv) {
                'd', 'x', 'X', 'o', 'c' => $this->table->isIntLike($at),
                's' => $this->table->isString($at),
                default => $this->table->isNumeric($at), // f / e
            };
            if (!$ok) {
                $this->error(
                    "printf() %{$conv} does not match the argument type (got " . $this->table->displayName($at) . ')',
                    $rest[$i]->pos,
                );
            }
        }
        for ($i = count($specs); $i < count($rest); $i++) {
            $this->checkExpr($rest[$i]);
        }
        return Type::I_VOID;
    }

    /**
     * 提取格式串的转换符列表（`%%` 除外；标志/宽度/精度跳过）。
     * @return list<string>
     */
    private function printfSpecs(string $fmt, ?\Tphp\Token\Pos $pos): array
    {
        $out = [];
        $n = strlen($fmt);
        for ($i = 0; $i < $n; $i++) {
            if ($fmt[$i] !== '%') {
                continue;
            }
            if ($i + 1 >= $n) {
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
                break;
            }
            $c = $fmt[$j];
            if ($c === '%') {
                $i = $j;
                continue;
            }
            if (strpos('dsfexXoc', $c) === false) {
                $this->error("printf() unsupported conversion specifier %{$c} (spec 04: %d %s %f %e %x %X %o %c %%)", $pos);
            } else {
                $out[] = $c;
            }
            $i = $j;
        }
        return $out;
    }

    /** strval/intval/floatval/boolval（规范 04 章：单参数，标量/数值限定）。 */
    private function checkConvertCall(CallExpr $e, string $name): int
    {
        if (count($e->args) !== 1) {
            $this->error("{$name}() accepts only one argument", $e->pos);
            foreach ($e->args as $a) {
                $this->checkExpr($a);
            }
            return $name === 'strval' ? Type::I_STRING : ($name === 'boolval' ? Type::I_BOOL : Type::I_F64);
        }
        $at = $this->checkExpr($e->args[0]);
        $num = $this->table->isNumeric($at);
        $scalar = $num || $this->table->isString($at) || $this->table->isBool($at);
        $bad = match ($name) {
            'strval', 'boolval' => !$scalar,
            default => !$num, // intval / floatval 需要数值
        };
        if ($bad) {
            $this->error("{$name}() parameter type mismatch (got " . $this->table->displayName($at) . ')', $e->args[0]->pos);
        }
        return match ($name) {
            'strval' => Type::I_STRING,
            'intval' => Type::I_INT,
            'boolval' => Type::I_BOOL,
            default => Type::I_F64, // floatval
        };
    }

    /** 方法实参个数校验；不合时仍检查各实参以尽量多报错。返回是否通过。 */
    private function bmArity(MethodCall $e, int $min, int $max): bool
    {
        $n = count($e->args);
        if ($n < $min || $n > $max) {
            $want = $min === $max ? (string) $min : $min . '~' . $max;
            $this->error("'{$e->name}()' wrong number of arguments (expected {$want}, got {$n})", $e->pos);
            foreach ($e->args as $a) {
                $this->checkExpr($a);
            }
            return false;
        }
        return true;
    }

    /** 第 $i 个实参须可赋给 $want（数组字面量实参按 $want 元素类型上下文定型）。 */
    private function bmArg(MethodCall $e, int $i, int $want, string $what): void
    {
        $at = $this->checkExprWith($e->args[$i], $want);
        if ($want !== Type::NONE && !$this->assignableExpr($want, $e->args[$i])) {
            $this->error(
                "'{$e->name}()' parameter " . ($i + 1) . " must be {$what}: expected "
                . $this->table->displayName($want) . ', got ' . $this->table->displayName($at),
                $e->args[$i]->pos,
            );
        }
    }

    /**
     * 校验内置方法的回调实参（fn 类型：闭包字面量 / fn 类型变量 / 具名函数）。
     * 值按 wantParams → 回调形参直传（C 无隐式收缩，故要求 want 可赋给形参）。
     *
     * @param list<int> $wantParams
     * @return int 回调返回类型（失败为 Type::NONE）
     */
    private function checkBuiltinCallback(MethodCall $e, Expr $arg, array $wantParams, int $wantRet): int
    {
        $label = "'{$e->name}()' callback";
        if ($arg instanceof NameExpr) {
            $fn = $this->table->fns[$arg->name] ?? null;
            if ($fn === null || $fn->isBuiltin) {
                $this->checkExpr($arg); // 交回原路径报错（未定义 / 内置不可作值传递）
                return Type::NONE;
            }
            if (count($fn->params) !== count($wantParams)) {
                $this->error($label . "parameter count mismatch (expected " . count($wantParams) . ', got ' . count($fn->params) . ')', $arg->pos);
                return Type::NONE;
            }
            foreach ($wantParams as $i => $wp) {
                if (!$this->assignable($wp, $fn->params[$i]->type)) {
                    $this->error(
                        $label . "parameter " . ($i + 1) . " type mismatch: callback needs "
                        . $this->table->displayName($fn->params[$i]->type) . ', element is '
                        . $this->table->displayName($wp),
                        $arg->pos,
                    );
                    return Type::NONE;
                }
            }
            if ($wantRet !== Type::NONE && !$this->assignable($wantRet, $fn->ret)) {
                $this->error(
                    $label . 'return type mismatch: expected ' . $this->table->displayName($wantRet)
                    . ', got ' . $this->table->displayName($fn->ret),
                    $arg->pos,
                );
                return Type::NONE;
            }
            $arg->fnAdapter = ['ret' => $fn->ret, 'params' => $wantParams];
            return $fn->ret;
        }

        $ft = $this->checkExpr($arg);
        if ($ft === Type::NONE) {
            return Type::NONE;
        }
        if (!$this->table->isFnType($ft)) {
            $this->error($label . 'requires fn type (got ' . $this->table->displayName($ft) . ')', $arg->pos);
            return Type::NONE;
        }
        $ps = $this->table->fnParamsOf($ft);
        $ret = $this->table->fnRetOf($ft);
        if (count($ps) !== count($wantParams)) {
            $this->error($label . 'parameter count mismatch (expected ' . count($wantParams) . ', got ' . count($ps) . ')', $arg->pos);
            return Type::NONE;
        }
        foreach ($wantParams as $i => $wp) {
            if (!$this->assignable($wp, $ps[$i])) {
                $this->error(
                    $label . 'parameter ' . ($i + 1) . ' type mismatch: callback needs '
                    . $this->table->displayName($ps[$i]) . ', element is ' . $this->table->displayName($wp),
                    $arg->pos,
                );
                return Type::NONE;
            }
        }
        if ($wantRet !== Type::NONE && !$this->assignable($wantRet, $ret)) {
            $this->error(
                $label . 'return type mismatch: expected ' . $this->table->displayName($wantRet)
                . ', got ' . $this->table->displayName($ret),
                $arg->pos,
            );
            return Type::NONE;
        }
        return $ret;
    }

    /** sort/min/max 的元素可比较性（规范 08 章：元素需可比较）。 */
    private function bmRequireComparable(MethodCall $e, int $t): bool
    {
        if ($this->orderable($t, $t)) {
            return true;
        }
        $this->error("'{$e->name}()' requires comparable elements (numeric or string), got " . $this->table->displayName($t), $e->pos);
        return false;
    }

    /** 相等搜索类方法的元素边界（与 `in` 同规则，规范 16/08 章）。 */
    private function bmRequireSearchable(MethodCall $e, int $t): bool
    {
        if ($this->table->isNullable($t) || $this->table->isInterface($t)) {
            $this->error("'{$e->name}()' nullable element and interface element arrays are not supported yet (boxing semantics)", $e->pos);
            return false;
        }
        if ($this->table->isClass($t) && $this->table->classByCode($t)?->isStruct) {
            $this->error("'{$e->name}()' struct element arrays are not supported (struct has no value equality semantics)", $e->pos);
            return false;
        }
        return true;
    }

    /** print/println 可打印类型（规范 04 章格式表）：标量/null/?T/数组（递归）/具体类；接口与 fn 不可。 */
    private function printableType(int $t): bool
    {
        if ($t === Type::I_NULL || $this->table->isScalar($t)) {
            return true;
        }
        if ($this->table->isNullable($t)) {
            return $this->printableType($this->table->nullableElemOf($t));
        }
        if ($this->table->isArray($t)) {
            return $this->printableType($this->table->arrayElemOf($t));
        }
        if ($this->table->isInterface($t)) {
            return true; // 运行时真实类名（规范 04 章）
        }
        if ($this->table->isClass($t)) {
            return true;
        }
        return false;
    }

    // ---------------------------------------------------------------- 字符串

    /** 字符串方法（规范 06 章）；非内置方法返回 null。 */
    private function checkStringMethod(MethodCall $e): ?int
    {
        $S = Type::I_STRING;
        $I = Type::I_INT;
        switch ($e->name) {
            case 'length':
            case 'charLength':
                $this->bmArity($e, 0, 0);
                return Type::I_INT;

            case 'isEmpty':
                $this->bmArity($e, 0, 0);
                return Type::I_BOOL;

            case 'contains':
            case 'startsWith':
            case 'endsWith':
                if ($this->bmArity($e, 1, 1)) {
                    $this->bmArg($e, 0, $S, 'string');
                }
                return Type::I_BOOL;

            case 'indexOf':
            case 'lastIndexOf':
                if ($this->bmArity($e, 1, 1)) {
                    $this->bmArg($e, 0, $S, 'string');
                }
                return $this->table->nullableOf($I);

            case 'charAt':
                if ($this->bmArity($e, 1, 1)) {
                    $this->bmArg($e, 0, $I, 'int');
                }
                return $S;

            case 'byteAt':
                if ($this->bmArity($e, 1, 1)) {
                    $this->bmArg($e, 0, $I, 'int');
                }
                return Type::I_U8;

            case 'substr':
            case 'substrBytes':
                if ($this->bmArity($e, 2, 2)) {
                    $this->bmArg($e, 0, $I, 'int');
                    $this->bmArg($e, 1, $I, 'int');
                }
                return $S;

            case 'slice':
                if ($this->bmArity($e, 1, 2)) {
                    $this->bmArg($e, 0, $I, 'int');
                    if (count($e->args) > 1) {
                        $this->bmArg($e, 1, $this->table->nullableOf($I), '?int');
                    }
                }
                return $S;

            case 'split':
                if ($this->bmArity($e, 1, 1)) {
                    $this->bmArg($e, 0, $S, 'string');
                }
                return $this->table->arrayOf($S);

            case 'chars':
            case 'lines':
                $this->bmArity($e, 0, 0);
                return $this->table->arrayOf($S);

            case 'trim':
            case 'trimStart':
            case 'trimEnd':
            case 'toUpper':
            case 'toLower':
                $this->bmArity($e, 0, 0);
                return $S;

            case 'replace':
                if ($this->bmArity($e, 2, 2)) {
                    $this->bmArg($e, 0, $S, 'string');
                    $this->bmArg($e, 1, $S, 'string');
                }
                return $S;

            case 'repeat':
                if ($this->bmArity($e, 1, 1)) {
                    $this->bmArg($e, 0, $I, 'int');
                }
                return $S;

            case 'padStart':
            case 'padEnd':
                if ($this->bmArity($e, 2, 2)) {
                    $this->bmArg($e, 0, $I, 'int');
                    $this->bmArg($e, 1, $S, 'string');
                }
                return $S;

            default:
                return null;
        }
    }

    // ---------------------------------------------------------------- 数组

    /** 数组方法（规范 08 章）；非内置方法返回 null。 */
    private function checkArrayMethod(MethodCall $e, int $arrT): ?int
    {
        $T = $this->table->arrayElemOf($arrT);
        $I = Type::I_INT;
        $S = Type::I_STRING;
        switch ($e->name) {
            case 'length':
            case 'capacity':
                $this->bmArity($e, 0, 0);
                return $I;

            case 'isEmpty':
                $this->bmArity($e, 0, 0);
                return Type::I_BOOL;

            case 'reserve':
                if ($this->bmArity($e, 1, 1)) {
                    $this->bmArg($e, 0, $I, 'int');
                }
                return Type::I_VOID;

            case 'push':
                if ($this->bmArity($e, 1, 1)) {
                    $this->bmArg($e, 0, $T, 'element type');
                }
                return Type::I_VOID;

            case 'pushAll':
                if ($this->bmArity($e, 1, 1)) {
                    $this->bmArg($e, 0, $arrT, 'array');
                }
                return Type::I_VOID;

            case 'pop':
                $this->bmArity($e, 0, 0);
                return $this->table->nullableOf($T);

            case 'insert':
                if ($this->bmArity($e, 2, 2)) {
                    $this->bmArg($e, 0, $I, 'int');
                    $this->bmArg($e, 1, $T, 'element type');
                }
                return Type::I_VOID;

            case 'removeAt':
                if ($this->bmArity($e, 1, 1)) {
                    $this->bmArg($e, 0, $I, 'int');
                }
                return $T;

            case 'clear':
                $this->bmArity($e, 0, 0);
                return Type::I_VOID;

            case 'get':
                if ($this->bmArity($e, 1, 1)) {
                    $this->bmArg($e, 0, $I, 'int');
                }
                return $this->table->nullableOf($T);

            case 'indexOf':
            case 'lastIndexOf':
                if ($this->bmArity($e, 1, 1)) {
                    $this->bmArg($e, 0, $T, 'element type');
                    $this->bmRequireSearchable($e, $T);
                }
                return $this->table->nullableOf($I);

            case 'contains':
            case 'count':
                if ($this->bmArity($e, 1, 1)) {
                    $this->bmArg($e, 0, $T, 'element type');
                    $this->bmRequireSearchable($e, $T);
                }
                return $e->name === 'count' ? $I : Type::I_BOOL;

            case 'slice':
                if ($this->bmArity($e, 2, 2)) {
                    $this->bmArg($e, 0, $I, 'int');
                    $this->bmArg($e, 1, $this->table->nullableOf($I), '?int');
                }
                return $arrT;

            case 'concat':
                if ($this->bmArity($e, 1, 1)) {
                    $this->bmArg($e, 0, $arrT, 'array');
                }
                return $arrT;

            case 'reverse':
            case 'clone':
                $this->bmArity($e, 0, 0);
                return $arrT;

            case 'sort':
                $this->bmArity($e, 0, 0);
                $this->bmRequireComparable($e, $T);
                return $arrT;

            case 'sortBy':
                if ($this->bmArity($e, 1, 1)) {
                    $this->checkBuiltinCallback($e, $e->args[0], [$T], $I);
                }
                return $arrT;

            case 'join':
                if ($this->bmArity($e, 1, 1)) {
                    $this->bmArg($e, 0, $S, 'string');
                }
                if (!$this->table->isScalar($T)) {
                    $this->error("'join()' only supports arrays of scalar elements, got " . $this->table->displayName($T), $e->pos);
                }
                return $S;

            case 'sum':
                $this->bmArity($e, 0, 0);
                if (!$this->table->isNumeric($T)) {
                    $this->error("'sum()' only supports numeric arrays, got " . $this->table->displayName($T), $e->pos);
                }
                return $T;

            case 'min':
            case 'max':
                $this->bmArity($e, 0, 0);
                $this->bmRequireComparable($e, $T);
                return $this->table->nullableOf($T);

            case 'map':
                if ($this->bmArity($e, 1, 1)) {
                    $u = $this->checkBuiltinCallback($e, $e->args[0], [$T], Type::NONE);
                    if ($u !== Type::NONE && $this->table->isVoid($u)) {
                        $this->error("'map()' callback must not return void", $e->args[0]->pos);
                        return $arrT;
                    }
                    return $u === Type::NONE ? $arrT : $this->table->arrayOf($u);
                }
                return $arrT;

            case 'filter':
                if ($this->bmArity($e, 1, 1)) {
                    $this->checkBuiltinCallback($e, $e->args[0], [$T], Type::I_BOOL);
                }
                return $arrT;

            case 'reduce':
                if ($this->bmArity($e, 2, 2)) {
                    $u = $this->checkExpr($e->args[1]);
                    $this->checkBuiltinCallback($e, $e->args[0], [$u, $T], $u);
                    return $u;
                }
                return Type::NONE;

            case 'any':
            case 'all':
                if ($this->bmArity($e, 1, 1)) {
                    $this->checkBuiltinCallback($e, $e->args[0], [$T], Type::I_BOOL);
                }
                return Type::I_BOOL;

            case 'find':
                if ($this->bmArity($e, 1, 1)) {
                    $this->checkBuiltinCallback($e, $e->args[0], [$T], Type::I_BOOL);
                }
                return $this->table->nullableOf($T);

            case 'findIndex':
                if ($this->bmArity($e, 1, 1)) {
                    $this->checkBuiltinCallback($e, $e->args[0], [$T], Type::I_BOOL);
                }
                return $this->table->nullableOf($I);

            default:
                return null;
        }
    }
}
