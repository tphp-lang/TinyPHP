<?php

declare(strict_types=1);

namespace Tphp\Gen;

use Tphp\Ast\Expr;
use Tphp\Ast\expr\ClosureExpr;
use Tphp\Ast\expr\InvokeExpr;
use Tphp\Ast\expr\VarExpr;
use Tphp\Table\VarSymbol;
use Tphp\Type\Type;

/**
 * 闭包生成（doc/guide/closure.md）：
 *
 *   捕获环境 struct  → typedefs 节
 *   thunk / env dtor → closures 节（原型进 protos）
 *   创建点           → 语句表达式：tphp_env_alloc + 填充 + (Callable){fn, env}
 *   引用捕获         → 堆盒子：变量存储提升，内外读写都解引用
 *
 * 捕获上下文栈（capCtx）负责闭包体内的变量重映射：
 *   按值捕获名   → ((ENV*)__env)-><f>
 *   引用捕获名   → (*((T*)((ENV*)__env)-><f>_box))
 *   $this        → ((ENV*)__env)->self
 */
trait GenClosureTrait
{
    /** @var list<array{env: string, map: array<string, array{c: string}>, autoThis: bool}> */
    private array $capCtx = [];

    /** 当前闭包的 C 变量名（thunk 的 env 参数名；与用户名隔离用双下划线前缀）。 */
    private const ENV_PARAM = '__env';

    /**
     * 已完成的闭包节文本（thunk/env dtor/box dtor/具名函数适配器定义）。
     * 统一在 generate() 尾部冲入 closures 节——嵌套闭包若直接追加到当前缓冲，
     * 内层定义会落进外层 thunk 函数体内（C 不允许函数内定义 static 函数）。
     * @var list<string>
     */
    private array $pendingClosures = [];

    // ------------------------------------------------------------------ 变量重映射

    /** 生成收尾：把收集到的完整闭包节文本冲入 closures 节（Gen::generate 在 emitBodies 后调用）。 */
    private function flushClosures(): void
    {
        $this->sections['closures'] .= implode('', $this->pendingClosures);
        $this->pendingClosures = [];
    }

    /** 闭包捕获 / 盒子变量的 C 读取文本；null = 普通变量。 */
    private function capLookup(string $phpName): ?string
    {
        $e = $this->capLookupEntry($phpName);
        return $e['c'] ?? null;
    }

    /** 查捕获映射（栈顶→底）；返回值访问形态 c 与 box 指针形态 raw（byRef 用）。 */
    private function capLookupEntry(string $phpName): ?array
    {
        for ($i = count($this->capCtx) - 1; $i >= 0; $i--) {
            if (isset($this->capCtx[$i]['map'][$phpName])) {
                return $this->capCtx[$i]['map'][$phpName];
            }
        }
        return null;
    }

    /** 变量是否是引用盒子（外层函数内的重映射）。 */
    private static function isBoxedSym(?object $sym): bool
    {
        return $sym instanceof VarSymbol && $sym->boxed;
    }

    // ------------------------------------------------------------------ 创建点

