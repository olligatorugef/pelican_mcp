<?php

namespace Xolli\PelicanMcp\Mcp;

use Throwable;
use Xolli\PelicanMcp\Mcp\Script\Interpreter;
use Xolli\PelicanMcp\Mcp\Script\Parser;
use Xolli\PelicanMcp\Mcp\Script\ScriptError;
use Xolli\PelicanMcp\Mcp\Script\ThrowSignal;

/**
 * Compact mode: three tools instead of one per action.
 *  - search:  find panel functions and their arguments (only when needed),
 *  - query:   run a read-only script (safe to auto-approve),
 *  - execute: run a script that may change things.
 * Scripts chain many calls in one round trip and return only what the model asks for,
 * which saves most of the tokens spent on tool definitions and large results.
 */
final class CompactTools
{
    public const SEARCH = 'search';

    public const QUERY = 'query';

    public const EXECUTE = 'execute';

    private const LANGUAGE = 'JavaScript subset: let/const, if/else, for...of, for, while, try/catch, arrow functions, '
        . 'template strings, spread, ?. and ??. Array/string methods (map, filter, find, some, sort, slice, join, includes, '
        . 'split, toFixed...), Math, JSON, Object.keys/values/entries. Extra: pick(list, ["id","name"]) keeps fields, '
        . 'sum(list, x => x.n), wait(seconds), print(...). Panel functions are called synchronously with one object '
        . 'argument: list_servers({}) (returns an array of servers with id, name, state...), read_console({server: "abcd1234", lines: 50}) (await is optional). '
        . 'A failed call throws {message} (catch it with try/catch). Return only the fields you need.';

    public function __construct(
        private readonly ToolRegistry $registry,
        private readonly McpServer $server,
    ) {}

    /** @return Tool[] */
    public function available(ToolContext $ctx): array
    {
        $available = $this->registry->available($ctx);
        $hasRead = false;
        $hasWrite = false;
        foreach ($available as $tool) {
            $tool->readOnly ? $hasRead = true : $hasWrite = true;
        }

        $groups = $this->groupedNames($available);
        $tools = [];

        $tools[] = new Tool(
            name: self::SEARCH,
            title: 'Search panel functions',
            description: "Look up the panel functions usable in query/execute scripts and their arguments. Functions you can use:\n$groups\n"
                . 'Call search only when you need argument details: query is a function name or words (e.g. "backup", "read_console").',
            scope: '',
            properties: ['query' => ['type' => 'string', 'description' => 'Function name or words. Empty lists everything with arguments.']],
            required: [],
            handler: fn (array $a, ToolContext $c) => $this->search((string) ($a['query'] ?? ''), $c),
            readOnly: true,
            idempotent: true,
        );

        if ($hasRead) {
            $tools[] = new Tool(
                name: self::QUERY,
                title: 'Read from the panel (script)',
                description: 'Run a read-only script against the panel: only functions that change nothing are allowed. '
                    . self::LANGUAGE . ' Example: const s = list_servers({}); return s.filter(x => x.state != "running").map(x => x.name)',
                scope: '',
                properties: ['code' => ['type' => 'string', 'description' => 'Script. Its "return" value (or last expression) is the result.']],
                required: ['code'],
                handler: fn (array $a, ToolContext $c) => $this->runScript((string) $a['code'], $c, readOnly: true),
                readOnly: true,
                idempotent: true,
            );
        }

        if ($hasWrite) {
            $tools[] = new Tool(
                name: self::EXECUTE,
                title: 'Act on the panel (script)',
                description: 'Run a script that may change things (power, console commands, files, backups, settings...). '
                    . 'Same language as query; use query for reads. Destructive actions (kill, delete, reinstall, restore) cannot be undone: confirm with the user first. '
                    . 'Example: for (const s of list_servers({})) if (s.state == "offline") power_action({server: s.id, signal: "start"})',
                scope: '',
                properties: ['code' => ['type' => 'string', 'description' => 'Script. Its "return" value (or last expression) is the result.']],
                required: ['code'],
                handler: fn (array $a, ToolContext $c) => $this->runScript((string) $a['code'], $c, readOnly: false),
                destructive: true,
            );
        }

        return $tools;
    }

    /** One line per scope: "servers:read: list_servers, get_server, ...". */
    private function groupedNames(array $tools): string
    {
        $byScope = [];
        foreach ($tools as $tool) {
            $byScope[$tool->scope][] = $tool->name;
        }

        return implode("\n", array_map(fn ($scope, $names) => "$scope: " . implode(', ', $names), array_keys($byScope), $byScope));
    }

