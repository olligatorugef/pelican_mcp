<?php

namespace Xolli\PelicanMcp\Mcp\Script;

use Closure;
use Throwable;
use Xolli\PelicanMcp\Mcp\ToolException;

/**
 * Tree-walking interpreter. Scripts can only compute values and call the panel tools
 * handed to it, each going through the normal scope and permission checks. There is no
 * access to PHP, files, network or the process: the language has no way to reach them.
 *
 * Objects and arrays are values (copied on assignment), unlike JavaScript references.
 */
final class Interpreter
{
    private int $ops = 0;

    private int $toolCalls = 0;

    private float $deadline;

    private int $depth = 0;

    private float $waited = 0;

    /** @var string[] */
    public array $logs = [];

    /** @var array<int, array{tool: string, ok: bool}> */
    public array $calls = [];

    private const NAMESPACES = ['Math', 'JSON', 'Object', 'Array', 'Promise', 'console', 'Date', 'Number', 'String'];

    private const GLOBALS = ['print', 'len', 'keys', 'values', 'pick', 'sum', 'wait', 'parseInt', 'parseFloat', 'Number', 'String', 'Boolean', 'isNaN'];

    /**
     * @param  array<string, bool|string>  $tools  tool name => allowed in this mode, or the reason it cannot be used
     * @param  Closure(string, array): mixed  $invoke  runs a tool, throws ToolException on failure
     */
    public function __construct(
        private readonly array $tools,
        private readonly Closure $invoke,
        private readonly int $maxToolCalls = 50,
        private readonly int $maxOps = 300000,
        int $timeLimit = 50,
        private readonly string $otherModeHint = '',
    ) {
        $this->deadline = microtime(true) + $timeLimit;
    }

    /** Runs a program; returns the value of "return", or of the last expression. */
    public function run(array $program): mixed
    {
        $scope = new Scope();
        $last = null;

        try {
            foreach ($program['body'] as $stmt) {
                $last = $this->runStatement($stmt, $scope);
            }
        } catch (ReturnSignal $r) {
            return $r->value;
        } catch (BreakSignal|ContinueSignal) {
            throw new ScriptError('"break" or "continue" outside of a loop');
        }

        return $last;
    }

    // ---- statements -------------------------------------------------------

    /** Returns the value of an expression statement (used for the implicit result). */
    private function runStatement(array $n, Scope $scope): mixed
    {
        $this->tick();

        switch ($n['t']) {
            case 'expr':
                return $this->evaluate($n['e'], $scope);

            case 'let':
                $value = $n['v'] === null ? null : $this->evaluate($n['v'], $scope);
                $this->bind($n['target'], $value, $scope, $n['line'] ?? null);

                return null;

            case 'block':
                $inner = ($n['scope'] ?? true) ? new Scope($scope) : $scope;
                $last = null;
                foreach ($n['body'] as $stmt) {
                    $last = $this->runStatement($stmt, $inner);
                }

                return $last;

            case 'if':
                if (self::truthy($this->evaluate($n['c'], $scope))) {
                    return $this->runStatement($n['a'], $scope);
                }

                return $n['b'] ? $this->runStatement($n['b'], $scope) : null;

            case 'forof':
                $iterable = $this->evaluate($n['e'], $scope);
                if (is_string($iterable)) {
                    $iterable = mb_str_split($iterable);
                }
                if (!is_array($iterable)) {
                    $this->fail('Cannot loop over ' . self::typeOf($iterable), $n['line']);
                }
                $items = $n['kind'] === 'in'
                    ? array_map(fn ($k) => is_int($k) ? (string) $k : $k, array_keys($iterable))
                    : array_values($iterable);
                foreach ($items as $item) {
                    $inner = new Scope($scope);
                    $this->bind($n['target'], $item, $inner, $n['line']);
                    try {
                        $this->runStatement($n['body'], $inner);
                    } catch (BreakSignal) {
                        break;
                    } catch (ContinueSignal) {
                        continue;
                    }
                }

                return null;

            case 'for':
                $loop = new Scope($scope);
                if ($n['init']) {
                    $this->runStatement($n['init'], $loop);
                }
                while ($n['test'] === null || self::truthy($this->evaluate($n['test'], $loop))) {
                    try {
                        $this->runStatement($n['body'], new Scope($loop));
                    } catch (BreakSignal) {
                        break;
                    } catch (ContinueSignal) {
                    }
                    if ($n['update']) {
                        $this->evaluate($n['update'], $loop);
                    }
                }

                return null;

            case 'while':
                while (self::truthy($this->evaluate($n['c'], $scope))) {
                    try {
                        $this->runStatement($n['body'], new Scope($scope));
                    } catch (BreakSignal) {
                        break;
                    } catch (ContinueSignal) {
                    }
                }

                return null;

            case 'break':
                throw new BreakSignal();

            case 'continue':
                throw new ContinueSignal();

            case 'ret':
                throw new ReturnSignal($n['e'] === null ? null : $this->evaluate($n['e'], $scope));

            case 'throw':
                $value = $this->evaluate($n['e'], $scope);
                throw new ThrowSignal(is_string($value) ? ['message' => $value] : $value, $n['line']);

            case 'try':
                try {
                    return $this->runStatement($n['b'], $scope);
                } catch (ThrowSignal $e) {
                    if ($n['c'] === null) {
                        throw $e;
                    }
                    $inner = new Scope($scope);
                    if ($n['n'] !== null) {
                        $inner->vars[$n['n']] = $e->value;
                    }

                    return $this->runStatement($n['c'], $inner);
                } finally {
                    if ($n['f'] !== null) {
                        $this->runStatement($n['f'], $scope);
                    }
                }
        }

        throw new ScriptError('Unsupported statement');
    }

