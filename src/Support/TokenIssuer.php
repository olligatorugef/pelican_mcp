<?php

namespace Xolli\PelicanMcp\Support;

use App\Models\User;
use Illuminate\Support\Str;
use Xolli\PelicanMcp\Models\McpClient;
use Xolli\PelicanMcp\Models\McpToken;

final class TokenIssuer
{
    public const PERSONAL_PREFIX = 'pmcp_';
    public const ACCESS_PREFIX = 'pmat_';
    public const REFRESH_PREFIX = 'pmrt_';

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    public static function random(string $prefix): string
    {
        return $prefix . Str::random(48);
    }

    /**
     * @param  string[]  $scopes
     * @param  int[]|null  $serverIds
     * @return array{0: McpToken, 1: string}
     */
    public static function personal(User $user, string $name, array $scopes, ?array $serverIds, ?\DateTimeInterface $expiresAt, array $disabledTools = []): array
    {
        $plain = self::random(self::PERSONAL_PREFIX);

        $token = McpToken::create([
            'user_id' => $user->id,
            'client_id' => null,
            'name' => $name,
            'token_prefix' => substr($plain, 0, 12),
            'access_token_hash' => self::hash($plain),
            'scopes' => array_values($scopes),
            'server_ids' => $serverIds ? array_values(array_map('intval', $serverIds)) : null,
            'disabled_tools' => $disabledTools ? array_values($disabledTools) : null,
            'access_expires_at' => $expiresAt,
        ]);

        return [$token, $plain];
    }

    /**
     * @param  string[]  $scopes
     * @param  int[]|null  $serverIds
     * @return array{token: McpToken, access_token: string, refresh_token: string}
     */
    public static function oauth(User $user, McpClient $client, array $scopes, ?array $serverIds, array $disabledTools = []): array
    {
        $access = self::random(self::ACCESS_PREFIX);
        $refresh = self::random(self::REFRESH_PREFIX);

        $token = McpToken::create([
            'user_id' => $user->id,
            'client_id' => $client->id,
            'name' => $client->name,
            'token_prefix' => substr($access, 0, 12),
            'access_token_hash' => self::hash($access),
            'refresh_token_hash' => self::hash($refresh),
            'scopes' => array_values($scopes),
            'server_ids' => $serverIds ? array_values(array_map('intval', $serverIds)) : null,
            'disabled_tools' => $disabledTools ? array_values($disabledTools) : null,
            'access_expires_at' => now()->addSeconds(self::accessTtl()),
            'refresh_expires_at' => now()->addDays(self::refreshTtlDays()),
        ]);

        return ['token' => $token, 'access_token' => $access, 'refresh_token' => $refresh];
    }

    /** @return array{access_token: string, refresh_token: string} */
    public static function rotate(McpToken $token): array
    {
        $access = self::random(self::ACCESS_PREFIX);
        $refresh = self::random(self::REFRESH_PREFIX);

        $token->forceFill([
            'token_prefix' => substr($access, 0, 12),
            'access_token_hash' => self::hash($access),
            'previous_refresh_token_hash' => $token->refresh_token_hash,
            'refresh_token_hash' => self::hash($refresh),
            'access_expires_at' => now()->addSeconds(self::accessTtl()),
            'refresh_expires_at' => now()->addDays(self::refreshTtlDays()),
            'refreshed_at' => now(),
        ])->save();

        return ['access_token' => $access, 'refresh_token' => $refresh];
    }

    /** Seconds during which the refresh token just replaced may still come back (a client retrying a lost answer). */
    public const REFRESH_REUSE_GRACE = 30;

    public static function accessTtl(): int
    {
        return max(60, (int) config('pelican-mcp.access_token_ttl', 3600));
    }

    public static function refreshTtlDays(): int
    {
        return max(1, (int) config('pelican-mcp.refresh_token_ttl_days', 30));
    }
}
