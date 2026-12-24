<?php

namespace Xolli\PelicanMcp\Support;

use App\Models\ActivityLog;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Xolli\PelicanMcp\Models\McpToken;

/**
 * Marks in the activity log what an AI did through MCP.
 *
 * Every entry written while an MCP request runs gets "via: mcp" and the connection name, the
 * panel's own entries included. The activity tables then show a robot icon, "via MCP · name"
 * under the event, and a "Via MCP" filter.
 */
final class McpActivity
{
    private static bool $registered = false;

    public static function register(): void
    {
        // The service provider may boot more than once: hook in a single time.
        if (self::$registered) {
            return;
        }
        self::$registered = true;

        ActivityLog::creating(function (ActivityLog $log) {
            $token = self::currentToken();
            if ($token === null) {
                return;
            }

            $log->properties = collect($log->properties ?? [])->merge(['via' => 'mcp', 'mcp_client' => $token->name]);
        });

        // Both activity resources may share one list of table changes: add ours once per list.
        $lists = [];
        foreach (['App\\Filament\\Server\\Resources\\Activities\\ActivityResource', 'App\\Filament\\Admin\\Resources\\Activities\\ActivityResource'] as $resource) {
            if (!class_exists($resource) || !method_exists($resource, 'modifyTable')) {
                continue;
            }
            $list = property_exists($resource, 'customTableModifications')
                ? (new \ReflectionProperty($resource, 'customTableModifications'))->getDeclaringClass()->getName()
                : $resource;
            if (!isset($lists[$list])) {
                $lists[$list] = true;
                $resource::modifyTable(fn (Table $table) => self::modifyTable($table));
            }
        }
    }

    public static function isMcp(ActivityLog $log): bool
    {
        return ($log->properties['via'] ?? null) === 'mcp';
    }

    private static function currentToken(): ?McpToken
    {
        if (!app()->bound('request')) {
            return null;
        }

        $token = request()->attributes->get('mcp_token');

        return $token instanceof McpToken ? $token : null;
    }

    private static function modifyTable(Table $table): Table
    {
        if ($table->getColumn('event') === null) {
            return $table;
        }

        // Under the event name, where the panel shows the event key: other plugins use the user column.
        $table->getColumn('event')
            ?->icon(fn (ActivityLog $log) => self::isMcp($log) ? 'tabler-robot' : $log->getIcon())
            ->description(fn (ActivityLog $log) => self::isMcp($log)
                ? $log->event . ' · ' . trans('pelican-mcp::strings.activity.via', ['client' => (string) ($log->properties['mcp_client'] ?? 'AI')])
                : $log->event);

        if (method_exists($table, 'pushFilters')) {
            $table->pushFilters([
                TernaryFilter::make('pelican_mcp')
                    ->label(trans('pelican-mcp::strings.activity.filter'))
                    ->queries(
                        true: fn (Builder $query) => $query->where('properties->via', 'mcp'),
                        false: fn (Builder $query) => $query->where(fn (Builder $q) => $q->whereNull('properties->via')->orWhere('properties->via', '!=', 'mcp')),
                    ),
            ]);
        }

        return $table;
    }
}
