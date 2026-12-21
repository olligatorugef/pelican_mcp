<?php

namespace Xolli\PelicanMcp\Filament\Admin\Pages;

use App\Models\User;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Xolli\PelicanMcp\Filament\Concerns\McpTokenTable;
use Xolli\PelicanMcp\Models\McpToken;

/** Every active AI connection on the panel, for root admins. */
class McpAdminConnections extends Page implements HasTable
{
    use InteractsWithTable;
    use McpTokenTable;

    protected string $view = 'pelican-mcp::admin-connections';

    protected static ?string $slug = 'mcp-connections';

    protected static string|\BackedEnum|null $navigationIcon = 'tabler-robot';

    protected static ?int $navigationSort = 95;

    public static function canAccess(): bool
    {
        /** @var User|null $user */
        $user = Filament::auth()->user();

        return $user?->isRootAdmin() ?? false;
    }

    public static function getNavigationLabel(): string
    {
        return trans('pelican-mcp::strings.nav.admin');
    }

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return trans('admin/dashboard.advanced');
    }

    public function getTitle(): string|Htmlable
    {
        return trans('pelican-mcp::strings.nav.admin');
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => McpToken::query()->active()->with(['client', 'user']))
            ->columns([
                TextColumn::make('user.username')->label(trans('pelican-mcp::strings.table.user'))->searchable(),
                ...self::tokenColumns(),
            ])
            ->filters([
                SelectFilter::make('type')->label(trans('pelican-mcp::strings.table.type'))
                    ->options(['personal' => trans('pelican-mcp::strings.table.personal'), 'oauth' => trans('pelican-mcp::strings.table.oauth')])
                    ->query(fn ($query, array $data) => match ($data['value'] ?? null) {
                        'personal' => $query->whereNull('client_id'),
                        'oauth' => $query->whereNotNull('client_id'),
                        default => $query,
                    }),
            ])
            ->recordActions([self::revokeAction()])
            ->defaultSort('last_used_at', 'desc')
            ->emptyStateHeading(trans('pelican-mcp::strings.connections.empty'))
            ->emptyStateIcon('tabler-robot');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('revoke_all')
                ->label(trans('pelican-mcp::strings.table.revoke_all'))
                ->icon('tabler-plug-connected-x')
                ->color('danger')
                ->requiresConfirmation()
                ->modalDescription(trans('pelican-mcp::strings.table.revoke_all_confirm'))
                ->action(fn () => McpToken::query()->whereNull('revoked_at')->update(['revoked_at' => now()])),
        ];
    }
}
