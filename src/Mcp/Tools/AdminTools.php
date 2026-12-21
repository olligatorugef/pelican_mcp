<?php

namespace Xolli\PelicanMcp\Mcp\Tools;

use App\Enums\SuspendAction;
use App\Models\Allocation;
use App\Models\Egg;
use App\Models\Node;
use App\Models\Objects\DeploymentObject;
use App\Models\Server;
use App\Models\User;
use App\Repositories\Daemon\DaemonSystemRepository;
use App\Services\Servers\BuildModificationService;
use App\Services\Servers\ServerCreationService;
use App\Services\Servers\ServerDeletionService;
use App\Services\Servers\SuspensionService;
use App\Services\Users\UserCreationService;
use Illuminate\Support\Str;
use Throwable;
use Xolli\PelicanMcp\Mcp\ToolContext;
use Xolli\PelicanMcp\Mcp\ToolException;
use Xolli\PelicanMcp\Support\Scopes;

/**
 * Panel administration. Hidden unless the user is an admin, and each call
 * still goes through the panel's role policies (and node restrictions).
 */
class AdminTools extends ToolGroup
{
    public function tools(): array
    {
        $admin = fn (ToolContext $ctx) => $ctx->user->isAdmin();
        $ro = ['readOnly' => true, 'visible' => $admin];

        return [
            $this->tool('admin_overview', 'Panel overview', 'Counts of servers, users, nodes and eggs, plus servers that are suspended or failed to install.',
                Scopes::ADMIN_READ, [], [],
                fn (array $a, ToolContext $ctx) => $this->overview($ctx), $ro),

            $this->tool('admin_list_nodes', 'List nodes', 'List nodes with their location, resources, allocated amounts and maintenance state.',
                Scopes::ADMIN_READ, ['with_system_info' => self::bool('Also query each node daemon for version/OS (slower).')], [],
                fn (array $a, ToolContext $ctx) => $this->nodes($a, $ctx), $ro),

            $this->tool('admin_list_users', 'List users', 'List panel users (search by username or email).',
                Scopes::ADMIN_READ, ['search' => self::str('Optional search.'), 'limit' => self::int('Max 200, default 50.')], [],
                fn (array $a, ToolContext $ctx) => $this->users($a, $ctx), $ro),

            $this->tool('admin_list_eggs', 'List eggs', 'List eggs (game/software templates) with their id, needed to create servers.',
                Scopes::ADMIN_READ, [], [],
                fn (array $a, ToolContext $ctx) => $this->eggs($ctx), $ro),

            $this->tool('admin_list_free_allocations', 'List free allocations', 'List unassigned IP:port allocations of a node.',
                Scopes::ADMIN_READ, ['node' => self::int('Node id.'), 'limit' => self::int('Max 200, default 50.')], ['node'],
                fn (array $a, ToolContext $ctx) => $this->freeAllocations($a, $ctx), $ro),

            $this->tool('admin_suspend_server', 'Suspend / unsuspend server', 'Suspend (stops it and blocks access) or unsuspend a server.',
                Scopes::ADMIN_WRITE, self::serverProp() + ['action' => self::str('suspend or unsuspend', ['enum' => ['suspend', 'unsuspend']])], ['server', 'action'],
                fn (array $a, ToolContext $ctx) => $this->suspend($a, $ctx), ['destructive' => true, 'visible' => $admin]),

            $this->tool('admin_update_server_limits', 'Update server limits', 'Change the resource and feature limits of a server. Omitted values are unchanged.',
                Scopes::ADMIN_WRITE, self::serverProp() + [
                    'memory' => self::int('Memory MB (0 = unlimited).'), 'swap' => self::int('Swap MB (-1 = unlimited).'), 'disk' => self::int('Disk MB (0 = unlimited).'),
                    'cpu' => self::int('CPU % (100 = one core, 0 = unlimited).'), 'databases' => self::int('Database limit.'), 'allocations' => self::int('Allocation limit.'), 'backups' => self::int('Backup limit.'),
                ], ['server'],
                fn (array $a, ToolContext $ctx) => $this->limits($a, $ctx), ['idempotent' => true, 'visible' => $admin]),

            $this->tool('admin_create_server', 'Create server', 'Create a new server. Give either "allocation" (a free allocation id) or "node" to pick a free port automatically.',
                Scopes::ADMIN_WRITE, [
                    'name' => self::str('Server name.'),
                    'owner' => self::str('Owner username or email.'),
                    'egg' => self::int('Egg id (admin_list_eggs).'),
                    'memory' => self::int('Memory MB (0 = unlimited).'),
                    'disk' => self::int('Disk MB (0 = unlimited).'),
                    'cpu' => self::int('CPU % (0 = unlimited).'),
                    'swap' => self::int('Swap MB, default 0.'),
                    'allocation' => self::int('Free allocation id.'),
                    'node' => self::int('Node id (used if no allocation is given).'),
                    'environment' => ['type' => 'object', 'description' => 'Egg variables, e.g. {"SERVER_JARFILE": "server.jar"}. Defaults are used for missing ones.', 'additionalProperties' => ['type' => 'string']],
                    'databases' => self::int('Database limit, default 0.'),
                    'backups' => self::int('Backup limit, default 0.'),
                    'allocations' => self::int('Allocation limit, default 0.'),
                    'start_on_completion' => self::bool('Start after install. Default true.'),
                    'description' => self::str('Optional description.'),
                ], ['name', 'owner', 'egg', 'memory', 'disk', 'cpu'],
                fn (array $a, ToolContext $ctx) => $this->createServer($a, $ctx), ['visible' => $admin]),

            $this->tool('admin_delete_server', 'Delete server', 'Permanently delete a server and all its files. Cannot be undone: always confirm with the user, quoting the server name.',
                Scopes::ADMIN_WRITE, self::serverProp() + ['confirm_name' => self::str('Must equal the exact server name, as a safety check.')], ['server', 'confirm_name'],
                fn (array $a, ToolContext $ctx) => $this->deleteServer($a, $ctx), ['destructive' => true, 'visible' => $admin]),

            $this->tool('admin_create_user', 'Create user', 'Create a panel user. Without password, they receive an email to set one.',
                Scopes::ADMIN_WRITE, ['email' => self::str('Email.'), 'username' => self::str('Username.'), 'password' => self::str('Optional password (min 8).')], ['email', 'username'],
                fn (array $a, ToolContext $ctx) => $this->createUser($a, $ctx), ['visible' => $admin]),
        ];
    }

