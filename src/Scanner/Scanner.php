<?php

declare(strict_types=1);

namespace Tphp\Scanner;

use Tphp\Errors\Errors;
use Tphp\Token\Pos;
use Tphp\Token\Token;
use Tphp\Token\TokenKind;

/**
 * 词法分析：字符流 → Token 流。
 *
 * 文件是纯声明流，没有任何 PHP 标签（源码中出现开标签会自然走到 `<` `?` 解析报错）；
 * 注释仅 `//`、`/* *\/`、`/** *\/` 三种，`##` 是管道占位符 token。
 * 字符串 Token 保存引号之间的原始字节，转义与插值交给 Parser 处理。
 */
final class Scanner
{
    private string $src;
    private int $n;
    private int $i = 0;
    private int $line = 1;
    private int $col = 1;
    private int $tokStart = 0;

    /** @var list<Token> */
    private array $tokens = [];

    public function __construct(
        private readonly string $file,
        string $src,
        private readonly Errors $errors,
    ) {
        // 去掉 UTF-8 BOM
        if (str_starts_with($src, "\xEF\xBB\xBF")) {
            $src = substr($src, 3);
        }
        $this->src = $src;
        $this->n = strlen($src);
    }

    /** @return list<Token> */
    public function scan(): array
    {
        while (!$this->eof()) {
            $this->skipTrivia();
            if ($this->eof()) {
                break;
            }
            $this->tokStart = $this->i;
            $this->scanToken();
        }

        $this->tokens[] = new Token(TokenKind::Eof, '', $this->here());
        return $this->tokens;
    }

    // ------------------------------------------------------------------ 基础

    private function eof(): bool
    {
        return $this->i >= $this->n;
    }

    private function peek(int $offset = 0): string
    {
        $j = $this->i + $offset;
        return $j < $this->n ? $this->src[$j] : '';
    }

    private function here(): Pos
    {
        return new Pos($this->file, $this->line, $this->col);
    }

    private function step(): string
    {
        $c = $this->src[$this->i++];
        if ($c === "\n") {
            $this->line++;
            $this->col = 1;
        } else {
            $this->col++;
        }
        return $c;
    }

    private function error(string $msg): void
    {
        $this->errors->add($msg, $this->here());
    }

    /**
     * heredoc（规范 06 章「EOF(heredoc) 使用」）：<<<LABEL / <<<"LABEL" / <<<'LABEL'。
     * 开始标识后接标识符（可带单/双引号）；不带引号或带双引号 = 双引号语义
     * （解释插值与转义），带单引号 = 原文（不解释变量与转义，rule 4）。
     * 结束标识必须顶格独自占一行（rule 3），后接分号（rule 1；缺失分号由
     * Parser 的语句层分号要求报错）。体内单双引号免转义（rule 5）。
     * Token：单引号标识 → RawStrLit（Parser 不做转义处理）；其余 → DStrLit
     * （体原始字节，插值与转义由 Parser 走双引号字面量同路径）。
     */
    private function scanHeredoc(Pos $start): void
    {
        $label = '';
        $raw = false;
        if ($this->peek() === "'" || $this->peek() === '"') {
            $quote = $this->step();
            $raw = $quote === "'";
            while (!$this->eof() && (ctype_alnum($this->peek()) || $this->peek() === '_')) {
                $label .= $this->step();
            }
            if (!$this->eof() && $this->peek() === $quote) {
                $this->step(); // 闭引号
            } else {
                $this->error('unterminated heredoc label (missing closing quote)');
            }
        } else {
            while (!$this->eof() && (ctype_alnum($this->peek()) || $this->peek() === '_')) {
                $label .= $this->step();
            }
        }
        if ($label === '') {
            // 标签无法识别：报错后以空串恢复，交由语句层继续（无法定位结束行，不再跳体）
            $this->error('heredoc requires an identifier label after <<< (spec 06)');
            $this->takeToLineEnd();
            if (!$this->eof()) {
                $this->step();
            }
            $this->tokens[] = new Token(TokenKind::StrLit, '', $start);
            return;
        }
        // 开标签行剩余内容跳到行尾（容忍尾随注释；规范示例为标签后直接换行）
        while (!$this->eof() && $this->peek() !== "\n") {
            $this->step();
        }
        if (!$this->eof()) {
            $this->step();
        }
        // 体：逐行累积，直到顶格 `label` / `label;` 结束行（rule 3：前后不衔接任何字符）
        $body = '';
        $closed = false;
        $closeSemi = false;
        while (!$this->eof()) {
            $lineStart = $this->i;
            while (!$this->eof() && $this->peek() !== "\n") {
                $this->step();
            }
            $line = rtrim(substr($this->src, $lineStart, $this->i - $lineStart), "\r");
            $atEol = !$this->eof();
            if ($atEol) {
                $this->step();
            }
            if ($line === $label || $line === $label . ';') {
                $closed = true;
                $closeSemi = $line !== $label;
                break;
            }
            $body .= ($body === '' ? '' : "\n") . $line;
            if (!$atEol) {
                break; // 文件在体中途结束
            }
        }
        if (!$closed) {
            $this->error("unterminated heredoc body (missing {$label}; terminator line)");
        }
        // 先体 token、后结束行分号（分号属于语句层，必须跟在字符串表达式之后）
        $this->tokens[] = new Token($raw ? TokenKind::RawStrLit : TokenKind::DStrLit, $body, $start);
        if ($closeSemi) {
            $this->tokens[] = new Token(TokenKind::Semicolon, ';', $this->here());
        }
    }

