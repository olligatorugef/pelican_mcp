<?php

namespace Xolli\PelicanMcp\Mcp\Script;

/**
 * Recursive descent parser producing a tree of plain arrays (['t' => type, ...]).
 * Supports the subset of JavaScript models write naturally: let/const, if, for...of,
 * classic for, while, try/catch, functions and arrows, objects, arrays, templates, spread.
 */
final class Parser
{
    /** @var array<int, array{0: string, 1: mixed, 2: int}> */
    private array $tokens;

    private int $pos = 0;

    private const ASSIGN_OPS = ['=', '+=', '-=', '*=', '/='];

    public function __construct(string $src, int $line = 1)
    {
        $this->tokens = Lexer::tokenize($src, $line);
    }

    /** @return array<string, mixed> */
    public static function program(string $src): array
    {
        $p = new self($src);
        $body = [];
        while (!$p->at('eof')) {
            if ($p->eatOp(';')) {
                continue;
            }
            $body[] = $p->statement();
        }

        return ['t' => 'block', 'body' => $body];
    }

    // ---- token helpers ----------------------------------------------------

    private function peek(int $ahead = 0): array
    {
        return $this->tokens[min($this->pos + $ahead, count($this->tokens) - 1)];
    }

    private function at(string $type, mixed $value = null, int $ahead = 0): bool
    {
        $t = $this->peek($ahead);

        return $t[0] === $type && ($value === null || $t[1] === $value);
    }

    private function isOp(string $op, int $ahead = 0): bool
    {
        return $this->at('op', $op, $ahead);
    }

    private function isWord(string $word, int $ahead = 0): bool
    {
        return $this->at('id', $word, $ahead);
    }

    private function next(): array
    {
        return $this->tokens[$this->pos++];
    }

    private function eatOp(string $op): bool
    {
        if ($this->isOp($op)) {
            $this->pos++;

            return true;
        }

        return false;
    }

    private function eatWord(string $word): bool
    {
        if ($this->isWord($word)) {
            $this->pos++;

            return true;
        }

        return false;
    }

    private function expectOp(string $op): void
    {
        if (!$this->eatOp($op)) {
            $t = $this->peek();
            throw new ScriptError("Expected \"$op\" but found " . self::describe($t), $t[2]);
        }
    }

    private function identifier(): string
    {
        $t = $this->peek();
        if ($t[0] !== 'id') {
            throw new ScriptError('Expected a name but found ' . self::describe($t), $t[2]);
        }
        $this->pos++;

        return $t[1];
    }

    private function line(): int
    {
        return $this->peek()[2];
    }

    private static function describe(array $t): string
    {
        return match ($t[0]) {
            'eof' => 'end of script',
            'str' => 'a string',
            'num' => 'a number',
            'tpl' => 'a template',
            default => '"' . $t[1] . '"',
        };
    }

    // ---- statements -------------------------------------------------------