    /** Declare a name or destructuring pattern in $scope. */
    private function bind(array $target, mixed $value, Scope $scope, ?int $line): void
    {
        if ($target['t'] === 'id') {
            $scope->vars[$target['n']] = $value;

            return;
        }

        if ($target['t'] === 'pobj') {
            foreach ($target['props'] as [$key, $name, $default]) {
                $v = is_array($value) ? ($value[$key] ?? null) : null;
                $scope->vars[$name] = $v === null && $default !== null ? $this->evaluate($default, $scope) : $v;
            }

            return;
        }

        $list = is_array($value) ? array_values($value) : [];
        foreach ($target['names'] as $i => $name) {
            if ($name !== null) {
                $scope->vars[$name] = $list[$i] ?? null;
            }
        }
    }

    // ---- expressions ------------------------------------------------------

    private function evaluate(array $n, Scope $scope): mixed
    {
        $this->tick();

        switch ($n['t']) {
            case 'lit':
                return $n['v'];

            case 'tpl':
                $out = '';
                foreach ($n['parts'] as $part) {
                    $out .= is_string($part) ? $part : self::toStr($this->evaluate($part, $scope));
                }

                return $out;

            case 'id':
                return $this->lookup($n['n'], $scope, $n['line'] ?? null);

            case 'arr':
                $out = [];
                foreach ($n['items'] as $item) {
                    if ($item['t'] === 'spread') {
                        $v = $this->evaluate($item['e'], $scope);
                        foreach (is_array($v) ? array_values($v) : (is_string($v) ? mb_str_split($v) : []) as $x) {
                            $out[] = $x;
                        }
                    } else {
                        $out[] = $this->evaluate($item, $scope);
                    }
                }

                return $out;

            case 'obj':
                $out = [];
                foreach ($n['props'] as [$key, $value]) {
                    if ($key === 'spread') {
                        $v = $this->evaluate($value, $scope);
                        if (is_array($v)) {
                            foreach ($v as $k => $x) {
                                $out[(string) $k] = $x;
                            }
                        }
                        continue;
                    }
                    $k = is_array($key) ? self::toStr($this->evaluate($key, $scope)) : $key;
                    $out[$k] = $this->evaluate($value, $scope);
                }

                return $out;

            case 'mem':
                $obj = $this->evaluate($n['o'], $scope);
                if ($obj === null && $n['opt']) {
                    return null;
                }

                return $this->member($obj, $n['p'], $n['line'] ?? null);

            case 'idx':
                $obj = $this->evaluate($n['o'], $scope);
                if ($obj === null && $n['opt']) {
                    return null;
                }
                $key = $this->evaluate($n['i'], $scope);

                return $this->member($obj, is_float($key) ? (int) $key : $key, $n['line'] ?? null);

            case 'call':
                return $this->call($n, $scope);

            case 'fn':
                return new ScriptFunction($n, $scope);

            case 'un':
                $v = $this->evaluate($n['e'], $scope);

                return match ($n['op']) {
                    '!' => !self::truthy($v),
                    '-' => self::num(-self::toNum($v)),
                    '+' => self::toNum($v),
                    'typeof' => self::typeOf($v),
                    'void' => null,
                };

            case 'bin':
                return $this->binary($n['op'], $this->evaluate($n['l'], $scope), $this->evaluate($n['r'], $scope), $n['line'] ?? null);

            case 'log':
                $l = $this->evaluate($n['l'], $scope);

                return match ($n['op']) {
                    '&&' => self::truthy($l) ? $this->evaluate($n['r'], $scope) : $l,
                    '||' => self::truthy($l) ? $l : $this->evaluate($n['r'], $scope),
                    '??' => $l ?? $this->evaluate($n['r'], $scope),
                };

            case 'cond':
                return self::truthy($this->evaluate($n['c'], $scope)) ? $this->evaluate($n['a'], $scope) : $this->evaluate($n['b'], $scope);

            case 'asg':
                $value = $this->evaluate($n['v'], $scope);
                if ($n['op'] !== '=') {
                    $value = $this->binary(substr($n['op'], 0, 1), $this->evaluate($n['target'], $scope), $value, null);
                }
                $this->assign($n['target'], $value, $scope);

                return $value;

            case 'upd':
                $old = self::toNum($this->evaluate($n['target'], $scope));
                $new = $n['op'] === '++' ? $old + 1 : $old - 1;
                $this->assign($n['target'], $new, $scope);

                return $n['prefix'] ? $new : $old;
        }

        throw new ScriptError('Unsupported expression');
    }