    private function overview(ToolContext $ctx): array
    {
        $u = $ctx->user;
        $servers = $u->can('viewAny', Server::class) ? $ctx->servers() : null;

        return [
            'servers' => $servers ? (clone $servers)->count('servers.id') : null,
            'suspended_servers' => $servers ? (clone $servers)->where('servers.status', 'suspended')->pluck('servers.name')->all() : null,
            'failed_installs' => $servers ? (clone $servers)->whereIn('servers.status', ['install_failed', 'reinstall_failed'])->pluck('servers.name')->all() : null,
            'installing' => $servers ? (clone $servers)->where('servers.status', 'installing')->pluck('servers.name')->all() : null,
            'users' => $u->can('viewAny', User::class) ? User::count() : null,
            'nodes' => $u->can('viewAny', Node::class) ? $u->accessibleNodes()->count() : null,
            'eggs' => $u->can('viewAny', Egg::class) ? Egg::count() : null,
            'panel_version' => config('app.version'),
        ];
    }

    private function nodes(array $a, ToolContext $ctx): array
    {
        $this->authorize($ctx, 'viewAny', Node::class);

        return ['nodes' => $ctx->user->accessibleNodes()->withCount('servers')->get()->map(function (Node $n) use ($a) {
            $row = [
                'id' => $n->id,
                'name' => $n->name,
                'fqdn' => $n->fqdn,
                'maintenance' => (bool) $n->maintenance_mode,
                'servers' => $n->servers_count,
                'memory_mb' => $n->memory,
                'disk_mb' => $n->disk,
                'cpu_percent' => $n->cpu,
                'allocated_memory_mb' => (int) $n->servers()->sum('memory'),
                'allocated_disk_mb' => (int) $n->servers()->sum('disk'),
                'free_allocations' => $n->allocations()->whereNull('server_id')->count(),
            ];

            if (!empty($a['with_system_info'])) {
                try {
                    $row['system'] = app(DaemonSystemRepository::class)->setNode($n)->getSystemInformation();
                } catch (Throwable $e) {
                    $row['system'] = 'unreachable';
                }
            }

            return $row;
        })->values()->all()];
    }