    private function statement(): array
    {
        $line = $this->line();

        if ($this->isOp('{')) {
            return $this->block();
        }

        if ($this->isWord('let') || $this->isWord('const') || $this->isWord('var')) {
            $this->pos++;
            $decls = [];
            do {
                $target = $this->bindingTarget();
                $value = $this->eatOp('=') ? $this->expression() : null;
                $decls[] = ['t' => 'let', 'target' => $target, 'v' => $value, 'line' => $line];
            } while ($this->eatOp(','));
            $this->eatOp(';');

            return count($decls) === 1 ? $decls[0] : ['t' => 'block', 'body' => $decls, 'scope' => false];
        }

        if ($this->isWord('async') && $this->isWord('function', 1)) {
            $this->pos++;
        }
        if ($this->isWord('function') && $this->at('id', null, 1)) {
            $this->pos++;
            $name = $this->identifier();
            $fn = $this->functionRest($line);

            return ['t' => 'let', 'target' => ['t' => 'id', 'n' => $name], 'v' => $fn, 'line' => $line];
        }

        if ($this->eatWord('if')) {
            $this->expectOp('(');
            $cond = $this->expression();
            $this->expectOp(')');
            $then = $this->statement();
            $else = $this->eatWord('else') ? $this->statement() : null;

            return ['t' => 'if', 'c' => $cond, 'a' => $then, 'b' => $else];
        }

        if ($this->eatWord('for')) {
            $this->eatWord('await');
            $this->expectOp('(');

            // for (const x of list) / for (const k in obj)
            $save = $this->pos;
            if ($this->isWord('let') || $this->isWord('const') || $this->isWord('var')) {
                $this->pos++;
            }
            if ($this->at('id') || $this->isOp('{') || $this->isOp('[')) {
                $target = $this->bindingTarget();
                if ($this->isWord('of') || $this->isWord('in')) {
                    $kind = $this->next()[1];
                    $iter = $this->expression();
                    $this->expectOp(')');

                    return ['t' => 'forof', 'kind' => $kind, 'target' => $target, 'e' => $iter, 'body' => $this->statement(), 'line' => $line];
                }
            }
            $this->pos = $save;

            $init = $this->isOp(';') ? null : $this->statement();
            if ($init !== null && $this->tokens[$this->pos - 1][1] !== ';') {
                $this->expectOp(';');
            } elseif ($init === null) {
                $this->expectOp(';');
            }
            $test = $this->isOp(';') ? null : $this->expression();
            $this->expectOp(';');
            $update = $this->isOp(')') ? null : $this->expression();
            $this->expectOp(')');

            return ['t' => 'for', 'init' => $init, 'test' => $test, 'update' => $update, 'body' => $this->statement(), 'line' => $line];
        }

        if ($this->eatWord('while')) {
            $this->expectOp('(');
            $cond = $this->expression();
            $this->expectOp(')');

            return ['t' => 'while', 'c' => $cond, 'body' => $this->statement(), 'line' => $line];
        }

        if ($this->eatWord('break')) {
            $this->eatOp(';');

            return ['t' => 'break'];
        }
        if ($this->eatWord('continue')) {
            $this->eatOp(';');

            return ['t' => 'continue'];
        }

        if ($this->eatWord('return')) {
            $value = ($this->isOp(';') || $this->isOp('}') || $this->at('eof')) ? null : $this->expression();
            $this->eatOp(';');

            return ['t' => 'ret', 'e' => $value];
        }

        if ($this->eatWord('throw')) {
            $value = $this->expression();
            $this->eatOp(';');

            return ['t' => 'throw', 'e' => $value, 'line' => $line];
        }

        if ($this->eatWord('try')) {
            $try = $this->block();
            $name = null;
            $catch = null;
            $finally = null;
            if ($this->eatWord('catch')) {
                if ($this->eatOp('(')) {
                    $name = $this->identifier();
                    $this->expectOp(')');
                }
                $catch = $this->block();
            }
            if ($this->eatWord('finally')) {
                $finally = $this->block();
            }

            return ['t' => 'try', 'b' => $try, 'n' => $name, 'c' => $catch, 'f' => $finally];
        }

        $expr = $this->expression();
        $this->eatOp(';');

        return ['t' => 'expr', 'e' => $expr, 'line' => $line];
    }

    private function block(): array
    {
        $this->expectOp('{');
        $body = [];
        while (!$this->isOp('}')) {
            if ($this->at('eof')) {
                throw new ScriptError('Missing "}"', $this->line());
            }
            if ($this->eatOp(';')) {
                continue;
            }
            $body[] = $this->statement();
        }
        $this->pos++;

        return ['t' => 'block', 'body' => $body];
    }

