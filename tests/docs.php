<?php

declare(strict_types=1);

/**
 * 文档漂移检查（纯 PHP，无外部依赖）：
 *   1) README.md 与 doc/**\/*.md 的 ```php / ```tp 代码块：
 *      - 围栏必须闭合；括号/花括号/方括号配平（忽略字符串与注释）；
 *      - 禁用不属于 TinyPHP 的写法（while/foreach/switch/do-while/<?php/
 *        echo/var_dump/print_r/.=）。
 *   2) doc/modules/*.md 的 API 表（函数/方法/成员/常量/字段）：
 *      - 首列反引号里的成员名必须能在 lib/<模块> 源码声明中找到
 *        （顶层函数、类/结构体方法、public 属性、顶层常量）；`Class::member`
 *        形式还要求 Class 在该模块源码中声明。
 *
 * 用法：php tests/docs.php
 */

$root = dirname(__DIR__);
$pass = 0;
$fail = 0;

function docCheck(bool $ok, string $name, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) {
        echo "PASS {$name}\n";
        $pass++;
    } else {
        echo "FAIL {$name}\n{$detail}\n";
        $fail++;
    }
}

/** 全部待检查的 markdown 文件（相对仓库根，统一 /）。 @return list<string> */
function docMarkdownFiles(string $root): array
{
    $files = [];
    if (is_file($root . '/README.md')) {
        $files[] = 'README.md';
    }
    $docDir = $root . '/doc';
    if (is_dir($docDir)) {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($docDir, FilesystemIterator::SKIP_DOTS)
        );
        $docFiles = [];
        $base = strlen(str_replace('\\', '/', $root)) + 1;
        foreach ($it as $f) {
            if ($f->isFile() && $f->getExtension() === 'md') {
                $docFiles[] = substr(str_replace('\\', '/', $f->getPathname()), $base);
            }
        }
        sort($docFiles);
        $files = array_merge($files, $docFiles);
    }
    return $files;
}

/**
 * 提取围栏代码块。
 * @return array{blocks: list<array{lang:string, line:int, code:string}>, unclosed: ?int}
 */
function docExtractBlocks(string $content): array
{
    $lines = preg_split('/\r\n|\n|\r/', $content) ?: [];
    $blocks = [];
    $in = false;
    $lang = '';
    $start = 0;
    $buf = [];
    foreach ($lines as $i => $line) {
        if (preg_match('/^\s*```(\S*)\s*$/', $line, $m)) {
            if (!$in) {
                $in = true;
                $lang = strtolower($m[1]);
                $start = $i + 1;
                $buf = [];
            } else {
                $blocks[] = ['lang' => $lang, 'line' => $start, 'code' => implode("\n", $buf)];
                $in = false;
                $lang = '';
                $buf = [];
            }
            continue;
        }
        if ($in) {
            $buf[] = $line;
        }
    }
    return ['blocks' => $blocks, 'unclosed' => $in ? $start : null];
}

/** 去掉字符串与注释（保留换行），返回只剩代码骨架的文本。 */
function docStripCode(string $code): string
{
    $out = '';
    $n = strlen($code);
    $i = 0;
    while ($i < $n) {
        $c = $code[$i];
        $d = $code[$i + 1] ?? '';
        if ($c === '/' && $d === '/') {
            while ($i < $n && $code[$i] !== "\n") {
                $i++;
            }
            $out .= ' ';
            continue;
        }
        if ($c === '/' && $d === '*') {
            $i += 2;
            while ($i < $n && !($code[$i] === '*' && ($code[$i + 1] ?? '') === '/')) {
                if ($code[$i] === "\n") {
                    $out .= "\n";
                }
                $i++;
            }
            $i += 2;
            $out .= ' ';
            continue;
        }
        if ($c === '"' || $c === "'") {
            $q = $c;
            $i++;
            while ($i < $n) {
                if ($code[$i] === '\\') {
                    $i += 2;
                    continue;
                }
                if ($code[$i] === $q) {
                    $i++;
                    break;
                }
                if ($code[$i] === "\n") {
                    $out .= "\n";
                }
                $i++;
            }
            $out .= '""';
            continue;
        }
        $out .= $c;
        $i++;
    }
    return $out;
}

/** 检查括号配平；返回错误描述或 null。 */
function docBalanceError(string $stripped): ?string
{
    $stack = [];
    $pairs = [')' => '(', ']' => '[', '}' => '{'];
    $n = strlen($stripped);
    for ($i = 0; $i < $n; $i++) {
        $c = $stripped[$i];
        if ($c === '(' || $c === '[' || $c === '{') {
            $stack[] = $c;
        } elseif ($c === ')' || $c === ']' || $c === '}') {
            if ($stack === [] || array_pop($stack) !== $pairs[$c]) {
                return "unexpected '{$c}'";
            }
        }
    }
    if ($stack !== []) {
        return 'unclosed ' . implode('', $stack);
    }
    return null;
}