    private function lookup(string $name, Scope $scope, ?int $line): mixed
    {
        if ($owner = $scope->owner($name)) {
            return $owner->vars[$name];
        }
        if (isset($this->tools[$name])) {
            return new NativeFunction('tool:' . $name);
        }
        if (in_array($name, self::NAMESPACES, true) || in_array($name, self::GLOBALS, true)) {
            return new NativeFunction($name);
        }
        if ($name === 'NaN') {
            return NAN;
        }
        if ($name === 'Infinity') {
            return INF;
        }

        $this->fail("$name is not defined" . (str_contains($name, '_') ? ' (unknown tool: use search to list the tools)' : ''), $line);
    }

    /** Write to a name, obj.prop or obj[key], copying containers back up the path. */
    private function assign(array $target, mixed $value, Scope $scope): void
    {
        if ($target['t'] === 'id') {
            $owner = $scope->owner($target['n']) ?? $this->root($scope);
            $owner->vars[$target['n']] = $value;

            return;
        }

        if (!in_array($target['t'], ['mem', 'idx'], true)) {
            throw new ScriptError('Invalid assignment target');
        }

        $container = $this->evaluate($target['o'], $scope);
        if ($container === null) {
            $container = [];
        }
        if (!is_array($container)) {
            $this->fail('Cannot set a property on ' . self::typeOf($container), $target['line'] ?? null);
        }
        $key = $target['t'] === 'mem' ? $target['p'] : $this->evaluate($target['i'], $scope);
        if (is_float($key)) {
            $key = (int) $key;
        }
        $container[$key] = $value;
        $this->assign($target['o'], $container, $scope);
    }

    private function root(Scope $scope): Scope
    {
        while ($scope->parent !== null) {
            $scope = $scope->parent;
        }

        return $scope;
    }

    private function member(mixed $obj, mixed $key, ?int $line): mixed
    {
        if ($obj instanceof NativeFunction) {
            if ($obj->name === 'Math' && in_array($key, ['PI', 'E'], true)) {
                return $key === 'PI' ? M_PI : M_E;
            }

            return new NativeFunction($obj->name . '.' . $key);
        }

        if (is_string($obj)) {
            if ($key === 'length') {
                return mb_strlen($obj);
            }
            if (is_int($key)) {
                return mb_substr($obj, $key, 1) ?: null;
            }

            return new BoundMethod($obj, (string) $key);
        }

        if (is_array($obj)) {
            if ($key === 'length' && array_is_list($obj)) {
                return count($obj);
            }
            if (array_key_exists($key, $obj)) {
                return $obj[$key];
            }
            if (is_string($key) && self::isMethodName($key)) {
                return new BoundMethod($obj, $key);
            }

            return null;
        }

        if (is_int($obj) || is_float($obj)) {
            return new BoundMethod($obj, (string) $key);
        }

        if ($obj === null) {
            $this->fail('Cannot read "' . self::toStr($key) . '" of null', $line);
        }

        return null;
    }

    private static function isMethodName(string $key): bool
    {
        return in_array($key, ['map', 'filter', 'find', 'findIndex', 'some', 'every', 'forEach', 'reduce', 'includes', 'indexOf',
            'join', 'slice', 'concat', 'reverse', 'sort', 'push', 'pop', 'shift', 'unshift', 'flat', 'flatMap', 'at', 'toString'], true);
    }

