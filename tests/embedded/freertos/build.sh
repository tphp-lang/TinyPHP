#!/bin/sh
# FreeRTOS + TinyPHP 参考工程一键构建与 QEMU 冒烟（doc/ops/embedded.md §3.2）。
# 依赖：build/freertos/Kernel（FreeRTOS-Kernel 浅克隆）、arm-none-eabi-gcc、
#       qemu-system-arm。用法：sh tests/embedded/freertos/build.sh [用例名]
# 用例默认 hello（tests/embedded/hello.tp）。
set -e
ROOT=$(cd "$(dirname "$0")/../../.." && pwd)
FS="$ROOT/tests/embedded/freertos"
KERNEL="$ROOT/build/freertos/Kernel"
OUT="$ROOT/build/freertos"
CASE="${1:-hello}"

if [ ! -d "$KERNEL/include" ]; then
    echo "FreeRTOS-Kernel missing: git clone --depth 1 https://github.com/FreeRTOS/FreeRTOS-Kernel.git build/freertos/Kernel"
    exit 2
fi
mkdir -p "$OUT"

# 1. TPHP 应用 C（freestanding + --no-main：宿主拉起形态 A）
php "$ROOT/main.php" "$ROOT/tests/embedded/$CASE.tp" --no-main --emit-c \
    -os freestanding -arch arm -o "$OUT/tphp_app.c"

# 2. 编译（注入宏经 -include 进生成 C，与 M1 分配器注入轨道同模式）
CFLAGS="-mcpu=cortex-m3 -mthumb -ffreestanding -Os -g0"
INC="-I$KERNEL/include -I$KERNEL/portable/GCC/ARM_CM3 -I$FS -I$ROOT/runtime -I$ROOT/lib"
HOOK="-include $FS/host_hooks.h"

arm-none-eabi-gcc $CFLAGS -c "$FS/startup_cm3.s" -o "$OUT/startup.o"
arm-none-eabi-gcc $CFLAGS $INC $HOOK -c "$OUT/tphp_app.c" -o "$OUT/tphp_app.o"
arm-none-eabi-gcc $CFLAGS $INC -c "$FS/main.c" -o "$OUT/main.o"
for f in tasks.c queue.c list.c event_groups.c timers.c; do
    arm-none-eabi-gcc $CFLAGS $INC -c "$KERNEL/$f" -o "$OUT/k_$f.o"
done
arm-none-eabi-gcc $CFLAGS $INC -c "$KERNEL/portable/GCC/ARM_CM3/port.c" -o "$OUT/port.o"
arm-none-eabi-gcc $CFLAGS $INC -c "$KERNEL/portable/MemMang/heap_4.c" -o "$OUT/heap4.o"

# 3. 链接：-nostartfiles（入口 = 自带 startup 的 Reset_Handler，免 newlib crt0 抢 main）
arm-none-eabi-gcc -mcpu=cortex-m3 -mthumb -nostartfiles \
    -T "$FS/mps2_cm3.ld" -Wl,-Map="$OUT/freertos_tphp.map" \
    "$OUT/startup.o" "$OUT/main.o" "$OUT/tphp_app.o" \
    "$OUT/k_tasks.c.o" "$OUT/k_queue.c.o" "$OUT/k_list.c.o" \
    "$OUT/k_event_groups.c.o" "$OUT/k_timers.c.o" \
    "$OUT/port.o" "$OUT/heap4.o" \
    --specs=nosys.specs -o "$OUT/freertos_tphp.elf" -lc -lgcc
arm-none-eabi-size "$OUT/freertos_tphp.elf"

# 4. QEMU 冒烟（UART0 → stdio：-nographic 已接主串口，勿再 -serial stdio 冲突）
#    FreeRTOS 调度器无退出概念——timeout 即正常完成（|| true 免 set -e 误判）
echo "===== qemu mps2-an385 ($CASE) ====="
timeout 10 qemu-system-arm -M mps2-an385 -nographic \
    -kernel "$OUT/freertos_tphp.elf" || true
echo "===== done ====="