/** 递归收集 lib 模块源码文件。 @return list<string> */
function docModuleSources(string $root, string $module): array
{
    $out = [];
    $dir = $root . '/lib/' . $module;
    if (is_dir($dir)) {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($it as $f) {
            if ($f->isFile() && $f->getExtension() === 'tp') {
                $out[] = str_replace('\\', '/', $f->getPathname());
            }
        }
        sort($out);
    }
    $single = $root . '/lib/' . $module . '.tp';
    if (is_file($single)) {
        $out[] = $single;
    }
    return $out;
}

/**
 * 解析模块 lib 源码中的声明名。
 * @return array{classes: array<string,true>, funcs: array<string,true>, methods: array<string,true>, props: array<string,true>, consts: array<string,true>}
 */
function docModuleDecls(string $root, string $module): array
{
    $classes = [];
    $funcs = [];
    $methods = [];
    $props = [];
    $consts = [];
    foreach (docModuleSources($root, $module) as $file) {
        $src = (string)file_get_contents($file);
        if (preg_match_all('/^(?:class|struct|interface|enum)\s+([A-Za-z_]\w*)/m', $src, $m)) {
            foreach ($m[1] as $name) {
                $classes[$name] = true;
            }
        }
        // 顶层函数（lib 风格：列首 function）
        if (preg_match_all('/^function\s+([A-Za-z_]\w*)\s*\(/m', $src, $m)) {
            foreach ($m[1] as $name) {
                $funcs[$name] = true;
            }
        }
        // 方法（类/结构体内 function，含 public/private/protected/static）
        if (preg_match_all('/\bfunction\s+([A-Za-z_]\w*)\s*\(/', $src, $m)) {
            foreach ($m[1] as $name) {
                $methods[$name] = true;
            }
        }
        // 属性（public/private/protected 声明，含构造器提升属性）
        if (preg_match_all('/\b(?:public|private|protected)\s+(?:static\s+)?(?:readonly\s+)?[^;$(){}\n]*\$([A-Za-z_]\w*)/', $src, $m)) {
            foreach ($m[1] as $name) {
                $props[$name] = true;
            }
        }
        // 顶层常量（NAME: type = ...）
        if (preg_match_all('/^([A-Z][A-Z0-9_]*)\s*:/m', $src, $m)) {
            foreach ($m[1] as $name) {
                $consts[$name] = true;
            }
        }
    }
    return ['classes' => $classes, 'funcs' => $funcs, 'methods' => $methods, 'props' => $props, 'consts' => $consts];
}

/**
 * 从表格首列提取 API 成员引用：`name(...)`、`a() / b()`、`Class::method()`、`$field` 等。
 * @return list<array{ident:string, class:?string}>
 */
function docCellRefs(string $cell): array
{
    $refs = [];
    if (!preg_match_all('/`([^`]+)`/', $cell, $m)) {
        return [];
    }
    foreach ($m[1] as $chunk) {
        $chunk = trim($chunk);
        $class = null;
        $pos = strpos($chunk, '::');
        if ($pos !== false) {
            $cls = trim(substr($chunk, 0, $pos));
            if (preg_match('/^([A-Za-z_]\w*)$/', $cls)) {
                $class = $cls;
            }
            $chunk = substr($chunk, $pos + 2);
        }
        // 在括号外按 / 拆分（覆盖 `a() / b()`、`debug/info/warn/err(...)`）
        $parts = [];
        $depth = 0;
        $cur = '';
        $len = strlen($chunk);
        for ($i = 0; $i < $len; $i++) {
            $ch = $chunk[$i];
            if ($ch === '(') {
                $depth++;
            } elseif ($ch === ')' && $depth > 0) {
                $depth--;
            }
            if ($ch === '/' && $depth === 0) {
                $parts[] = $cur;
                $cur = '';
                continue;
            }
            $cur .= $ch;
        }
        $parts[] = $cur;
        foreach ($parts as $part) {
            $part = ltrim(trim($part), '$');
            if (preg_match('/^([A-Za-z_][A-Za-z0-9_]*)/', $part, $mm)) {
                $ident = $mm[1];
                // 跳过明显不是标识符的说明词
                if (in_array($ident, ['static', 'fn', 'void', 'string', 'int', 'bool', 'i64', 'f64', '字段'], true)) {
                    continue;
                }
                $refs[] = ['ident' => $ident, 'class' => $class];
            }
        }
    }
    return $refs;
}

