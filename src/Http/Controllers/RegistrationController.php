<?php

namespace Xolli\PelicanMcp\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Str;
use Xolli\PelicanMcp\Models\McpClient;
use Xolli\PelicanMcp\Support\RedirectUri;
use Xolli\PelicanMcp\Support\TokenIssuer;

/**
 * RFC 7591 Dynamic Client Registration.
 * Registering a client grants nothing: a user still has to sign in and approve it.
 */
class RegistrationController extends Controller
{
    public function register(Request $request): JsonResponse
    {
        if (!config('pelican-mcp.allow_dynamic_registration', true)) {
            return $this->error('invalid_request', 'Dynamic client registration is disabled on this panel.', 403);
        }

        $data = $request->json()->all() ?: $request->all();

        $redirects = $data['redirect_uris'] ?? null;
        if (!is_array($redirects) || $redirects === [] || count($redirects) > 10) {
            return $this->error('invalid_redirect_uri', 'redirect_uris must be a non-empty array.');
        }

        foreach ($redirects as $uri) {
            if (!is_string($uri) || !RedirectUri::isAcceptable($uri)) {
                return $this->error('invalid_redirect_uri', 'Redirect URI not allowed: ' . (is_string($uri) ? $uri : 'invalid'));
            }
        }

        $grantTypes = $data['grant_types'] ?? ['authorization_code', 'refresh_token'];
        if (!is_array($grantTypes) || array_diff($grantTypes, ['authorization_code', 'refresh_token']) !== []) {
            return $this->error('invalid_client_metadata', 'Only authorization_code and refresh_token grants are supported.');
        }

        $authMethod = $data['token_endpoint_auth_method'] ?? 'none';
        if (!in_array($authMethod, ['none', 'client_secret_post', 'client_secret_basic'], true)) {
            return $this->error('invalid_client_metadata', 'Unsupported token_endpoint_auth_method.');
        }

        $name = trim((string) ($data['client_name'] ?? 'MCP client'));
        $name = mb_substr(strip_tags($name), 0, 120) ?: 'MCP client';

        $secret = $authMethod === 'none' ? null : 'pmcs_' . Str::random(48);

        $client = McpClient::create([
            'id' => 'mcp_' . Str::lower(Str::random(32)),
            'name' => $name,
            'redirect_uris' => array_values($redirects),
            'secret_hash' => $secret ? TokenIssuer::hash($secret) : null,
            'client_uri' => $this->url($data['client_uri'] ?? null),
            'logo_uri' => $this->url($data['logo_uri'] ?? null),
            'registration_type' => 'dynamic',
            'registered_ip' => $request->ip(),
        ]);

        return response()->json(array_filter([
            'client_id' => $client->id,
            'client_id_issued_at' => $client->created_at->getTimestamp(),
            'client_secret' => $secret,
            'client_secret_expires_at' => $secret ? 0 : null,
            'client_name' => $client->name,
            'redirect_uris' => $client->redirect_uris,
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => $authMethod,
            'client_uri' => $client->client_uri,
            'logo_uri' => $client->logo_uri,
        ], fn ($v) => $v !== null), 201, ['Cache-Control' => 'no-store'], JSON_UNESCAPED_SLASHES);
    }

    private function url(mixed $value): ?string
    {
        return is_string($value) && str_starts_with($value, 'https://') && strlen($value) <= 2048 ? $value : null;
    }

    private function error(string $error, string $description, int $status = 400): JsonResponse
    {
        return response()->json(['error' => $error, 'error_description' => $description], $status);
    }
}
