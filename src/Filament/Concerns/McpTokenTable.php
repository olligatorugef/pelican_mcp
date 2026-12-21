<?php

namespace Xolli\PelicanMcp\Filament\Concerns;

use Filament\Actions\Action;
use Filament\Tables\Columns\TextColumn;
use Xolli\PelicanMcp\Models\McpToken;
use Xolli\PelicanMcp\Support\Scopes;

trait McpTokenTable
{
    /** @return array<int, TextColumn> */
    protected static function tokenColumns(): array
    {
        $t = fn (string $k) => trans("pelican-mcp::strings.table.$k");

        return [
            TextColumn::make('name')->label($t('name'))->searchable()->weight('bold')
                ->description(fn (McpToken $r) => $r->isPersonal() ? $t('personal') : $t('oauth') . ($r->client?->registration_type === 'metadata' ? ' · ' . parse_url($r->client_id, PHP_URL_HOST) : '')),
            TextColumn::make('scopes')->label($t('scopes'))->badge()->separator(',')
                ->color(fn (string $state) => match (Scopes::definitions()[$state]['risk'] ?? 'low') { 'critical' => 'danger', 'high' => 'warning', 'medium' => 'info', default => 'gray' }),
            TextColumn::make('server_ids')->label($t('servers'))
                ->state(fn (McpToken $r) => $r->server_ids === null ? $t('all_servers') : trans_choice('pelican-mcp::strings.table.n_servers', count($r->server_ids), ['count' => count($r->server_ids)])),
            TextColumn::make('last_used_at')->label($t('last_used'))->since()->placeholder($t('never'))
                ->description(fn (McpToken $r) => $r->last_used_ip),
            TextColumn::make('expires')->label($t('expires'))
                ->state(fn (McpToken $r) => $r->isPersonal() ? ($r->access_expires_at?->diffForHumans() ?? $t('never')) : ($r->refresh_expires_at?->diffForHumans() ?? '—')),
            TextColumn::make('created_at')->label($t('created'))->dateTime()->sortable()->toggleable(isToggledHiddenByDefault: true),
        ];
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