    /**
     * 反引号字符字面量（规范 09 章 match 范围模式）：`x` → 单字符。
     * lit 保存字符本体（转义已解析）；Parser 转为 CharLit（int 字符码）。
     */
    private function scanBacktickChar(Pos $start): void
    {
        // 开反引号已由 scanOperator 的 step() 消费，这里从字符本体开始
        if ($this->eof() || $this->peek() === "\n") {
            $this->error('unterminated character literal (expected `x`)');
            return;
        }
        $ch = $this->step();
        if ($ch === '\\') {
            if ($this->eof()) {
                $this->error('unterminated character literal (expected `x`)');
                return;
            }
            $esc = $this->step();
            $ch = match ($esc) {
                'n' => "\n",
                't' => "\t",
                'r' => "\r",
                '0' => "\0",
                '\\' => '\\',
                '`' => '`',
                default => null,
            };
            if ($ch === null) {
                $this->error("unsupported escape '\\{$esc}' in character literal");
                return;
            }
        }
        if ($this->eof() || $this->peek() !== '`') {
            $this->error('character literal must be a single character (expected `x`)');
            return;
        }
        $this->step(); // 闭反引号
        $this->tokens[] = new Token(TokenKind::BacktickChar, $ch, $start);
    }

    private function skipTrivia(): void
    {
        while (!$this->eof()) {
            $c = $this->peek();
            if ($c === ' ' || $c === "\t" || $c === "\r" || $c === "\n") {
                $this->step();
                continue;
            }
            if ($c === '/' && $this->peek(1) === '/') {
                while (!$this->eof() && $this->peek() !== "\n") {
                    $this->step();
                }
                continue;
            }
            if ($c === '/' && $this->peek(1) === '*') {
                $start = $this->here();
                $this->step();
                $this->step();
                while (!$this->eof() && !($this->peek() === '*' && $this->peek(1) === '/')) {
                    $this->step();
                }
                if ($this->eof()) {
                    $this->errors->add('unterminated block comment', $start);
                    return;
                }
                $this->step();
                $this->step();
                continue;
            }
            break;
        }
    }

    // ------------------------------------------------------------------ Token

