<?php

namespace Xolli\PelicanMcp\Mcp\Tools;

use App\Enums\SubuserPermission;
use App\Models\ActivityLog;
use App\Models\ActivityLogSubject;
use App\Models\Server;
use App\Repositories\Daemon\DaemonServerRepository;
use App\Services\Servers\StartupCommandService;
use Xolli\PelicanMcp\Mcp\ToolContext;
use Xolli\PelicanMcp\Mcp\ToolException;
use Xolli\PelicanMcp\Support\Scopes;

class ServerTools extends ToolGroup
{
    public function tools(): array
    {
        return [
            $this->tool('list_servers', 'List servers', 'List the game servers this connection can access, with their short id, status, address and limits. Use the "id" field as the "server" argument of every other tool.',
                Scopes::SERVERS_READ,
                ['search' => self::str('Optional filter on name or description.'), 'with_state' => self::bool('Also ask the nodes whether each server is running (slower). Default true.')],
                [],
                fn (array $a, ToolContext $ctx) => $this->listServers($a, $ctx),
                ['readOnly' => true]),

            $this->tool('get_server', 'Get server details', 'Full details of one server: live state and resource usage, limits, allocations, egg, docker image and startup command.',
                Scopes::SERVERS_READ, self::serverProp(), ['server'],
                fn (array $a, ToolContext $ctx) => $this->getServer($a, $ctx),
                ['readOnly' => true]),

            $this->tool('get_server_resources', 'Get live resource usage', 'Current state (running, offline...), CPU, memory, disk, network and uptime of a server.',
                Scopes::SERVERS_READ, self::serverProp(), ['server'],
                fn (array $a, ToolContext $ctx) => $this->resources($ctx->server($a['server'], null, false)),
                ['readOnly' => true]),

            $this->tool('get_activity_log', 'Get server activity log', 'Recent activity on a server (who did what, when).',
                Scopes::SERVERS_READ,
                self::serverProp() + ['limit' => self::int('Number of entries, max 100. Default 25.'), 'event' => self::str('Optional event filter, e.g. "server:file" or "server:power".')],
                ['server'],
                fn (array $a, ToolContext $ctx) => $this->activity($a, $ctx),
                ['readOnly' => true]),

            $this->tool('get_startup', 'Get startup configuration', 'Startup command, docker image and the startup variables (environment) of a server, with which ones are editable.',
                Scopes::SERVERS_READ, self::serverProp(), ['server'],
                fn (array $a, ToolContext $ctx) => $this->startup($ctx->server($a['server'], SubuserPermission::StartupRead, false)),
                ['readOnly' => true]),

            $this->tool('power_action', 'Start / stop / restart / kill', 'Send a power signal to a server. "kill" force-stops it immediately and may lose unsaved data: confirm with the user first.',
                Scopes::POWER,
                self::serverProp() + ['signal' => self::str('Power signal.', ['enum' => ['start', 'stop', 'restart', 'kill']])],
                ['server', 'signal'],
                fn (array $a, ToolContext $ctx) => $this->power($a, $ctx),
                ['destructive' => true]),

            $this->tool('send_command', 'Send console command', 'Send a command to the server console (the server must be running). Use read_console afterwards to see the output.',
                Scopes::CONSOLE,
                self::serverProp() + ['command' => self::str('The console command, without leading slash for most games.')],
                ['server', 'command'],
                fn (array $a, ToolContext $ctx) => $this->command($a, $ctx),
                ['destructive' => true]),

            $this->tool('read_console', 'Read console output', 'Read the last lines of the server console output (colors stripped).',
                Scopes::CONSOLE,
                self::serverProp() + ['lines' => self::int('Number of lines, 1-500. Default 100.')],
                ['server'],
                fn (array $a, ToolContext $ctx) => $this->console($a, $ctx),
                ['readOnly' => true]),
        ];
    }

    private function listServers(array $a, ToolContext $ctx): array
    {
        $query = $ctx->servers()->with(['node', 'egg', 'allocation']);

        if (!empty($a['search'])) {
            $search = '%' . str_replace(['%', '_'], ['\%', '\_'], (string) $a['search']) . '%';
            $query->where(fn ($q) => $q->where('servers.name', 'like', $search)->orWhere('servers.description', 'like', $search));
        }

        $servers = $query->orderBy('servers.name')->limit(200)->get();
        $withState = ($a['with_state'] ?? true) !== false;

        return [
            'count' => $servers->count(),
            'servers' => $servers->map(function (Server $s) use ($ctx, $withState) {
                $row = self::serverSummary($s, $ctx);
                if ($withState) {
                    $row['state'] = $s->retrieveStatus()->value;
                }

                return $row;
            })->values()->all(),
        ];
    }

    private function getServer(array $a, ToolContext $ctx): array
    {
        $server = $ctx->server($a['server'], null, false);
        $server->loadMissing(['node', 'egg', 'allocation', 'allocations']);

        $data = self::serverSummary($server, $ctx);
        $data['resources'] = $this->resources($server);
        $data['docker_image'] = $server->image;
        $data['allocations'] = $server->allocations->map(fn ($al) => [
            'id' => $al->id, 'address' => $al->address, 'is_primary' => $al->id === $server->allocation_id, 'notes' => $al->notes,
        ])->values()->all();

        if ($ctx->user->can(SubuserPermission::StartupRead, $server)) {
            $data['startup_command'] = app(StartupCommandService::class)->handle($server);
        }

        $data['sftp'] = $ctx->user->can(SubuserPermission::FileSftp, $server) ? $server->getSftpUrl($ctx->user->username) : null;
        $data['your_permissions'] = $this->permissionsOn($server, $ctx);

        return $data;
    }

