<?php

declare(strict_types=1);

namespace Tphp\Table;

use Tphp\Token\Pos;

/**
 * 函数/方法符号。
 *
 * 全局函数与类方法共用一个符号；isMethod 为 true 时 ownerClass 指向所属类。
 * 内置函数（len/dump）用 isBuiltin 标记，签名由 Checker 按调用点校验。
 */
final class FnSymbol
{
    /** @var list<ParamSymbol> */
    public array $params = [];

    /** `!T` / `: !` 返回类型：可能 panic（规范 14/15 章；阶段 6 接 err 传播）。 */
    public bool $mayPanic = false;

    public function __construct(
        public readonly string $name,
        public readonly ?Pos $pos = null,
        public bool $isMethod = false,
        public ?ClassSymbol $ownerClass = null,
        public bool $isStatic = false,
        public bool $isCtor = false,
        public string $vis = 'public',
        public int $ret = 0,
        public bool $isBuiltin = false,
        public bool $isDefined = true,
        public bool $isDtor = false, // __destruct 用户析构（对象引用归零时先于字段释放调用）
        public bool $needsDepthGuard = true, // 在调用环上（或未分析）→ 插深度保护；Checker 环检测后收敛
        public bool $forceDepthGuard = false, // 经闭包等不可静态分析的调用 → 强制保护
        public bool $usesLsb = false, // 静态方法体内使用 static::（延迟静态绑定）→ 签名携带链参数（规范 12 章）
        public bool $retIsSelf = false, // 接口方法返回类型为 self（规范 13 章：延迟绑定到实现类；签名记录为接口码）
        public bool $isExtern = false, // extern fn C_x(...);（规范 18 章，无函数体）
        public string $cName = '',     // extern：去掉 C_ 前缀的 C 符号名
        public string $exportAs = '',  // #[export("sym")]：导出给 C 的符号名（空 = 不导出）
    ) {}

    /** 方法体（AST 语句表）。 */
    public ?array $body = null;

    /** 注册顺序（决定方法体检查与函数生成顺序）。 */
    public int $ordinal = 0;
}