    // ---- calls ------------------------------------------------------------

    private function call(array $n, Scope $scope): mixed
    {
        $f = $n['f'];

        // Mutating array methods write back to the variable they were called on.
        if ($f['t'] === 'mem' && in_array($f['p'], ['push', 'pop', 'shift', 'unshift', 'sort', 'reverse'], true)
            && in_array($f['o']['t'], ['id', 'mem', 'idx'], true)) {
            $target = $this->evaluate($f['o'], $scope);
            if (is_array($target) && array_is_list($target)) {
                $args = $this->args($n['args'], $scope);
                [$result, $updated] = $this->mutate($target, $f['p'], $args);
                $this->assign($f['o'], $updated, $scope);

                return $result;
            }
        }

        $callee = $this->evaluate($f, $scope);
        if ($callee === null && $n['opt']) {
            return null;
        }
        $args = $this->args($n['args'], $scope);

        return $this->invokeValue($callee, $args, $n['line'] ?? null, $f);
    }

    private function args(array $nodes, Scope $scope): array
    {
        $args = [];
        foreach ($nodes as $node) {
            if ($node['t'] === 'spread') {
                $v = $this->evaluate($node['e'], $scope);
                foreach (is_array($v) ? array_values($v) : [] as $x) {
                    $args[] = $x;
                }
            } else {
                $args[] = $this->evaluate($node, $scope);
            }
        }

        return $args;
    }

    public function invokeValue(mixed $callee, array $args, ?int $line = null, ?array $node = null): mixed
    {
        if ($callee instanceof ScriptFunction) {
            return $this->callFunction($callee, $args);
        }
        if ($callee instanceof NativeFunction) {
            return $this->native($callee->name, $args, $line);
        }
        if ($callee instanceof BoundMethod) {
            return $this->method($callee->target, $callee->name, $args, $line);
        }

        $what = $node && $node['t'] === 'mem' ? '.' . $node['p'] : ($node && $node['t'] === 'id' ? $node['n'] : 'value');
        $this->fail("$what is not a function", $line);
    }

    private function callFunction(ScriptFunction $fn, array $args): mixed
    {
        if (++$this->depth > 100) {
            throw new ScriptError('Too much recursion');
        }

        $scope = new Scope($fn->scope);
        foreach ($fn->node['params'] as $i => [$target, $default]) {
            $value = $args[$i] ?? null;
            if ($value === null && $default !== null) {
                $value = $this->evaluate($default, $scope);
            }
            $this->bind($target, $value, $scope, $fn->node['line'] ?? null);
        }

        try {
            if ($fn->node['expr']) {
                return $this->evaluate($fn->node['body'], $scope);
            }
            $this->runStatement($fn->node['body'], $scope);

            return null;
        } catch (ReturnSignal $r) {
            return $r->value;
        } finally {
            $this->depth--;
        }
    }

    private function callback(mixed $fn, ?int $line): Closure
    {
        if (!($fn instanceof ScriptFunction || $fn instanceof NativeFunction || $fn instanceof BoundMethod)) {
            $this->fail('Expected a function', $line);
        }

        return fn (...$args) => $this->invokeValue($fn, $args, $line);
    }

    private function callTool(string $name, array $args, ?int $line): mixed
    {
        if (is_string($this->tools[$name])) {
            $this->fail($this->tools[$name], $line);
        }
        if (!$this->tools[$name]) {
            $this->fail("$name changes things on the panel and cannot run here." . ($this->otherModeHint ? ' ' . $this->otherModeHint : ''), $line);
        }
        if (++$this->toolCalls > $this->maxToolCalls) {
            throw new ScriptError("Too many tool calls (limit {$this->maxToolCalls} per script)", $line);
        }

        $input = $args[0] ?? [];
        if (is_string($input) || is_int($input)) {
            $input = ['server' => (string) $input] + (is_array($args[1] ?? null) ? $args[1] : []);
        }
        if (!is_array($input) || ($input !== [] && array_is_list($input))) {
            $this->fail("$name expects one object argument, e.g. $name({server: \"abcd1234\"})", $line);
        }

        try {
            $result = ($this->invoke)($name, $input);
            $this->calls[] = ['tool' => $name, 'ok' => true];

            return $result;
        } catch (ToolException $e) {
            $this->calls[] = ['tool' => $name, 'ok' => false];
            throw new ThrowSignal(['message' => $e->getMessage(), 'tool' => $name], $line);
        }
    }

