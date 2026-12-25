<?php

declare(strict_types=1);

namespace Tphp\Builder;

/**
 * 外部命令执行（非阻塞双管道读取 + 可选超时杀进程树）。
 *
 * Cc / CxxBuild / ApkBuilder 共用：stdout 与 stderr 必须同时消费，
 * 先读完一个管道再读另一个时，子进程若把另一个管道写满（编译器大量
 * 诊断输出）就会阻塞在 write 上、父进程阻塞在 read 上形成死锁。
 */
final class ProcRunner
{
    /**
     * @param string $cmd     已按平台转义好的命令行（proc_open 字符串形式）
     * @param float  $timeout 超时秒数；<= 0 表示不设超时
     * @return array{0:int, 1:string, 2:string} [退出码（超时 = 124）, stdout, stderr]
     */
    public static function run(string $cmd, float $timeout = 0.0): array
    {
        $proc = proc_open($cmd, [
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes);
        if (!is_resource($proc)) {
            return [127, '', "cannot start process\n"];
        }
        // Windows 管道非阻塞不可靠：stream_select 轮询防死锁（与 tests/pkg.php 同法）
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $stdout = '';
        $stderr = '';
        $open = [1 => true, 2 => true];
        $start = microtime(true);
        $timedOut = false;
        $code = 0;
        while (true) {
            $r = [];
            if ($open[1]) {
                $r[] = $pipes[1];
            }
            if ($open[2]) {
                $r[] = $pipes[2];
            }
            $w = null;
            $e = null;
            $sel = $r === [] ? 0 : @stream_select($r, $w, $e, 0, 50000);
            if ($sel !== false && $sel > 0) {
                foreach ($r as $stream) {
                    $idx = $stream === $pipes[1] ? 1 : 2;
                    $chunk = @fread($stream, 65536);
                    if ($chunk === false || $chunk === '') {
                        if (feof($stream)) {
                            $open[$idx] = false;
                        }
                        continue;
                    }
                    if ($idx === 1) {
                        $stdout .= $chunk;
                    } else {
                        $stderr .= $chunk;
                    }
                }
            } elseif ($r === []) {
                usleep(1000);
            }
            $st = proc_get_status($proc);
            if (!$st['running']) {
                $code = (int)$st['exitcode'];
                break;
            }
            if ($timeout > 0 && microtime(true) - $start > $timeout) {
                self::killTree($proc, (int)$st['pid']);
                $timedOut = true;
                $code = 124;
                break;
            }
        }
        // 排空残余管道缓冲（进程退出后仍可能有未读数据）
        foreach ([1 => &$stdout, 2 => &$stderr] as $idx => &$buf) {
            if (!$open[$idx]) {
                continue;
            }
            while (($chunk = @fread($pipes[$idx], 65536)) !== false && $chunk !== '') {
                $buf .= $chunk;
            }
        }
        unset($buf);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
        if ($timedOut) {
            $stderr .= "\ntimed out after {$timeout}s\n";
        }
        return [$code, $stdout, $stderr];
    }

    /** 终止子进程：Windows 杀整棵进程树；POSIX 先清直接子进程再 SIGKILL。 */
    public static function killTree($proc, int $pid): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            @exec('taskkill /F /T /PID ' . $pid . ' >nul 2>&1');
        } else {
            @exec('pkill -KILL -P ' . $pid . ' >/dev/null 2>&1');
        }
        @proc_terminate($proc, 9);
    }
}