    private function scanToken(): void
    {
        $start = $this->here();
        $c = $this->peek();

        if (ctype_digit($c)) {
            $this->scanNumber($start);
            return;
        }
        if ($c === '$') {
            $this->scanVar($start);
            return;
        }
        if ($c === '_' || ctype_alpha($c)) {
            $this->scanIdent($start);
            return;
        }
        if ($c === "'" || $c === '"') {
            $this->scanString($start, $c);
            return;
        }
        $this->scanOperator($start);
    }

    private function scanNumber(Pos $start): void
    {
        $isFloat = false;

        if ($this->peek() === '0' && ($this->peek(1) === 'x' || $this->peek(1) === 'X')) {
            $this->step();
            $this->step();
            if (!$this->takeDigits(fn ($c) => ctype_xdigit($c))) {
                $this->error('invalid hex literal');
            }
        } elseif ($this->peek() === '0' && ($this->peek(1) === 'b' || $this->peek(1) === 'B')) {
            $this->step();
            $this->step();
            if (!$this->takeDigits(fn ($c) => $c === '0' || $c === '1')) {
                $this->error('invalid binary literal');
            }
        } elseif ($this->peek() === '0' && ($this->peek(1) === 'o' || $this->peek(1) === 'O')) {
            $this->step();
            $this->step();
            if (!$this->takeDigits(fn ($c) => $c >= '0' && $c <= '7')) {
                $this->error('invalid octal literal');
            }
        } else {
            $this->takeDigits(fn ($c) => ctype_digit($c));
            if ($this->peek() === '.' && ctype_digit($this->peek(1))) {
                $isFloat = true;
                $this->step();
                $this->takeDigits(fn ($c) => ctype_digit($c));
            }
            if ($this->peek() === 'e' || $this->peek() === 'E') {
                $nxt = $this->peek(1);
                if (ctype_digit($nxt) || (($nxt === '+' || $nxt === '-') && ctype_digit($this->peek(2)))) {
                    $isFloat = true;
                    $this->step();
                    if ($this->peek() === '+' || $this->peek() === '-') {
                        $this->step();
                    }
                    $this->takeDigits(fn ($c) => ctype_digit($c));
                }
            }
        }

        // 123abc 之类的残缺数字
        if (ctype_alpha($this->peek()) || $this->peek() === '_') {
            $this->error('letter cannot directly follow a numeric literal');
        }

        // 数字分隔符 `_`（规范 05 章）：剥离后再交给 Parser 解析字面量值
        $lit = str_replace('_', '', substr($this->src, $this->tokStart, $this->i - $this->tokStart));
        $this->tokens[] = new Token($isFloat ? TokenKind::FloatLit : TokenKind::IntLit, $lit, $start);
    }

    /**
     * 数字扫描（支持 `_` 分隔符，规范 05 章 `1_000`）：
     * `_` 必须夹在两个合法数字字符之间（`1_000` / `0xFF_FF`），位置非法报错并吞掉恢复。
     * @param callable(string):bool $pred
     */
    private function takeDigits(callable $pred): bool
    {
        $any = false;
        while (!$this->eof()) {
            $c = $this->peek();
            if ($c === '_') {
                $prevOk = $this->i > $this->tokStart && $pred($this->src[$this->i - 1]);
                $nextOk = !$this->eof() && $pred($this->peek(1));
                if (!$prevOk || !$nextOk) {
                    $this->error('digit separator _ must sit between two digits');
                }
                $this->step(); // 吃掉 _（无论合法与否，避免死循环）
                continue;
            }
            if (!$pred($c)) {
                break;
            }
            $this->step();
            $any = true;
        }
        return $any;
    }

    private function scanVar(Pos $start): void
    {
        $this->step(); // $
        if (!ctype_alpha($this->peek()) && $this->peek() !== '_') {
            $this->error('$ must be followed by an identifier');
            return;
        }
        $this->takeWhile(fn ($c) => ctype_alnum($c) || $c === '_');
        // $this 是关键字
        if (substr($this->src, $this->tokStart + 1, $this->i - $this->tokStart - 1) === 'this') {
            $this->tokens[] = new Token(TokenKind::KwThis, '$this', $start);
            return;
        }
        $this->emit(TokenKind::Var, $start);
    }