    // ---- built-ins ----------------------------------------------------------

    private function native(string $name, array $args, ?int $line): mixed
    {
        if (str_starts_with($name, 'tool:')) {
            return $this->callTool(substr($name, 5), $args, $line);
        }

        $a = $args[0] ?? null;
        $b = $args[1] ?? null;

        switch ($name) {
            case 'print':
            case 'console.log':
            case 'console.info':
            case 'console.warn':
            case 'console.error':
                if (count($this->logs) < 200) {
                    $this->logs[] = implode(' ', array_map(fn ($v) => is_string($v) ? $v : self::json($v), $args));
                }

                return null;
            case 'len':
                return is_string($a) ? mb_strlen($a) : (is_array($a) ? count($a) : 0);
            case 'keys':
            case 'Object.keys':
                return is_array($a) ? array_map('strval', array_keys($a)) : [];
            case 'values':
            case 'Object.values':
                return is_array($a) ? array_values($a) : [];
            case 'Object.entries':
                return is_array($a) ? array_map(fn ($k, $v) => [(string) $k, $v], array_keys($a), array_values($a)) : [];
            case 'Object.fromEntries':
                $out = [];
                foreach (is_array($a) ? $a : [] as $pair) {
                    if (is_array($pair)) {
                        $out[self::toStr($pair[0] ?? '')] = $pair[1] ?? null;
                    }
                }

                return $out;
            case 'Object.assign':
                $out = is_array($a) ? $a : [];
                foreach (array_slice($args, 1) as $more) {
                    if (is_array($more)) {
                        $out = array_replace($out, $more);
                    }
                }

                return $out;
            case 'Array.isArray':
                return is_array($a) && array_is_list($a);
            case 'Array.from':
                return is_array($a) ? array_values($a) : (is_string($a) ? mb_str_split($a) : []);
            case 'Promise.all':
            case 'Promise.allSettled':
                return is_array($a) ? array_values($a) : [];
            case 'Promise.resolve':
                return $a;
            case 'pick':
                return self::pick($a, is_array($b) ? $b : array_slice($args, 1));
            case 'sum':
                $total = 0;
                foreach (is_array($a) ? $a : [] as $item) {
                    $total += self::toNum($b !== null ? $this->invokeValue($b, [$item], $line) : $item);
                }

                return self::num($total);
            case 'wait':
                $seconds = max(0, min(15, self::toNum($a)));
                if ($this->waited + $seconds > 30) {
                    throw new ScriptError('wait() is limited to 30 seconds per script', $line);
                }
                $this->waited += $seconds;
                usleep((int) ($seconds * 1000000));

                return null;
            case 'JSON.stringify':
                return self::json($a, $args[2] ?? null);
            case 'JSON.parse':
                $decoded = json_decode(self::toStr($a), true);
                if ($decoded === null && trim(self::toStr($a)) !== 'null') {
                    $this->fail('JSON.parse: invalid JSON', $line);
                }

                return $decoded;
            case 'Date.now':
                return (int) floor(microtime(true) * 1000);
            case 'Date':
                return gmdate('c');
            case 'Number':
                return self::toNum($a);
            case 'String':
                return self::toStr($a);
            case 'Boolean':
                return self::truthy($a);
            case 'parseInt':
                return is_numeric(trim(self::toStr($a))) || preg_match('/^\s*-?\d/', self::toStr($a)) ? (int) self::toStr($a) : NAN;
            case 'parseFloat':
            case 'Number.parseFloat':
                return preg_match('/^\s*-?(\d+\.?\d*|\.\d+)/', self::toStr($a), $m) ? self::num((float) $m[0]) : NAN;
            case 'isNaN':
            case 'Number.isNaN':
                return is_float(self::toNum($a)) && is_nan(self::toNum($a));
            case 'Number.isInteger':
                return is_int($a) || (is_float($a) && floor($a) === $a);
            case 'Math.round':
                return self::num(floor(self::toNum($a) + 0.5));
            case 'Math.floor':
                return self::num(floor(self::toNum($a)));
            case 'Math.ceil':
                return self::num(ceil(self::toNum($a)));
            case 'Math.abs':
                return self::num(abs(self::toNum($a)));
            case 'Math.sqrt':
                return self::num(sqrt(self::toNum($a)));
            case 'Math.pow':
                return self::num(self::toNum($a) ** self::toNum($b));
            case 'Math.trunc':
                return self::num((int) self::toNum($a));
            case 'Math.sign':
                return self::toNum($a) <=> 0;
            case 'Math.random':
                return mt_rand() / mt_getrandmax();
            case 'Math.max':
            case 'Math.min':
                $nums = array_map(fn ($v) => self::toNum($v), $args);
                if ($nums === []) {
                    return $name === 'Math.max' ? -INF : INF;
                }

                return self::num($name === 'Math.max' ? max($nums) : min($nums));
        }

        $this->fail("$name is not a function", $line);
    }

