<?php

namespace Xolli\PelicanMcp\Mcp\Tools;

use App\Enums\SubuserPermission;
use App\Extensions\Tasks\TaskService;
use App\Helpers\Utilities;
use App\Models\Schedule;
use App\Models\Server;
use App\Models\Task;
use App\Services\Schedules\ProcessScheduleService;
use Illuminate\Support\Facades\DB;
use Throwable;
use Xolli\PelicanMcp\Mcp\ToolContext;
use Xolli\PelicanMcp\Mcp\ToolRegistry;
use Xolli\PelicanMcp\Mcp\ToolException;
use Xolli\PelicanMcp\Support\Scopes;

class ScheduleTools extends ToolGroup
{
    /**
     * The tool each task type stands for. A schedule must not let a connection do
     * through a task what it cannot do directly (missing scope or tool turned off).
     */
    private const TASK_TOOLS = [
        'command' => 'send_command',
        'power' => 'power_action',
        'backup' => 'create_backup',
        'delete_files' => 'delete_files',
    ];

    private function assertTaskAllowed(string $action, ToolContext $ctx): void
    {
        $name = self::TASK_TOOLS[$action] ?? null;
        $tool = $name ? app(ToolRegistry::class)->find($name) : null;

        if (!$tool) {
            throw new ToolException("\"$action\" tasks cannot be managed through MCP.");
        }

        if (!$ctx->allows($tool)) {
            throw new ToolException("This connection is not allowed to use $name, so it cannot use \"$action\" tasks either.");
        }
    }

    /** Running or activating a schedule runs all its tasks: each one must be allowed. */
    private function assertScheduleAllowed(Schedule $schedule, ToolContext $ctx): void
    {
        foreach ($schedule->tasks()->pluck('action')->unique() as $action) {
            $this->assertTaskAllowed((string) $action, $ctx);
        }
    }

    public function tools(): array
    {
        $schedule = ['schedule' => self::int('Schedule id (from list_schedules).')];
        $cron = [
            'name' => self::str('Schedule name.'),
            'minute' => self::str('Cron minute, e.g. "0" or "*/15". Default "*".'),
            'hour' => self::str('Cron hour. Default "*".'),
            'day_of_month' => self::str('Cron day of month. Default "*".'),
            'month' => self::str('Cron month. Default "*".'),
            'day_of_week' => self::str('Cron day of week (0-6). Default "*".'),
            'is_active' => self::bool('Enabled. Default true.'),
            'only_when_online' => self::bool('Only run when the server is online. Default false.'),
        ];

        return [
            $this->tool('list_schedules', 'List schedules', 'List the scheduled tasks (cron) of a server with their tasks.',
                Scopes::SCHEDULES, self::serverProp(), ['server'],
                fn (array $a, ToolContext $ctx) => $this->list($a, $ctx), ['readOnly' => true]),

            $this->tool('create_schedule', 'Create schedule', 'Create a cron schedule. Add actions to it with add_schedule_task.',
                Scopes::SCHEDULES, self::serverProp() + $cron, ['server', 'name'],
                fn (array $a, ToolContext $ctx) => $this->create($a, $ctx)),

            $this->tool('update_schedule', 'Update schedule', 'Change the name, timing or state of a schedule. Omitted fields keep their value.',
                Scopes::SCHEDULES, self::serverProp() + $schedule + $cron, ['server', 'schedule'],
                fn (array $a, ToolContext $ctx) => $this->update($a, $ctx), ['idempotent' => true]),

            $this->tool('delete_schedule', 'Delete schedule', 'Delete a schedule and its tasks.',
                Scopes::SCHEDULES, self::serverProp() + $schedule, ['server', 'schedule'],
                fn (array $a, ToolContext $ctx) => $this->delete($a, $ctx), ['destructive' => true]),

            $this->tool('run_schedule', 'Run schedule now', 'Trigger a schedule immediately.',
                Scopes::SCHEDULES, self::serverProp() + $schedule, ['server', 'schedule'],
                fn (array $a, ToolContext $ctx) => $this->run($a, $ctx)),

            $this->tool('add_schedule_task', 'Add task to schedule', 'Append an action to a schedule. action: "command" (payload = console command), "power" (payload = start|stop|restart|kill), "backup" (payload = ignored files, optional), "delete_files" (payload = files).',
                Scopes::SCHEDULES, self::serverProp() + $schedule + [
                    'action' => self::str('Task type.', ['enum' => array_keys(app(TaskService::class)->getAll())]),
                    'payload' => self::str('Task payload, depends on the action.'),
                    'time_offset' => self::int('Seconds to wait after the previous task (0-900). Default 0.'),
                    'continue_on_failure' => self::bool('Continue the schedule if this task fails. Default false.'),
                ], ['server', 'schedule', 'action'],
                fn (array $a, ToolContext $ctx) => $this->addTask($a, $ctx)),

            $this->tool('update_schedule_task', 'Update schedule task', 'Change one task of a schedule (action, payload, delay or failure behaviour). Omitted fields keep their value.',
                Scopes::SCHEDULES, self::serverProp() + $schedule + [
                    'task' => self::int('Task id (from list_schedules).'),
                    'action' => self::str('Task type.', ['enum' => array_keys(app(TaskService::class)->getAll())]),
                    'payload' => self::str('Task payload, depends on the action.'),
                    'time_offset' => self::int('Seconds to wait after the previous task (0-900).'),
                    'continue_on_failure' => self::bool('Continue the schedule if this task fails.'),
                ], ['server', 'schedule', 'task'],
                fn (array $a, ToolContext $ctx) => $this->updateTask($a, $ctx), ['idempotent' => true]),

            $this->tool('delete_schedule_task', 'Delete schedule task', 'Remove one task from a schedule.',
                Scopes::SCHEDULES, self::serverProp() + $schedule + ['task' => self::int('Task id.')], ['server', 'schedule', 'task'],
                fn (array $a, ToolContext $ctx) => $this->deleteTask($a, $ctx), ['destructive' => true]),
        ];
    }