    private function scanIdent(Pos $start): void
    {
        $this->takeWhile(fn ($c) => ctype_alnum($c) || $c === '_');
        $begin = $this->tokStart;
        $word = substr($this->src, $begin, $this->i - $begin);
        $kind = $this->keyword($word) ?? TokenKind::Ident;
        $this->emit($kind, $start);
    }

    /** 吃掉 `#[...]` 注解（到配对的 ]，字符串内跳过）；lit = 全文。入口已消费 '#'，i 指向 '['。 */
    private function scanDirAttr(Pos $start): void
    {
        $this->step(); // [
        $depth = 1;
        while (!$this->eof()) {
            $c = $this->peek();
            if ($c === '"' || $c === "'") {
                $quote = $c;
                $this->step();
                while (!$this->eof() && $this->peek() !== $quote && $this->peek() !== "\n") {
                    if ($this->peek() === '\\') {
                        $this->step();
                    }
                    if (!$this->eof()) {
                        $this->step();
                    }
                }
                if (!$this->eof()) {
                    $this->step(); // 闭引号
                }
                continue;
            }
            if ($c === '[') {
                $depth++;
            } elseif ($c === ']') {
                $depth--;
                $this->step();
                if ($depth === 0) {
                    $this->emit(TokenKind::DirAttr, $start);
                    return;
                }
                continue;
            }
            if ($c === "\n") {
                break;
            }
            $this->step();
        }
        $this->error('unterminated #[...] annotation');
        $this->emit(TokenKind::DirAttr, $start);
    }

    /** 吃掉指令行的剩余部分（到行尾，不含换行）。 */
    private function takeToLineEnd(): void
    {
        while (!$this->eof()) {
            $c = $this->peek();
            if ($c === "\n" || $c === "\r") {
                break;
            }
            $this->step();
        }
    }

    private function scanString(Pos $start, string $quote): void
    {
        $this->step(); // 开引号
        $begin = $this->i;
        while (true) {
            if ($this->eof() || $this->peek() === "\n") {
                $this->error('unterminated string literal');
                break;
            }
            $c = $this->peek();
            if ($c === '\\') {
                $this->step();
                if (!$this->eof()) {
                    $this->step();
                }
                continue;
            }
            if ($c === $quote) {
                break;
            }
            $this->step();
        }
        $raw = substr($this->src, $begin, $this->i - $begin);
        if (!$this->eof() && $this->peek() === $quote) {
            $this->step(); // 闭引号
        }
        $this->tokens[] = new Token(
            $quote === "'" ? TokenKind::StrLit : TokenKind::DStrLit,
            $raw,
            $start,
        );
    }