    /** A name, or a destructuring pattern {a, b: c} / [a, b]. */
    private function bindingTarget(): array
    {
        if ($this->eatOp('{')) {
            $props = [];
            while (!$this->eatOp('}')) {
                $key = $this->at('str') ? $this->next()[1] : $this->identifier();
                $name = $this->eatOp(':') ? $this->identifier() : $key;
                $default = $this->eatOp('=') ? $this->assignment() : null;
                $props[] = [$key, $name, $default];
                if (!$this->eatOp(',')) {
                    $this->expectOp('}');
                    break;
                }
            }

            return ['t' => 'pobj', 'props' => $props];
        }

        if ($this->eatOp('[')) {
            $names = [];
            while (!$this->eatOp(']')) {
                $names[] = $this->isOp(',') ? null : $this->identifier();
                if (!$this->eatOp(',')) {
                    $this->expectOp(']');
                    break;
                }
            }

            return ['t' => 'parr', 'names' => $names];
        }

        return ['t' => 'id', 'n' => $this->identifier()];
    }

    private function functionRest(int $line): array
    {
        $this->expectOp('(');
        $params = $this->params();
        $body = $this->block();

        return ['t' => 'fn', 'params' => $params, 'body' => $body, 'expr' => false, 'line' => $line];
    }

    /** Parameters after "(" up to and including ")". */
    private function params(): array
    {
        $params = [];
        while (!$this->eatOp(')')) {
            $target = $this->bindingTarget();
            $default = $this->eatOp('=') ? $this->assignment() : null;
            $params[] = [$target, $default];
            if (!$this->eatOp(',')) {
                $this->expectOp(')');
                break;
            }
        }

        return $params;
    }

    // ---- expressions ------------------------------------------------------

    public function expression(): array
    {
        $expr = $this->assignment();
        // Comma expressions are rare; keep the last value.
        while ($this->isOp(',') && $this->inParenSequence) {
            $this->pos++;
            $expr = $this->assignment();
        }

        return $expr;
    }

    private bool $inParenSequence = false;

    private function assignment(): array
    {
        if ($arrow = $this->tryArrow()) {
            return $arrow;
        }

        $left = $this->conditional();

        if ($this->at('op') && in_array($this->peek()[1], self::ASSIGN_OPS, true)) {
            $op = $this->next()[1];
            if (!in_array($left['t'], ['id', 'mem', 'idx'], true)) {
                throw new ScriptError('Invalid assignment target', $this->line());
            }

            return ['t' => 'asg', 'op' => $op, 'target' => $left, 'v' => $this->assignment()];
        }

        return $left;
    }

    private function tryArrow(): ?array
    {
        $line = $this->line();
        $start = $this->pos;
        if ($this->isWord('async') && ($this->at('id', null, 1) || $this->isOp('(', 1))) {
            $this->pos++;
        }

        // x => ...
        if ($this->at('id') && $this->isOp('=>', 1)) {
            $name = $this->identifier();
            $this->pos++;

            return $this->arrowBody([[['t' => 'id', 'n' => $name], null]], $line);
        }

        // (a, b) => ...  : find the matching ")" and look for "=>".
        if ($this->isOp('(')) {
            $depth = 0;
            $j = $this->pos;
            $count = count($this->tokens);
            for (; $j < $count; $j++) {
                [$type, $value] = $this->tokens[$j];
                if ($type === 'op' && in_array($value, ['(', '[', '{'], true)) {
                    $depth++;
                } elseif ($type === 'op' && in_array($value, [')', ']', '}'], true)) {
                    if (--$depth === 0) {
                        break;
                    }
                } elseif ($type === 'eof') {
                    break;
                }
            }
            if (($this->tokens[$j + 1][0] ?? '') === 'op' && ($this->tokens[$j + 1][1] ?? '') === '=>') {
                $this->pos++;
                $params = $this->params();
                $this->expectOp('=>');

                return $this->arrowBody($params, $line);
            }
        }

        $this->pos = $start;

        return null;
    }

    private function arrowBody(array $params, int $line): array
    {
        if ($this->isOp('{')) {
            return ['t' => 'fn', 'params' => $params, 'body' => $this->block(), 'expr' => false, 'line' => $line];
        }

        return ['t' => 'fn', 'params' => $params, 'body' => $this->assignment(), 'expr' => true, 'line' => $line];
    }