    private function resources(Server $server): array
    {
        $details = app(DaemonServerRepository::class)->setServer($server)->getDetailsIfAnswered(3);
        if ($details === null) {
            return ['state' => 'unknown', 'note' => 'The node did not answer.'];
        }

        $u = $details['utilization'] ?? [];

        return [
            'state' => $details['state'] ?? ($u['state'] ?? 'unknown'),
            'cpu_percent' => round((float) ($u['cpu_absolute'] ?? 0), 2),
            'memory_mb' => round(($u['memory_bytes'] ?? 0) / 1048576, 1),
            'memory_limit_mb' => $server->memory ?: null,
            'disk_mb' => round(($u['disk_bytes'] ?? 0) / 1048576, 1),
            'disk_limit_mb' => $server->disk ?: null,
            'network_rx_mb' => round(($u['network']['rx_bytes'] ?? 0) / 1048576, 2),
            'network_tx_mb' => round(($u['network']['tx_bytes'] ?? 0) / 1048576, 2),
            'uptime_seconds' => (int) (($u['uptime'] ?? 0) / 1000),
        ];
    }

    private function activity(array $a, ToolContext $ctx): array
    {
        $server = $ctx->server($a['server'], SubuserPermission::ActivityRead, false);
        $limit = max(1, min(100, (int) ($a['limit'] ?? 25)));

        $query = ActivityLog::whereIn('activity_logs.id', ActivityLogSubject::select('activity_log_id')->where('subject_id', $server->id)->where('subject_type', $server->getMorphClass()))
            ->visibleEvents()
            ->when(config('activity.hide_admin_activity'), fn ($b) => $b->hideAdminActivity($server))
            ->when(!empty($a['event']), fn ($b) => $b->where('event', 'like', str_replace(['%', '_'], ['\%', '\_'], (string) $a['event']) . '%'))
            ->with('actor')
            ->orderByDesc('timestamp')
            ->limit($limit);

        return ['entries' => $query->get()->map(fn (ActivityLog $l) => [
            'event' => $l->event,
            'actor' => $l->actor?->username ?? 'system',
            'timestamp' => $l->timestamp?->toIso8601String(),
            'ip' => ($l->actor?->is($ctx->user) || $ctx->user->can('seeIps activityLog')) ? $l->ip : null,
            'via_mcp' => ($l->properties['via'] ?? null) === 'mcp' ? (string) ($l->properties['mcp_client'] ?? 'AI') : null,
            'properties' => collect($l->properties ?? [])->except(['via', 'mcp_client'])->toArray() ?: null,
        ])->values()->all()];
    }

    private function startup(Server $server): array
    {
        return [
            'startup_command' => app(StartupCommandService::class)->handle($server),
            'raw_startup_command' => $server->startup,
            'docker_image' => $server->image,
            'available_docker_images' => $server->egg->docker_images,
            'variables' => $server->variables()->where('user_viewable', true)->orderBy('sort')->get()->map(fn ($v) => [
                'name' => $v->name,
                'env_variable' => $v->env_variable,
                'description' => $v->description,
                'value' => $v->server_value ?? $v->default_value,
                'default' => $v->default_value,
                'editable' => (bool) $v->user_editable,
                'rules' => $v->rules,
            ])->values()->all(),
        ];
    }

    private function power(array $a, ToolContext $ctx): string
    {
        $signal = (string) $a['signal'];
        $permission = match ($signal) {
            'start' => SubuserPermission::ControlStart,
            'stop', 'kill' => SubuserPermission::ControlStop,
            'restart' => SubuserPermission::ControlRestart,
            default => throw new ToolException('signal must be one of start, stop, restart, kill.'),
        };

        $server = $ctx->server($a['server'], $permission);
        app(DaemonServerRepository::class)->setServer($server)->power($signal);

        cache()->forget("resources:$server->uuid");
        $server->forgetStatus();

        return "Signal \"$signal\" sent to {$server->name}. Use get_server_resources in a few seconds to check the new state.";
    }

    private function command(array $a, ToolContext $ctx): string
    {
        $server = $ctx->server($a['server'], SubuserPermission::ControlConsole);
        $command = trim((string) $a['command']);

        if ($command === '' || mb_strlen($command) > 1000) {
            throw new ToolException('The command must be between 1 and 1000 characters.');
        }

        try {
            $server->send($command);
        } catch (\Throwable $e) {
            throw new ToolException('The command could not be sent. The server must be running. (' . $e->getMessage() . ')');
        }

        $this->log($ctx, 'server:console.command', ['command' => $command]);

        return "Command sent to {$server->name}: $command";
    }

    private function console(array $a, ToolContext $ctx): array
    {
        $server = $ctx->server($a['server'], SubuserPermission::WebsocketConnect, false);
        $lines = max(1, min(500, (int) ($a['lines'] ?? 100)));

        $response = app(DaemonServerRepository::class)->setServer($server)->getHttpClient()
            ->timeout(10)
            ->get("/api/servers/{$server->uuid}/logs", ['size' => $lines]);

        if (!$response->successful()) {
            throw new ToolException('The node could not return the console output (is the server installed and has it been started at least once?).');
        }

        return [
            'server' => $server->name,
            'lines' => array_map(fn ($l) => self::stripAnsi((string) $l), $response->json('data') ?? []),
        ];
    }

    /** @return string[] */
    private function permissionsOn(Server $server, ToolContext $ctx): array
    {
        return array_values(array_map(fn (SubuserPermission $p) => $p->value, array_filter(SubuserPermission::cases(), fn (SubuserPermission $p) => $ctx->user->can($p, $server))));
    }
}
