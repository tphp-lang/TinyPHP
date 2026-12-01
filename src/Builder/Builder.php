<?php

declare(strict_types=1);

namespace Tphp\Builder;

use Tphp\Checker\Checker;
use Tphp\Errors\Errors;
use Tphp\Gen\Gen;
use Tphp\Install\Paths;
use Tphp\Parser\Parser;
use Tphp\Pref\Pref;
use Tphp\Table\Table;

/**
 * 编译流水线：
 *
 *   Pref → Scanner+Parser → Checker（两遍）→ Gen → C 源码 → Cc（TCC/GCC/Clang）
 *
 * 各阶段只通过显式产物衔接：File[] → (Table + 标注后的 AST) → C 字符串。
 */
final class Builder
{
    public function __construct(private readonly Pref $pref) {}

    public function run(): int
    {
        foreach ($this->pref->inputs as $input) {
            if (!is_file($input)) {
                fwrite(STDERR, "TinyPHP: file not found: {$input}\n");
                return 1;
            }
        }

        // 多文件（与旧版机制一致）：入口 = 含全局 function main 的文件（可只有一个），
        // 第一个参数仅用于输出命名；解析顺序为辅助文件在前、入口在后。
        $entryIndex = null;
        $sources = [];
        foreach ($this->pref->inputs as $idx => $input) {
            $src = file_get_contents($input);
            if ($src === false) {
                fwrite(STDERR, "TinyPHP: cannot read file: {$input}\n");
                return 1;
            }
            // 顶层 function main（列首，避免把类内无修饰符的 main 方法误判为入口）
            if (preg_match('/^function\s+main\s*\(/m', $src) === 1) {
                if ($entryIndex !== null) {
                    fwrite(STDERR, "TinyPHP: multiple entry files containing function main: {$this->pref->inputs[$entryIndex]} and {$input}\n");
                    return 1;
                }
                $entryIndex = $idx;
            }
            $sources[$idx] = $src;
        }

        $errors = new Errors();
        $table = new Table();
        $parser = new Parser($errors);

        // 解析顺序：CLI 辅助文件 → 入口（含全局 function main）最后
        $ordered = array_keys($sources);
        if ($entryIndex !== null) {
            $ordered = array_diff($ordered, [$entryIndex]);
        }
        $plan = [];
        foreach ($ordered as $idx) {
            $plan[] = [str_replace('\\', '/', $this->pref->inputs[$idx]), $sources[$idx]];
        }
        if ($entryIndex !== null) {
            $plan[] = [str_replace('\\', '/', $this->pref->inputs[$entryIndex]), $sources[$entryIndex]];
        }

        $files = [];
        foreach ($plan as [$path, $src]) {
            $files[] = $parser->parseFile($path, $src);
        }
        if ($errors->hasErrors()) {
            return $this->report($errors);
        }

        // namespace 目录映射校验（规范 10 章）：子目录文件必须声明与路径一致的 namespace，
        // 根目录文件不声明。根 = 全部输入文件的公共目录（单文件即其所在目录）。
        if (!$this->validateNamespaceMapping($files)) {
            return 1;
        }

        $entryPath = $entryIndex !== null ? str_replace('\\', '/', $this->pref->inputs[$entryIndex]) : str_replace('\\', '/', $this->pref->inputs[0]);
        (new Checker($table, $errors))->check($files, $entryPath, $this->pref->noMain);
        $this->printWarnings($errors);
        if ($errors->hasErrors()) {
            return $this->report($errors);
        }

        $cSource = (new Gen($table, $errors, $this->pref->noMain, $this->pref->memStats))->generate($files);

        // 输出路径：可执行文件默认当前目录（根目录）；C 源码默认放 build/ 目录。
        // -o 显式指定输出路径时，C 源码与产物同目录。
        // 命名用入口文件（含全局 function main 的文件；`.` 展开等场景下与参数顺序无关）。
        $base = pathinfo($this->pref->inputs[$entryIndex ?? 0], PATHINFO_FILENAME);
        $exePath = $this->pref->output ?? $base . ($this->pref->os === 'windows' ? '.exe' : '');
        $exeDir = dirname($exePath);
        $exeName = pathinfo($exePath, PATHINFO_FILENAME);
        $cDir = $this->pref->output !== null ? $exeDir : ($exeDir === '.' ? 'build' : $exeDir . '/build');
        $cPath = ($cDir === '.' ? '' : $cDir . '/') . $exeName . '.c';

        $dir = dirname($cPath);
        if (!is_dir($dir) && !mkdir($dir, 0777, true)) {
            fwrite(STDERR, "TinyPHP: cannot create directory: {$dir}\n");
            return 1;
        }
        file_put_contents($cPath, $cSource);
        echo "Generated C source: {$cPath}\n";

        $emitC = $this->pref->emitC;
        if ($this->pref->noMain && !$emitC) {
            // 库模式没有 main，无法链接可执行文件：退回只输出 C
            echo "note: --no-main does not generate main(); emitting C source only\n";
            $emitC = true;
        }
        if ($emitC) {
            return 0;
        }

        $exe = Cc::compile($this->pref, $cPath, $exePath, Paths::root() . '/runtime');
        if ($exe === null) {
            return 1;
        }
        echo "Build finished: {$exe}\n";

        if ($this->pref->run) {
            if (!$this->canRunHere()) {
                fwrite(STDERR, "TinyPHP: cannot run target {$this->pref->os}/{$this->pref->arch} output on this host\n");
                return 1;
            }
            return $this->runExe($exe);
        }
        return 0;
    }

