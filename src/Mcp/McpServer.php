<?php

namespace Xolli\PelicanMcp\Mcp;

use App\Exceptions\DisplayException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * JSON-RPC 2.0 dispatcher implementing the MCP server side (tools capability).
 */
final class McpServer
{
    public const SUPPORTED_VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'];

    private ?CompactTools $compact = null;

    public function __construct(private readonly ToolRegistry $registry) {}

    private function compactTools(): CompactTools
    {
        return $this->compact ??= new CompactTools($this->registry, $this);
    }

    /**
     * Tools listed for this connection:
     *  compact = search/query/execute only, full = one tool per action, all = both.
     *
     * @return Tool[]
     */
    public function listedTools(ToolContext $ctx): array
    {
        return match ($ctx->mode) {
            'full' => $this->registry->available($ctx),
            'all' => array_merge($this->compactTools()->available($ctx), $this->registry->available($ctx)),
            default => $this->compactTools()->available($ctx),
        };
    }

    /**
     * @param  array<string, mixed>  $message
     * @return array<string, mixed>|null null for notifications
     */
    public function handle(array $message, ToolContext $ctx): ?array
    {
        $id = $message['id'] ?? null;
        $method = $message['method'] ?? null;
        $isNotification = !array_key_exists('id', $message);

        if (($message['jsonrpc'] ?? null) !== '2.0' || !is_string($method)) {
            // A response sent by the client (we never send requests) is simply ignored.
            if (array_key_exists('result', $message) || array_key_exists('error', $message)) {
                return null;
            }

            return $this->error($id, -32600, 'Invalid Request');
        }

        $params = is_array($message['params'] ?? null) ? $message['params'] : [];

        try {
            $result = match ($method) {
                'initialize' => $this->initialize($params, $ctx),
                'ping' => new \stdClass(),
                'tools/list' => ['tools' => array_map(fn (Tool $t) => $t->toArray(), $this->listedTools($ctx))],
                'tools/call' => $this->callTool($params, $ctx),
                'resources/list' => ['resources' => []],
                'resources/templates/list' => ['resourceTemplates' => []],
                'prompts/list' => ['prompts' => []],
                'logging/setLevel' => new \stdClass(),
                'completion/complete' => ['completion' => ['values' => [], 'hasMore' => false]],
                default => str_starts_with($method, 'notifications/') ? null : throw new JsonRpcException(-32601, "Method not found: $method"),
            };
        } catch (JsonRpcException $e) {
            return $isNotification ? null : $this->error($id, $e->getCode(), $e->getMessage());
        }

        if ($isNotification) {
            return null;
        }

        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    private function initialize(array $params, ToolContext $ctx): array
    {
        $requested = (string) ($params['protocolVersion'] ?? '');
        $version = in_array($requested, self::SUPPORTED_VERSIONS, true) ? $requested : self::SUPPORTED_VERSIONS[0];

        $scopes = implode(', ', $ctx->token->scopes ?: ['none']);
        $restricted = $ctx->token->server_ids === null ? 'all of their servers' : count($ctx->token->server_ids) . ' selected server(s)';

        return [
            'protocolVersion' => $version,
            'capabilities' => [
                'tools' => ['listChanged' => false],
                'resources' => new \stdClass(),
                'prompts' => new \stdClass(),
                'logging' => new \stdClass(),
            ],
            'serverInfo' => [
                'name' => 'pelican-mcp',
                'title' => config('app.name', 'Pelican') . ' (Pelican Panel)',
                'version' => '1.2.2',
            ],
            'instructions' => "You are connected to the Pelican game server panel \"" . config('app.name', 'Pelican') . "\" as user \"{$ctx->user->username}\". "
                . "Granted scopes: $scopes. Access is limited to $restricted. "
                . ($ctx->mode === 'full'
                    ? 'Start with list_servers to find server ids (the 8 character "id" field). '
                    : 'Use the query tool to read and execute to act: one script can chain many panel functions and should return only what is needed. Server ids are the 8 character "id" field of list_servers. ')
                . 'Destructive actions (delete, kill, reinstall, restore) cannot be undone: confirm with the user first. '
                . 'If a tool says a scope or permission is missing, tell the user to reconnect and grant it, or to ask the server owner.',
        ];
    }

    private function callTool(array $params, ToolContext $ctx): array
    {
        $name = (string) ($params['name'] ?? '');
        $args = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];

        $compact = null;
        foreach ($this->compactTools()->available($ctx) as $candidate) {
            if ($candidate->name === $name) {
                $compact = $candidate;
            }
        }

        $tool = $compact ?? $this->registry->find($name);
        if (!$tool) {
            throw new JsonRpcException(-32602, "Unknown tool: $name");
        }

        try {
            $result = $compact
                ? $this->guard($name, fn () => ($compact->handler)($this->checkArgs($compact, $args), $ctx))
                : $this->runTool($tool, $args, $ctx);
        } catch (ToolException $e) {
            return $this->toolError($e->getMessage());
        }

        if (is_string($result)) {
            return ['content' => [['type' => 'text', 'text' => $result]], 'isError' => false];
        }

        // Compact mode returns minified JSON: indentation alone can cost a third of the tokens.
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | ($compact || $ctx->mode !== 'full' ? 0 : JSON_PRETTY_PRINT);
        $json = (string) json_encode($result, $flags | JSON_PARTIAL_OUTPUT_ON_ERROR);

        $max = (int) config('pelican-mcp.max_result_chars', 60000);
        if ($max > 0 && strlen($json) > $max) {
            $json = mb_strcut($json, 0, $max) . "\n[truncated: result was " . strlen($json) . ' characters. Return fewer fields or items.]';

            return ['content' => [['type' => 'text', 'text' => $json]], 'isError' => false];
        }

        $response = ['content' => [['type' => 'text', 'text' => $json]], 'isError' => false];
        if (!$compact && $ctx->mode === 'full' && is_array($result) && !array_is_list($result)) {
            $response['structuredContent'] = $result;
        }

        return $response;
    }