    /** @return array{0: mixed, 1: array} [return value, updated list] */
    private function mutate(array $list, string $method, array $args): array
    {
        switch ($method) {
            case 'push':
                foreach ($args as $a) {
                    $list[] = $a;
                }

                return [count($list), $list];
            case 'unshift':
                $list = array_merge($args, $list);

                return [count($list), $list];
            case 'pop':
                $v = array_pop($list);

                return [$v, $list];
            case 'shift':
                $v = array_shift($list);

                return [$v, $list];
            default:
                $result = $this->method($list, $method, $args, null);

                return [$result, $result];
        }
    }

    private function method(mixed $target, string $name, array $args, ?int $line): mixed
    {
        $a = $args[0] ?? null;
        $b = $args[1] ?? null;

        if (is_string($target)) {
            return match ($name) {
                'includes' => str_contains($target, self::toStr($a)),
                'startsWith' => str_starts_with($target, self::toStr($a)),
                'endsWith' => str_ends_with($target, self::toStr($a)),
                'toLowerCase', 'toLocaleLowerCase' => mb_strtolower($target),
                'toUpperCase', 'toLocaleUpperCase' => mb_strtoupper($target),
                'trim' => trim($target),
                'trimStart' => ltrim($target),
                'trimEnd' => rtrim($target),
                'split' => $a === null ? [$target] : ($a === '' ? mb_str_split($target) : explode(self::toStr($a), $target)),
                'indexOf' => ($p = mb_strpos($target, self::toStr($a))) === false ? -1 : $p,
                'lastIndexOf' => ($p = mb_strrpos($target, self::toStr($a))) === false ? -1 : $p,
                'slice', 'substring' => self::sliceString($target, $a, $b, $name === 'substring'),
                'replace' => ($p = strpos($target, self::toStr($a))) === false ? $target : substr_replace($target, self::toStr($b), $p, strlen(self::toStr($a))),
                'replaceAll' => str_replace(self::toStr($a), self::toStr($b), $target),
                'padStart' => self::pad($target, $a, $b, STR_PAD_LEFT),
                'padEnd' => self::pad($target, $a, $b, STR_PAD_RIGHT),
                'repeat' => str_repeat($target, max(0, min(1000, (int) self::toNum($a)))),
                'at' => mb_substr($target, (int) self::toNum($a), 1) ?: null,
                'charAt' => mb_substr($target, (int) self::toNum($a), 1),
                'concat' => $target . implode('', array_map(fn ($v) => self::toStr($v), $args)),
                'toString' => $target,
                default => $this->fail("String method .$name() is not supported", $line),
            };
        }

        if (is_int($target) || is_float($target)) {
            return match ($name) {
                'toFixed' => number_format((float) $target, max(0, min(20, (int) self::toNum($a ?? 0))), '.', ''),
                'toString' => self::toStr($target),
                default => $this->fail("Number method .$name() is not supported", $line),
            };
        }

        if (!is_array($target)) {
            $this->fail(".$name() cannot be used on " . self::typeOf($target), $line);
        }

        $list = array_values($target);
        $cb = fn () => $this->callback($a, $line);

        switch ($name) {
            case 'map':
                $f = $cb();

                return array_map(fn ($v, $i) => $f($v, $i), $list, array_keys($list));
            case 'filter':
                $f = $cb();

                return array_values(array_filter($list, fn ($v, $i) => self::truthy($f($v, $i)), ARRAY_FILTER_USE_BOTH));
            case 'find':
            case 'findIndex':
                $f = $cb();
                foreach ($list as $i => $v) {
                    if (self::truthy($f($v, $i))) {
                        return $name === 'find' ? $v : $i;
                    }
                }

                return $name === 'find' ? null : -1;
            case 'some':
            case 'every':
                $f = $cb();
                foreach ($list as $i => $v) {
                    $ok = self::truthy($f($v, $i));
                    if ($name === 'some' && $ok) {
                        return true;
                    }
                    if ($name === 'every' && !$ok) {
                        return false;
                    }
                }

                return $name === 'every';
            case 'forEach':
                $f = $cb();
                foreach ($list as $i => $v) {
                    $f($v, $i);
                }

                return null;
            case 'reduce':
                $f = $cb();
                $hasInit = count($args) > 1;
                $acc = $hasInit ? $b : ($list[0] ?? null);
                foreach (array_slice($list, $hasInit ? 0 : 1, null, true) as $i => $v) {
                    $acc = $f($acc, $v, $i);
                }

                return $acc;
            case 'flatMap':
                $f = $cb();
                $out = [];
                foreach ($list as $i => $v) {
                    $r = $f($v, $i);
                    array_push($out, ...(is_array($r) && array_is_list($r) ? $r : [$r]));
                }

                return $out;
            case 'includes':
                foreach ($list as $v) {
                    if (self::strictEquals($v, $a)) {
                        return true;
                    }
                }

                return false;
            case 'indexOf':
                foreach ($list as $i => $v) {
                    if (self::strictEquals($v, $a)) {
                        return $i;
                    }
                }

                return -1;
            case 'join':
                return implode($a === null ? ',' : self::toStr($a), array_map(fn ($v) => $v === null ? '' : self::toStr($v), $list));
            case 'slice':
                $count = count($list);
                $start = $a === null ? 0 : (int) self::toNum($a);
                $end = $b === null ? $count : (int) self::toNum($b);
                $start = $start < 0 ? max(0, $count + $start) : min($start, $count);
                $end = $end < 0 ? max(0, $count + $end) : min($end, $count);

                return array_slice($list, $start, max(0, $end - $start));
            case 'concat':
                foreach ($args as $more) {
                    $list = array_merge($list, is_array($more) && array_is_list($more) ? $more : [$more]);
                }

                return $list;
            case 'reverse':
                return array_reverse($list);
            case 'flat':
                $out = [];
                foreach ($list as $v) {
                    array_push($out, ...(is_array($v) && array_is_list($v) ? $v : [$v]));
                }

                return $out;
            case 'at':
                $i = (int) self::toNum($a);

                return $list[$i < 0 ? count($list) + $i : $i] ?? null;
            case 'sort':
                if ($a !== null) {
                    $f = $cb();
                    usort($list, fn ($x, $y) => (int) (self::toNum($f($x, $y)) <=> 0));
                } else {
                    usort($list, fn ($x, $y) => strcmp(self::toStr($x), self::toStr($y)));
                }

                return $list;
            case 'push':
            case 'unshift':
            case 'pop':
            case 'shift':
                return $this->mutate($list, $name, $args)[0];
            case 'toString':
                return implode(',', array_map(fn ($v) => self::toStr($v), $list));
        }

        $this->fail(".$name() is not a function", $line);
    }

