<?php

namespace Xolli\PelicanMcp\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Xolli\PelicanMcp\Support\Scopes;

class MetadataController extends Controller
{
    /** RFC 9728 OAuth Protected Resource Metadata. */
    public function protectedResource(): JsonResponse
    {
        return $this->json([
            'resource' => url('/mcp'),
            'authorization_servers' => [self::issuer()],
            'scopes_supported' => Scopes::all(),
            'bearer_methods_supported' => ['header'],
            'resource_name' => config('app.name', 'Pelican') . ' MCP',
            'resource_documentation' => url('/mcp-connections'),
        ]);
    }

    /** RFC 8414 OAuth Authorization Server Metadata (also served as openid-configuration for clients that only look there). */
    public function authorizationServer(): JsonResponse
    {
        return $this->json(array_filter([
            'issuer' => self::issuer(),
            'authorization_endpoint' => url('/mcp-authorize'),
            'token_endpoint' => url('/oauth/mcp/token'),
            'revocation_endpoint' => url('/oauth/mcp/revoke'),
            'registration_endpoint' => config('pelican-mcp.allow_dynamic_registration', true) ? url('/oauth/mcp/register') : null,
            'scopes_supported' => Scopes::all(),
            'response_types_supported' => ['code'],
            'response_modes_supported' => ['query'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none', 'client_secret_post', 'client_secret_basic'],
            'revocation_endpoint_auth_methods_supported' => ['none', 'client_secret_post', 'client_secret_basic'],
            'client_id_metadata_document_supported' => (bool) config('pelican-mcp.allow_client_metadata_documents', true),
            'authorization_response_iss_parameter_supported' => true,
            'service_documentation' => url('/mcp-connections'),
        ], fn ($v) => $v !== null));
    }

    public static function issuer(): string
    {
        return rtrim(url('/'), '/');
    }

    private function json(array $data): JsonResponse
    {
        return response()->json($data, 200, ['Cache-Control' => 'public, max-age=300'], JSON_UNESCAPED_SLASHES);
    }
}