    /** run 命令仅对本机目标可用。 */
    private function canRunHere(): bool
    {
        $hostOs = strtolower(PHP_OS_FAMILY); // windows / linux / darwin
        if ($this->pref->os !== $hostOs) {
            return false;
        }
        return $this->pref->arch === Pref::normalizeArch(php_uname('m'));
    }

    private function report(Errors $errors): int
    {
        fwrite(STDERR, $errors->report());
        fwrite(STDERR, $errors->count() . " error(s)\n");
        return 1;
    }

    /**
     * namespace 目录映射校验（规范 10 章，目录映射是强制的）：
     * 子目录文件必须声明与路径一致的 namespace（Lib/Calc.tp → namespace Lib;），
     * 根目录文件不声明 namespace；缺失或不一致均为编译错误。
     * 根 = 全部输入文件的公共目录（单文件编译即其所在目录，根内文件相对路径为 basename）。
     */
    private function validateNamespaceMapping(array $files): bool
    {
        if (count($files) <= 1) {
            return true; // 单文件编译不做映射校验（无目录结构语义）
        }
        $paths = array_map(
            static fn ($f) => str_replace('\\', '/', $f->path),
            $files,
        );
        // 最长公共目录前缀（按 / 分段比较）
        $rootSegs = explode('/', $paths[0]);
        array_pop($rootSegs);
        foreach (array_slice($paths, 1) as $p) {
            $segs = explode('/', $p);
            array_pop($segs);
            $k = 0;
            while ($k < count($rootSegs) && $k < count($segs) && $rootSegs[$k] === $segs[$k]) {
                $k++;
            }
            $rootSegs = array_slice($rootSegs, 0, $k);
        }
        $rootLen = count($rootSegs);
        foreach ($files as $file) {
            $rel = explode('/', str_replace('\\', '/', $file->path));
            $rel = array_slice($rel, $rootLen, -1); // 去根前缀与文件名 → 目录段
            $expected = implode('\\', $rel);
            if ($file->namespace !== $expected) {
                $msg = $expected === ''
                    ? "namespace mapping mismatch: {$file->path} is in the root directory and must not declare a namespace"
                    : "namespace mapping mismatch: {$file->path} directory requires namespace {$expected}, but declares"
                      . ($file->namespace === '' ? ' (missing)' : " {$file->namespace}");
                fwrite(STDERR, "TinyPHP: {$msg}\n");
                return false; // 报告一次即可，避免逐文件刷屏
            }
        }
        return true;
    }

    /** 警告不阻断编译，统一在检查完成后输出。 */
    private function printWarnings(Errors $errors): void
    {
        $text = $errors->reportWarnings();
        if ($text === '') {
            return;
        }
        fwrite(STDERR, $text);
        fwrite(STDERR, $errors->warningCount() . " warning(s)\n");
    }

    /**
     * 启动编译产物并等待退出。
     *
     * 用 proc_open + php://stdin/stdout/stderr 让子进程继承 PHP 进程的真实
     * 控制台句柄（Windows 上 passthru/popen 会创建管道，C 运行时检测到非终端
     * 就切全缓冲——长时间运行的程序输出攒到退出才可见）。
     * 子进程拿到真正的控制台后，C 运行时自动切行缓冲，每行实时刷出。
     */
    private function runExe(string $exe): int
    {
        $descriptors = [
            0 => ['file', 'php://stdin', 'r'],
            1 => ['file', 'php://stdout', 'w'],
            2 => ['file', 'php://stderr', 'w'],
        ];
        $proc = proc_open(escapeshellarg($exe), $descriptors, $pipes);
        if (!is_resource($proc)) {
            fwrite(STDERR, "TinyPHP: cannot start {$exe}\n");
            return 1;
        }
        $code = proc_close($proc);
        return (int)$code;
    }
}
