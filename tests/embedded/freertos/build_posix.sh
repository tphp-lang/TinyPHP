#!/bin/sh
# FreeRTOS POSIX 本机轨道（embedded.md §3.3 本机进程级：无 QEMU 最快反馈）。
# 与 build.sh（mps2 QEMU 板级）互补：本机 pthread 调度 + hosted tphp_app
# （普通 prelude，零注入）。用法：sh tests/embedded/freertos/build_posix.sh [用例名]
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

# tphp_app：普通目标（本机 linux/windows）——pthread TLS/calloc/printf 全 hosted
php "$ROOT/main.php" "$ROOT/tests/embedded/$CASE.tp" --no-main -o "$OUT/posix_app.c"

gcc -O2 -Wall -Wno-unused-function \
    -I"$KERNEL/include" -I"$KERNEL/portable/ThirdParty/GCC/Posix" -I"$FS" \
    -I"$ROOT/runtime" -I"$ROOT/lib" \
    "$KERNEL/tasks.c" "$KERNEL/queue.c" "$KERNEL/list.c" \
    "$KERNEL/event_groups.c" "$KERNEL/timers.c" \
    "$KERNEL/portable/ThirdParty/GCC/Posix/port.c" \
    "$KERNEL/portable/ThirdParty/GCC/Posix/utils/wait_for_event.c" \
    "$KERNEL/portable/MemMang/heap_4.c" \
    "$FS/posix_main.c" "$OUT/posix_app.c" \
    -lpthread -o "$OUT/posix_$CASE"

echo "===== run posix $CASE ====="
"$OUT/posix_$CASE"
echo "===== done ====="
