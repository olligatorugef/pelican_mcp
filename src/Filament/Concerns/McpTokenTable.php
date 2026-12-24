<?php

namespace Xolli\PelicanMcp\Filament\Concerns;

use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Xolli\PelicanMcp\Models\McpToken;
use Xolli\PelicanMcp\Support\Scopes;

trait McpTokenTable
{
    use ScopeFields;

    /** @return array<int, TextColumn> */
    protected static function tokenColumns(): array
    {
        $t = fn (string $k) => trans("pelican-mcp::strings.table.$k");

        return [
            TextColumn::make('name')->label($t('name'))->searchable()->weight('bold')
                ->description(fn (McpToken $r) => $r->isPersonal() ? $t('personal') : $t('oauth') . ($r->client?->registration_type === 'metadata' ? ' · ' . parse_url($r->client_id, PHP_URL_HOST) : '')),
            TextColumn::make('scopes')->label($t('scopes'))->badge()->separator(',')
                ->color(fn (string $state) => match (Scopes::definitions()[$state]['risk'] ?? 'low') { 'critical' => 'danger', 'high' => 'warning', 'medium' => 'info', default => 'gray' })
                ->description(fn (McpToken $r) => $r->disabled_tools ? trans_choice('pelican-mcp::strings.table.n_tools_off', count($r->disabled_tools), ['count' => count($r->disabled_tools)]) : null),
            TextColumn::make('server_ids')->label($t('servers'))
                ->state(fn (McpToken $r) => $r->server_ids === null ? $t('all_servers') : trans_choice('pelican-mcp::strings.table.n_servers', count($r->server_ids), ['count' => count($r->server_ids)])),
            TextColumn::make('last_used_at')->label($t('last_used'))->since()->placeholder($t('never'))
                ->description(fn (McpToken $r) => $r->last_used_ip),
            TextColumn::make('expires')->label($t('expires'))
                ->state(fn (McpToken $r) => $r->isPersonal() ? ($r->access_expires_at?->diffForHumans() ?? $t('never')) : ($r->refresh_expires_at?->diffForHumans() ?? '—')),
            TextColumn::make('created_at')->label($t('created'))->dateTime()->sortable()->toggleable(isToggledHiddenByDefault: true),
        ];
    }

    /**
     * Change what a connection may do without reconnecting the AI app.
     * Only the owner of the connection sees it, and only within their own rights.
     */
    protected static function editPermissionsAction(): Action
    {
        return Action::make('edit_permissions')
            ->label(trans('pelican-mcp::strings.table.edit_permissions'))
            ->icon('tabler-adjustments')
            ->modalWidth('3xl')
            ->visible(fn (McpToken $record) => $record->user_id === auth()->id() && $record->revoked_at === null)
            ->fillForm(function (McpToken $record) {
                $grantable = Scopes::grantableBy($record->user);
                $scopes = array_values(array_intersect($record->scopes ?? [], $grantable));
                $disabled = self::cleanDisabledTools($record->disabled_tools, $scopes);

                return [
                    'preset' => self::presetFor($scopes, $grantable, $disabled),
                    'scopes' => $scopes,
                    'disabled_tools' => $disabled,
                    'server_access' => $record->server_ids === null ? 'all' : 'selected',
                    'servers' => array_map('strval', $record->server_ids ?? []),
                ];
            })
            ->schema(fn (McpToken $record) => [
                ...self::scopeFields(Scopes::grantableBy($record->user)),
                ...self::serverFields(fn () => $record->user->accessibleServers()->orderBy('servers.name')->limit(500)->pluck('servers.name', 'servers.id')->all()),
            ])
            ->action(function (McpToken $record, array $data) {
                if ($record->user_id !== auth()->id()) {
                    return;
                }

                $scopes = array_values(array_intersect(Scopes::all(), $data['scopes'] ?? [], Scopes::grantableBy($record->user)));
                if ($scopes === []) {
                    return;
                }

                $serverIds = null;
                if (($data['server_access'] ?? 'all') === 'selected') {
                    $serverIds = $record->user->accessibleServers()->whereIn('servers.id', array_map('intval', $data['servers'] ?? []))
                        ->pluck('servers.id')->map(fn ($id) => (int) $id)->all();
                    if ($serverIds === []) {
                        return;
                    }
                }

                $record->forceFill([
                    'scopes' => $scopes,
                    'server_ids' => $serverIds,
                    'disabled_tools' => self::cleanDisabledTools($data['disabled_tools'] ?? [], $scopes) ?: null,
                ])->save();

                Notification::make()->title(trans('pelican-mcp::strings.table.permissions_saved'))->body(trans('pelican-mcp::strings.table.permissions_saved_desc'))->success()->send();
            });
    }

    protected static function revokeAction(): Action
    {
        return Action::make('revoke')
            ->label(trans('pelican-mcp::strings.table.revoke'))
            ->icon('tabler-plug-connected-x')
            ->color('danger')
            ->requiresConfirmation()
            ->modalDescription(trans('pelican-mcp::strings.table.revoke_confirm'))
            ->action(fn (McpToken $record) => $record->revoke());
    }
}
