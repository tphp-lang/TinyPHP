#!/bin/sh
# 体积跟踪常态化（doc/ops/embedded.md §3.4）：freestanding 编译冒烟用例 →
# arm-none-eabi-size → 与 size_baseline.tsv 对比。
#   - text 增长超容忍度（默认 10%，SIZE_TEXT_TOLERANCE 覆盖）→ exit 1（门禁）
#   - 用例不在 baseline（新增）→ 警告不失败（提醒补录）
#   - data/bss 仅打印（配置项影响，见 baseline 注释）
# 依赖：arm-none-eabi-gcc。用法：sh tests/embedded/size_check.sh
set -e
ROOT=$(cd "$(dirname "$0")/../.." && pwd)
BASE="$ROOT/tests/embedded/size_baseline.tsv"
TOL="${SIZE_TEXT_TOLERANCE:-10}"
OUT="$ROOT/build/size_check"
mkdir -p "$OUT"

fail=0
for case in hello calc; do
    php "$ROOT/main.php" "$ROOT/tests/embedded/$case.tp" \
        -os freestanding -arch arm -o "$OUT/$case.elf" >/dev/null
    # size 输出首行表头、次行数值：text data bss dec hex file
    set -- $(arm-none-eabi-size "$OUT/$case.elf" | sed -n 2p)
    t=$1; d=$2; b=$3
    bl=$(awk -v c="$case" '$1 == c && $0 !~ /^#/ { print $2 }' "$BASE")
    if [ -z "$bl" ]; then
        echo "WARN {$case} 不在 baseline——新增用例请补录 size_baseline.tsv"
        continue
    fi
    growth=$(( (t - bl) * 100 / bl ))
    printf '%-6s text %6d (baseline %6d, %+d%%)  data %5d  bss %7d\n' \
        "$case" "$t" "$bl" "$growth" "$d" "$b"
    if [ "$growth" -gt "$TOL" ]; then
        echo "FAIL {$case} text 回归 +${growth}% > 容忍 ${TOL}%（有意增长则更新 size_baseline.tsv）"
        fail=1
    fi
done
exit $fail
