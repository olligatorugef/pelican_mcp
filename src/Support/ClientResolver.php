<?php

namespace Xolli\PelicanMcp\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;
use Xolli\PelicanMcp\Models\McpClient;

/**
 * Finds an OAuth client: either a dynamically registered one (RFC 7591), or a
 * Client ID Metadata Document, where the client_id is an https URL serving its metadata.
 */
final class ClientResolver
{
    public static function find(?string $clientId): ?McpClient
    {
        if ($clientId === null || $clientId === '' || strlen($clientId) > 191) {
            return null;
        }

        if (str_starts_with($clientId, 'https://')) {
            return self::fromMetadataDocument($clientId);
        }

        return McpClient::find($clientId);
    }

    private static function fromMetadataDocument(string $url): ?McpClient
    {
        if (!config('pelican-mcp.allow_client_metadata_documents', true) || !self::isSafeUrl($url)) {
            return null;
        }

        $doc = Cache::remember('pelican-mcp:cimd:' . sha1($url), now()->addHour(), function () use ($url) {
            try {
                $response = Http::timeout(5)->connectTimeout(3)->withoutRedirecting()
                    ->accept('application/json')->get($url);

                if (!$response->successful() || strlen($response->body()) > 10240) {
                    return null;
                }

                return $response->json();
            } catch (Throwable) {
                return null;
            }
        });

        if (!is_array($doc) || ($doc['client_id'] ?? null) !== $url || empty($doc['redirect_uris']) || !is_array($doc['redirect_uris'])) {
            return null;
        }

        $redirects = array_values(array_filter($doc['redirect_uris'], fn ($u) => is_string($u) && RedirectUri::isAcceptable($u)));
        if ($redirects === []) {
            return null;
        }

        return McpClient::updateOrCreate(['id' => $url], [
            'name' => mb_substr((string) ($doc['client_name'] ?? parse_url($url, PHP_URL_HOST)), 0, 120),
            'redirect_uris' => $redirects,
            'client_uri' => is_string($doc['client_uri'] ?? null) ? $doc['client_uri'] : null,
            'logo_uri' => is_string($doc['logo_uri'] ?? null) ? $doc['logo_uri'] : null,
            'registration_type' => 'metadata',
        ]);
    }

    /** Refuse URLs pointing at private networks (SSRF). */
    private static function isSafeUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (($parts['scheme'] ?? null) !== 'https' || empty($parts['host']) || empty($parts['path']) || $parts['path'] === '/') {
            return false;
        }

        $ips = gethostbynamel($parts['host']) ?: [];
        if ($ips === []) {
            return false;
        }

        foreach ($ips as $ip) {
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return false;
            }
        }

        return true;
    }
}