    // ---- helpers ------------------------------------------------------------

    private function binary(string $op, mixed $l, mixed $r, ?int $line): mixed
    {
        switch ($op) {
            case '+':
                if (is_string($l) || is_string($r) || (is_array($l) || is_array($r))) {
                    return self::toStr($l) . self::toStr($r);
                }

                return self::num(self::toNum($l) + self::toNum($r));
            case '-':
                return self::num(self::toNum($l) - self::toNum($r));
            case '*':
                return self::num(self::toNum($l) * self::toNum($r));
            case '/':
                $d = self::toNum($r);
                if ($d == 0) {
                    return self::toNum($l) == 0 ? NAN : (self::toNum($l) > 0 ? INF : -INF);
                }

                return self::num(self::toNum($l) / $d);
            case '%':
                $d = self::toNum($r);

                return $d == 0 ? NAN : self::num(fmod(self::toNum($l), $d));
            case '**':
                return self::num(self::toNum($l) ** self::toNum($r));
            case '==':
            case '===':
                return self::strictEquals($l, $r);
            case '!=':
            case '!==':
                return !self::strictEquals($l, $r);
            case '<':
            case '>':
            case '<=':
            case '>=':
                $cmp = (is_string($l) && is_string($r)) ? strcmp($l, $r) : (self::toNum($l) <=> self::toNum($r));

                return match ($op) {
                    '<' => $cmp < 0,
                    '>' => $cmp > 0,
                    '<=' => $cmp <= 0,
                    '>=' => $cmp >= 0,
                };
            case 'in':
                return is_array($r) && array_key_exists(is_float($l) ? (int) $l : $l, $r);
            case 'instanceof':
                return false;
        }

        $this->fail("Unsupported operator $op", $line);
    }

    private function tick(): void
    {
        if (++$this->ops > $this->maxOps) {
            throw new ScriptError('Script too long to run (operation limit reached)');
        }
        if (($this->ops & 1023) === 0 && microtime(true) > $this->deadline) {
            throw new ScriptError('Script took too long (time limit reached)');
        }
    }

