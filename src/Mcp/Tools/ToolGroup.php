<?php

namespace Xolli\PelicanMcp\Mcp\Tools;

use App\Facades\Activity;
use App\Models\Server;
use Closure;
use Xolli\PelicanMcp\Mcp\Tool;
use Xolli\PelicanMcp\Mcp\ToolContext;
use Xolli\PelicanMcp\Mcp\ToolException;

abstract class ToolGroup
{
    /** @return Tool[] */
    abstract public function tools(): array;

    /**
     * @param  array<string, mixed>  $properties
     * @param  string[]  $required
     * @param  array{readOnly?: bool, destructive?: bool, idempotent?: bool, visible?: Closure}  $hints
     */
    protected function tool(string $name, string $title, string $description, string $scope, array $properties, array $required, Closure $handler, array $hints = []): Tool
    {
        return new Tool(
            name: $name,
            title: $title,
            description: $description,
            scope: $scope,
            properties: $properties,
            required: $required,
            handler: $handler,
            readOnly: $hints['readOnly'] ?? false,
            destructive: $hints['destructive'] ?? false,
            idempotent: $hints['idempotent'] ?? ($hints['readOnly'] ?? false),
            visible: $hints['visible'] ?? null,
        );
    }

    protected static function serverProp(): array
    {
        return ['server' => ['type' => 'string', 'description' => 'Server id: the 8 character short id from list_servers (full uuid or exact name also accepted).']];
    }

    protected static function str(string $description, array $extra = []): array
    {
        return ['type' => 'string', 'description' => $description] + $extra;
    }

    protected static function int(string $description, array $extra = []): array
    {
        return ['type' => 'integer', 'description' => $description] + $extra;
    }

    protected static function bool(string $description): array
    {
        return ['type' => 'boolean', 'description' => $description];
    }

    protected static function strings(string $description): array
    {
        return ['type' => 'array', 'items' => ['type' => 'string'], 'description' => $description];
    }

    protected static function path(mixed $value, string $default = '/'): string
    {
        $value = is_string($value) && $value !== '' ? $value : $default;

        if (str_contains($value, "\0")) {
            throw new ToolException('Invalid path.');
        }

        return '/' . ltrim(str_replace('\\', '/', $value), '/');
    }

    /** @return string[] */
    protected static function stringList(mixed $value, string $field): array
    {
        if (is_string($value)) {
            $value = [$value];
        }

        if (!is_array($value) || $value === []) {
            throw new ToolException("\"$field\" must be a non-empty list of strings.");
        }

        return array_values(array_map(fn ($v) => (string) $v, $value));
    }

    /** Activity entry tagged as coming from MCP. */
    protected function log(ToolContext $ctx, string $event, array $properties = [], mixed ...$subjects): void
    {
        $activity = Activity::event($event)->property(array_merge($properties, ['via' => 'mcp', 'mcp_client' => $ctx->token->name]));
        if ($subjects) {
            $activity->subject(...$subjects);
        }
        $activity->log();
    }

    protected static function serverSummary(Server $server, ToolContext $ctx): array
    {
        return [
            'id' => $server->uuid_short,
            'uuid' => $server->uuid,
            'name' => $server->name,
            'description' => $server->description ?: null,
            'node' => $server->node?->name,
            'egg' => $server->egg?->name,
            'status' => $server->status?->value ?? ($server->isSuspended() ? 'suspended' : 'installed'),
            'is_owner' => $server->owner_id === $ctx->user->id,
            'address' => $server->allocation ? $server->allocation->address : null,
            'limits' => [
                'memory_mb' => $server->memory,
                'swap_mb' => $server->swap,
                'disk_mb' => $server->disk,
                'cpu_percent' => $server->cpu,
            ],
            'feature_limits' => [
                'databases' => $server->database_limit,
                'allocations' => $server->allocation_limit,
                'backups' => $server->backup_limit,
            ],
        ];
    }

    protected static function stripAnsi(string $line): string
    {
        return preg_replace('/\x1B\[[0-9;?]*[ -\/]*[@-~]|\x1B\][^\x07]*\x07/', '', $line) ?? $line;
    }
}
