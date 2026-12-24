<?php

namespace Xolli\PelicanMcp\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One row = one grant (an OAuth connection or a personal token).
 *
 * @property int $id
 * @property int $user_id
 * @property string|null $client_id
 * @property string $name
 * @property string $token_prefix
 * @property string $access_token_hash
 * @property string|null $refresh_token_hash
 * @property string|null $previous_refresh_token_hash
 * @property array<int, string> $scopes
 * @property array<int, string>|null $disabled_tools
 * @property array<int, int>|null $server_ids
 * @property \Carbon\Carbon|null $access_expires_at
 * @property \Carbon\Carbon|null $refresh_expires_at
 * @property \Carbon\Carbon|null $refreshed_at
 * @property \Carbon\Carbon|null $last_used_at
 * @property string|null $last_used_ip
 * @property \Carbon\Carbon|null $revoked_at
 * @property User $user
 * @property McpClient|null $client
 */
class McpToken extends Model
{
    protected $table = 'mcp_tokens';

    protected $guarded = [];

    protected $hidden = ['access_token_hash', 'refresh_token_hash', 'previous_refresh_token_hash'];

    protected function casts(): array
    {
        return [
            'scopes' => 'array',
            'server_ids' => 'array',
            'disabled_tools' => 'array',
            'access_expires_at' => 'datetime',
            'refresh_expires_at' => 'datetime',
            'refreshed_at' => 'datetime',
            'last_used_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(McpClient::class, 'client_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('revoked_at')->where(function (Builder $q) {
            $q->whereNull('refresh_expires_at')->orWhere('refresh_expires_at', '>', now());
        })->where(function (Builder $q) {
            // Personal tokens have no refresh token: their access expiry is their lifetime.
            $q->whereNotNull('refresh_token_hash')->orWhereNull('access_expires_at')->orWhere('access_expires_at', '>', now());
        });
    }

    public function isPersonal(): bool
    {
        return $this->client_id === null;
    }

    public function hasScope(string $scope): bool
    {
        return in_array($scope, $this->scopes ?? [], true);
    }

    /** False when the user turned this tool off for the connection. */
    public function allowsTool(string $name): bool
    {
        return !in_array($name, $this->disabled_tools ?? [], true);
    }

    public function allowsServerId(int $serverId): bool
    {
        return $this->server_ids === null || in_array($serverId, array_map('intval', $this->server_ids), true);
    }

    public function revoke(): void
    {
        $this->forceFill(['revoked_at' => now()])->save();
    }
}
