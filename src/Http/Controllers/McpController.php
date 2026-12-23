<?php

namespace Xolli\PelicanMcp\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Xolli\PelicanMcp\Mcp\McpServer;
use Xolli\PelicanMcp\Mcp\ToolContext;

/**
 * MCP Streamable HTTP transport. Every request is answered with a single JSON body;
 * the server never opens an SSE stream (allowed by the spec), which keeps PHP-FPM happy.
 */
class McpController extends Controller
{
    public function __construct(private readonly McpServer $server) {}

    public function post(Request $request): JsonResponse|Response
    {
        $payload = json_decode($request->getContent(), true);

        if (!is_array($payload)) {
            return response()->json(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32700, 'message' => 'Parse error']], 400);
        }

        // Tool layout: ?tools=compact|full|all on the URL, else the panel default.
        $mode = (string) ($request->query('tools') ?: config('pelican-mcp.tool_mode', 'compact'));
        if (!in_array($mode, ['compact', 'full', 'all'], true)) {
            $mode = 'compact';
        }

        $ctx = new ToolContext($request->user(), $request->attributes->get('mcp_token'), $mode);

        $isBatch = array_is_list($payload) && $payload !== [];
        $messages = $isBatch ? $payload : [$payload];

        $responses = [];
        foreach ($messages as $message) {
            if (!is_array($message)) {
                $responses[] = ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32600, 'message' => 'Invalid Request']];
                continue;
            }

            $response = $this->server->handle($message, $ctx);
            if ($response !== null) {
                $responses[] = $response;
            }
        }

        if ($responses === []) {
            return response('', 202);
        }

        $headers = ['Cache-Control' => 'no-store'];
        if ($version = $request->header('MCP-Protocol-Version')) {
            $headers['MCP-Protocol-Version'] = $version;
        }

        return response()->json($isBatch ? $responses : $responses[0], 200, $headers, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /** No server-initiated stream is offered. */
    public function get(): Response
    {
        return response('', 405, ['Allow' => 'POST, DELETE']);
    }

    /** Stateless server: nothing to terminate. */
    public function delete(): Response
    {
        return response('', 204);
    }
}
