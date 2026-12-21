<?php

namespace Xolli\PelicanMcp\Support;

final class RedirectUri
{
    /**
     * https anywhere, http only on loopback, or a private-use scheme for native apps (e.g. cursor://).
     * Never javascript:, data:, file: and the like.
     */
    public static function isAcceptable(string $uri): bool
    {
        if (strlen($uri) > 2048 || str_contains($uri, '#')) {
            return false;
        }

        $parts = parse_url($uri);
        $scheme = strtolower($parts['scheme'] ?? '');

        if ($scheme === 'https') {
            return !empty($parts['host']);
        }

        if ($scheme === 'http') {
            return in_array($parts['host'] ?? '', ['127.0.0.1', 'localhost', '[::1]', '::1'], true);
        }

        if (in_array($scheme, ['javascript', 'data', 'file', 'vbscript', 'about', 'blob', 'ftp', 'ws', 'wss', ''], true)) {
            return false;
        }

        // Private-use URI scheme (RFC 8252 §7.1), e.g. cursor://, vscode://, com.example.app:/
        return (bool) preg_match('/^[a-z][a-z0-9+.\-]*$/', $scheme);
    }

    /** @param array<string, string> $params */
    public static function withParams(string $uri, array $params): string
    {
        return $uri . (str_contains($uri, '?') ? '&' : '?') . http_build_query($params);
    }
}
