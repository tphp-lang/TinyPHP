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
     * Heredoc / Nowdoc（<<<Label / <<<'Label'）。
     * 内容自下一行起，到 `Label;` 结束行结束——结束标识必须顶格独占一行
     * （从行首开始，前后不能衔接任何空白和字符），且标识后紧跟分号
     * （规范 06 章 EOF 规则 1/3）；
     * heredoc → DStrLit（支持插值），nowdoc → NowdocLit（原文，无转义处理）。
     */
    private function scanHeredoc(Pos $start): void
    {
        $label = '';
        while (!$this->eof() && (ctype_alpha($this->peek()) || $this->peek() === '_')) {
            $label .= $this->step();
        }
        $nowdoc = false;
        if ($this->peek() === "'") {
            $this->step();
            $label = '';
            while (!$this->eof() && (ctype_alpha($this->peek()) || $this->peek() === '_')) {
                $label .= $this->step();
            }
            if ($this->peek() !== "'") {
                $this->error("nowdoc missing closing quote: <<<'{$label}");
                return;
            }
            $this->step();
            $nowdoc = true;
        } elseif ($this->peek() === '"') {
            $this->step(); // <<"Label" 形式 = heredoc
        }
        if ($label === '') {
            $this->error('heredoc missing label: expected an identifier after <<<');
            return;
        }
        // 开标签行剩余内容必须为空白
        while (!$this->eof() && ($this->peek() === ' ' || $this->peek() === "\t" || $this->peek() === "\r")) {
            $this->step();
        }
        if (!$this->eof() && $this->peek() !== "\n") {
            $this->error('only whitespace allowed at end of heredoc opening label line');
            return;
        }
        if (!$this->eof()) {
            $this->step(); // 行尾
        }
        // 收集行直到 `label;` 结束行：结束标识必须行首顶格、独占一行，
        // 标识后紧跟分号（规范 06 章 EOF 规则 1/3）；形似但不合规的结束行报错。
        $lines = [];
        $closed = false;
        while (!$this->eof()) {
            $linePos = $this->here();
            $lineStart = $this->i;
            while (!$this->eof() && $this->peek() !== "\n") {
                $this->step();
            }
            $line = rtrim(substr($this->src, $lineStart, $this->i - $lineStart), "\r");
            if (!$this->eof()) {
                $this->step(); // 行尾
            }
            if ($line === $label . ';') {
                $closed = true;
                break;
            }
            // 形似结束行（缩进 / 分号前有空白 / 缺分号 / 结束行后带其他内容）→ 报错
            $bare = ltrim($line);
            if (str_starts_with($bare, $label)) {
                $rest = substr($bare, strlen($label));
                if (preg_match('/^[ \t]*$/', $rest) === 1 || preg_match('/^[ \t]*;/', $rest) === 1) {
                    $this->errors->add(
                        "heredoc ending label must start at column 1 on its own line, immediately followed by a semicolon (expected '{$label};')",
                        $linePos,
                    );
                    $closed = true; // 按结束行恢复，避免级联解析错误
                    break;
                }
            }
            $lines[] = $line;
        }
        if (!$closed) {
            $this->error("unterminated heredoc: missing {$label} ending line");
            return;
        }
        // 先内容（pos = 开标签处），后结束行的 `;`（归还给语句层）
        $content = implode("\n", $lines);
        $this->tokens[] = new Token($nowdoc ? TokenKind::NowdocLit : TokenKind::DStrLit, $content, $start);
        $this->tokens[] = new Token(TokenKind::Semicolon, ';', $this->here());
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
            if (!$this->takeWhile(fn ($c) => ctype_xdigit($c))) {
                $this->error('invalid hex literal');
            }
        } elseif ($this->peek() === '0' && ($this->peek(1) === 'b' || $this->peek(1) === 'B')) {
            $this->step();
            $this->step();
            if (!$this->takeWhile(fn ($c) => $c === '0' || $c === '1')) {
                $this->error('invalid binary literal');
            }
        } elseif ($this->peek() === '0' && ($this->peek(1) === 'o' || $this->peek(1) === 'O')) {
            $this->step();
            $this->step();
            if (!$this->takeWhile(fn ($c) => $c >= '0' && $c <= '7')) {
                $this->error('invalid octal literal');
            }
        } else {
            $this->takeWhile(fn ($c) => ctype_digit($c));
            if ($this->peek() === '.' && ctype_digit($this->peek(1))) {
                $isFloat = true;
                $this->step();
                $this->takeWhile(fn ($c) => ctype_digit($c));
            }
            if ($this->peek() === 'e' || $this->peek() === 'E') {
                $nxt = $this->peek(1);
                if (ctype_digit($nxt) || (($nxt === '+' || $nxt === '-') && ctype_digit($this->peek(2)))) {
                    $isFloat = true;
                    $this->step();
                    if ($this->peek() === '+' || $this->peek() === '-') {
                        $this->step();
                    }
                    $this->takeWhile(fn ($c) => ctype_digit($c));
                }
            }
        }

        // 123abc 之类的残缺数字
        if (ctype_alpha($this->peek()) || $this->peek() === '_') {
            $this->error('letter cannot directly follow a numeric literal');
        }

        $this->emit($isFloat ? TokenKind::FloatLit : TokenKind::IntLit, $start);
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
            $this->scanHeredoc($start);
            return;
        }
        if ($c === '#') {
            // `##` = 管道占位符；单独的 `#` 不是注释（规范只有 //、/* */、/** */ 三种注释）
            if ($c2 === '#') {
                $this->step();
                $this->emit(TokenKind::HashHash, $start);
            } else {
                $this->error("unknown character '#'");
            }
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
