<?php

namespace Xolli\PelicanMcp\Mcp\Script;

/**
 * Tokenizer for the small JavaScript-like language run by the "query" and "execute" tools.
 * Nothing here is ever handed to PHP for execution: the tokens are only read by Parser.
 */
final class Lexer
{
    private const OPERATORS = [
        '===', '!==', '...', '**',
        '==', '!=', '<=', '>=', '&&', '||', '??', '?.', '=>', '+=', '-=', '*=', '/=', '++', '--',
        '+', '-', '*', '/', '%', '<', '>', '!', '=', '?', ':', '.', ',', ';', '(', ')', '[', ']', '{', '}',
    ];

    /** @return array<int, array{0: string, 1: mixed, 2: int}> [type, value, line] */
    public static function tokenize(string $src, int $line = 1): array
    {
        $tokens = [];
        $i = 0;
        $n = strlen($src);

        while ($i < $n) {
            $c = $src[$i];

            if ($c === "\n") {
                $line++;
                $i++;
                continue;
            }
            if (ctype_space($c)) {
                $i++;
                continue;
            }

            // Comments
            if ($c === '/' && ($src[$i + 1] ?? '') === '/') {
                while ($i < $n && $src[$i] !== "\n") {
                    $i++;
                }
                continue;
            }
            if ($c === '/' && ($src[$i + 1] ?? '') === '*') {
                $end = strpos($src, '*/', $i + 2);
                if ($end === false) {
                    throw new ScriptError('Unclosed comment', $line);
                }
                $line += substr_count(substr($src, $i, $end - $i), "\n");
                $i = $end + 2;
                continue;
            }

            // Numbers
            if (ctype_digit($c) || ($c === '.' && ctype_digit($src[$i + 1] ?? ''))) {
                if (preg_match('/\G(?:0[xX][0-9a-fA-F]+|\d[\d_]*(?:\.\d+)?(?:[eE][+-]?\d+)?|\.\d+(?:[eE][+-]?\d+)?)/', $src, $m, 0, $i)) {
                    $raw = str_replace('_', '', $m[0]);
                    $value = str_starts_with(strtolower($raw), '0x') ? hexdec(substr($raw, 2))
                        : (preg_match('/[.eE]/', $raw) ? (float) $raw : (int) $raw);
                    $tokens[] = ['num', $value, $line];
                    $i += strlen($m[0]);
                    continue;
                }
            }

            // Identifiers and keywords
            if (ctype_alpha($c) || $c === '_' || $c === '$') {
                preg_match('/\G[A-Za-z_$][A-Za-z0-9_$]*/', $src, $m, 0, $i);
                $tokens[] = ['id', $m[0], $line];
                $i += strlen($m[0]);
                continue;
            }

            // Strings
            if ($c === '"' || $c === "'") {
                [$value, $i, $line] = self::readString($src, $i, $line);
                $tokens[] = ['str', $value, $line];
                continue;
            }

            // Template literals: parts are strings and raw expression sources.
            if ($c === '`') {
                [$parts, $i, $startLine, $line] = self::readTemplate($src, $i, $line);
                $tokens[] = ['tpl', $parts, $startLine];
                continue;
            }

            foreach (self::OPERATORS as $op) {
                if (substr_compare($src, $op, $i, strlen($op)) === 0) {
                    $tokens[] = ['op', $op, $line];
                    $i += strlen($op);
                    continue 2;
                }
            }

            throw new ScriptError("Unexpected character \"$c\"", $line);
        }

        $tokens[] = ['eof', null, $line];

        return $tokens;
    }

    /** @return array{0: string, 1: int, 2: int} */
    private static function readString(string $src, int $i, int $line): array
    {
        $quote = $src[$i++];
        $out = '';
        $n = strlen($src);

        while ($i < $n) {
            $c = $src[$i];
            if ($c === $quote) {
                return [$out, $i + 1, $line];
            }
            if ($c === "\n") {
                throw new ScriptError('Unterminated string', $line);
            }
            if ($c === '\\') {
                [$chunk, $i] = self::escape($src, $i);
                $out .= $chunk;
                continue;
            }
            $out .= $c;
            $i++;
        }

        throw new ScriptError('Unterminated string', $line);
    }

    /** @return array{0: string, 1: int} */
    private static function escape(string $src, int $i): array
    {
        $e = $src[$i + 1] ?? '';

        return match ($e) {
            'n' => ["\n", $i + 2],
            't' => ["\t", $i + 2],
            'r' => ["\r", $i + 2],
            '0' => ["\0", $i + 2],
            'u' => preg_match('/\G\\\\u([0-9a-fA-F]{4})/', $src, $m, 0, $i)
                ? [mb_chr(hexdec($m[1]), 'UTF-8') ?: '', $i + 6]
                : ['u', $i + 2],
            "\n" => ['', $i + 2],
            default => [$e, $i + 2],
        };
    }

    /** @return array{0: array<int, array{0: string, 1: string, 2: int}>, 1: int, 2: int, 3: int} */
    private static function readTemplate(string $src, int $i, int $line): array
    {
        $startLine = $line;
        $i++;
        $n = strlen($src);
        $parts = [];
        $text = '';

        while ($i < $n) {
            $c = $src[$i];
            if ($c === '`') {
                $parts[] = ['s', $text, $line];

                return [$parts, $i + 1, $startLine, $line];
            }
            if ($c === '\\') {
                [$chunk, $i] = self::escape($src, $i);
                $text .= $chunk;
                continue;
            }
            if ($c === '$' && ($src[$i + 1] ?? '') === '{') {
                $parts[] = ['s', $text, $line];
                $text = '';
                $i += 2;
                $depth = 1;
                $expr = '';
                $exprLine = $line;
                while ($i < $n) {
                    $d = $src[$i];
                    if ($d === '{') {
                        $depth++;
                    } elseif ($d === '}' && --$depth === 0) {
                        break;
                    } elseif ($d === '"' || $d === "'") {
                        [, $j] = self::readString($src, $i, $line);
                        $expr .= substr($src, $i, $j - $i);
                        $i = $j;
                        continue;
                    } elseif ($d === "\n") {
                        $line++;
                    }
                    $expr .= $d;
                    $i++;
                }
                if ($i >= $n) {
                    throw new ScriptError('Unterminated template literal', $startLine);
                }
                $parts[] = ['e', $expr, $exprLine];
                $i++;
                continue;
            }
            if ($c === "\n") {
                $line++;
            }
            $text .= $c;
            $i++;
        }

        throw new ScriptError('Unterminated template literal', $startLine);
    }
}
