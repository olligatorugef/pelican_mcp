<?php

namespace Xolli\PelicanMcp\Support;

use App\Events\User\PasswordChanged;
use App\Models\Subuser;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Support\Facades\Event;
use Xolli\PelicanMcp\Models\McpToken;

/**
 * Ends MCP connections as soon as the access behind them goes away, instead of
 * waiting for each call to be refused.
 */
final class McpRevocation
{
    private static bool $registered = false;

    public static function register(): void
    {
        if (self::$registered) {
            return;
        }
        self::$registered = true;

        // New password: apps signed in with the old one must sign in again (like panel sessions).
        Event::listen([PasswordChanged::class, PasswordReset::class], function (PasswordChanged|PasswordReset $event) {
            if ($event->user?->id) {
                self::revokeOAuthConnections((int) $event->user->id);
            }
        });

        // Removed from a server: connections limited to that server lose it.
        Subuser::deleted(fn (Subuser $subuser) => self::forgetServer((int) $subuser->user_id, (int) $subuser->server_id));
    }

    public static function revokeOAuthConnections(int $userId): int
    {
        return McpToken::query()
            ->where('user_id', $userId)
            ->whereNotNull('client_id')
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now()]);
    }

    /** Takes a server out of the user's server limited connections; one left with none is revoked. */
    public static function forgetServer(int $userId, int $serverId): void
    {
        McpToken::query()
            ->where('user_id', $userId)
            ->whereNull('revoked_at')
            ->whereNotNull('server_ids')
            ->get()
            ->each(function (McpToken $token) use ($serverId) {
                $ids = array_map('intval', $token->server_ids ?? []);
                if (!in_array($serverId, $ids, true)) {
                    return;
                }

                $left = array_values(array_diff($ids, [$serverId]));
                $left === []
                    ? $token->forceFill(['server_ids' => [], 'revoked_at' => now()])->save()
                    : $token->forceFill(['server_ids' => $left])->save();
            });
    }
}
