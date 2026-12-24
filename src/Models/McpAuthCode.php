<?php

namespace Xolli\PelicanMcp\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property string $code_hash
 * @property string $client_id
 * @property int $user_id
 * @property array<int, string> $scopes
 * @property array<int, int>|null $server_ids
 * @property string $redirect_uri
 * @property string $code_challenge
 * @property string|null $resource
 * @property \Carbon\Carbon $expires_at
 */
class McpAuthCode extends Model
{
    protected $table = 'mcp_auth_codes';

    protected $primaryKey = 'code_hash';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'scopes' => 'array',
            'server_ids' => 'array',
            'disabled_tools' => 'array',
            'expires_at' => 'datetime',
        ];
    }
}