    private function scanOperator(Pos $start): void
    {
        $c = $this->step();
        $c2 = $this->peek();
        $c3 = $this->peek(1);

        // 明确拒绝的 PHP 运算符
        if ($c === '=' && $c2 === '=' && $c3 === '=') {
            $this->error('=== is not supported (types are fixed in this language, == is identity)');
            return;
        }
        if ($c === '!' && $c2 === '=' && $c3 === '=') {
            $this->error('!== is not supported (types are fixed in this language, != is identity)');
            return;
        }
        if ($c === '<' && $c2 === '=' && $c3 === '>') {
            $this->error('<=> spaceship operator is not supported');
            return;
        }
        if ($c === '?' && $c2 === '?') {
            $this->error('?? operator is not supported (see spec 14 for null semantics: null-check narrowing / or fallback)');
            return;
        }
        if ($c === '?' && $c2 === '-' && $c3 === '>') {
            $this->step(); // -
            $this->step(); // >
            $this->emit(TokenKind::QuestionArrow, $start); // ?-> 可空链（规范 14 章）
            return;
        }
        if ($c === '.' && $c2 === '.' && $c3 === '.') {
            $this->step(); // 第二个点
            $this->step(); // 第三个点
            $this->emit(TokenKind::Ellipsis, $start);
            return;
        }
        if ($c === '.' && $c2 === '.') {
            $this->step(); // 第二个点
            $this->emit(TokenKind::DotDot, $start); // .. 闭区间（规范 16 章）
            return;
        }
        if ($c === '<' && $c2 === '<' && $c3 === '<') {
            $this->step(); // 第二个 <
            $this->step(); // 第三个 <
            $this->scanHeredoc($start); // heredoc（规范 06 章「EOF(heredoc) 使用」）
            return;
        }
        if ($c === '#') {
            // `##` = 管道占位符；`#[...]` 注解；`#include/#flag/#if/#elseif/#else/#pkgconfig`
            // 整行指令（规范 18 章）；其余 `#` 一律报错（不是注释）
            if ($c2 === '#') {
                $this->step();
                $this->emit(TokenKind::HashHash, $start);
                return;
            }
            if ($c2 === '[') {
                $this->scanDirAttr($start);
                return;
            }
            if (ctype_alpha($c2) || $c2 === '_') {
                // 入口已消费 '#'，i 指向指令词首字符——直接读词，不要再 step
                $begin = $this->i;
                $this->takeWhile(fn ($ch) => ctype_alnum($ch) || $ch === '_');
                $word = substr($this->src, $begin, $this->i - $begin);
                if (in_array($word, ['include', 'flag', 'if', 'elseif', 'else', 'pkgconfig'], true)) {
                    $this->takeToLineEnd();
                    $this->emit(TokenKind::DirLine, $start);
                    return;
                }
                $this->error("unknown directive '#{$word}'");
                return;
            }
            $this->error("unknown character '#'");
            return;
        }
        if ($c === '`') {
            $this->scanBacktickChar($start);
            return;
        }
        if ($c === '@') {
            $this->error("unexpected character '{$c}'");
            return;
        }

        $kind = match ($c . $c2) {
            '**=' => TokenKind::PowEq,
            '<<=' => TokenKind::ShlEq,
            '>>=' => TokenKind::ShrEq,
            '**' => TokenKind::Pow,
            '==' => TokenKind::EqEq,
            '!=' => TokenKind::NotEq,
            '<=' => TokenKind::LtEq,
            '>=' => TokenKind::GtEq,
            '&&' => TokenKind::AndAnd,
            '||' => TokenKind::OrOr,
            '<<' => TokenKind::Shl,
            '>>' => TokenKind::Shr,
            '++' => TokenKind::Inc,
            '--' => TokenKind::Dec,
            '+=' => TokenKind::PlusEq,
            '-=' => TokenKind::MinusEq,
            '*=' => TokenKind::StarEq,
            '/=' => TokenKind::SlashEq,
            '%=' => TokenKind::PercentEq,
            '.=' => TokenKind::DotEq,
            '&=' => TokenKind::AmpEq,
            '|=' => TokenKind::PipeEq,
            '|>' => TokenKind::PipeRight,
            '^=' => TokenKind::CaretEq,
            '->' => TokenKind::Arrow,
            '=>' => TokenKind::FatArrow,
            '::' => TokenKind::DoubleColon,
            default => null,
        };
        if ($kind !== null) {
            $this->step(); // 吃掉第二个字符
            $this->emit($kind, $start);
            return;
        }

        $kind = match ($c) {
            '+' => TokenKind::Plus,
            '-' => TokenKind::Minus,
            '*' => TokenKind::Star,
            '/' => TokenKind::Slash,
            '%' => TokenKind::Percent,
            '.' => TokenKind::Dot,
            '=' => TokenKind::Eq,
            '<' => TokenKind::Lt,
            '>' => TokenKind::Gt,
            '!' => TokenKind::Not,
            '&' => TokenKind::Amp,
            '|' => TokenKind::Pipe,
            '^' => TokenKind::Caret,
            '~' => TokenKind::Tilde,
            '?' => TokenKind::Question,
            ':' => TokenKind::Colon,
            ',' => TokenKind::Comma,
            ';' => TokenKind::Semicolon,
            '\\' => TokenKind::Backslash,
            '(' => TokenKind::Lparen,
            ')' => TokenKind::Rparen,
            '[' => TokenKind::Lbracket,
            ']' => TokenKind::Rbracket,
            '{' => TokenKind::Lbrace,
            '}' => TokenKind::Rbrace,
            default => null,
        };
        if ($kind !== null) {
            $this->emit($kind, $start);
            return;
        }

        $this->error("unexpected character '{$c}'");
    }