    private function conditional(): array
    {
        $cond = $this->binary(0);
        if ($this->eatOp('?')) {
            $a = $this->assignment();
            $this->expectOp(':');
            $b = $this->assignment();

            return ['t' => 'cond', 'c' => $cond, 'a' => $a, 'b' => $b];
        }

        return $cond;
    }

    private const LEVELS = [
        ['??'],
        ['||'],
        ['&&'],
        ['==', '!=', '===', '!=='],
        ['<', '>', '<=', '>=', 'in', 'instanceof'],
        ['+', '-'],
        ['*', '/', '%'],
        ['**'],
    ];

    private function binary(int $level): array
    {
        if ($level >= count(self::LEVELS)) {
            return $this->unary();
        }

        $left = $this->binary($level + 1);
        while (true) {
            $t = $this->peek();
            $isOp = ($t[0] === 'op' || ($t[0] === 'id' && in_array($t[1], ['in', 'instanceof'], true)))
                && in_array($t[1], self::LEVELS[$level], true);
            if (!$isOp) {
                return $left;
            }
            $this->pos++;
            $op = $t[1];
            $right = $op === '**' ? $this->binary($level) : $this->binary($level + 1);
            $left = in_array($op, ['&&', '||', '??'], true)
                ? ['t' => 'log', 'op' => $op, 'l' => $left, 'r' => $right]
                : ['t' => 'bin', 'op' => $op, 'l' => $left, 'r' => $right, 'line' => $t[2]];
        }
    }

    private function unary(): array
    {
        $t = $this->peek();
        if ($t[0] === 'op' && in_array($t[1], ['!', '-', '+'], true)) {
            $this->pos++;

            return ['t' => 'un', 'op' => $t[1], 'e' => $this->unary()];
        }
        if ($t[0] === 'op' && in_array($t[1], ['++', '--'], true)) {
            $this->pos++;
            $target = $this->unary();

            return ['t' => 'upd', 'op' => $t[1], 'target' => $target, 'prefix' => true];
        }
        if ($t[0] === 'id' && in_array($t[1], ['typeof', 'await', 'void', 'new'], true) && !$this->isOp('=>', 1)) {
            $this->pos++;
            $e = $this->unary();

            return in_array($t[1], ['await', 'new'], true) ? $e : ['t' => 'un', 'op' => $t[1], 'e' => $e];
        }

        return $this->postfix();
    }

    private function postfix(): array
    {
        $expr = $this->primary();

        while (true) {
            $line = $this->line();
            if ($this->eatOp('.')) {
                $expr = ['t' => 'mem', 'o' => $expr, 'p' => $this->identifier(), 'opt' => false, 'line' => $line];
            } elseif ($this->eatOp('?.')) {
                if ($this->eatOp('(')) {
                    $expr = ['t' => 'call', 'f' => $expr, 'args' => $this->args(), 'opt' => true, 'line' => $line];
                } elseif ($this->eatOp('[')) {
                    $index = $this->expression();
                    $this->expectOp(']');
                    $expr = ['t' => 'idx', 'o' => $expr, 'i' => $index, 'opt' => true, 'line' => $line];
                } else {
                    $expr = ['t' => 'mem', 'o' => $expr, 'p' => $this->identifier(), 'opt' => true, 'line' => $line];
                }
            } elseif ($this->eatOp('[')) {
                $index = $this->expression();
                $this->expectOp(']');
                $expr = ['t' => 'idx', 'o' => $expr, 'i' => $index, 'opt' => false, 'line' => $line];
            } elseif ($this->eatOp('(')) {
                $expr = ['t' => 'call', 'f' => $expr, 'args' => $this->args(), 'opt' => false, 'line' => $line];
            } elseif ($this->at('tpl')) {
                // Tagged templates are not supported: treat as end of expression.
                return $expr;
            } elseif ($this->isOp('++') || $this->isOp('--')) {
                $op = $this->next()[1];
                $expr = ['t' => 'upd', 'op' => $op, 'target' => $expr, 'prefix' => false];
            } else {
                return $expr;
            }
        }
    }

