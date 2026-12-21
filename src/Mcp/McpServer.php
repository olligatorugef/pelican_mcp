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

    public function __construct(private readonly ToolRegistry $registry) {}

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
                'tools/list' => ['tools' => array_map(fn (Tool $t) => $t->toArray(), $this->registry->available($ctx))],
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
                'version' => '1.0.0',
            ],
            'instructions' => "You are connected to the Pelican game server panel \"" . config('app.name', 'Pelican') . "\" as user \"{$ctx->user->username}\". "
                . "Granted scopes: $scopes. Access is limited to $restricted. "
                . 'Start with list_servers to find server ids (the 8 character "id" field). '
                . 'Destructive actions (delete, kill, reinstall, restore) cannot be undone: confirm with the user first. '
                . 'If a tool says a scope or permission is missing, tell the user to reconnect and grant it, or to ask the server owner.',
        ];
    }

    private function callTool(array $params, ToolContext $ctx): array
    {
        $name = (string) ($params['name'] ?? '');
        $args = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];

        $tool = $this->registry->find($name);
        if (!$tool) {
            throw new JsonRpcException(-32602, "Unknown tool: $name");
        }

        if (!$ctx->hasScope($tool->scope)) {
            return $this->toolError("This connection was not granted the \"{$tool->scope}\" scope required by $name. Ask the user to reconnect and allow it.");
        }

        if ($tool->visible && !($tool->visible)($ctx)) {
            return $this->toolError("Your panel account is not allowed to use $name.");
        }

        foreach ($tool->required as $field) {
            if (!array_key_exists($field, $args) || $args[$field] === null || $args[$field] === '') {
                return $this->toolError("Missing required argument \"$field\".");
            }
        }

        try {
            $result = $ctx->withoutTenant(fn () => ($tool->handler)($args, $ctx));
        } catch (ToolException|DisplayException $e) {
            return $this->toolError($e->getMessage());
        } catch (ValidationException $e) {
            return $this->toolError('Invalid input: ' . implode(' ', $e->validator->errors()->all()));
        } catch (AuthorizationException) {
            return $this->toolError('Your panel account is not allowed to do this.');
        } catch (ModelNotFoundException) {
            return $this->toolError('The requested item was not found.');
        } catch (ConnectionException) {
            return $this->toolError('The node (Wings daemon) hosting this server could not be reached.');
        } catch (RequestException $e) {
            $status = $e->response->status();
            $detail = $e->response->json('errors.0.detail') ?? $e->response->json('error') ?? '';

            return $this->toolError("The node returned HTTP $status" . ($detail ? ": $detail" : '.') . ($status === 502 ? ' (is the server running?)' : ''));
        } catch (HttpExceptionInterface $e) {
            return $this->toolError($e->getMessage() ?: 'Request refused (HTTP ' . $e->getStatusCode() . ').');
        } catch (Throwable $e) {
            Log::warning('[pelican-mcp] tool ' . $name . ' failed: ' . $e->getMessage(), ['exception' => $e]);

            return $this->toolError('Unexpected error while running ' . $name . ': ' . class_basename($e) . ' — ' . $e->getMessage());
        }

        if (is_string($result)) {
            return ['content' => [['type' => 'text', 'text' => $result]], 'isError' => false];
        }

        $json = json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

        $response = ['content' => [['type' => 'text', 'text' => $json]], 'isError' => false];
        if (is_array($result) && !array_is_list($result)) {
            $response['structuredContent'] = $result;
        }

        return $response;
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