    private function users(array $a, ToolContext $ctx): array
    {
        $this->authorize($ctx, 'viewAny', User::class);
        $limit = max(1, min(200, (int) ($a['limit'] ?? 50)));

        $query = User::query()->withCount('servers')->orderBy('id');
        if (!empty($a['search'])) {
            $s = '%' . str_replace(['%', '_'], ['\%', '\_'], (string) $a['search']) . '%';
            $query->where(fn ($q) => $q->where('username', 'like', $s)->orWhere('email', 'like', $s));
        }

        return ['users' => $query->limit($limit)->get()->map(fn (User $user) => [
            'id' => $user->id, 'username' => $user->username, 'email' => $user->email,
            'is_root_admin' => $user->isRootAdmin(), 'roles' => $user->roles->pluck('name')->all(),
            'owned_servers' => $user->servers_count, 'created_at' => $user->created_at?->toIso8601String(),
        ])->values()->all()];
    }

    private function eggs(ToolContext $ctx): array
    {
        $this->authorize($ctx, 'viewAny', Egg::class);

        return ['eggs' => Egg::query()->orderBy('name')->get()->map(fn (Egg $e) => [
            'id' => $e->id, 'name' => $e->name, 'author' => $e->author, 'tags' => $e->tags ?? [],
            'docker_images' => $e->docker_images,
            'variables' => $e->variables->map(fn ($v) => ['env' => $v->env_variable, 'name' => $v->name, 'default' => $v->default_value, 'rules' => $v->rules])->values()->all(),
        ])->values()->all()];
    }

    private function freeAllocations(array $a, ToolContext $ctx): array
    {
        $node = $ctx->user->accessibleNodes()->find((int) $a['node']);
        if (!$node) {
            throw new ToolException('Node not found.');
        }
        $this->authorize($ctx, 'view', $node);
        $limit = max(1, min(200, (int) ($a['limit'] ?? 50)));

        return ['allocations' => $node->allocations()->whereNull('server_id')->orderBy('port')->limit($limit)->get()
            ->map(fn (Allocation $al) => ['id' => $al->id, 'address' => $al->address, 'port' => $al->port])->values()->all()];
    }

    private function suspend(array $a, ToolContext $ctx): string
    {
        $server = $ctx->server($a['server'], null, false);
        $this->authorize($ctx, 'update', $server);

        $action = $a['action'] === 'unsuspend' ? SuspendAction::Unsuspend : SuspendAction::Suspend;
        app(SuspensionService::class)->handle($server, $action);
        $this->log($ctx, $action === SuspendAction::Suspend ? 'server:suspend' : 'server:unsuspend');

        return "Server {$server->name} " . ($action === SuspendAction::Suspend ? 'suspended' : 'unsuspended') . '.';
    }

    private function limits(array $a, ToolContext $ctx): array
    {
        $server = $ctx->server($a['server'], null, false);
        $this->authorize($ctx, 'update', $server);

        $map = ['memory' => 'memory', 'swap' => 'swap', 'disk' => 'disk', 'cpu' => 'cpu', 'databases' => 'database_limit', 'allocations' => 'allocation_limit', 'backups' => 'backup_limit'];
        $data = [
            'memory' => $server->memory, 'swap' => $server->swap, 'disk' => $server->disk, 'io' => $server->io, 'cpu' => $server->cpu,
            'threads' => $server->threads, 'oom_killer' => $server->oom_killer, 'database_limit' => $server->database_limit,
            'allocation_limit' => $server->allocation_limit, 'backup_limit' => $server->backup_limit, 'allocation_id' => $server->allocation_id,
        ];
        foreach ($map as $arg => $column) {
            if (isset($a[$arg])) {
                $data[$column] = (int) $a[$arg];
            }
        }

        $server = app(BuildModificationService::class)->handle($server, $data);
        $this->log($ctx, 'server:build.update', array_intersect_key($data, array_flip(array_values($map))));

        return self::serverSummary($server->refresh(), $ctx);
    }

