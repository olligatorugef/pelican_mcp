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
            $this->tool('whoami', 'Who am I', 'The panel account behind this connection, whether it is an admin, the connection name, its scopes, its server restriction and how many servers it can reach. Useful to know what is possible before acting.',
                Scopes::SERVERS_READ, [], [],
                fn (array $a, ToolContext $ctx) => $this->whoami($ctx),
                ['readOnly' => true]),

            $this->tool('wait_for_state', 'Wait for server state', 'Wait until a server reaches a state (e.g. "running" after a start, "offline" after a stop), up to 50 seconds. Returns the state reached and how long it took.',
                Scopes::SERVERS_READ,
                self::serverProp() + ['state' => self::str('State to wait for.', ['enum' => ['running', 'offline', 'starting', 'stopping']]), 'timeout' => self::int('Max seconds to wait, 5-50. Default 40.')],
                ['server', 'state'],
                fn (array $a, ToolContext $ctx) => $this->waitForState($a, $ctx),
                ['readOnly' => true]),

            $this->tool('send_command_and_wait', 'Send command and get its output', 'Send a console command, wait a moment and return only the console lines printed after it (e.g. the answer to "list", "tps", "status"). Saves a read_console call.',
                Scopes::CONSOLE,
                self::serverProp() + ['command' => self::str('The console command.'), 'wait_seconds' => self::int('Seconds to wait for the output, 1-15. Default 2.')],
                ['server', 'command'],
                fn (array $a, ToolContext $ctx) => $this->commandAndWait($a, $ctx),
                ['destructive' => true]),

            $this->tool('diagnose_server', 'Diagnose server', 'One call health check: state, resource usage against limits, the last console lines and the known problems found in them (out of memory, port in use, wrong Java version, crash, EULA, missing files, lag...) with a hint for each. Use it first when a server does not start, crashes or lags.',
                Scopes::SERVERS_READ,
                self::serverProp() + ['lines' => self::int('Console lines to analyse, 20-500. Default 150.')],
                ['server'],
                fn (array $a, ToolContext $ctx) => $this->diagnose($a, $ctx),
                ['readOnly' => true]),
        ];
    }

    private function whoami(ToolContext $ctx): array
    {
        $t = $ctx->token;

        return [
            'username' => $ctx->user->username,
            'email' => $ctx->user->email,
            'is_admin' => $ctx->user->isAdmin(),
            'is_root_admin' => $ctx->user->isRootAdmin(),
            'connection' => $t->name,
            'connection_type' => $t->isPersonal() ? 'personal token' : 'app sign-in (OAuth)',
            'scopes' => array_values($t->scopes ?? []),
            'disabled_tools' => array_values($t->disabled_tools ?? []),
            'limited_to_servers' => $t->server_ids === null ? null : $ctx->servers()->pluck('servers.uuid_short')->all(),
            'reachable_servers' => $ctx->servers()->count('servers.id'),
            'expires_at' => $t->isPersonal() ? $t->access_expires_at?->toIso8601String() : $t->refresh_expires_at?->toIso8601String(),
        ];
    }

    private function waitForState(array $a, ToolContext $ctx): array
    {
        $server = $ctx->server($a['server'], null, false);
        $target = (string) $a['state'];
        $timeout = max(5, min(50, (int) ($a['timeout'] ?? 40)));
        $started = microtime(true);
        $state = 'unknown';

        while (true) {
            $server->forgetStatus();
            $details = app(DaemonServerRepository::class)->setServer($server)->getDetailsIfAnswered(3);
            $state = $details['state'] ?? ($details['utilization']['state'] ?? 'unknown');
            $elapsed = microtime(true) - $started;

            if ($state === $target || $elapsed >= $timeout) {
                break;
            }
            usleep(2_000_000);
        }

        return [
            'server' => $server->name,
            'state' => $state,
            'reached' => $state === $target,
            'waited_seconds' => (int) round(microtime(true) - $started),
            'hint' => $state === $target ? null : 'Not reached yet: call wait_for_state again, or diagnose_server if it is stuck.',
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

        return ['server' => $server->name, 'lines' => $this->consoleLines($server, $lines)];
    }

    /** @return string[] */
    private function consoleLines(Server $server, int $lines): array
    {
        $response = app(DaemonServerRepository::class)->setServer($server)->getHttpClient()
            ->timeout(10)
            ->get("/api/servers/{$server->uuid}/logs", ['size' => $lines]);

        if (!$response->successful()) {
            throw new ToolException('The node could not return the console output (is the server installed and has it been started at least once?).');
        }

        // A carriage return inside a line means the start was overwritten (console prompt): keep what is visible.
        return array_map(function ($l) {
            $l = rtrim(self::stripAnsi((string) $l), "\r");
            $cr = strrpos($l, "\r");

            $l = $cr === false ? $l : substr($l, $cr + 1);

            // Leftover console prompt (">...." before a log line).
            return preg_replace('/^>\.{0,8}\s*(?=\[)/', '', $l) ?? $l;
        }, $response->json('data') ?? []);
    }

    private function commandAndWait(array $a, ToolContext $ctx): array
    {
        $server = $ctx->server($a['server'], SubuserPermission::ControlConsole);
        if (!$ctx->user->can(SubuserPermission::WebsocketConnect, $server)) {
            throw new ToolException("Your panel account cannot read the console of \"{$server->name}\". Use send_command instead.");
        }

        $before = $this->consoleLines($server, 200);
        $this->command($a, $ctx);
        usleep(max(1, min(15, (int) ($a['wait_seconds'] ?? 2))) * 1_000_000);
        $after = $this->consoleLines($server, 300);

        return [
            'server' => $server->name,
            'command' => trim((string) $a['command']),
            'output' => self::newLines($before, $after),
        ];
    }

    /**
     * Lines of $after that come after the end of $before. The console is a rolling
     * window, so the tail of $before is searched for inside $after.
     *
     * @param  string[]  $before
     * @param  string[]  $after
     * @return string[]
     */
    private static function newLines(array $before, array $after): array
    {
        if ($before === []) {
            return $after;
        }

        for ($size = min(5, count($before)); $size >= 1; $size--) {
            $tail = array_slice($before, -$size);
            for ($i = count($after) - $size; $i >= 0; $i--) {
                if (array_slice($after, $i, $size) === $tail) {
                    return array_values(array_slice($after, $i + $size));
                }
            }
        }

        // Everything scrolled away: the whole window is new.
        return $after;
    }

    private function diagnose(array $a, ToolContext $ctx): array
    {
        $server = $ctx->server($a['server'], null, false);
        $server->loadMissing(['egg', 'allocation']);
        $issues = [];

        $status = $server->status?->value;
        if ($status !== null) {
            $issues[] = match ($status) {
                'suspended' => ['problem' => 'The server is suspended.', 'hint' => 'Only an admin can unsuspend it.'],
                'installing' => ['problem' => 'The server is still installing.', 'hint' => 'Wait for the installation to finish.'],
                'install_failed', 'reinstall_failed' => ['problem' => 'The installation failed.', 'hint' => 'Check the egg variables (get_startup) then reinstall_server.'],
                'restoring_backup' => ['problem' => 'A backup is being restored.', 'hint' => 'Wait for the restore to finish.'],
                default => ['problem' => "Server status: $status.", 'hint' => null],
            };
        }

        $resources = $this->resources($server);
        $state = $resources['state'] ?? 'unknown';

        if (($resources['memory_limit_mb'] ?? null) && ($resources['memory_mb'] ?? 0) >= 0.95 * $resources['memory_limit_mb']) {
            $issues[] = ['problem' => 'Memory usage is at the limit (' . $resources['memory_mb'] . ' / ' . $resources['memory_limit_mb'] . ' MB).', 'hint' => 'Lower the heap (-Xmx) below the limit, remove mods/plugins, or raise the memory limit.'];
        }
        if (($resources['disk_limit_mb'] ?? null) && ($resources['disk_mb'] ?? 0) >= 0.9 * $resources['disk_limit_mb']) {
            $issues[] = ['problem' => 'The disk is almost full (' . $resources['disk_mb'] . ' / ' . $resources['disk_limit_mb'] . ' MB).', 'hint' => 'Delete old logs, backups or worlds, or raise the disk limit.'];
        }

        $lines = [];
        $consoleNote = null;
        if ($ctx->user->can(SubuserPermission::WebsocketConnect, $server)) {
            try {
                $lines = $this->consoleLines($server, max(20, min(500, (int) ($a['lines'] ?? 150))));
            } catch (ToolException $e) {
                $consoleNote = $e->getMessage();
            }
        } else {
            $consoleNote = 'Your panel account cannot read the console of this server.';
        }

        $seen = [];
        foreach ($lines as $line) {
            foreach (self::PATTERNS as [$regex, $problem, $hint]) {
                if (!isset($seen[$problem]) && preg_match($regex, $line)) {
                    $seen[$problem] = true;
                    $issues[] = ['problem' => $problem, 'hint' => $hint, 'line' => mb_substr(trim($line), 0, 300)];
                }
            }
        }

        if ($state === 'offline' && $issues === []) {
            $issues[] = ['problem' => 'The server is offline and the console shows no known error.', 'hint' => 'Start it with power_action, then run diagnose_server again.'];
        }

        return [
            'server' => $server->name,
            'state' => $state,
            'egg' => $server->egg?->name,
            'address' => $server->allocation?->address,
            'resources' => $resources,
            'issues' => $issues,
            'healthy' => $issues === [] && $state === 'running',
            'console_note' => $consoleNote,
            'last_console_lines' => array_slice($lines, -30),
        ];
    }

    /** [regex, problem, hint] checked against each console line. */
    private const PATTERNS = [
        ['/OutOfMemoryError|Cannot allocate memory|Killed process|OOM ?kill/i', 'The server ran out of memory.', 'Raise the memory limit or lower -Xmx / the number of mods and players.'],
        ['/address already in use|FAILED TO BIND TO PORT|BindException|EADDRINUSE/i', 'The port is already in use.', 'Another process or server uses this port: check the allocation (list_allocations) and the port in the config file.'],
        ['/UnsupportedClassVersionError|has been compiled by a more recent version of the Java Runtime|requires Java \d+|Java \d+ or (newer|above)/i', 'Wrong Java version for this server or a mod/plugin.', 'Pick another Java docker image with set_docker_image (see get_startup).'],
        ['/agree to the EULA|eula\.txt/i', 'The Minecraft EULA is not accepted.', 'Set eula=true in /eula.txt with write_file.'],
        ['/Unable to access jarfile|Error: Could not find or load main class|No such file or directory/i', 'A file needed to start is missing.', 'Check the jar / executable name in the startup variables (get_startup) and that the file exists (list_files).'],
        ['/This crash report has been saved to|---- Minecraft Crash Report ----|Encountered an unexpected exception|Exception in thread "main"/i', 'The server crashed.', 'Read the crash report in /crash-reports with read_file, or look at the exception lines.'],
        ['/Mod .* requires|Missing or unsupported mandatory dependencies|Could not find required mod|DependencyResolutionException|Incompatible mod set/i', 'A mod or plugin dependency is missing or incompatible.', 'Install the missing dependency in the right version, or remove the mod/plugin.'],
        ['/Could not load .*plugin|Error occurred while enabling|Invalid plugin\.yml/i', 'A plugin failed to load.', 'Update or remove the plugin named in the line.'],
        ['/Can\'t keep up!|Running \d+ms or \d+ ticks behind/i', 'The server is lagging (ticks behind).', 'Check CPU usage, pre-generate the world, reduce view distance or entities.'],
        ['/No space left on device|Disk quota exceeded/i', 'The disk is full.', 'Free space or raise the disk limit.'],
        ['/Failed to (start|load) the (minecraft )?server|Failed to load level|Exception reading .*level\.dat|world is corrupt/i', 'The world or the server failed to load.', 'Restore a backup or check the world folder.'],
        ['/Permission denied/i', 'A file cannot be read or written (permission denied).', 'Fix the file mode with chmod_files.'],
    ];

    /** @return string[] */
    private function permissionsOn(Server $server, ToolContext $ctx): array
    {
        return array_values(array_map(fn (SubuserPermission $p) => $p->value, array_filter(SubuserPermission::cases(), fn (SubuserPermission $p) => $ctx->user->can($p, $server))));
    }
}
