<?php

declare(strict_types=1);

namespace Tphp\Token;

/**
 * 词法单元种类（单一枚举）。
 *
 * 关键字与类型名都是独立 case，杜绝旧版把内置函数名硬编码进词法层的做法。
 */
enum TokenKind
{
    case Eof;
    case Unknown;

    // 字面量与名字
    case IntLit;
    case FloatLit;
    case StrLit;      // '...' 单引号，原始内容
    case DStrLit;     // "..." 双引号，原始内容（可能含插值）
    case RawStrLit;   // heredoc 单引号开始标识（规范 06 章 rule 4：原文，不解释变量与转义）
    case BacktickChar; // `x` 反引号字符字面量（match 范围模式，规范 09 章）
    case Ident;       // 名字（函数/类/类型别名 c.*）
    case Var;         // $name

    // 关键字 — 控制流
    case KwIf;
    case KwElseIf;
    case KwElse;
    case KwFor;
    case KwAs;
    case KwCase;
    case KwDefault;
    case KwBreak;
    case KwContinue;
    case KwReturn;
    case KwMatch;
    case KwGoto;
    case KwIn;        // in 成员判断（规范 16 章优先级 7）；!in 由 Parser 组合为二元运算
    case NotIn;       // !in（Parser 组合出的二元运算，非词法直出）

    // 关键字 — 声明
    case KwFunction;
    case KwFn;      // fn(...) => expr 箭头闭包
    case KwClass;
    case KwStruct;
    case KwConst;
    case KwExtends;
    case KwInterface;
    case KwEnum;      // enum Name [: int|string] { case X = v; ... } 枚举类（KwCase 复用 switch 的 case）
    case KwImplements;
    case KwNamespace;
    case KwUse;
    case KwNew;
    case KwThis;
    case KwSelf;
    case KwParent;
    case KwPublic;
    case KwPrivate;
    case KwProtected;
    case KwStatic;
    case KwExtern;    // extern fn C_name(...); C 互操作声明（规范 18 章）

    // 关键字 — 字面量 / 语句
    case KwTrue;
    case KwFalse;
    case KwNull;
    case KwOr;
    case KwVar;      // var $x = 1（变量声明的可选前缀，规范 03 章）

    // 类型关键字（规范 05 章：i8~u64、f32/f64、int/float 为别名）
    case KwInt;
    case KwFloat;
    case KwI8;
    case KwI16;
    case KwI32;
    case KwI64;
    case KwU8;
    case KwU16;
    case KwU32;
    case KwU64;
    case KwF32;
    case KwF64;
    case KwBool;
    case KwString;
    case KwInstanceof;
    case KwVoid;
    case KwVoidptr;   // voidptr 类型关键字（规范 18 章 C 互操作）
    case KwCfun;      // cfun(T): R 单字 C 函数指针类型（规范 18 章）

    // C 互操作指令（规范 18 章）：整行 token（#include/#flag/#if/#elseif/#else/#pkgconfig）
    case DirLine;
    case DirAttr;     // #[export("sym")] 注解（从 #[ 到配对 ]）

    // 标点
    case Lparen;
    case Rparen;
    case Lbracket;
    case Rbracket;
    case Lbrace;
    case Rbrace;
    case Comma;
    case Semicolon;
    case Backslash;   // \ 命名空间分隔符
    case Dot;
    case DotDot;       // .. 闭区间（仅 for 范围循环与 match 范围模式，规范 16 章）
    case Arrow;        // ->
    case DoubleColon;  // ::
    case Question;
    case QuestionArrow;   // ?-> 可空链成员访问（规范 14 章）
    case Colon;
    case FatArrow;     // =>

    // 运算符
    case Plus;
    case Minus;
    case Star;
    case Slash;
    case Percent;
    case Pow;          // **
    case Eq;
    case EqEq;
    case NotEq;
    case Lt;
    case Gt;
    case LtEq;
    case GtEq;
    case AndAnd;
    case OrOr;
    case Not;
    case Amp;
    case Pipe;
    case Caret;
    case Tilde;
    case Shl;
    case Shr;
    case Inc;
    case Dec;
    case PlusEq;
    case MinusEq;
    case StarEq;
    case SlashEq;
    case PercentEq;
    case PowEq;
    case DotEq;
    case AmpEq;
    case PipeEq;
    case PipeRight;  // |> 管道：左值插入右侧调用首参
    case Ellipsis;   // ... 可变参数 / 一等可调用 f(...)（管道占位符已改用 HashHash）
    case HashHash;   // ## 管道占位符（仅管道右侧调用参数中合法）
    case CaretEq;
    case ShlEq;
    case ShrEq;

    /** 是否可作为类型声明的起始 Token（? 前缀与 fn 类型由 parseTypeRef 单独处理）。 */
    public function isTypeStart(): bool
    {
        return match ($this) {
            self::KwInt, self::KwFloat, self::KwI8, self::KwI16, self::KwI32, self::KwI64,
            self::KwU8, self::KwU16, self::KwU32, self::KwU64, self::KwF32, self::KwF64,
            self::KwBool, self::KwString, self::KwVoid, self::KwVoidptr, self::KwCfun, self::KwNull,
            self::Ident,
            self::KwFn,   // fn(T): T 类型起始（属性/结构体字段的函数类型，规范 04 章）
            self::Amp => true,   // &T 指针类型起始（规范 18 章）
            default => false,
        };
    }
}