    private function genClosureExpr(ClosureExpr $e, bool $cfunArg = false, ?int $cfunType = null): string
    {
        $id = $e->closureId ??= $this->closureSeq++;
        $envName = '_env_' . $id;
        $thunk = 'tphp_closure_' . $id;
        $dtor = '_env_dtor_' . $id;

        $retC = $this->cType($e->sig['ret']);
        $paramCs = [];
        foreach ($e->sig['params'] as $pt) {
            $paramCs[] = $this->cType($pt);
        }

        // 1) env struct → typedefs
        $fields = '';
        foreach ($e->resolvedCaptures as $i => $c) {
            $ct = $this->cType($c['type']);
            $fname = $c['name'] === 'this' ? 'self' : 'c' . $i;
            $fields .= '    ' . $ct . ($c['byRef'] ? '* ' : ' ') . $fname . ";\n";
        }
        $this->sections['typedefs'] .= "typedef struct {\n" . $fields . '} ' . $envName . ";\n\n";

        // 2) dtor（堆类型按值捕获才需要）→ closures 节；原型 → protos
        $heapCaps = array_filter($e->resolvedCaptures, fn (array $c) => !$c['byRef'] && $this->isHeapType($c['type']));
        $dtorName = $heapCaps === [] ? 'NULL' : $dtor;
        if ($heapCaps !== []) {
            $body = '    ' . $envName . '* e = (' . $envName . '*)p;' . "\n";
            foreach ($heapCaps as $i => $c) {
                $fname = $c['name'] === 'this' ? 'self' : 'c' . $i;
                $body .= '    ' . $this->rcUnrefText('e->' . $fname, $c['type']) . ";\n";
            }
            $this->sections['protos'] .= 'static void ' . $dtor . '(void *p);' . "\n";
            $this->pendingClosures[] = "static void " . $dtor . "(void *p)\n{\n" . $body . "}\n\n";
        }

        // 3) thunk 原型 → protos；定义在遍历到闭包体时写入 closures 节
        // 约定：环境指针是最后一个参数（与 invoke 的函数指针强转类型一致）
        $plist = '';
        $argNames = '';
        foreach ($e->sig['params'] as $i => $pt) {
            $argNames .= ($i > 0 ? ', ' : '') . Names::localVar($e->params[$i]->name);
            $plist .= ($i > 0 ? ', ' : '') . $this->cType($pt) . ' ' . Names::localVar($e->params[$i]->name);
        }
        $argPlist = $plist; // 无 env 的参数列表（cfun 零 env 转发 thunk 用）
        $plist .= ($plist !== '' ? ', ' : '') . $envName . '* ' . self::ENV_PARAM;
        $this->sections['protos'] .= 'static ' . $retC . ' ' . $thunk . '(' . $plist . ");\n";

        // 4) thunk 定义（嵌套在外层函数生成中：全部生成状态先存后还）
        $savedCtx = $this->capCtx;
        $savedScopes = $this->rcScopes;
        $savedReleases = $this->rcStmtReleases;
        $savedDepthGuard = $this->curDepthGuard;
        $savedIndent = $this->indent;
        $savedRet = $this->curRet;
        $savedClass = $this->curClassSym;
        $savedIsStatic = $this->curIsStatic;
        $savedCur = $this->cur;
        $savedFile = $this->curFile;
        $map = [];
        foreach ($e->resolvedCaptures as $i => $c) {
            $fname = $c['name'] === 'this' ? 'self' : 'c' . $i;
            $raw = '(' . self::ENV_PARAM . '->' . $fname . ')';
            $map[$c['name']] = [
                'c' => $c['byRef'] ? '(*(' . $this->cType($c['type']) . '*)' . $raw . ')' : $raw,
                'raw' => $raw, // box 指针形态（创建点 byRef 源用）
            ];
        }
        $this->capCtx[] = ['env' => $envName, 'map' => $map];

        // thunk 体写入独立缓冲：生成过程中嵌套的内层闭包（完整 thunk 定义）收进
        // pendingClosures，不落进本缓冲——本缓冲完成后也整体进 pendingClosures
        $savedClosures = $this->sections['closures'];
        $this->sections['closures'] = '';
        $this->sections['closures'] .= 'static ' . $retC . ' ' . $thunk . '(' . $plist . ")\n{\n";
        $this->cur = 'closures'; // thunk 体写入 closures 节（w() 按当前节落笔）
        $this->curFile = $e->pos->file ?? '';
        $this->indent = 1;
        $this->curRet = $e->sig['ret'];
        $this->curClassSym = null;
        $this->curIsStatic = false;
        $this->curFnMayPanic = false; // 闭包无 ! 返回声明：error() 视为硬 panic
        $this->sourceLine($e->pos);
        $this->curDepthGuard = true; // thunk 静态不可分析，恒插深度保护
        $this->rcScopes = []; // thunk 的 RC 栈独立（否则 rcCleanupReturn 会清理外层函数的变量）
        $this->rcScopeBegin('closure');
        $this->curLabelDepths = [];
        $this->collectLabels($e->body, 1); // 闭包体是独立函数：标签空间独立
        if ($this->curDepthGuard) {
            $this->w('tphp_depth_enter();');
        }
        foreach ($e->sig['params'] as $i => $pt) {
            $cName = Names::localVar($e->params[$i]->name);
            $this->rcDeclareLocal($cName, $pt);
            if ($this->isHeapType($pt)) {
                $this->rcRefStmt($cName, $pt);
            }
        }
        foreach ($e->resolvedCaptures as $c) {
            if ($c['name'] === 'this') {
                continue;
            }
            $this->rcDeclareLocal(Names::localVar($c['name']), $c['type'], true);
        }
        $this->genBodyStmts($e->body);
        $this->rcCleanupReturn();
        $this->emitFallbackReturn($e->sig['ret']);
        $this->sections['closures'] .= "}\n\n";
        $this->pendingClosures[] = $this->sections['closures'];
        $this->sections['closures'] = $savedClosures;
        $this->capCtx = $savedCtx;
        $this->rcScopes = $savedScopes;
        $this->rcStmtReleases = $savedReleases;
        $this->indent = $savedIndent;
        $this->curRet = $savedRet;
        $this->curClassSym = $savedClass;
        $this->curIsStatic = $savedIsStatic;
        $this->cur = $savedCur;
        $this->curFile = $savedFile;
        $this->curDepthGuard = $savedDepthGuard;

        if ($cfunArg) {
            if ($e->resolvedCaptures === [] || $cfunType === null) {
                // cfun 实参（规范 18 章 §3）：零捕获闭包 → 零 env 转发 thunk 直接取址。
                // Checker 已保证零捕获（thunk 体不读 __env，转发传 NULL）；不生成 env 创建表达式。
                $fwd = $thunk . '_cfun';
                $this->sections['protos'] .= 'static ' . $retC . ' ' . $fwd . '(' . $argPlist . ");\n";
                $this->pendingClosures[] = 'static ' . $retC . ' ' . $fwd . '(' . $argPlist . ")\n{\n    return "
                    . $thunk . '(' . ($argNames !== '' ? $argNames . ', ' : '') . "NULL);\n}\n\n";
                return '&' . $fwd;
            }
            // 捕获闭包 + cfun+ctx 自动配对（spec 18 章 §3 方向 A'）：ctx 转发 thunk——
            // C 回调末参 = ctx（调用点装箱的 Callable*），解出 fn/env 转调闭包 thunk。
            // 形参 = cfun 签名原样（末位 voidptr 即 ctx 位）；闭包两种形态：
            // 少末位（K=N-1，ctx 由语言接管）或全参（K=N，闭包自收 ctx）。
            // 创建点表达式生成一次缓存（ctx 实参位复用——env typedef/thunk 只发一次）。
            $e->boxedCtxExpr ??= $this->genClosureCreate($e);
            $fwd = $thunk . '_cfunctx';
            $cparams = $this->table->fnParamsOf($cfunType);
            $cn = count($cparams);
            $ck = count($e->sig['params']);
            $cdecls = '';
            for ($i = 0; $i < $cn; $i++) {
                $cdecls .= ($i > 0 ? ', ' : '') . $this->cType($cparams[$i]) . ' __ca' . $i;
            }
            $cargs = '';
            for ($i = 0; $i < $ck; $i++) {
                $cargs .= ($i > 0 ? ', ' : '') . '__ca' . $i;
            }
            $fwdBody = 'return ' . $thunk . '('
                . ($cargs !== '' ? $cargs . ', ' : '')
                . '((Callable *)__ca' . ($cn - 1) . ')->env);';
            $this->sections['protos'] .= 'static ' . $retC . ' ' . $fwd . '(' . $cdecls . ");\n";
            $this->pendingClosures[] = 'static ' . $retC . ' ' . $fwd . '(' . $cdecls . ")\n{\n    "
                . $fwdBody . "\n}\n\n";
            return '&' . $fwd;
        }

        // 5) 创建表达式
        return $this->genClosureCreate($e);
    }