    /**
     * Run one panel tool with every check (scope, account permission, arguments).
     * Used by direct tool calls and by scripts. Throws ToolException with a readable message.
     */
    public function runTool(Tool $tool, array $args, ToolContext $ctx): mixed
    {
        $name = $tool->name;

        if (!$ctx->hasScope($tool->scope)) {
            throw new ToolException("This connection was not granted the \"{$tool->scope}\" scope required by $name. Ask the user to reconnect and allow it.");
        }

        if (!$ctx->token->allowsTool($name)) {
            throw new ToolException("The user turned $name off for this connection. They can turn it back on in AI connections → Edit permissions.");
        }

        if ($tool->visible && !($tool->visible)($ctx)) {
            throw new ToolException("Your panel account is not allowed to use $name.");
        }

        $args = $this->checkArgs($tool, $args);

        return $this->guard($name, fn () => $ctx->withoutTenant(fn () => ($tool->handler)($args, $ctx)));
    }

    /** Required arguments present, no unknown ones (a typo would otherwise be silently ignored). */
    private function checkArgs(Tool $tool, array $args): array
    {
        foreach ($tool->required as $field) {
            if (!array_key_exists($field, $args) || $args[$field] === null || $args[$field] === '') {
                throw new ToolException("{$tool->name}: missing required argument \"$field\". Signature: " . strtok(CompactTools::signature($tool), "\n"));
            }
        }

        $unknown = array_diff(array_keys($args), array_keys($tool->properties));
        if ($unknown !== []) {
            throw new ToolException("{$tool->name}: unknown argument \"" . implode('", "', $unknown) . '". Signature: ' . strtok(CompactTools::signature($tool), "\n"));
        }

        return $args;
    }

    /** Turn every failure into a ToolException with a message the model can act on. */
    private function guard(string $name, callable $callback): mixed
    {
        try {
            return $callback();
        } catch (ToolException $e) {
            throw $e;
        } catch (DisplayException $e) {
            throw new ToolException($e->getMessage());
        } catch (ValidationException $e) {
            throw new ToolException("$name: invalid input: " . implode(' ', $e->validator->errors()->all()));
        } catch (AuthorizationException) {
            throw new ToolException("$name: your panel account is not allowed to do this.");
        } catch (ModelNotFoundException) {
            throw new ToolException("$name: the requested item was not found.");
        } catch (ConnectionException) {
            throw new ToolException("$name: the node (Wings daemon) hosting this server could not be reached.");
        } catch (RequestException $e) {
            $status = $e->response->status();
            $detail = $e->response->json('errors.0.detail') ?? $e->response->json('error') ?? '';

            throw new ToolException("$name: the node returned HTTP $status" . ($detail ? ": $detail" : '.') . ($status === 502 ? ' (is the server running?)' : ''));
        } catch (HttpExceptionInterface $e) {
            throw new ToolException("$name: " . ($e->getMessage() ?: 'request refused (HTTP ' . $e->getStatusCode() . ').'));
        } catch (Throwable $e) {
            Log::warning('[pelican-mcp] tool ' . $name . ' failed: ' . $e->getMessage(), ['exception' => $e]);

            throw new ToolException('Unexpected error while running ' . $name . ': ' . class_basename($e) . ' — ' . $e->getMessage());
        }
    }

    private function toolError(string $message): array
    {
        return ['content' => [['type' => 'text', 'text' => $message]], 'isError' => true];
    }

    private function error(mixed $id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }
}
