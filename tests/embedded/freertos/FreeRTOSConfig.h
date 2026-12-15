/* FreeRTOS 最小配置——mps2-an385（Cortex-M3）QEMU 参考工程
 * （doc/ops/embedded.md §3.2）。heap_4 64KB：任务栈 + TPHP 分配共用。 */
#ifndef FREERTOS_CONFIG_H
#define FREERTOS_CONFIG_H

#define configUSE_PREEMPTION                    1
#define configUSE_IDLE_HOOK                     0
#define configUSE_TICK_HOOK                     0
#define configCPU_CLOCK_HZ                      25000000u /* AN385 标称 ~25MHz；QEMU 下 tick 不依赖真实时钟 */
#define configTICK_RATE_HZ                      1000
#define configMINIMAL_STACK_SIZE                128
#define configTOTAL_HEAP_SIZE                   (64 * 1024)
#define configMAX_PRIORITIES                    8
#define configMAX_SYSCALL_INTERRUPT_PRIORITY    5 /* CM3 BASEPRI 门槛：优先级数值 ≥5 的中断才可进 FreeRTOS 临界区（AN385 3 位优先级） */
#define configKERNEL_INTERRUPT_PRIORITY         7 /* 最低：PendSV/SysTick */
#define configMAX_TASKS_PRIORITIES              8
#define configUSE_MUTEXES                       0
#define configUSE_COUNTING_SEMAPHORES           0
#define configUSE_TIMERS                        0
#define configUSE_TRACE_FACILITY                0
#define configUSE_16_BIT_TICKS                  0
#define configIDLE_SHOULD_YIELD                 1
#define configSUPPORT_STATIC_ALLOCATION         0
#define configSUPPORT_DYNAMIC_ALLOCATION        1

#define INCLUDE_vTaskDelay                      1
#define INCLUDE_vTaskDelete                     1
#define INCLUDE_vTaskSuspend                    1
#define INCLUDE_xTaskGetCurrentTaskHandle       1

/* port 中断处理函数名对齐 startup_cm3.s 向量表 */
#define vPortSVCHandler                         SVC_Handler
#define xPortPendSVHandler                      PendSV_Handler
#define xPortSysTickHandler                     SysTick_Handler

#endif /* FREERTOS_CONFIG_H */