    private function fail(string $message, ?int $line): never
    {
        throw new ThrowSignal(['message' => $message], $line);
    }

    public static function truthy(mixed $v): bool
    {
        if (is_array($v) || is_object($v)) {
            return true;
        }
        if (is_float($v) && is_nan($v)) {
            return false;
        }

        return (bool) $v;
    }

    public static function strictEquals(mixed $a, mixed $b): bool
    {
        if ((is_int($a) || is_float($a)) && (is_int($b) || is_float($b))) {
            return $a == $b;
        }

        return $a === $b;
    }

    public static function toNum(mixed $v): int|float
    {
        if (is_int($v) || is_float($v)) {
            return $v;
        }
        if (is_bool($v)) {
            return (int) $v;
        }
        if ($v === null) {
            return 0;
        }
        if (is_string($v)) {
            $t = trim($v);
            if ($t === '') {
                return 0;
            }

            return is_numeric($t) ? self::num($t + 0) : NAN;
        }

        return NAN;
    }

    /** Integral floats become ints, so JSON shows 2 rather than 2.0. */
    public static function num(int|float $v): int|float
    {
        if (is_float($v) && is_finite($v) && floor($v) === $v && abs($v) < 9.0e15) {
            return (int) $v;
        }

        return $v;
    }

    public static function toStr(mixed $v): string
    {
        return match (true) {
            is_string($v) => $v,
            $v === null => 'null',
            is_bool($v) => $v ? 'true' : 'false',
            is_int($v) => (string) $v,
            is_float($v) => is_nan($v) ? 'NaN' : (is_infinite($v) ? ($v > 0 ? 'Infinity' : '-Infinity') : rtrim(rtrim(sprintf('%.10F', $v), '0'), '.')),
            is_array($v) => array_is_list($v) ? implode(',', array_map(fn ($x) => self::toStr($x), $v)) : self::json($v),
            default => '[function]',
        };
    }

    public static function typeOf(mixed $v): string
    {
        return match (true) {
            $v === null => 'undefined',
            is_bool($v) => 'boolean',
            is_int($v), is_float($v) => 'number',
            is_string($v) => 'string',
            is_array($v) => 'object',
            default => 'function',
        };
    }

    public static function json(mixed $v, mixed $indent = null): string
    {
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR;
        if ($indent) {
            $flags |= JSON_PRETTY_PRINT;
        }

        return (string) json_encode(self::plain($v), $flags);
    }

    /** Functions become null so results are always JSON. */
    public static function plain(mixed $v): mixed
    {
        if (is_array($v)) {
            return array_map(fn ($x) => self::plain($x), $v);
        }
        if (is_object($v)) {
            return null;
        }
        if (is_float($v) && !is_finite($v)) {
            return null;
        }

        return $v;
    }

    /** pick(list|object, ["a", "b.c"]) keeps only those fields. */
    public static function pick(mixed $value, array $fields): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_map(fn ($v) => self::pick($v, $fields), $value);
        }

        $out = [];
        foreach ($fields as $field) {
            $path = explode('.', self::toStr($field));
            $cur = $value;
            foreach ($path as $part) {
                $cur = is_array($cur) ? ($cur[$part] ?? null) : null;
            }
            $out[end($path)] = $cur;
        }

        return $out;
    }

    private static function sliceString(string $s, mixed $a, mixed $b, bool $substring): string
    {
        $len = mb_strlen($s);
        $start = $a === null ? 0 : (int) self::toNum($a);
        $end = $b === null ? $len : (int) self::toNum($b);
        if ($substring) {
            $start = max(0, $start);
            $end = max(0, $end);
            if ($start > $end) {
                [$start, $end] = [$end, $start];
            }
        } else {
            $start = $start < 0 ? max(0, $len + $start) : $start;
            $end = $end < 0 ? max(0, $len + $end) : $end;
        }

        return $end > $start ? mb_substr($s, $start, $end - $start) : '';
    }

    private static function pad(string $s, mixed $length, mixed $with, int $type): string
    {
        $length = min(10000, (int) self::toNum($length));

        return str_pad($s, $length, $with === null ? ' ' : (self::toStr($with) ?: ' '), $type);
    }

    /** Wraps an unexpected PHP failure inside the script engine. */
    public static function internal(Throwable $e): ScriptError
    {
        return new ScriptError('Internal script error: ' . $e->getMessage());
    }
}
