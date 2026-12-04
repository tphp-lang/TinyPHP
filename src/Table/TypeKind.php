<?php

declare(strict_types=1);

namespace Tphp\Table;

/** 类型条目的种类。 */
enum TypeKind
{
    case Builtin;     // void / bool / string / null / 裸数组
    case IntType;     // 整型族一等类型（i8~u64，含 int=i32）
    case FloatType;   // 浮点族一等类型（f32/f64，含 float=f32）
    case ArrayOf;     // T[] 实例
    case FnType;      // fn(T, U): R 函数类型（替代旧 callable）
    case Nullable;    // ?T 可空类型（引用类型 = 可空指针；值类型 = tag 结构）
    case PtrType;     // &T 指针（规范 18 章，C T*）
    case CfunType;    // cfun(T): R 单字 C 函数指针（规范 18 章；区别于 FnType 双字 Callable）
    case WeakType;    // weak<T> 弱引用（C 同 T 指针；weak_count 钉壳，不持强引用）
    case ClassType;
    case InterfaceType;
}
