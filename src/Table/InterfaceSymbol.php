<?php

declare(strict_types=1);

namespace Tphp\Table;

use Tphp\Ast\Expr;
use Tphp\Token\Pos;

/**
 * 接口符号：方法签名集（Go itab 风格的静态接口）+ 可选常量 + 可选属性契约（规范 13 章）。
 *
 * orderedMethods() 给出 itab 的槽位顺序：父接口槽位在前（前缀布局），
 * 本接口新增方法在后——子接口的 itab 指针可安全地按父接口布局复用。
 */
final class InterfaceSymbol
{
    /** @var array<string, FnSymbol> 方法名 → 签名 */
    public array $methods = [];

    /**
     * 接口静态方法（规范 13 章：public static function create(): self;）。
     * 纯契约、不进 itab；实现类必须提供同签名的 public static 方法。
     *
     * @var array<string, FnSymbol>
     */
    public array $staticMethods = [];

    /** @var list<InterfaceSymbol> 已解析的父接口 */
    public array $extends = [];

    /**
     * 接口常量（规范 13 章：实现类可覆盖，经接口名访问恒为接口值；含继承展平）。
     * owner 恒为 null（非类成员，恒 public）。
     *
     * @var array<string, ConstSymbol>
     */
    public array $consts = [];

    /**
     * 属性契约（规范 13 章：不占存储，实现类提供；实现类省略时按接口默认值合成——用户裁决 2026-11-30）。
     *
     * @var array<string, array{type: int, hasDefault: bool, default: Expr|null, pos: Pos}>
     */
    public array $props = [];

    public function __construct(
        public readonly string $name,
        public readonly int $code,
        public readonly ?Pos $pos = null,
    ) {
    }

    /** 沿 extends 链查找方法签名。 */
    public function findMethod(string $name): ?FnSymbol
    {
        if (isset($this->methods[$name])) {
            return $this->methods[$name];
        }
        foreach ($this->extends as $parent) {
            $fn = $parent->findMethod($name);
            if ($fn !== null) {
                return $fn;
            }
        }
        return null;
    }

    /** itab 槽位顺序：父接口在前、本接口新增在后（去重）。 */
    public function orderedMethods(): array
    {
        $out = [];
        foreach ($this->extends as $parent) {
            foreach ($parent->orderedMethods() as $name => $fn) {
                $out[$name] = $fn;
            }
        }
        foreach ($this->methods as $name => $fn) {
            $out[$name] ??= $fn;
        }
        return $out;
    }

    /** 自身及全部祖先接口（去重）。 */
    public function extendsClosure(): array
    {
        $out = [$this->name => $this];
        foreach ($this->extends as $parent) {
            foreach ($parent->extendsClosure() as $name => $iface) {
                $out[$name] ??= $iface;
            }
        }
        return $out;
    }

    public function isSubinterfaceOf(self $other): bool
    {
        if ($this === $other) {
            return true;
        }
        foreach ($this->extends as $parent) {
            if ($parent->isSubinterfaceOf($other)) {
                return true;
            }
        }
        return false;
    }

    /** 沿 extends 链查找常量（规范 13 章接口常量继承）。 */
    public function findConst(string $name): ?ConstSymbol
    {
        if (isset($this->consts[$name])) {
            return $this->consts[$name];
        }
        foreach ($this->extends as $parent) {
            $c = $parent->findConst($name);
            if ($c !== null) {
                return $c;
            }
        }
        return null;
    }

    /** 沿 extends 链查找属性契约。 @return array{type: int, hasDefault: bool, default: Expr|null, pos: Pos}|null */
    public function findProp(string $name): ?array
    {
        if (isset($this->props[$name])) {
            return $this->props[$name];
        }
        foreach ($this->extends as $parent) {
            $p = $parent->findProp($name);
            if ($p !== null) {
                return $p;
            }
        }
        return null;
    }
}