    private function search(string $query, ToolContext $ctx): string
    {
        $tools = $this->registry->available($ctx);
        $query = mb_strtolower(trim($query));

        if ($query !== '') {
            $words = preg_split('/[\s,]+/', $query) ?: [];
            $scored = [];
            foreach ($tools as $tool) {
                $haystack = mb_strtolower($tool->name . ' ' . $tool->title . ' ' . $tool->description . ' ' . implode(' ', array_keys($tool->properties)));
                $score = $tool->name === $query ? 100 : 0;
                foreach ($words as $word) {
                    if ($word !== '' && str_contains($haystack, $word)) {
                        $score += str_contains($tool->name, $word) ? 3 : 1;
                    }
                }
                if ($score > 0) {
                    $scored[] = [$score, $tool];
                }
            }
            usort($scored, fn ($a, $b) => $b[0] <=> $a[0]);
            $tools = array_column(array_slice($scored, 0, 8), 1);

            if ($tools === []) {
                $hidden = array_filter($this->registry->all(), fn (Tool $t) => str_contains($t->name, $query) && !$ctx->allows($t));

                return "No usable function matches \"$query\"." . ($hidden !== []
                    ? ' Matching functions exist but this connection may not use them: ' . implode(', ', array_map(fn (Tool $t) => $ctx->hasScope($t->scope) ? "{$t->name} (turned off by the user)" : "{$t->name} (needs the {$t->scope} scope)", $hidden)) . '.'
                    : ' Call search with an empty query to list everything.');
            }
        }

        return implode("\n\n", array_map(fn (Tool $t) => self::signature($t), $tools));
    }

    /** Short text signature: name(arg, opt?) — description, then one line per argument. */
    public static function signature(Tool $tool): string
    {
        $args = [];
        $lines = [];
        foreach ($tool->properties as $name => $schema) {
            $required = in_array($name, $tool->required, true);
            $args[] = $name . ($required ? '' : '?');

            $type = $schema['type'] ?? 'any';
            if ($type === 'array') {
                $type = ($schema['items']['type'] ?? 'any') . '[]';
            }
            if (isset($schema['enum'])) {
                $type = implode('|', array_map(fn ($v) => json_encode($v), $schema['enum']));
            }
            $lines[] = "  $name: $type" . (empty($schema['description']) ? '' : ' — ' . $schema['description']);
        }

        $flags = $tool->readOnly ? 'read' : ($tool->destructive ? 'destructive' : 'write');

        return "{$tool->name}(" . implode(', ', $args) . ") [$flags] — {$tool->description}" . ($lines ? "\n" . implode("\n", $lines) : '');
    }

    private function runScript(string $code, ToolContext $ctx, bool $readOnly): mixed
    {
        $allowed = [];
        foreach ($this->registry->all() as $tool) {
            if ($tool->visible && !($tool->visible)($ctx)) {
                continue;
            }
            $allowed[$tool->name] = $ctx->hasScope($tool->scope)
                ? "The user turned {$tool->name} off for this connection."
                : "{$tool->name} needs the \"{$tool->scope}\" scope, which this connection was not granted. Ask the user to reconnect and allow it.";
        }
        foreach ($this->registry->available($ctx) as $tool) {
            $allowed[$tool->name] = !$readOnly || $tool->readOnly;
        }

        $interpreter = new Interpreter(
            tools: $allowed,
            invoke: function (string $name, array $args) use ($ctx) {
                $result = $this->server->runTool($this->registry->find($name), $args, $ctx);

                // In scripts list_servers returns the array itself, as models expect.
                return $name === 'list_servers' && is_array($result) && isset($result['servers']) ? $result['servers'] : $result;
            },
            maxToolCalls: (int) config('pelican-mcp.script_max_calls', 50),
            otherModeHint: $readOnly ? 'Use the execute tool for actions.' : '',
        );

        try {
            $result = $interpreter->run(Parser::program($code));
        } catch (ThrowSignal $e) {
            throw new ToolException(self::failure('Error' . ($e->scriptLine ? " (line {$e->scriptLine})" : '') . ': ' . $e->getMessage(), $interpreter));
        } catch (ScriptError $e) {
            throw new ToolException(self::failure($e->getMessage(), $interpreter));
        } catch (ToolException $e) {
            throw $e;
        } catch (Throwable $e) {
            report($e);
            throw new ToolException(self::failure('Internal error: ' . $e->getMessage(), $interpreter));
        }

        $result = self::compact(Interpreter::plain($result));
        if ($interpreter->logs === []) {
            return $result ?? 'null';
        }

        return ['result' => $result, 'logs' => $interpreter->logs];
    }

    /** Error text, plus which calls already ran (so the model knows what changed). */
    private static function failure(string $message, Interpreter $interpreter): string
    {
        $done = array_filter($interpreter->calls, fn ($c) => $c['ok']);
        if ($done !== []) {
            $message .= "\nCalls that completed before the error: " . implode(', ', array_map(fn ($c) => $c['tool'], $done));
        }
        if ($interpreter->logs !== []) {
            $message .= "\nLogs:\n" . implode("\n", array_slice($interpreter->logs, -20));
        }

        return $message;
    }

    /** Drop null fields recursively: they cost tokens and carry nothing. */
    public static function compact(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $isList = array_is_list($value);
        $out = [];
        foreach ($value as $k => $v) {
            if ($v === null && !$isList) {
                continue;
            }
            $out[$k] = self::compact($v);
        }

        return $out;
    }
}
