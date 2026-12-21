<?php

declare(strict_types=1);

// CLI 参数（PHP 自动全局，静态分析不识别——显式取值供 PHPStan 与运行期同源）
$argv = $_SERVER['argv'] ?? [];

/*
 * Windows 控制台编码修复（必须在任何输出之前）。
 * Windows 控制台默认使用 GBK/GB2312 等 OEM 代码页，而本工具的中文输出是 UTF-8 字节，
 * 被按 GBK 解析就会产生「缂哄皯杈撳叆鏂囦欢」这类乱码。把控制台输出代码页切到
 * UTF-8（65001）即可正确显示。sapi_windows_cp_set 底层调用 SetConsoleOutputCP；
 * 再补一次 chcp 作为兜底，覆盖该函数未实际切换控制台代码页的旧 PHP 版本。
 * 该块仅在 Windows 生效，非 Windows / 重定向到文件或管道时无副作用。
 */
if (PHP_OS_FAMILY === 'Windows') {
    if (function_exists('sapi_windows_cp_set')) {
        @sapi_windows_cp_set(65001);
    }
    @system('chcp 65001 >nul 2>&1');
}

/*
 * 版本号唯一来源（统一在此设置）：
 * CLI `-v/--version` 输出、生成 C 头注释、TPHP_VERSION 预定义常量均取此值。
 */
const TPHP_VERSION = '0.3.3';

/*
 * TinyPHP —— 类 PHP 语法的强类型语言 → C 转译器。
 * （编译型、静态强类型、无异常、失败编码进类型系统；语法形态借鉴 PHP，语义是一门独立语言。）
 *
 * CLI 入口：解析参数后交给 Builder 串联完整流水线。
 * 自带 PSR-4 自动加载兜底，未执行 composer install 也可直接运行。
 */

/**
 * CLI 输出 RGB 真彩色文本（返回字符串）
 * @param string $str 要着色的文本
 * @param int $r 红色通道 0-255
 * @param int $g 绿色通道 0-255
 * @param int $b 蓝色通道 0-255
 * @return string 着色后的字符串，非终端/非CLI环境自动返回纯文本
 */
function echoRgb(string $str, int $r, int $g, int $b): string
{
    // 1. 非 CLI 环境直接返回纯文本（避免 web 场景输出乱码）
    if (PHP_SAPI !== 'cli') {
        return $str;
    }

    // 2. RGB 值钳位到 0-255 合法范围，防止越界
    $r = max(0, min(255, $r));
    $g = max(0, min(255, $g));
    $b = max(0, min(255, $b));

    // 3. 非终端输出（重定向到文件/管道）自动去除颜色码
    // stream_isatty 是 PHP 7.2+ 内置跨平台函数，兼容 Windows
    if (!stream_isatty(STDOUT)) {
        return $str;
    }

    // 4. 拼接 ANSI 24位真彩色转义序列 + 文本 + 重置格式
    // 格式：\033[38;2;R;G;Bm 文本 \033[0m
    return "\033[38;2;{$r};{$g};{$b}m{$str}\033[0m";
}

spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'Tphp\\')) {
        return;
    }
    $path = __DIR__ . '/src/' . str_replace('\\', '/', substr($class, 5)) . '.php';
    if (is_file($path)) {
        require $path;
    }
});

if (is_file(__DIR__ . '/vendor/autoload.php')) {
    require __DIR__ . '/vendor/autoload.php';
}

use Tphp\Pref\Pref;

// `pkg` 子命令在编译器参数解析前分发：pkg 的参数是包名/选项而非 .tp 输入，
// 不进编译流水线（RFC §9.1）。
if (($argv[1] ?? '') === 'pkg') {
    exit((new Tphp\Pkg\Cli())->run(array_slice($argv, 2)));
}

$pref = Pref::parse($argv);

if ($pref->errors !== []) {
    foreach ($pref->errors as $error) {
        fwrite(STDERR, "TinyPHP: {$error}\n");
    }
    fwrite(STDERR, Pref::usage());
    exit(2);
}

if ($pref->help) {
    echo Pref::usage();
    exit(0);
}

if ($pref->version) {
    echo 'TinyPHP ' . TPHP_VERSION . "\n";
    exit(0);
}

exit((new Tphp\Builder\Builder($pref))->run());
