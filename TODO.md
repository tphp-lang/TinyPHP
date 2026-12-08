# 已解决：Http 库 POST 路径残留串泄漏（leaks=2）

2026-12-08 修复，全量 146 用例通过（leaks=0）。根因与修法留档：

## 根因

`Client::post` 的默认 Content-Type（`application/x-www-form-urlencoded`，33 字节 >
SSO 阈值 23 → 堆分配）随 POST 请求头进入服务端 dispatch 的头枚举：

```php
$hvs->push(strFromC($pairs[$j]->value));   // fresh 堆串作 push 实参
```

`push` 系运行时助手（`tphp_arr_push_str/arr/obj`）**incref 拿自己的引用**，而编译器
对内置数组/字符串方法的实参直出 `genExpr`，fresh 生产者（ref=1）的创建者本份无人
释放 → 每 POST 泄漏 1 堆串。GET 头值全部 ≤23 字节走 SSO 免计数，故 GET 恒 0 泄漏。

## 修法（编译器侧，GenBuiltinMethodTrait）

- `genStringMethod` / `genArrayMethod` 的实参闭包统一经新增 `hoistFreshArg`
  （GenRcTrait）：fresh 堆实参 `rcHoist` 入临时、语句尾释放创建者本份——与
  `genArgs` 对普通函数调用的既有约定对齐；同时修掉 indexOf/contains/count/
  replace 等借用语义助手的同型潜在泄漏（结果 >23 字节才显形）。
- 两个护栏：push 的**接口装箱路径**（`needsIfaceWrap`）自带 iw 登记机制，回退
  直出避免双重释放；`insert` 助手对 IFACE 元素无 incref 分支，fresh 直出维持现状
  （hoist 反致悬垂）。

## 排查工具（复用价值）

临时给 `tphp_str_alloc/tphp_str_unref` 加串号 + 存活注册表、退出时打印泄漏串内容，
一次定位（泄漏串即 Content-Type 头值）。探针在 build/usetest/probeA、probeB。