    /**
     * 创建点表达式（在**父作用域**求值）：tphp_env_alloc + 捕获填充 + (Callable){fn, env}。
     * 可多次生成——cfun+ctx 自动配对的 fn/ctx 两实参各需一份（boxedCtxExpr 缓存
     * 首次结果复用，env typedef/thunk 只在主流程发一次，避免重复定义）。
     */
    private function genClosureCreate(ClosureExpr $e): string
    {
        $id = $e->closureId;
        $envName = '_env_' . $id;
        $thunk = 'tphp_closure_' . $id;
        $dtor = '_env_dtor_' . $id;
        $heapCaps = array_filter($e->resolvedCaptures, fn (array $c) => !$c['byRef'] && $this->isHeapType($c['type']));
        $dtorName = $heapCaps === [] ? 'NULL' : $dtor;
        // 捕获源先查捕获链（本闭包在外层 thunk 体内创建时，源是外层的捕获——
        // 裸局部名会 undeclared），未命中才用局部名。
        // 局部变量名用 _envc<id>：与外层 thunk 的 __env 参数同名会遮蔽，
        // 使链上返回的 (__env->cN) 误解析到本创建点刚声明的 env。
        $envVar = '_envc' . $id;
        $allocFn = $e->taskEnv ? 'tphp_env_alloc_task' : 'tphp_env_alloc';
        $init = '';
        foreach ($e->resolvedCaptures as $i => $c) {
            $fname = $c['name'] === 'this' ? 'self' : 'c' . $i;
            if ($c['name'] === 'this') {
                $src = $this->genThis(new \Tphp\Ast\expr\ThisExpr());
            } else {
                $hit = $this->capLookupEntry($c['name']);
                $src = $hit['c'] ?? Names::localVar($c['name']);
            }
            if ($c['byRef']) {
                // box 指针：链上命中取 raw（env 字段本身存 box 指针），否则局部 _box 后缀
                $hitB = $c['name'] === 'this' ? null : $this->capLookupEntry($c['name']);
                $box = $hitB['raw'] ?? (Names::localVar($c['name']) . '_box');
                $init .= '    ' . $envVar . '->' . $fname . ' = ' . $box . ";\n";
            } else {
                // 捕获源恒为借用（按名捕获）：堆类型需要自己的引用
                $init .= $this->isHeapType($c['type'])
                    ? '    ' . $envVar . '->' . $fname . ' = (' . $this->rcRefText($src, $c['type']) . ', ' . $src . ");\n"
                    : '    ' . $envVar . '->' . $fname . ' = ' . $src . ";\n";
            }
        }
        return '({ ' . $envName . '* ' . $envVar . ' = (' . $envName
            . '*)' . $allocFn . '(sizeof(' . $envName . '), ' . $dtorName . ");\n"
            . $init
            . '    (Callable){ .fn = (void*)' . $thunk . ', .env = ' . $envVar . " };\n})";
    }