    private function find(Server $server, mixed $id): Schedule
    {
        $schedule = $server->schedules()->where('id', (int) $id)->first();
        if (!$schedule) {
            throw new ToolException("Schedule \"$id\" not found on this server. Use list_schedules.");
        }

        return $schedule;
    }

    private static function format(Schedule $s): array
    {
        $s->loadMissing('tasks');

        return [
            'id' => $s->id,
            'name' => $s->name,
            'cron' => "{$s->cron_minute} {$s->cron_hour} {$s->cron_day_of_month} {$s->cron_month} {$s->cron_day_of_week}",
            'is_active' => (bool) $s->is_active,
            'is_processing' => (bool) $s->is_processing,
            'only_when_online' => (bool) $s->only_when_online,
            'last_run_at' => $s->last_run_at?->toIso8601String(),
            'next_run_at' => $s->next_run_at?->toIso8601String(),
            'tasks' => $s->tasks->sortBy('sequence_id')->map(fn (Task $t) => [
                'id' => $t->id, 'sequence' => $t->sequence_id, 'action' => $t->action, 'payload' => $t->payload,
                'time_offset' => $t->time_offset, 'continue_on_failure' => (bool) $t->continue_on_failure,
            ])->values()->all(),
        ];
    }

    private function list(array $a, ToolContext $ctx): array
    {
        $server = $ctx->server($a['server'], SubuserPermission::ScheduleRead, false);

        return ['schedules' => $server->schedules()->with('tasks')->get()->map(fn (Schedule $s) => self::format($s))->values()->all()];
    }

    /** @return array<string, mixed> */
    private function cronData(array $a, ?Schedule $existing): array
    {
        $pick = fn (string $key, string $column) => isset($a[$key]) && $a[$key] !== '' ? (string) $a[$key] : ($existing?->{$column} ?? '*');

        $data = [
            'cron_minute' => $pick('minute', 'cron_minute'),
            'cron_hour' => $pick('hour', 'cron_hour'),
            'cron_day_of_month' => $pick('day_of_month', 'cron_day_of_month'),
            'cron_month' => $pick('month', 'cron_month'),
            'cron_day_of_week' => $pick('day_of_week', 'cron_day_of_week'),
        ];

        try {
            $data['next_run_at'] = Utilities::getScheduleNextRunDate($data['cron_minute'], $data['cron_hour'], $data['cron_day_of_month'], $data['cron_month'], $data['cron_day_of_week'], $existing?->timezone ?? 'UTC');
        } catch (Throwable) {
            throw new ToolException('The cron values do not form a valid expression.');
        }

        return $data;
    }

    private function create(array $a, ToolContext $ctx): array
    {
        $server = $ctx->server($a['server'], SubuserPermission::ScheduleCreate);

        $schedule = Schedule::query()->create($this->cronData($a, null) + [
            'server_id' => $server->id,
            'name' => mb_substr((string) $a['name'], 0, 191),
            'is_active' => (bool) ($a['is_active'] ?? true),
            'only_when_online' => (bool) ($a['only_when_online'] ?? false),
        ]);

        $this->log($ctx, 'server:schedule.create', ['name' => $schedule->name], $schedule);

        return self::format($schedule);
    }

    private function update(array $a, ToolContext $ctx): array
    {
        $server = $ctx->server($a['server'], SubuserPermission::ScheduleUpdate);
        $schedule = $this->find($server, $a['schedule']);

        $data = $this->cronData($a, $schedule);
        if (isset($a['name'])) {
            $data['name'] = mb_substr((string) $a['name'], 0, 191);
        }
        if (isset($a['only_when_online'])) {
            $data['only_when_online'] = (bool) $a['only_when_online'];
        }
        if (isset($a['is_active'])) {
            $data['is_active'] = (bool) $a['is_active'];
            if ($data['is_active'] && !$schedule->is_active) {
                $this->assertScheduleAllowed($schedule, $ctx);
            }
            if ($schedule->is_active !== $data['is_active']) {
                $data['is_processing'] = false;
            }
        }

        $schedule->update($data);
        $this->log($ctx, 'server:schedule.update', ['name' => $schedule->name, 'active' => $schedule->is_active], $schedule);

        return self::format($schedule->refresh());
    }