// ============================================================ 1) 代码块检查
$files = docMarkdownFiles($root);
$blockCount = 0;
$blockErrors = [];
foreach ($files as $rel) {
    $content = (string)file_get_contents($root . '/' . $rel);
    $extracted = docExtractBlocks($content);
    if ($extracted['unclosed'] !== null) {
        $blockErrors[] = "{$rel}:{$extracted['unclosed']}: unclosed code fence";
        continue;
    }
    foreach ($extracted['blocks'] as $block) {
        if ($block['lang'] !== 'php' && $block['lang'] !== 'tp') {
            continue;
        }
        $blockCount++;
        $stripped = docStripCode($block['code']);
        $bal = docBalanceError($stripped);
        if ($bal !== null) {
            $blockErrors[] = "{$rel}:{$block['line']}: bracket mismatch ({$bal})";
        }
        $forbidden = [
            '/\bwhile\s*\(/' => 'while loop (use for (expr))',
            '/\bforeach\s*\(/' => 'foreach (use for ($arr as $v))',
            '/\bswitch\s*\(/' => 'switch (use match)',
            '/\bdo\s*\{/' => 'do-while (not in TinyPHP)',
            '/<\?php/' => 'PHP open tag <?php',
            '/\bvar_dump\s*\(/' => 'var_dump (use dump)',
            '/\bprint_r\s*\(/' => 'print_r (not in TinyPHP)',
            '/\becho\s+/' => 'echo (use print/println)',
            '/\.=/' => '.= string concat (use +)',
        ];
        foreach ($forbidden as $pat => $why) {
            if (preg_match($pat, $stripped, $mm)) {
                $blockErrors[] = "{$rel}:{$block['line']}: forbidden syntax '{$mm[0]}' - {$why}";
            }
        }
    }
}
docCheck($blockErrors === [], "文档代码块卫生（{$blockCount} 个 php/tp 块）", implode("\n", $blockErrors));

// ============================================================ 2) 模块 API 表核对
$apiErrors = [];
$refCount = 0;
$tableCount = 0;
foreach ($files as $rel) {
    if (!preg_match('#^doc/modules/([A-Za-z0-9_]+)\.md$#', $rel, $mm)) {
        continue;
    }
    $module = $mm[1];
    $lines = preg_split('/\r\n|\n|\r/', (string)file_get_contents($root . '/' . $rel)) ?: [];
    // 先看文档是否有需要核对的 API 表（Json 等内建模块只有 C 声明面、无 API 表）
    $hasApiTable = false;
    foreach ($lines as $line) {
        $trim = trim($line);
        if (!str_starts_with($trim, '|')) {
            continue;
        }
        $first = trim(explode('|', trim($trim, '|'))[0] ?? '');
        if (preg_match('/成员|函数|方法|常量|字段/', $first)) {
            $hasApiTable = true;
            break;
        }
    }
    if (!$hasApiTable) {
        continue;
    }
    $decls = docModuleDecls($root, $module);
    if ($decls['classes'] === [] && $decls['funcs'] === [] && $decls['methods'] === []) {
        $apiErrors[] = "{$rel}: no lib/{$module} declarations found";
        continue;
    }
    $inTable = false;
    $kind = null;
    foreach ($lines as $i => $line) {
        $trim = trim($line);
        if (!str_starts_with($trim, '|')) {
            $inTable = false;
            $kind = null;
            continue;
        }
        $cells = array_map('trim', explode('|', trim($trim, '|')));
        if (!$inTable) {
            $inTable = true;
            $hdr = $cells[0] ?? '';
            if (str_contains($hdr, '字段')) {
                $kind = 'field';
            } elseif (str_contains($hdr, '常量')) {
                $kind = str_contains($hdr, '函数') ? 'func_or_const' : 'const';
            } elseif (str_contains($hdr, '函数')) {
                $kind = 'func_or_const';
            } elseif (str_contains($hdr, '方法') || str_contains($hdr, '成员')) {
                $kind = 'member';
            } else {
                $kind = null;
            }
            if ($kind !== null) {
                $tableCount++;
            }
            continue;
        }
        if ($kind === null) {
            continue;
        }
        // 分隔行
        if (preg_match('/^[\s:\-]+$/', $cells[0] ?? '')) {
            continue;
        }
        foreach (docCellRefs($cells[0] ?? '') as $ref) {
            $refCount++;
            $ident = $ref['ident'];
            if ($ref['class'] !== null && !isset($decls['classes'][$ref['class']])) {
                $apiErrors[] = "{$rel}:" . ($i + 1) . ": class '{$ref['class']}' not found in lib/{$module} (member '{$ident}')";
                continue;
            }
            $ok = match ($kind) {
                'const' => isset($decls['consts'][$ident]),
                'field' => isset($decls['props'][$ident]),
                'func_or_const' => isset($decls['funcs'][$ident]) || isset($decls['consts'][$ident]),
                'member' => isset($decls['methods'][$ident]) || isset($decls['funcs'][$ident]) || isset($decls['props'][$ident]),
                default => true,
            };
            if (!$ok) {
                $apiErrors[] = "{$rel}:" . ($i + 1) . ": '{$ident}' ({$kind}) not declared in lib/{$module}";
            }
        }
    }
}
docCheck($apiErrors === [], "模块文档 API 表（{$tableCount} 张表 / {$refCount} 个成员引用）", implode("\n", $apiErrors));

echo "\n{$pass} 通过, {$fail} 失败\n";
exit($fail === 0 ? 0 : 1);