    // ------------------------------------------------------------------ 调用点

    private function genInvoke(InvokeExpr $e): string
    {
        $sig = $e->sig;
        // spawn* 的 taskEnv 置标在 genCall（裸名 → CallExpr，FQ 名判定）；
        // $f(...) 变量调用到不了 spawn 自由函数，这里不做置标（曾按 callee 名
        // 误判 $spawn 变量 → 字面量 env 被标任务专属却无人回收，已移除）。
        $callee = $e->callee instanceof VarExpr
            ? $this->varReadText($e->callee)
            : $this->genExpr($e->callee);
        $args = $this->genArgs($e->args, $sig['params']);
        // cfun 单字 C 函数指针（规范 18 章）：裸指针直调，无 env
        if ($e->isCfn) {
            return $callee . '(' . $args . ')';
        }
        $retC = $this->cType($sig['ret']);
        $fptr = $retC . ' (*)(' . implode(', ', array_map(fn (int $t) => $this->cType($t), $sig['params']))
            . (count($sig['params']) > 0 ? ', ' : '') . 'void*)';
        if ($sig['ret'] === Type::I_VOID) {
            return '({ Callable __iv = ' . $callee . '; ((' . $fptr . ')__iv.fn)(' . $args . (count($sig['params']) > 0 ? ', ' : '') . '__iv.env); })';
        }
        return '({ Callable __iv = ' . $callee . '; ' . $retC . ' __cr = ((' . $fptr . ')__iv.fn)('
            . $args . (count($sig['params']) > 0 ? ', ' : '') . '__iv.env); __cr; })';
    }

    // ------------------------------------------------------------------ 盒子

    /**
     * cfun+ctx 自动配对的 ctx 实参（spec 18 §3 方向 A'）：带捕获闭包装箱
     * {fn,env} 进 tphp_env_alloc 块（与闭包环境同链、atexit 统一回收，不计
     * 泄漏门禁）——fwd_ctx 回调时从 ctx 解出转调；零捕获无环境可带 → NULL。
     */
    private function genCfunCtxArg(\Tphp\Ast\expr\ClosureExpr $cl): string
    {
        if ($cl->resolvedCaptures === []) {
            return '(void *)0';
        }
        // 创建点表达式由 fn 位（genClosureExpr cfunArg 分支）生成缓存；兜底现场生成
        $create = $cl->boxedCtxExpr ??= $this->genClosureCreate($cl);
        return '({ Callable __cv = ' . $create
            . '; Callable *__cb = (Callable *)tphp_env_alloc(sizeof(Callable), NULL);'
            . ' *__cb = __cv; __cb; })';
    }

    /** 函数入口：被引用捕获的参数落地为堆盒子（读写经解引用，所有权不归本作用域）。 */
    private function genBoxedParams(\Tphp\Table\FnSymbol $fn): void
    {
        foreach ($fn->params as $param) {
            if (!$param->boxed) {
                continue;
            }
            foreach ($this->genBoxDecl($param->name, $param->type) as $line) {
                $this->w($line);
            }
            $this->rcDeclareLocal(Names::localVar($param->name), $param->type, true);
        }
    }

    /**
     * 引用捕获变量的盒子声明行（LocalDecl / 参数入口用）。
     * @return list<string>
     */
    private function genBoxDecl(string $phpName, int $type): array
    {
        $lines = [];
        $box = Names::localVar($phpName) . '_box';
        $ct = $this->cType($type);
        $dtor = 'NULL';
        if ($this->isHeapType($type)) {
            $id = $this->closureSeq++;
            $dtor = '_box_dtor_' . $id;
            $unref = str_replace(
                '__X__',
                '*(' . $ct . '*)p',
                $this->rcUnrefText('__X__', $type),
            );
            $this->sections['protos'] .= 'static void ' . $dtor . '(void *p);' . "\n";
            $this->pendingClosures[] = "static void " . $dtor . "(void *p)\n{\n    " . $unref . ";\n}\n\n";
        }
        $lines[] = $ct . '* ' . $box . ' = (' . $ct . '*)tphp_env_alloc(sizeof(' . $ct . '), ' . $dtor . ');';
        return $lines;
    }
}
