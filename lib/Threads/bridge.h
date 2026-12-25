#ifndef TPHP_THREADS_BRIDGE_H
#define TPHP_THREADS_BRIDGE_H

/*
 * Threads 桥（doc/modules/Threads.md）：唯一的平台分叉 C 岛。
 * 原型仅此一份；bridge.c 为唯一实现 TU（#flag 引号路径编译，走源旁 .o 缓存）。
 *
 * 约束（规范 18 章 §6）：所有资源活在 C 侧槽表，TPHP 侧只持 i64 slot id；
 * slot 从 1 开始，0 = 无效/失败。
 *
 * 多线程前提：TPHP_NO_TLS（单进入变体）与多线程互斥——直接编译错拦截。
 */
#if defined(TPHP_NO_TLS)
#error "Threads requires thread support (TLS); TPHP_NO_TLS / freestanding builds must not use Threads (doc/modules/Threads.md 使用须知)"
#endif

#include <stdint.h>
#include <stdbool.h>

#ifdef __cplusplus
extern "C" {
#endif

/* ---- 槽表 ---- */
/* 固定容量槽表（TPHP_THREADS_SLOT_MAX=4096）：Thread 句柄在 join/detach 后随
 * Thread 对象析构或显式 release() 回收槽位，可长期循环复用；耗尽/池 OOM 显式 panic。 */

/* ---- Thread ----
 * spawn：callable 指向 TPHP 双字闭包 {fn, env}（借用——本调用内立即拷贝进任务）。
 * 返回槽 id；0 = 线程创建失败（EAGAIN 等）。
 * 错误模型与主线程一致（TPHP !T 不写 or{} 即 panic）：trampoline 不做错误收割。
 */
int64_t threads_thread_spawn(void *callable);

/* join：等待收尾。返回 0 = 成功（含幂等重入）；1 = 已 detach（不可 join）。 */
int64_t threads_thread_join(int64_t slot);

/* detach：转守护；返回 0 = 成功；1 = 已收尾/正在收尾（重复 detach/join 冲突）。 */
int64_t threads_thread_detach(int64_t slot);

/* Thread 句柄对象释放引用（__destruct / release() 调用，幂等安全）：
 * join/detach 完成后或 detach 线程已退出后回收槽位；线程未收尾时不丢 OS 句柄。 */
void threads_thread_handle_drop(int64_t slot);

/* spawnInt/spawnStr 包装闭包收尾：同步读取 {fn, env}，释放 taskOwned 的外层闭包 env
 *（在生成 C TU 内用宿主 TPHP_FREE 释放；全局链 env no-op）。 */
void threads_callable_env_release(void *callable);

/* alive：未 join 未 detach 且仍在运行 → 1（诊断级；join/detach 后恒 0）。 */
int threads_thread_alive(int64_t slot);

/* 未收尾句柄数（spawn 起、join/detach 止）——退出检查用（Threads.md 使用须知）。 */
int64_t threads_thread_pending(void);

/* 诊断用线程 id（非 OS tid 约定；Windows = GetCurrentThreadId，POSIX = pthread_self 转整）。 */
int64_t threads_current_id(void);

/* ---- Mutex（非递归；同线程重入 = 死锁） ---- */
int64_t threads_mutex_new(void);
void threads_mutex_destroy(int64_t slot);
void threads_mutex_lock(int64_t slot);
void threads_mutex_unlock(int64_t slot);
int threads_mutex_trylock(int64_t slot); /* 1 = 拿到 */

/* ---- CondVar（wait 需先持有配套 mutex；假性唤醒由 TPHP 谓词循环处理） ---- */
int64_t threads_cond_new(void);
void threads_cond_destroy(int64_t slot);
void threads_cond_wait(int64_t cond_slot, int64_t mutex_slot);
/* 超时等待（Threads.md CondVar）：返回 0 = 被唤醒（含假性唤醒，谓词由
 * TPHP 复查）；1 = 超时。须先持有配套 mutex（与 wait 同契约）。 */
int threads_cond_timedwait(int64_t cond_slot, int64_t mutex_slot, int64_t ms);
void threads_cond_signal(int64_t slot);
void threads_cond_broadcast(int64_t slot);

/* ---- Atomic（int64 承载；AtomicBool 以值域 0/1 复用同套） ---- */
int64_t threads_atomic_new(int64_t init);
void threads_atomic_destroy(int64_t slot);
int64_t threads_atomic_load(int64_t slot);
void threads_atomic_store(int64_t slot, int64_t v);
int64_t threads_atomic_add(int64_t slot, int64_t d);   /* 返回新值 */
int64_t threads_atomic_swap(int64_t slot, int64_t v);  /* 返回旧值 */
/* 真比较交换：仅当当前值 == expect 才写 v；返回操作时实际旧值
 *（成功 = 旧值 == expect，且此时才发生写入——CAS 循环契约）。 */
int64_t threads_atomic_cas(int64_t slot, int64_t expect, int64_t v);

/* ---- ThreadPool（Threads.md ThreadPool）----
 * 闭包任务队列 + N 工人线程——**队列与工人全在 C**：fn 类型不能作字段/数组
 * 元素（实测：$this->f() 解析为方法调用、fn[] 元素类型非法），TPHP 层存不了
 * 闭包队列，故此 C 岛是语言边界所迫（非平台分叉）。TPHP 侧 ThreadPool 薄封装。
 * submit 收 Callable 双字（同 spawn 借用契约——C 立即拷入队列节点）；
 * queueCap <= 0 = 无界，> 0 = 队列满时 submit 阻塞（有界背压），停收唤醒拒收。 */
int64_t threads_pool_new(int64_t workers, int64_t queueCap); /*失败 C 侧 panic（构造器无 !T） */
int threads_pool_submit(int64_t slot, void *callable); /* 0 = ok；1 = shutting（停收） */
int threads_pool_shutdown(int64_t slot);              /* 停收 + 等队列排空 + 工人退出；0 = ok */
void threads_pool_wait_idle(int64_t slot);            /* 阻塞至队列与运行中任务全清 */
int64_t threads_pool_active(int64_t slot);            /* 诊断：队列中 + 运行中任务数 */
void threads_pool_destroy(int64_t slot);              /* 释放池（未 shutdown 则内部先停收；幂等） */

#ifdef __cplusplus
}
#endif

#endif /* TPHP_THREADS_BRIDGE_H */