    /** Arguments after "(" up to and including ")". */
    private function args(): array
    {
        $args = [];
        while (!$this->eatOp(')')) {
            $args[] = $this->eatOp('...') ? ['t' => 'spread', 'e' => $this->assignment()] : $this->assignment();
            if (!$this->eatOp(',')) {
                $this->expectOp(')');
                break;
            }
        }

        return $args;
    }

    private function primary(): array
    {
        $t = $this->next();
        [$type, $value, $line] = $t;

        switch ($type) {
            case 'num':
            case 'str':
                return ['t' => 'lit', 'v' => $value];

            case 'tpl':
                $parts = [];
                foreach ($value as [$kind, $text, $partLine]) {
                    if ($kind === 's') {
                        if ($text !== '') {
                            $parts[] = $text;
                        }
                    } else {
                        $sub = new self($text, $partLine);
                        $parts[] = $sub->expression();
                        if (!$sub->at('eof')) {
                            throw new ScriptError('Invalid expression in template', $partLine);
                        }
                    }
                }

                return ['t' => 'tpl', 'parts' => $parts];

            case 'id':
                return match ($value) {
                    'true' => ['t' => 'lit', 'v' => true],
                    'false' => ['t' => 'lit', 'v' => false],
                    'null', 'undefined' => ['t' => 'lit', 'v' => null],
                    'function' => $this->functionRest($line),
                    default => ['t' => 'id', 'n' => $value, 'line' => $line],
                };

            case 'op':
                if ($value === '(') {
                    $was = $this->inParenSequence;
                    $this->inParenSequence = true;
                    $e = $this->expression();
                    $this->inParenSequence = $was;
                    $this->expectOp(')');

                    return $e;
                }
                if ($value === '[') {
                    $items = [];
                    while (!$this->eatOp(']')) {
                        $items[] = $this->eatOp('...') ? ['t' => 'spread', 'e' => $this->assignment()] : $this->assignment();
                        if (!$this->eatOp(',')) {
                            $this->expectOp(']');
                            break;
                        }
                    }

                    return ['t' => 'arr', 'items' => $items];
                }
                if ($value === '{') {
                    return $this->objectLiteral();
                }
        }

        throw new ScriptError('Unexpected ' . self::describe($t), $line);
    }

    private function objectLiteral(): array
    {
        $props = [];
        while (!$this->eatOp('}')) {
            if ($this->eatOp('...')) {
                $props[] = ['spread', $this->assignment()];
            } else {
                $line = $this->line();
                if ($this->eatOp('[')) {
                    $key = $this->assignment();
                    $this->expectOp(']');
                } else {
                    $t = $this->next();
                    if (!in_array($t[0], ['id', 'str', 'num'], true)) {
                        throw new ScriptError('Invalid object key ' . self::describe($t), $t[2]);
                    }
                    $key = (string) $t[1];
                }

                if ($this->eatOp(':')) {
                    $props[] = [$key, $this->assignment()];
                } elseif ($this->isOp('(') && is_string($key)) {
                    $this->pos++;
                    $params = $this->params();
                    $props[] = [$key, ['t' => 'fn', 'params' => $params, 'body' => $this->block(), 'expr' => false, 'line' => $line]];
                } elseif (is_string($key)) {
                    $props[] = [$key, ['t' => 'id', 'n' => $key, 'line' => $line]];
                } else {
                    throw new ScriptError('Expected ":"', $line);
                }
            }
            if (!$this->eatOp(',')) {
                $this->expectOp('}');
                break;
            }
        }

        return ['t' => 'obj', 'props' => $props];
    }
}
