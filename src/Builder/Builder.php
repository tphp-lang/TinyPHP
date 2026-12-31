<?php

declare(strict_types=1);

namespace Tphp\Builder;

use Tphp\Ast\decl\FunctionDecl;
use Tphp\Ast\dir\CondNode;
use Tphp\Ast\expr\StrLit;
use Tphp\Ast\File;
use Tphp\Checker\Checker;
use Tphp\Errors\Errors;
use Tphp\Gen\Gen;
use Tphp\Install\Paths;
use Tphp\Builder\CxxBuild;
use Tphp\Parser\Parser;
use Tphp\Pkg\Installer;
use Tphp\Pkg\Lockfile;
use Tphp\Pkg\Manifest;
use Tphp\Pref\Pref;
use Tphp\Table\ConstSymbol;
use Tphp\Table\Table;
use Tphp\Type\Type;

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

    /** @var array<string, true> 已加载的安装库 ns（lib/ 相对路径，如 Json）——内建库激活判定与 lib/ 根 -I 用 */
    private array $loadedLibNs = [];

    /** @var array<string, true> 已激活的包根（vendor/<vendor>/<name> 绝对路径）——包根 -I 用（RFC §11.4） */
    private array $loadedPkgRoots = [];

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
        $sources = [];
        foreach ($this->pref->inputs as $idx => $input) {
            $src = file_get_contents($input);
            if ($src === false) {
                fwrite(STDERR, "TinyPHP: cannot read file: {$input}\n");
                return 1;
            }
            $sources[$idx] = $src;
        }

        $errors = new Errors();
        $parser = new Parser($errors);
        $parsed = [];
        foreach ($sources as $idx => $src) {
            $parsed[$idx] = $parser->parseFile(str_replace('\\', '/', $this->pref->inputs[$idx]), $src);
        }
        if ($errors->hasErrors()) {
            return $this->report($errors);
        }

        // 入口判定基于 AST 顶层声明（不扫源码文本：块注释里的假 main 不会误判，
        // 缩进的合法 main 也不会漏判；类内无修饰符的 main 方法不是顶层函数声明）
        $entryIndex = null;
        foreach ($parsed as $idx => $file) {
            if ($this->fileDefinesEntry($file)) {
                if ($entryIndex !== null) {
                    fwrite(STDERR, "TinyPHP: multiple entry files containing function main: {$this->pref->inputs[$entryIndex]} and {$this->pref->inputs[$idx]}\n");
                    return 1;
                }
                $entryIndex = $idx;
            }
        }

        // TPHP_USE（规范 07 章）= 入口文件（含 function main）所在目录；无入口时取首个输入
        $entryInput = $this->pref->inputs[$entryIndex ?? 0];
        $entryReal = realpath($entryInput) ?: $entryInput;
        $table = new Table(dirname($entryReal), $this->pref->os, $this->pref->arch);

        // 检查/生成顺序：CLI 辅助文件 → 入口（含全局 function main）最后
        $ordered = array_keys($parsed);
        if ($entryIndex !== null) {
            $ordered = array_values(array_diff($ordered, [$entryIndex]));
            $ordered[] = $entryIndex;
        }
        $files = [];
        foreach ($ordered as $idx) {
            $files[] = $parsed[$idx];
        }

        // 项目包解析（RFC §11.1）：入口目录向上找 tphp.json；有清单则校验锁一致性
        // 与 engines，缺失/不满足给出修复命令。无清单项目零变化。
        $pkgRoots = [];
        $projectRoot = '';
        if (!$this->loadProjectPackages(dirname($entryReal), $pkgRoots, $projectRoot)) {
            return 1;
        }
        // TPHP_VENDOR（规范 07 章）：应用/标准库引用点 = 应用根（tphp.json 所在层，
        // 无清单回退入口目录）；编译期字面量作运行期回退（exe 所在目录优先，与 TPHP_USE 同锚）
        $table->projectRoot = $projectRoot !== ''
            ? str_replace('\\', '/', $projectRoot)
            : str_replace('\\', '/', dirname($entryReal));
        $table->consts['TPHP_VENDOR'] = new ConstSymbol(
            'TPHP_VENDOR',
            Type::I_STRING,
            new StrLit(str_replace('/', DIRECTORY_SEPARATOR, $table->projectRoot)),
            vendorRel: '',
        );

        $libRoot = Paths::root() . '/lib';

        // 安装库 ns 冲突检测（架构行为，见 doc/ops/compiler.md）：
        // 安装库优先——用户公共根下出现与 lib/ 同名的含 .tp 目录即报错（防静默遮蔽）。
        if (!$this->detectLibNsConflict($files, $libRoot)) {
            return 1;
        }

        // 包间 / 包 vs 安装库 / 包 vs 用户公共根 的命名空间冲突（RFC §11.3）：
        // 跨根提供者必须唯一，段级前缀重叠即错误。
        if (!$this->detectPkgNsConflicts($files, $libRoot, $pkgRoots)) {
            return 1;
        }

        // namespace 目录映射校验（规范 10 章）：先校验用户文件——公共根只算用户文件
        // （库文件随后并入，安装根不在用户文件的公共路径上，混算会把根拉爆）。
        // 输入中直接携带的包文件（如钩子编译把整包 .tp 列为输入）：文件向上最近的
        // tphp.json 若是包清单（type 非 app——钩子编译的"项目"就是包自身，应用根
        // 即包根的场景同样成立）则按包根+包名前缀单独校验，不参与用户公共根计算
        //（与下方 loadInstallLibs 拉入的包文件同规则；不依赖 pkgRoots——包自身清单
        // require 为空时该列表不会注册包根）。
        $userFiles = [];
        $directPkgFiles = [];
        foreach ($files as $f) {
            $fp = str_replace('\\', '/', (string)$f->path);
            $pkgRoot = null;
            $probe = dirname($fp);
            while (true) {
                if (is_file($probe . '/tphp.json')) {
                    $pm0 = null;
                    $pe0 = null;
                    if (Manifest::load($probe . '/tphp.json', $pm0, $pe0) && $pm0->type !== 'app') {
                        $pkgRoot = $probe;
                    }
                    break;
                }
                $parent = dirname($probe);
                if ($parent === $probe) {
                    break;
                }
                $probe = $parent;
            }
            if ($pkgRoot !== null) {
                $directPkgFiles[$pkgRoot][] = $f;
            } else {
                $userFiles[] = $f;
            }
        }
        if (!$this->validateNamespaceMapping($userFiles)) {
            return 1;
        }

        // 包内本地测试自测（如 type: lib 仓库根下 tphp run ./tests/01demo.tp）：
        // 显式输入归属的非 app 包根若尚未在 vendor 查找根中，追加到包根列表末尾——
        // 在 detectPkgNsConflicts 之后追加，避免本包输入与自身公共根扫描误报自冲突；
        // use 查找优先级仍低于安装库 lib/ 与既有 vendor 依赖（追加在 $pkgRoots 尾部）。
        $knownPkgRoots = [];
        foreach ($pkgRoots as $pr0) {
            $abs0 = rtrim(str_replace('\\', '/', (string)(realpath($pr0) ?: $pr0)), '/');
            $knownPkgRoots[strtolower($abs0)] = true;
        }
        foreach (array_keys($directPkgFiles) as $ownRoot) {
            $absOwn = rtrim(str_replace('\\', '/', (string)(realpath($ownRoot) ?: $ownRoot)), '/');
            $ownKey = strtolower($absOwn);
            if ($absOwn === '' || isset($knownPkgRoots[$ownKey])) {
                continue;
            }
            $knownPkgRoots[$ownKey] = true;
            $pkgRoots[] = $absOwn;
        }

        // 安装库自动加载（架构行为，见 doc/ops/compiler.md）：
        // use 指向的 ns 前缀在 <安装根>/lib/ 下有目录 → 并入该目录全部顶层 .tp，
        // 库文件自身的 use 继续入队，迭代至不动点。
        [$libFiles, $pkgFilesByRoot] = $this->loadInstallLibs($files, $libRoot, $parser, $pkgRoots);
        if ($errors->hasErrors()) {
            return $this->report($errors);
        }
        // 库文件按 lib/ 根独立校验 namespace 映射
        if ($libFiles !== [] && !$this->validateNamespaceMapping($libFiles, $libRoot)) {
            return 1;
        }
        // 包文件按各自包根校验 namespace 映射（RFC §11.2：包根即命名空间根）；
        // 输入中直接携带的包文件与 use 自动拉入的合并同规则校验
        foreach ($directPkgFiles as $pr => $fs) {
            $pkgFilesByRoot[$pr] = array_merge($pkgFilesByRoot[$pr] ?? [], $fs);
        }
        foreach ($pkgFilesByRoot as $pkgRoot => $pkgFiles) {
            $pm = null;
            $pe = null;
            $nsPrefix = '';
            if (Manifest::load($pkgRoot . '/tphp.json', $pm, $pe)
                && preg_match(Manifest::NAME_V2_RE, $pm->name) === 1) {
                $nsPrefix = str_replace('/', '\\', $pm->name);
            }
            if (!$this->validateNamespaceMapping($pkgFiles, $pkgRoot, $nsPrefix)) {
                return 1;
            }
        }

        // TPHP_VENDOR 引用点归属（规范 07 章）：文件路径 → 包相对根（'vendor/<name>'）。
        // 包文件路径以包根为前缀命中；用户输入与安装库文件不命中 → 引用点按应用根解析。
        $pkgPrefixes = [];
        foreach ($pkgRoots as $pr) {
            $pkgPrefixes[] = rtrim(str_replace('\\', '/', $pr), '/');
        }
        foreach ($files as $f) {
            $p = str_replace('\\', '/', $f->path);
            foreach ($pkgPrefixes as $pr) {
                if (str_starts_with($p, $pr . '/') && str_starts_with($pr, $table->projectRoot . '/')) {
                    $table->vendorRelByFile[$f->path] = substr($pr, strlen($table->projectRoot) + 1);
                    break;
                }
            }
        }

        // 声明式包构建（RFC §11.5，v1.1）：激活包声明了 build → 编译期按需
        // 构建 C++ payload 为 .o/.a（缓存命中即跳过），产物由包内 .tp 的
        // #flag "x.a" 引号透传链接（规范 18 章）——此处只负责把产物准备好。
        // tcc 无法链接 C++ 工具链的对象（RFC §18.14 实测确认）——链接期整链
        // 切换到构建所用的同一工具链（$forcedCc）。
        $forcedCc = null;
        foreach (array_keys($this->loadedPkgRoots) as $pkgRoot) {
            $pkgManifest = null;
            $pkgManifestErr = null;
            if (Manifest::load($pkgRoot . '/tphp.json', $pkgManifest, $pkgManifestErr)
                && $pkgManifest->build !== null) {
                $buildErr = null;
                $buildTool = null;
                if (!CxxBuild::buildForPackage($pkgRoot, $pkgManifest->build, $this->pref, $buildErr, $buildTool)) {
                    fwrite(STDERR, "TinyPHP: " . $buildErr . "
");
                    return 1;
                }
                $forcedCc = $buildTool;
            }
        }
        $entryPath = $entryIndex !== null ? str_replace('\\', '/', $this->pref->inputs[$entryIndex]) : str_replace('\\', '/', $this->pref->inputs[0]);
        (new Checker($table, $errors, $this->loadedLibNs, $this->pref->os, $this->pref->arch, $this->pref->cc))->check($files, $entryPath, $this->pref->noMain || $this->pref->shared);
        $this->printWarnings($errors);
        if ($errors->hasErrors()) {
            return $this->report($errors);
        }

        // C 互操作指令（规范 18 章）：按目标平台/架构/C 编译器求值 #if/#flag 条件，执行 #pkgconfig
        $dirs = $this->collectDirectives($files, str_replace('\\', '/', dirname($entryReal)), $table);
        if ($dirs === null) {
            return 1;
        }
        [$includes, $flags, $sources, $sourceFlags] = $dirs;

        // shared（规范 18 章）：不生成 main，产出动态库
        $noMain = $this->pref->noMain || $this->pref->shared;
        $cSource = (new Gen($table, $errors, $noMain, $this->pref->memStats, $includes, $this->pref->os))->generate($files);

        // 输出路径：可执行文件默认当前目录（根目录）；C 源码放产物同目录，
        // 但产物在当前目录时收进 build/——根目录只留产物，不散落中间文件。
        // 命名用入口文件（含全局 function main 的文件；`.` 展开等场景下与参数顺序无关）。
        $base = pathinfo($this->pref->inputs[$entryIndex ?? 0], PATHINFO_FILENAME);
        if ($this->pref->shared) {
            // 动态库后缀按目标平台（规范 18 章 §7）
            $ext = match ($this->pref->os) {
                'windows' => '.dll',
                'darwin' => '.dylib',
                default => '.so',
            };
            $exePath = $this->pref->output ?? $base . $ext;
        } else {
            $exePath = $this->pref->output ?? $base . ($this->pref->os === 'windows' ? '.exe' : '');
        }
        $exeDir = dirname($exePath);
        $exeName = pathinfo($exePath, PATHINFO_FILENAME);
        $cDir = $exeDir === '.' ? 'build' : $exeDir;
        $cPath = ($cDir === '.' ? '' : $cDir . '/') . $exeName . '.c';

        $dir = dirname($cPath);
        if (!is_dir($dir) && !mkdir($dir, 0777, true)) {
            fwrite(STDERR, "TinyPHP: cannot create directory: {$dir}\n");
            return 1;
        }
        file_put_contents($cPath, $cSource);
        echo "Generated C source: {$cPath}\n";

        $emitC = $this->pref->emitC;
        if ($this->pref->noMain && !$this->pref->shared && !$emitC) {
            // 库模式没有 main，无法链接可执行文件：退回只输出 C
            echo "note: --no-main does not generate main(); emitting C source only\n";
            $emitC = true;
        }
        if ($emitC) {
            return 0;
        }

        // 安装库激活时 lib/ 根自动进入头文件搜索路径（安装根动态、静态文本写不了 -I；
        // 库内头文件一律相对 lib/ 根引用，如 #include "Json\yyjson.h"，见 doc/ops/compiler.md）
        if ($this->loadedLibNs !== []) {
            $flags[] = '-I' . Paths::root() . '/lib';
        }
        // 激活包根加入头文件搜索路径：包内 #include 相对包根引用（RFC §11.4）；
        // 包 .c 源经 collectDirectives 解析为绝对路径，.o 缓存按库源语义（Cc）。
        foreach (array_keys($this->loadedPkgRoots) as $pkgRoot) {
            $flags[] = '-I' . $pkgRoot;
        }
        // 库源语义根：安装根 lib/ + 激活包根（包 .c 源按声明旗标编译，.o 缓存键归一，RFC §11.4）
        $libRoots = array_merge([Paths::root() . '/lib'], array_keys($this->loadedPkgRoots));
        $exe = Cc::compile($this->pref, $cPath, $exePath, Paths::root() . '/runtime', $flags, $sources, $sourceFlags, $libRoots, $forcedCc);
        if ($exe === null) {
            return 1;
        }
        echo "Build finished: {$exe}\n";

        // Android 目标：.so → APK 打包（NativeActivity）
        if ($this->pref->os === 'android' && !$this->pref->shared) {
            $sdk = getenv('ANDROID_SDK');
            if ($sdk === false || $sdk === '' || !is_dir($sdk)) {
                $sdk = getenv('ANDROID_HOME');
            }
            if ($sdk === false || $sdk === '' || !is_dir($sdk)) {
                fwrite(STDERR, "TinyPHP: APK packaging requires ANDROID_SDK environment variable\n");
                fwrite(STDERR, "  -> install Android SDK build-tools: https://developer.android.com/studio\n");
                fwrite(STDERR, "  -> set ANDROID_SDK=C:/env/android-sdk (or your SDK path)\n");
                return 1;
            }
            require_once __DIR__ . '/../Android/ApkBuilder.php';
            // 打包配置：--config 显式指定 > 入口 .tp 同目录 android.json 自动探测 >
            // 无配置（全默认值，零配置可打包）；校验失败显式报错不静默降级
            $configErr = null;
            $config = null;
            if ($this->pref->config !== null) {
                $config = \Tphp\Android\AppConfig::tryLoad($this->pref->config, $configErr);
            } else {
                $autoJson = dirname($this->pref->inputs[$entryIndex ?? 0]) . '/android.json';
                if (is_file($autoJson)) {
                    $config = \Tphp\Android\AppConfig::tryLoad($autoJson, $configErr);
                }
            }
            if ($config === null && $configErr !== null) {
                fwrite(STDERR, "TinyPHP: {$configErr}\n");
                return 1;
            }
            $apkB = new \Tphp\Android\ApkBuilder($sdk);
            $outApk = $exe . '.apk';
            // 入口 .tp 同目录的 assets/ 自动打进 APK（字体等资源：assets/fonts/…，
            // C 桥 ttf_load fopen 失败时从 assets 读取，见 lib/Ui/ttf_impl.h）
            $assetsDir = dirname($this->pref->inputs[$entryIndex ?? 0]) . '/assets';
            $assetsDir = is_dir($assetsDir) ? $assetsDir : null;
            if (!$apkB->build($exe, $outApk, $config, '', $assetsDir)) {
                fwrite(STDERR, "TinyPHP: APK packaging failed: {$outApk}\n");
                return 1;
            }
            echo "APK generated: {$outApk}\n";
        }

        if ($this->pref->run) {
            if (!$this->canRunHere()) {
                fwrite(STDERR, "TinyPHP: cannot run target {$this->pref->os}/{$this->pref->arch} output on this host\n");
                return 1;
            }
            return $this->runExe($exe);
        }
        return 0;
    }

    /** 文件是否声明了全局入口 `function main`（AST 顶层声明判定；extern 声明不算）。 */
    private function fileDefinesEntry(File $file): bool
    {
        if ($file->namespace !== '') {
            return false;
        }
        foreach ($file->decls as $decl) {
            if ($decl instanceof FunctionDecl && !$decl->extern && $decl->name === 'main') {
                return true;
            }
        }
        return false;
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
     * C 互操作指令收集（规范 18 章 §4）：
     * 按目标平台/架构/C 编译器（--cc）求值 #if 条件、#flag 平台与编译器限定首词，执行 #pkgconfig；
     * 带引号的 #flag 路径词与 `.c` 词按声明文件所在目录解析为绝对附加编译源；
     * flag 词支持 {TPHP_ROOT}/{TPHP_LIB}/{TPHP_USE}/{TPHP_VENDOR} 路径占位符（安装根编译期动态，静态文本写不了）。
     * @param list<\Tphp\Ast\File> $files
     * @param Table $table TPHP_VENDOR 占位符取文件所属包根（规范 07 章）
     * @return array{list<string>, list<string>, list<string>, array<string, list<string>>}|null
     *   [includes 原文, flags 参数, 附加 .c 源, 每源「声明文件旗标」映射（.o 缓存按源归属，
     *   与程序的库组合无关——随包预编译对象才能对任意组合命中）]；失败返回 null
     */
    private function collectDirectives(array $files, string $useDir, Table $table): ?array
    {
        $os = $this->pref->os;
        $arch = $this->pref->arch;
        $cc = $this->pref->cc;
        $eval = fn (CondNode $c): bool => CondNode::eval($c, $os, $arch, $cc);

        $installRoot = str_replace('\\', '/', Paths::root());
        $paths = [
            '{TPHP_ROOT}' => $installRoot,
            '{TPHP_LIB}' => $installRoot . '/lib',
            '{TPHP_USE}' => $useDir,
        ];

        $includes = [];
        $flags = [];
        $sources = []; // #flag 携带的 .c 附加编译源（去重）
        $sourceFlags = []; // 源 → 其声明文件引出的旗标（.o 缓存编译与签名用）
        foreach ($files as $file) {
            // #flag 路径词以声明文件所在目录为基准（安装根动态，静态文本写不了绝对路径）
            $fileDir = dirname(str_replace('\\', '/', $file->path));
            // {TPHP_VENDOR}：本文件所属包根绝对路径（规范 07 章同语义；应用/标准库 = 应用根）
            $vendorRel = $table->vendorRelByFile[$file->path] ?? '';
            $filePaths = $paths;
            $filePaths['{TPHP_VENDOR}'] = $table->projectRoot
                . ($vendorRel !== '' ? '/' . $vendorRel : '');
            $fileFlags = []; // 本文件引出的旗标（归属到本文件声明的源）
            $fileSources = [];
            foreach ($file->directives as $d) {
                if ($d->cond !== null && !$eval($d->cond)) {
                    continue; // 假分支整块跳过（规范 18 章）
                }
                if ($d->kind === 'include') {
                    // 分隔符归一：Windows 习惯的 \ 在 POSIX 目标上不是路径分隔符（规范 18 章）
                    $includes[] = str_replace('\\', '/', $d->text);
                    continue;
                }
                $words = preg_split('/\s+/', $d->text) ?: [];
                if ($words === []) {
                    continue;
                }
                if ($d->kind === 'flag') {
                    // 限定首词（规范 18 章 #flag <os|cc> ...）：平台名或编译器名，不匹配则整行跳过
                    if (in_array($words[0], ['windows', 'linux', 'darwin', 'freestanding'], true)) {
                        if ($words[0] !== $os) {
                            continue;
                        }
                        array_shift($words);
                    } elseif (in_array($words[0], ['tcc', 'gcc', 'clang'], true)) {
                        if ($words[0] !== $cc) {
                            continue;
                        }
                        array_shift($words);
                    }
                    if ($words === []) {
                        continue;
                    }
                    foreach ($words as $w) {
                        if (!$this->pushFlagWord($w, $fileDir, $filePaths, $fileFlags, $fileSources)) {
                            return null;
                        }
                    }
                    continue;
                }
                if ($d->kind === 'pkgconfig') {
                    $args = array_map('escapeshellarg', $words);
                    $cmd = 'pkg-config --cflags --libs ' . implode(' ', $args);
                    $out = [];
                    $code = 0;
                    @exec($cmd . ' 2>&1', $out, $code);
                    if ($code !== 0) {
                        fwrite(STDERR, 'TinyPHP: pkg-config failed (' . $cmd . '): ' . implode("\n", $out) . "\n");
                        fwrite(STDERR, "TinyPHP: install pkg-config or use #flag / --cflag instead\n");
                        return null;
                    }
                    foreach (preg_split('/\s+/', trim(implode(' ', $out))) ?: [] as $w) {
                        if ($w !== '') {
                            $fileFlags[] = $w;
                        }
                    }
                }
            }
            // 归并全局集 + 源旗标归属（同源多声明时首个为准，与 $sources 去重一致）
            foreach ($fileFlags as $f) {
                $flags[] = $f;
            }
            foreach ($fileSources as $s => $_) {
                $sources[$s] = true;
                if (!isset($sourceFlags[$s])) {
                    $sourceFlags[$s] = $fileFlags;
                }
            }
        }
        return [$includes, $flags, array_keys($sources), $sourceFlags];
    }

    /**
     * #flag 单词归置（规范 18 章）：先做 {TPHP_ROOT}/{TPHP_LIB}/{TPHP_USE}/{TPHP_VENDOR} 路径占位符替换
     * （未知 {TPHP_*} 占位符显式报错，不静默透传）；带引号的词按路径处理，
     * `.c` 词一律视为附加编译源；相对路径以**声明文件所在目录**解析为绝对路径、
     * 分隔符归一为 `/`，其余词原样透传给 C 编译器。
     *
     * @param array<string, string> $paths 占位符 → 绝对路径（/ 归一）
     * @param list<string> $flags @param array<string, true> $sources
     * @return bool false = 遇到未知占位符（调用方终止并返回失败）
     */
    private function pushFlagWord(string $w, string $fileDir, array $paths, array &$flags, array &$sources): bool
    {
        $w = strtr($w, $paths);
        if (preg_match('/\{TPHP_[A-Z0-9_]*\}/', $w, $m) === 1) {
            fwrite(STDERR, "TinyPHP: unknown path placeholder {$m[0]} in #flag"
                . " (supported: {TPHP_ROOT} {TPHP_LIB} {TPHP_USE} {TPHP_VENDOR})\n");
            return false;
        }
        $quoted = false;
        if (strlen($w) >= 2 && ($w[0] === '"' || $w[0] === "'") && str_ends_with($w, $w[0])) {
            $w = substr($w, 1, -1);
            $quoted = true;
        }
        $isSource = str_ends_with(strtolower($w), '.c');
        if (!$quoted && !$isSource) {
            $flags[] = $w;
            return true;
        }
        $w = str_replace('\\', '/', $w);
        if (!$this->isAbsPath($w)) {
            $w = $fileDir . '/' . $w;
        }
        if ($isSource) {
            $sources[$w] = true;
            return true;
        }
        $flags[] = $w;
        return true;
    }

    /** 绝对路径判定（POSIX 根 / Windows 盘符）。 */
    private function isAbsPath(string $p): bool
    {
        return str_starts_with($p, '/')
            || (strlen($p) >= 3 && ctype_alpha($p[0]) && $p[1] === ':' && $p[2] === '/');
    }

    /**
     * 安装库 ns 冲突检测（架构行为，见 doc/ops/compiler.md）：
     * 安装库优先——用户公共根下存在与 lib/ 同名的含 .tp 目录即报错，
     * 防止同 ns 双源被静默合并或遮蔽（use 永远解析到安装库，用户目录将不可达）。
     *
     * @param list<\Tphp\Ast\File> $files
     */
    private function detectLibNsConflict(array $files, string $libRoot): bool
    {
        if (!is_dir($libRoot)) {
            return true;
        }
        // lib/ 下全部含 .tp 的目录（相对路径集合，Mylib/Sub 形态）
        $libDirs = [];
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($libRoot, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($it as $f) {
            if ($f->isFile() && str_ends_with($f->getFilename(), '.tp')) {
                $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($libRoot) + 1));
                $segs = explode('/', $rel);
                array_pop($segs);
                if ($segs !== []) {
                    $libDirs[implode('/', $segs)] = true;
                }
            }
        }
        if ($libDirs === []) {
            return true;
        }
        $root = $this->commonRootDir($files);
        foreach (array_keys($libDirs) as $rel) {
            $cand = $root . '/' . $rel;
            if (is_dir($cand) && glob($cand . '/*.tp') !== [] && glob($cand . '/*.tp') !== false) {
                $ns = str_replace('/', '\\', $rel);
                fwrite(STDERR, "TinyPHP: namespace conflict: project directory {$rel}/ contains .tp files "
                    . "and collides with the install library (lib/{$rel}); the install library takes priority - "
                    . "rename your directory or remove it\n");
                return false;
            }
        }
        return true;
    }

    /**
     * 项目包解析（RFC §11.1）：从入口目录向上找 tphp.json；找到清单则：
     * 锁缺失/不一致/vendor 缺目录 → 编译错误 + 修复命令；engines 校验（§7
     * 三处落地之编译期）。无清单项目零变化。返回激活包根列表
     * （vendor/<vendor>/<name> 绝对路径，按锁序）。
     *
     * @param string &$projectRoot 应用根输出（/ 归一）：清单所在目录；
     *                             无清单回退起始目录（TPHP_VENDOR 基准值）
     */
    private function loadProjectPackages(string $startDir, array &$pkgRoots, string &$projectRoot): bool
    {
        $dir = rtrim(str_replace('\\', '/', $startDir), '/');
        $startNorm = $dir;
        $manifestPath = null;
        while (true) {
            if (is_file($dir . '/tphp.json')) {
                $manifestPath = $dir . '/tphp.json';
                break;
            }
            $parent = dirname($dir);
            if ($parent === $dir) {
                break;
            }
            $dir = $parent;
        }
        $projectRoot = $manifestPath !== null ? $dir : $startNorm;
        if ($manifestPath === null) {
            return true; // 无清单：零变化（RFC §11.6 兼容）
        }
        $manifest = null;
        $err = null;
        if (!Manifest::load($manifestPath, $manifest, $err)) {
            fwrite(STDERR, "TinyPHP: {$err}\n");
            return false;
        }
        if ($manifest->require === []) {
            // 清单存在但无依赖：应用无包可加载；**已安装包**（vendor/ 下，如包内
            // 钩子编译以包为项目）注册为包根，use 本包代码可按需拉取（包根即
            // 命名空间根）。应用根即使 type=lib 也不注册——防其与自身用户文件
            // 在 detectPkgNsConflicts 中自相冲突。
            if ($manifest->type !== 'app' && preg_match('#/vendor/#', '/' . $projectRoot . '/') === 1) {
                $pkgRoots[] = $projectRoot;
            }
            return true;
        }
        $projectRoot = $manifest->dir();
        $lockRes = Lockfile::load($projectRoot, $lock, $err);
        if ($lockRes === null) {
            fwrite(STDERR, "TinyPHP: dependencies are not installed or tphp.lock is out of date;"
                . " run 'tphp pkg install'\n");
            return false;
        }
        if ($lockRes === false) {
            fwrite(STDERR, "TinyPHP: {$err}\n");
            return false;
        }
        if (($msg = $lock->checkConsistent($manifest)) !== null) {
            fwrite(STDERR, "TinyPHP: {$msg}\n  run 'tphp pkg install'\n");
            return false;
        }
        if (($msg = $lock->checkEngines(TPHP_VERSION)) !== null) {
            fwrite(STDERR, "TinyPHP: {$msg}\n");
            return false;
        }
        $badPair = Manifest::prefixConflict(array_keys($lock->packages));
        if ($badPair !== null) {
            fwrite(STDERR, "TinyPHP: [conflict] packages {$badPair[0]} and {$badPair[1]} cannot coexist"
                . " (a single-segment package name conflicts with its X/... subpackages)\n");
            return false;
        }
        foreach (array_keys($lock->packages) as $name) {
            $pkgRoot = $projectRoot . '/vendor/' . $name;
            if (!is_dir($pkgRoot) || !is_file($pkgRoot . '/tphp.json')) {
                fwrite(STDERR, "TinyPHP: dependency package directory missing: vendor/{$name}"
                    . " - run 'tphp pkg install'\n");
                return false;
            }
            // build 声明防漂移（RFC §11.5）：锁镜像 = vendor 清单 build 的基准。
            // vendor 手改（换源/旗标）或锁过期（镜像特性前装的包）都在这里显式
            // 拦下，不让篡改后的构建声明进入编译编排（CxxBuild）
            $pm = null;
            $pe = null;
            if (Manifest::load($pkgRoot . '/tphp.json', $pm, $pe)) {
                $lockedBuild = $lock->packages[$name]['build'] ?? null;
                if ($lockedBuild === null && $pm->build !== null) {
                    fwrite(STDERR, "TinyPHP: [lock] package {$name} declares a build payload but the lockfile"
                        . " has no mirror - re-run 'tphp pkg install' to refresh the lock (RFC 11.5)\n");
                    return false;
                }
                if ($lockedBuild !== null && $lockedBuild !== $pm->build) {
                    fwrite(STDERR, "TinyPHP: [lock] package {$name} build declaration drifted from the lockfile"
                        . " (hand-edited vendor/tphp.json?) - run 'tphp pkg install' to restore (RFC 11.5)\n");
                    return false;
                }
            }
            $pkgRoots[] = $pkgRoot;
        }
        return true;
    }

    /**
     * 包命名空间冲突检测（RFC §11.3）：包根间、包根 vs 安装库（保留名）、
     * 包根 vs 用户公共根——段级前缀重叠即错误（跨根提供者必须唯一）。
     * lib ↔ 用户目录的冲突保持 detectLibNsConflict 原语义（精确同名）。
     */
    private function detectPkgNsConflicts(array $files, string $libRoot, array $pkgRoots): bool
    {
        if ($pkgRoots === []) {
            return true;
        }
        $libNs = Installer::scanNsDirs($libRoot);
        $userRoot = $this->commonRootDir($files);
        $userNs = Installer::scanNsDirs($userRoot);
        $checked = []; // 已检查过的包根 → [包名, ns 集合]
        foreach ($pkgRoots as $pkgRoot) {
            // 包清单的 ignore（含默认 scripts//tests/）不参与命名空间扫描（RFC §4）
            $pm = null;
            $pe = null;
            Manifest::load($pkgRoot . '/tphp.json', $pm, $pe);
            $pkgName = ($pm !== null && $pm->name !== '') ? $pm->name : basename($pkgRoot);
            $pkgNs = Installer::scanNsDirs($pkgRoot, $pm);
            if ($pkgNs === []) {
                $checked[$pkgRoot] = [$pkgName, $pkgNs];
                continue;
            }
            $hit = Installer::prefixOverlap(array_keys($pkgNs), array_keys($libNs));
            if ($hit !== null) {
                fwrite(STDERR, "TinyPHP: namespace conflict: package {$pkgName} provides namespace '{$hit}'"
                    . " which collides with the install library (lib/{$hit}) - rename the package namespace\n");
                return false;
            }
            $hit = Installer::prefixOverlap(array_keys($pkgNs), array_keys($userNs));
            if ($hit !== null) {
                fwrite(STDERR, "TinyPHP: namespace conflict: package {$pkgName} provides namespace '{$hit}'"
                    . " which collides with the project files - rename the package or your directory\n");
                return false;
            }
            foreach ($checked as $otherRoot => [$otherName, $otherNs]) {
                $hit = Installer::prefixOverlap(array_keys($pkgNs), array_keys($otherNs));
                if ($hit !== null) {
                    fwrite(STDERR, "TinyPHP: namespace conflict: namespace '{$hit}' is provided by both"
                        . " {$pkgName} and {$otherName} (cross-root providers must be unique)\n");
                    return false;
                }
            }
            $checked[$pkgRoot] = [$pkgName, $pkgNs];
        }
        return true;
    }

    /** 用户输入的公共根目录（单文件 = 其所在目录；多文件 = 路径公共前缀）。 */
    private function commonRootDir(array $files): string
    {
        $paths = array_map(
            static fn ($f) => str_replace('\\', '/', $f->path),
            $files,
        );
        $rootSegs = self::commonDirSegs($paths);
        return $rootSegs === [] ? '.' : implode('/', $rootSegs);
    }

    /** 路径列表的最长公共目录前缀分段（各路径末段视为文件名，一并剔除）。 */
    private static function commonDirSegs(array $paths): array
    {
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
        return $rootSegs;
    }

    /**
     * 安装库自动加载（架构行为，见 doc/ops/compiler.md）：
     * 收集已解析文件的 use 全限定名，按 ns 前缀逐段在查找根下找目录
     * （并入其全部顶层 .tp），同前缀的根级单文件 lib/<ns>.tp（无 namespace 的
     * 声明面，如 lib/Json.tp）一并载入；新文件的 use 继续入队——迭代至不动点。
     * 库携带的 C 源/头由库 .tp 的 #flag/#include 显式声明，此处不做隐式收集。
     * 非 lib/ 下的 use（项目内文件）由显式列文件覆盖，此处静默跳过。
     * 查找根：安装库 lib/ 优先，其后各项目包根（RFC §11.2）。
     * v2 包（PascalCase 名）包根即命名空间根：`name` 对应包根顶层 .tp，
     * `name\Sub` 对应包根 Sub/；v1 registry 包仍按 lib/ 同款目录路径查找。
     *
     * @param list<\Tphp\Ast\File> $files 就地追加库文件（进入后续校验/检查/生成）
     * @param list<string> $pkgRoots 项目包根（vendor/<name> 绝对路径，RFC §11.2）
     * @return array{0: list<\Tphp\Ast\File>, 1: array<string, list<\Tphp\Ast\File>>}
     *         [安装库文件, 包根 → 包文件]（各自根校验 ns 映射）
     */
    private function loadInstallLibs(array &$files, string $libRoot, Parser $parser, array $pkgRoots = []): array
    {
        $libRootOk = is_dir($libRoot);
        if (!$libRootOk && $pkgRoots === []) {
            return [[], []];
        }
        $queue = [];
        foreach ($files as $f) {
            foreach ($f->useFq as $fq) {
                $queue[] = $fq;
            }
        }
        $loaded = [];      // 已加载的 ns 目录（根路径 + 命名空间路径，多根不互撞）
        $loadedFiles = []; // 已加载的 .tp 文件（目录内顶层文件与根级单文件 lib/<ns>.tp 共用去重）
        $libFiles = [];
        $pkgFiles = [];    // 包根 → 载入文件（各自根校验 ns 映射）
        // 载入单个库 .tp（失败返回 false；新文件的 use 继续入队——迭代至不动点）。
        // $pkgBase = null 表示安装库根 lib/；否则为包根路径（文件按根归组）。
        $loadTp = function (string $libPath, ?string $pkgBase) use (&$queue, &$libFiles, &$pkgFiles, &$files, &$loadedFiles, $parser): bool {
            // 去重：优先 inode（大小写不敏感卷上 realpath 的返回大小写随请求变，
            // `use Time\Time` 拼出的 Time.tp 与 glob 的 time.tp 会算成两个键、
            // 同文件载两遍——Docker 挂载 Windows 目录实测；inode 同一即同一文件）。
            // 无 inode（部分网络卷）退回 realpath 归一。
            $ino = @fileinode($libPath);
            if ($ino !== false && $ino > 0) {
                $key = 'ino:' . $ino;
            } else {
                $key = realpath($libPath) ?: $libPath;
            }
            if (isset($loadedFiles[$key])) {
                return true;
            }
            $loadedFiles[$key] = true;
            $src = file_get_contents($libPath);
            if ($src === false) {
                fwrite(STDERR, "TinyPHP: cannot read library file: {$libPath}\n");
                return false;
            }
            $libFile = $parser->parseFile(str_replace('\\', '/', $libPath), $src);
            if ($pkgBase === null) {
                $libFiles[] = $libFile;
            } else {
                $pkgFiles[$pkgBase][] = $libFile;
            }
            $files[] = $libFile;
            foreach ($libFile->useFq as $next) {
                $queue[] = $next;
            }
            return true;
        };
        // 根级全局标准库（规范 10 章查找顺序 #4）：lib/*.tp 中无 C payload（#flag/#pkgconfig）
        // 的根级文件恒加载——全局函数免 use 直接可用；携带 payload 的根级文件
        // （如 lib/Json.tp）仍由 use 触发（payload 只随激活参与编译链接）。
        // 包根无恒加载语义（根级 .tp 属于包命名空间，仅由 use 触发）。
        if ($libRootOk) {
            foreach (glob($libRoot . '/*.tp') ?: [] as $rootPath) {
                $probe = $parser->parseFile(str_replace('\\', '/', $rootPath), (string)file_get_contents($rootPath));
                $hasPayload = false;
                foreach ($probe->directives as $d) {
                    if ($d->kind === 'flag' || $d->kind === 'pkgconfig') {
                        $hasPayload = true;
                        break;
                    }
                }
                if ($hasPayload) {
                    continue; // use 触发路径再载（loadTp 按 realpath 去重）
                }
                if (!$loadTp(str_replace('\\', '/', $rootPath), null)) {
                    return [$libFiles, $pkgFiles];
                }
                // 恒加载库记入激活表：其 #include 需要 -I lib 解析（安装根动态，静态文本写不了）
                $this->loadedLibNs[basename($rootPath, '.tp')] = true;
            }
        }
        // 查找根：安装库 lib/ 优先，其后各项目包根（RFC §11.2）——
        // 预检保证跨根命名空间无重叠，use 前缀在首个命中根解析完成。
        // 项目包根携带清单：ignore（含默认 scripts//tests/）命中的文件不进编译输入（§4）。
        // 元组：[$baseRoot, $pkgBase, $manifest, $nsBase]；$nsBase = null 表示按目录路径
        // 查找（lib/ 与 v1 包），数组表示 v2 包的命名空间根段（包根即命名空间根）。
        $roots = [];
        if ($libRootOk) {
            $roots[] = [$libRoot, null, null, null];
        }
        foreach ($pkgRoots as $pr) {
            $pm = null;
            $pe = null;
            Manifest::load($pr . '/tphp.json', $pm, $pe);
            $nsBase = null;
            if ($pm !== null && preg_match(Manifest::NAME_V2_RE, $pm->name) === 1) {
                $nsBase = explode('\\', str_replace('/', '\\', $pm->name));
            }
            $roots[] = [$pr, $pr, $pm, $nsBase];
        }
        while ($queue !== []) {
            $fq = array_shift($queue);
            // 从短到长尝试 ns 前缀（use Mylib\hello → lib/Mylib；use Mylib\Sub\f → + lib/Mylib/Sub）
            $prefix = [];
            foreach (explode('\\', $fq) as $seg) {
                $prefix[] = $seg;
                foreach ($roots as [$baseRoot, $pkgBase, $pkgManifest, $nsBase]) {
                    if ($nsBase === null) {
                        $relSegs = $prefix;
                        $nsPath = implode('/', $prefix);
                    } else {
                        $baseCount = count($nsBase);
                        if (count($prefix) < $baseCount || array_slice($prefix, 0, $baseCount) !== $nsBase) {
                            continue;
                        }
                        $relSegs = array_slice($prefix, $baseCount);
                        $nsPath = ($pkgManifest !== null ? $pkgManifest->name : '')
                            . ($relSegs === [] ? '' : '/' . implode('/', $relSegs));
                    }
                    $relPath = $nsBase === null ? implode('/', $prefix) : implode('/', $relSegs);
                    $dir = $relPath === '' ? $baseRoot : $baseRoot . '/' . $relPath;
                    $rootFile = $relPath === '' ? '' : $baseRoot . '/' . $relPath . '.tp';
                    // 目录命中 = 存在且有顶层 .tp：只有子目录的目录不是提供者
                    //（如 extra 包的 Acme/ 只容纳子段），继续查下一根（RFC §11.2）；
                    // 全被 ignore 的目录同样不算提供者
                    $dirTp = is_dir($dir) ? $this->tpFilesIn($dir, $pkgManifest, $relPath) : [];
                    // v2 app 包根命名空间：顶层无 namespace 的 .tp 是全局入口，不随包命名空间载入
                    if ($dirTp !== [] && $nsBase !== null && $relPath === ''
                        && $pkgManifest !== null && ($pkgManifest->type ?? 'lib') === 'app') {
                        $dirTp = array_values(array_filter(
                            $dirTp,
                            static function (string $p): bool {
                                $src = @file_get_contents($p);
                                return $src !== false && Installer::declaredNamespace($src) !== null;
                            },
                        ));
                    }
                    $dirHit = $dirTp !== [];
                    $fileHit = $rootFile !== '' && is_file($rootFile)
                        && !($pkgManifest !== null && $pkgManifest->ignoredFromBuild($relPath . '.tp'));
                    if (!$dirHit && !$fileHit) {
                        continue;
                    }
                    $this->loadedLibNs[$nsPath] = true;
                    $loadedKey = $baseRoot . '|' . $nsPath;
                    if ($dirHit && !isset($loaded[$loadedKey])) {
                        $loaded[$loadedKey] = true;
                        // C 源/头不再隐式收集：由库 .tp 用 #flag "path.c" / #include 显式声明
                        // （相对路径按声明文件所在目录解析，安装根动态也无需静态写绝对路径）
                        foreach ($dirTp as $libPath) {
                            if (!$loadTp($libPath, $pkgBase)) {
                                return [$libFiles, $pkgFiles];
                            }
                        }
                    }
                    // 根级单文件库（lib/<ns>.tp，无 namespace 的声明面，如 lib/Json.tp；
                    // v2 包内 <Sub>.tp 同样命中，ns 映射由包根校验）
                    if ($fileHit && !$loadTp($rootFile, $pkgBase)) {
                        return [$libFiles, $pkgFiles];
                    }
                    // 该前缀在此根命中即完成（包根激活记入 -I 列表）
                    if ($pkgBase !== null) {
                        $this->loadedPkgRoots[$pkgBase] = true;
                    }
                    break;
                }
            }
        }
        return [$libFiles, $pkgFiles];
    }

    /**
     * 目录内顶层 .tp 文件列表（按包清单 ignore 过滤，RFC §4：被忽略内容不带入编译输入）。
     * $relPrefix = 该目录相对包根的路径（用于匹配清单黑名单）。
     * @return list<string>
     */
    private function tpFilesIn(string $dir, ?Manifest $manifest, string $relPrefix): array
    {
        $out = [];
        foreach (glob($dir . '/*.tp') ?: [] as $p) {
            $p = str_replace('\\', '/', $p);
            $rel = $relPrefix === '' ? basename($p) : $relPrefix . '/' . basename($p);
            if ($manifest !== null && $manifest->ignoredFromBuild($rel)) {
                continue;
            }
            $out[] = $p;
        }
        return $out;
    }

    /**
     * namespace 目录映射校验（规范 10 章，目录映射是强制的）：
     * 子目录文件必须声明与路径一致的 namespace（Lib/Calc.tp → namespace Lib;），
     * 根目录文件不声明 namespace；缺失或不一致均为编译错误。
     * 根 = 全部输入文件的公共目录（单文件编译即其所在目录，根内文件相对路径为 basename）。
     * 给定 $root（安装库/包根校验）时以该目录为基准逐文件校验，不算公共根；
     * $nsPrefix 非空时（v2 包）期望 namespace = $nsPrefix + 相对目录段。
     */
    private function validateNamespaceMapping(array $files, ?string $root = null, string $nsPrefix = ''): bool
    {
        if ($files === []) {
            return true;
        }
        if ($root === null && count($files) <= 1) {
            return true; // 单文件编译不做映射校验（无目录结构语义）
        }
        // packages.md：scripts/、tests/、ignore 命中的文件不参与布局校验（允许测试脚本
        // 为无 namespace 的全局 main 入口）。rel 经 realpath 归一后相对基准目录计算，
        // 兼容显式输入带 ./ 相对路径或绝对路径两种形态。
        $baseForRel = $root !== null ? $root : $this->commonRootDir($files);
        $absBase = rtrim(str_replace('\\', '/', (string)(realpath($baseForRel) ?: $baseForRel)), '/');
        $ignoreList = [];
        $probeDir = $absBase;
        for ($i = 0; $i < 64; $i++) {
            if ($probeDir !== '' && is_file($probeDir . '/tphp.json')) {
                $pmIg = null;
                $peIg = null;
                if (Manifest::load($probeDir . '/tphp.json', $pmIg, $peIg) && $pmIg !== null) {
                    $ignoreList = $pmIg->ignore;
                }
                break;
            }
            $parent = str_replace('\\', '/', dirname($probeDir));
            if ($parent === $probeDir || $probeDir === '') {
                break;
            }
            $probeDir = rtrim($parent, '/');
        }
        $isIgnored = static function (string $filePath) use ($absBase, $ignoreList): bool {
            $absFile = str_replace('\\', '/', (string)(realpath($filePath) ?: $filePath));
            $rel = str_starts_with($absFile, $absBase . '/') ? substr($absFile, strlen($absBase) + 1) : $filePath;
            return Manifest::matchBuildIgnore($rel, $ignoreList);
        };

        if ($root !== null) {
            // 安装库：每个文件相对 lib/ 的目录段即期望 namespace；
            // v2 包：包根即命名空间根（期望 = 包名 + 相对目录段）
            $base = rtrim(str_replace('\\', '/', $root), '/');
            $rootLen = strlen($base) + 1;
            foreach ($files as $file) {
                if ($isIgnored($file->path)) {
                    continue;
                }
                $p = str_replace('\\', '/', $file->path);
                if (!str_starts_with($p, $base . '/')) {
                    continue;
                }
                $segs = explode('/', substr($p, $rootLen));
                // scripts/ 与 .tphp-build/ 非命名空间目录：脚本（RFC §13.2）与构建
                // 产物目录不参与映射校验（脚本为全局命名空间入口）
                if ($segs[0] === 'scripts' || $segs[0] === '.tphp-build') {
                    continue;
                }
                array_pop($segs); // 去文件名 → 目录段
                $dirNs = implode('\\', $segs);
                $expected = trim($nsPrefix . '\\' . $dirNs, '\\');
                if ($file->namespace !== $expected) {
                    $msg = "namespace mapping mismatch: {$file->path} directory requires namespace "
                        . ($expected === '' ? '(root, none)' : $expected)
                        . ', but declares' . ($file->namespace === '' ? ' (missing)' : " {$file->namespace}");
                    fwrite(STDERR, "TinyPHP: {$msg}\n");
                    return false;
                }
            }
            return true;
        }
        if (count($files) <= 1) {
            return true; // 单文件编译不做映射校验（无目录结构语义）
        }
        $paths = array_map(
            static fn ($f) => str_replace('\\', '/', $f->path),
            $files,
        );
        // 最长公共目录前缀（按 / 分段比较，与 commonRootDir 共用实现）
        $rootSegs = self::commonDirSegs($paths);
        $rootLen = count($rootSegs);
        foreach ($files as $file) {
            if ($isIgnored($file->path)) {
                continue;
            }
            $rel = explode('/', str_replace('\\', '/', $file->path));
            $rel = array_slice($rel, $rootLen, -1); // 去根前缀与文件名 → 目录段
            // scripts/ 与 .tphp-build/ 非命名空间目录（RFC §13.2）：钩子脚本为全局
            // 命名空间入口，构建产物目录不参与映射
            if (($rel[0] ?? '') === 'scripts' || ($rel[0] ?? '') === '.tphp-build') {
                continue;
            }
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
        // POSIX 下相对路径须 ./ 前缀——sh 不在 PATH 中搜当前目录
        //（Windows CreateProcess 搜索当前目录，无需处理）
        if (PHP_OS_FAMILY !== 'Windows' && $exe !== '' && $exe[0] !== '/'
            && !str_starts_with($exe, './')) {
            $exe = './' . $exe;
        }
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
