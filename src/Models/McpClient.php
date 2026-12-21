<?php

namespace Xolli\PelicanMcp\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $id
 * @property string $name
 * @property array<int, string> $redirect_uris
 * @property string|null $secret_hash
 * @property string|null $client_uri
 * @property string|null $logo_uri
 * @property string $registration_type
 * @property string|null $registered_ip
 * @property \Carbon\Carbon|null $last_used_at
 */
class McpClient extends Model
{
    protected $table = 'mcp_clients';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $guarded = [];

    protected $hidden = ['secret_hash'];

    protected function casts(): array
    {
        return [
            'redirect_uris' => 'array',
            'last_used_at' => 'datetime',
        ];
    }

    public function tokens(): HasMany
    {
        return $this->hasMany(McpToken::class, 'client_id');
    }

    public function isConfidential(): bool
    {
        return $this->secret_hash !== null;
    }

    /**
     * Exact match, except loopback redirects where any port is allowed (RFC 8252 §7.3).
     */
    public function allowsRedirect(string $uri): bool
    {
        foreach ($this->redirect_uris as $registered) {
            if (hash_equals($registered, $uri)) {
                return true;
            }

            $a = parse_url($registered);
            $b = parse_url($uri);
            if (!$a || !$b) {
                continue;
            }

            $loopback = ['127.0.0.1', 'localhost', '[::1]', '::1'];
            if (($a['scheme'] ?? '') === 'http' && ($b['scheme'] ?? '') === 'http'
                && in_array($a['host'] ?? '', $loopback, true) && ($a['host'] ?? '') === ($b['host'] ?? '')
                && ($a['path'] ?? '/') === ($b['path'] ?? '/')) {
                return true;
            }
        }

        return false;
    }
}