    private function delete(array $a, ToolContext $ctx): string
    {
        $server = $ctx->server($a['server'], SubuserPermission::ScheduleDelete);
        $schedule = $this->find($server, $a['schedule']);
        $schedule->delete();
        $this->log($ctx, 'server:schedule.delete', ['name' => $schedule->name], $schedule);

        return "Schedule \"{$schedule->name}\" deleted.";
    }

    private function run(array $a, ToolContext $ctx): string
    {
        $server = $ctx->server($a['server'], SubuserPermission::ScheduleUpdate);
        $schedule = $this->find($server, $a['schedule']);
        $this->assertScheduleAllowed($schedule, $ctx);
        app(ProcessScheduleService::class)->handle($schedule, true);
        $this->log($ctx, 'server:schedule.execute', ['name' => $schedule->name], $schedule);

        return "Schedule \"{$schedule->name}\" triggered.";
    }

    private function addTask(array $a, ToolContext $ctx): array
    {
        $server = $ctx->server($a['server'], SubuserPermission::ScheduleUpdate);
        $schedule = $this->find($server, $a['schedule']);
        $action = (string) $a['action'];
        $payload = (string) ($a['payload'] ?? '');
        $this->assertTaskAllowed($action, $ctx);

        $limit = config('panel.client_features.schedules.per_schedule_task_limit', 10);
        if ($schedule->tasks()->count() >= $limit) {
            throw new ToolException("A schedule may not have more than $limit tasks.");
        }
        if ($server->backup_limit === 0 && $action === 'backup') {
            throw new ToolException('A backup task cannot be created when the backup limit is 0.');
        }

        $schema = app(TaskService::class)->get($action);
        if (!$schema || !$schema->canCreate($schedule, $ctx->user, $payload)) {
            throw new ToolException(trans('server/schedule.tasks.no_permission'));
        }

        $offset = max(0, min(900, (int) ($a['time_offset'] ?? 0)));

        $task = DB::transaction(function () use ($schedule, $action, $payload, $offset, $a) {
            $sequence = ($schedule->tasks()->max('sequence_id') ?? 0) + 1;

            return Task::query()->create([
                'schedule_id' => $schedule->id,
                'sequence_id' => $sequence,
                'action' => $action,
                'payload' => $payload,
                'time_offset' => $offset,
                'continue_on_failure' => (bool) ($a['continue_on_failure'] ?? false),
            ]);
        });

        $this->log($ctx, 'server:task.create', ['name' => $schedule->name, 'action' => $task->action, 'payload' => $task->payload], $schedule, $task);

        return self::format($schedule->refresh());
    }

    private function updateTask(array $a, ToolContext $ctx): array
    {
        $server = $ctx->server($a['server'], SubuserPermission::ScheduleUpdate);
        $schedule = $this->find($server, $a['schedule']);
        $task = $schedule->tasks()->where('id', (int) $a['task'])->first();
        if (!$task) {
            throw new ToolException('Task not found in this schedule.');
        }

        $action = isset($a['action']) ? (string) $a['action'] : $task->action;
        $payload = array_key_exists('payload', $a) ? (string) ($a['payload'] ?? '') : (string) $task->payload;
        $this->assertTaskAllowed($action, $ctx);

        if ($server->backup_limit === 0 && $action === 'backup') {
            throw new ToolException('A backup task cannot be used when the backup limit is 0.');
        }

        $schema = app(TaskService::class)->get($action);
        if (!$schema || !$schema->canCreate($schedule, $ctx->user, $payload)) {
            throw new ToolException(trans('server/schedule.tasks.no_permission'));
        }

        $task->forceFill([
            'action' => $action,
            'payload' => $payload,
            'time_offset' => isset($a['time_offset']) ? max(0, min(900, (int) $a['time_offset'])) : $task->time_offset,
            'continue_on_failure' => isset($a['continue_on_failure']) ? (bool) $a['continue_on_failure'] : $task->continue_on_failure,
        ])->save();

        $this->log($ctx, 'server:task.update', ['name' => $schedule->name, 'action' => $task->action, 'payload' => $task->payload], $schedule, $task);

        return self::format($schedule->refresh());
    }

    private function deleteTask(array $a, ToolContext $ctx): array
    {
        $server = $ctx->server($a['server'], SubuserPermission::ScheduleDelete);
        $schedule = $this->find($server, $a['schedule']);
        $task = $schedule->tasks()->where('id', (int) $a['task'])->first();

        if (!$task) {
            throw new ToolException('Task not found in this schedule.');
        }

        $schedule->tasks()->where('sequence_id', '>', $task->sequence_id)->decrement('sequence_id');
        $task->delete();
        $this->log($ctx, 'server:task.delete', ['name' => $schedule->name], $schedule, $task);

        return self::format($schedule->refresh());
    }
}
