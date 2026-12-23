#!/bin/sh
# Threads TSan 轨道（doc/modules/Threads.md §12）：clang -fsanitize=thread 全量
# 插桩跑 threads 套件——生成的 C 与 bridge.c 同插桩，检测出的 race 即设计或实现
# bug（P0 验收门槛，对齐 Go -race / V -race 文化）。
#
# tcc 无 TSan、Windows 无 TSan → 本脚本仅 linux-x86_64 CI（clang 格）使用。
# lib_threads_exit 预期 panic（退出码 1 + "still running at exit"）——单独断言。
#
# 用法：PHP_BIN=/path/to/php sh tests/threads_tsan.sh
#   依赖：clang（-fsanitize=thread）、bash 环境（CI linux 预装）。

set -e
ROOT=$(cd "$(dirname "$0")/.." && pwd)
PHP=${PHP_BIN:-php}
CC=${CLANG:-clang}
cd "$ROOT"

WORK=build/tsan
rm -rf "$WORK"
mkdir -p "$WORK"

fails=0
cases=0
for case_file in tests/cases/lib_threads_*.tp; do
    name=$(basename "$case_file" .tp)
    cases=$((cases + 1))
    out="$WORK/$name"
    if ! "$PHP" main.php "$case_file" --cc "$CC" --cflag -fsanitize=thread -o "$out" \
        > "$WORK/$name.build.log" 2>&1; then
        echo "FAIL(build) $name"
        cat "$WORK/$name.build.log"
        fails=$((fails + 1))
        continue
    fi
    i=0
    while [ "$i" -lt 2 ]; do
        # TSan 慢 5-15x：给足超时（卡死 = 潜在死锁，也算失败）
        if timeout 120 "$out" > "$WORK/$name.run.log" 2>&1; then
            rc=0
        else
            rc=$?
        fi
        if [ "$name" = "lib_threads_exit" ]; then
            # 预期 panic：退出码 1 + 关键字
            if [ "$rc" -eq 0 ] || ! grep -q "still running at exit" "$WORK/$name.run.log"; then
                echo "FAIL(expect-panic) $name (rc=$rc)"
                cat "$WORK/$name.run.log"
                fails=$((fails + 1))
            fi
        else
            if [ "$rc" -ne 0 ] && [ "$rc" != 124 ]; then
                echo "FAIL(run) $name (rc=$rc)"
                cat "$WORK/$name.run.log"
                fails=$((fails + 1))
            fi
        fi
        if [ "$rc" = 124 ]; then
            echo "FAIL(timeout) $name（疑似死锁）"
            cat "$WORK/$name.run.log"
            fails=$((fails + 1))
        fi
        if grep -q "ThreadSanitizer" "$WORK/$name.run.log"; then
            echo "FAIL(tsan) $name"
            cat "$WORK/$name.run.log"
            fails=$((fails + 1))
        fi
        i=$((i + 1))
    done
    echo "PASS $name"
done

echo "threads_tsan: $cases cases x2 runs, $fails failures"
[ "$fails" -eq 0 ]
