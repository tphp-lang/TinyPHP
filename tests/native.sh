#!/bin/sh
# 原生平台全量回归（CI test.yml 的 tcc 原生格调用；本机复现同一组）。
#
# 此前 23 格矩阵每格只跑 hello 冒烟，tests/run.php 全量只在 embedded job
# （ubuntu-latest）执行——Windows / macOS / linux-arm64 没有回归覆盖，Linux 的
# tcc 默认配置（TLS 开启、无注入）也没有单独跑过。本脚本补上这一层：
#   run.php       语言与标准库全量用例（断言 leaks=0）
#   dot.php       `.` 目录输入
#   cross.php     自带 TCC 交叉编译（宿主无目标后端时 SKIP）
#   pkg.php       包管理端到端（缺 C++ 工具链的组自动 SKIP）
#   android.php   android.json 打包配置校验
#   toolchain.php 入口识别 / 安装根 / Android 缺 NDK 报错边界
#   docs.php      文档代码块卫生与模块 API 表漂移检查
#
# 用法：PHP_BIN=/path/to/php sh tests/native.sh
#   PHP_BIN 缺省为 php；任一套件失败即非零退出（set -e）。
set -e
ROOT=$(cd "$(dirname "$0")/.." && pwd)
PHP=${PHP_BIN:-php}
cd "$ROOT"

for suite in run dot cross pkg android toolchain docs; do
    echo "===== tests/${suite}.php ====="
    "$PHP" "tests/${suite}.php"
done
