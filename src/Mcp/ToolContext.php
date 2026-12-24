<?php

namespace Xolli\PelicanMcp\Mcp;

use App\Enums\SubuserPermission;
use App\Exceptions\Http\Server\ServerStateConflictException;
use App\Facades\LogTarget;
use App\Models\Server;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Builder;
use Xolli\PelicanMcp\Models\McpToken;

final class ToolContext
{
    public function __construct(
        public readonly User $user,
        public readonly McpToken $token,
        public readonly string $mode = 'compact',
    ) {}

    public function hasScope(string $scope): bool
    {
        return $this->token->hasScope($scope);
    }

    /** The connection has the tool's scope and the user did not turn the tool off. */
    public function allows(Tool $tool): bool
    {
        return $this->token->hasScope($tool->scope) && $this->token->allowsTool($tool->name);
    }

    /** Servers the user can access AND the token is allowed to touch. */
    public function servers(): Builder
    {
        $query = $this->user->accessibleServers();

        if ($this->token->server_ids !== null) {
            $query->whereIn('servers.id', array_map('intval', $this->token->server_ids));
        }

        return $query;
    }

    /**
     * Resolve a server by short id, uuid, numeric id or exact name, then enforce
     * the token restriction, the user's real permission and the server state.
     */
    public function server(mixed $identifier, ?SubuserPermission $permission = null, bool $requireReady = true): Server
    {
        $identifier = trim((string) $identifier);
        if ($identifier === '') {
            throw new ToolException('The "server" argument is required. Use list_servers to find server ids.');
        }

        $server = $this->servers()
            ->where(function (Builder $q) use ($identifier) {
                $q->where('servers.uuid_short', $identifier)->orWhere('servers.uuid', $identifier)->orWhere('servers.name', $identifier);
                if (ctype_digit($identifier)) {
                    $q->orWhere('servers.id', (int) $identifier);
                }
            })
            ->first();

        if (!$server) {
            throw new ToolException("Server \"$identifier\" not found, or this connection is not allowed to access it. Use list_servers.");
        }

        // Same rule as the client API: owner, subuser, or an admin who may view it.
        if ($server->owner_id !== $this->user->id && $this->user->cannot('view', $server) && $this->user->cannot('update', $server)
            && !$server->subusers->contains('user_id', $this->user->id)) {
            throw new ToolException("Server \"$identifier\" not found.");
        }

        if ($permission !== null && !$this->user->can($permission, $server)) {
            throw new ToolException("Your panel account lacks the \"{$permission->value}\" permission on server \"{$server->name}\".");
        }

        if ($requireReady) {
            try {
                $server->validateCurrentState();
            } catch (ServerStateConflictException $e) {
                throw new ToolException('Server "' . $server->name . '" is not available right now: ' . $e->getMessage());
            }
        }

        // Attribute activity log entries to this server.
        LogTarget::setSubject($server);

        return $server;
    }

    /** Run without a Filament tenant scope (tools work across servers). */
    public function withoutTenant(callable $callback): mixed
    {
        $tenant = Filament::getTenant();
        if ($tenant === null) {
            return $callback();
        }

        Filament::setTenant(null, isQuiet: true);
        try {
            return $callback();
        } finally {
            Filament::setTenant($tenant, isQuiet: true);
        }
    }
}