    private function createServer(array $a, ToolContext $ctx): array
    {
        $this->authorize($ctx, 'create', Server::class);

        $owner = User::query()->where('username', (string) $a['owner'])->orWhere('email', (string) $a['owner'])->first();
        if (!$owner) {
            throw new ToolException("Owner \"{$a['owner']}\" not found.");
        }

        $egg = Egg::find((int) $a['egg']);
        if (!$egg) {
            throw new ToolException('Egg not found. Use admin_list_eggs.');
        }

        $data = [
            'name' => mb_substr((string) $a['name'], 0, 191),
            'description' => (string) ($a['description'] ?? ''),
            'owner_id' => $owner->id,
            'egg_id' => $egg->id,
            'memory' => (int) $a['memory'],
            'swap' => (int) ($a['swap'] ?? 0),
            'disk' => (int) $a['disk'],
            'io' => 500,
            'cpu' => (int) $a['cpu'],
            'threads' => null,
            'oom_killer' => false,
            'environment' => is_array($a['environment'] ?? null) ? array_map('strval', $a['environment']) : [],
            'database_limit' => (int) ($a['databases'] ?? 0),
            'allocation_limit' => (int) ($a['allocations'] ?? 0),
            'backup_limit' => (int) ($a['backups'] ?? 0),
            'start_on_completion' => (bool) ($a['start_on_completion'] ?? true),
        ];

        // Missing egg variables fall back to their defaults.
        foreach ($egg->variables as $variable) {
            $data['environment'][$variable->env_variable] ??= (string) ($variable->default_value ?? '');
        }

        if (!empty($a['allocation'])) {
            $allocation = Allocation::query()->whereNull('server_id')->find((int) $a['allocation']);
            if (!$allocation || !$ctx->user->accessibleNodes()->whereKey($allocation->node_id)->exists()) {
                throw new ToolException('This allocation is not free or not on a node you can manage.');
            }
            $data['allocation_id'] = $allocation->id;
            $data['node_id'] = $allocation->node_id;
        } elseif (!empty($a['node'])) {
            $node = $ctx->user->accessibleNodes()->find((int) $a['node']);
            if (!$node) {
                throw new ToolException('Node not found.');
            }
            $allocation = $node->allocations()->whereNull('server_id')->inRandomOrder()->first();
            if (!$allocation) {
                throw new ToolException('This node has no free allocation.');
            }
            $data['allocation_id'] = $allocation->id;
            $data['node_id'] = $node->id;
        } else {
            throw new ToolException('Give "allocation" or "node". Use admin_list_nodes / admin_list_free_allocations.');
        }

        $server = app(ServerCreationService::class)->handle($data);
        $this->log($ctx, 'server:create', ['name' => $server->name], $server);

        return ['message' => 'Server created, installation started.', 'server' => self::serverSummary($server->refresh(), $ctx)];
    }

    private function deleteServer(array $a, ToolContext $ctx): string
    {
        $server = $ctx->server($a['server'], null, false);
        $this->authorize($ctx, 'delete', $server);

        if ((string) $a['confirm_name'] !== $server->name) {
            throw new ToolException("confirm_name must be exactly \"{$server->name}\".");
        }

        $name = $server->name;
        app(ServerDeletionService::class)->handle($server);
        $this->log($ctx, 'server:delete', ['name' => $name]);

        return "Server \"$name\" deleted.";
    }

    private function createUser(array $a, ToolContext $ctx): array
    {
        $this->authorize($ctx, 'create', User::class);

        $email = (string) $a['email'];
        $username = (string) $a['username'];
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new ToolException('Invalid email.');
        }
        if (!preg_match('/^[a-z0-9]([\w\.-]+)[a-z0-9]$/i', $username)) {
            throw new ToolException('Invalid username.');
        }
        if (isset($a['password']) && strlen((string) $a['password']) < 8) {
            throw new ToolException('The password must be at least 8 characters.');
        }

        $user = app(UserCreationService::class)->handle(array_filter([
            'email' => $email,
            'username' => Str::lower($username),
            'password' => $a['password'] ?? null,
        ]));

        return ['id' => $user->id, 'username' => $user->username, 'email' => $user->email];
    }

    private function authorize(ToolContext $ctx, string $ability, mixed $target): void
    {
        if (!$ctx->user->can($ability, $target)) {
            throw new ToolException('Your admin role does not allow this action.');
        }
        if ($target instanceof Node && !$ctx->user->canTarget($target)) {
            throw new ToolException('Your admin role does not allow this node.');
        }
    }
}