    // ------------------------------------------------------------------ 辅助

    /** @param callable(string):bool $pred */
    private function takeWhile(callable $pred): bool
    {
        $any = false;
        while (!$this->eof() && $pred($this->peek())) {
            $this->step();
            $any = true;
        }
        return $any;
    }

    private function keyword(string $word): ?TokenKind
    {
        return match ($word) {
            'if' => TokenKind::KwIf,
            'elseif' => TokenKind::KwElseIf,
            'else' => TokenKind::KwElse,
            'for' => TokenKind::KwFor,
            'as' => TokenKind::KwAs,
            'case' => TokenKind::KwCase,
            'default' => TokenKind::KwDefault,
            'break' => TokenKind::KwBreak,
            'continue' => TokenKind::KwContinue,
            'return' => TokenKind::KwReturn,
            'match' => TokenKind::KwMatch,
            'goto' => TokenKind::KwGoto,
            'in' => TokenKind::KwIn,
            'or' => TokenKind::KwOr,
            'voidptr' => TokenKind::KwVoidptr,
            'cfun' => TokenKind::KwCfun,
            'extern' => TokenKind::KwExtern,
            'function' => TokenKind::KwFunction,
            'fn' => TokenKind::KwFn,
            'class' => TokenKind::KwClass,
            'const' => TokenKind::KwConst,
            'extends' => TokenKind::KwExtends,
            'interface' => TokenKind::KwInterface,
            'enum' => TokenKind::KwEnum,
            'case' => TokenKind::KwCase,
            'implements' => TokenKind::KwImplements,
            'struct' => TokenKind::KwStruct,
            'namespace' => TokenKind::KwNamespace,
            'use' => TokenKind::KwUse,
            'new' => TokenKind::KwNew,
            'this' => TokenKind::KwThis,
            'self' => TokenKind::KwSelf,
            'parent' => TokenKind::KwParent,
            'public' => TokenKind::KwPublic,
            'private' => TokenKind::KwPrivate,
            'protected' => TokenKind::KwProtected,
            'static' => TokenKind::KwStatic,
            'true' => TokenKind::KwTrue,
            'false' => TokenKind::KwFalse,
            'null' => TokenKind::KwNull,
            'var' => TokenKind::KwVar,
            'int' => TokenKind::KwInt,
            'float' => TokenKind::KwFloat,
            'i8' => TokenKind::KwI8,
            'i16' => TokenKind::KwI16,
            'i32' => TokenKind::KwI32,
            'i64' => TokenKind::KwI64,
            'u8' => TokenKind::KwU8,
            'u16' => TokenKind::KwU16,
            'u32' => TokenKind::KwU32,
            'u64' => TokenKind::KwU64,
            'f32' => TokenKind::KwF32,
            'f64' => TokenKind::KwF64,
            'bool' => TokenKind::KwBool,
            'string' => TokenKind::KwString,
            'instanceof' => TokenKind::KwInstanceof,
            'void' => TokenKind::KwVoid,
            default => null,
        };
    }

    private function emit(TokenKind $kind, Pos $start): void
    {
        $lit = substr($this->src, $this->tokStart, $this->i - $this->tokStart);
        $this->tokens[] = new Token($kind, $lit, $start);
    }
}
