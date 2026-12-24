<?php

namespace Xolli\PelicanMcp\Filament\App\Pages;

use App\Models\User;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Xolli\PelicanMcp\Filament\Concerns\McpTokenTable;
use Xolli\PelicanMcp\Models\McpToken;
use Xolli\PelicanMcp\Support\Scopes;
use Xolli\PelicanMcp\Support\TokenIssuer;

class McpConnections extends Page implements HasTable
{
    use InteractsWithTable;
    use McpTokenTable;

    protected string $view = 'pelican-mcp::connections';

    protected static ?string $slug = 'mcp-connections';

    protected static bool $shouldRegisterNavigation = false;

    /** Shown once, right after creation. */
    public ?string $newToken = null;

    public function getTitle(): string|Htmlable
    {
        return trans('pelican-mcp::strings.nav.connections');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return trans('pelican-mcp::strings.connections.subheading');
    }

    public function mcpUrl(): string
    {
        return url('/mcp');
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => McpToken::query()->active()->with('client')->where('user_id', Filament::auth()->id()))
            ->columns(self::tokenColumns())
            ->recordActions([self::editPermissionsAction(), self::revokeAction()])
            ->defaultSort('created_at', 'desc')
            ->emptyStateHeading(trans('pelican-mcp::strings.connections.empty'))
            ->emptyStateDescription(trans('pelican-mcp::strings.connections.empty_desc'))
            ->emptyStateIcon('tabler-robot');
    }

    protected function getHeaderActions(): array
    {
        $t = fn (string $k) => trans("pelican-mcp::strings.connections.$k");

        return [
            Action::make('create_token')
                ->label($t('create_token'))
                ->icon('tabler-key')
                ->visible(fn () => (bool) config('pelican-mcp.allow_personal_tokens', true))
                ->modalWidth('3xl')
                ->fillForm(function () {
                    $grantable = Scopes::grantableBy(Filament::auth()->user());
                    $scopes = array_values(array_intersect(Scopes::DEFAULT, $grantable));

                    return ['preset' => self::presetFor($scopes, $grantable), 'scopes' => $scopes, 'disabled_tools' => [], 'server_access' => 'all', 'expires' => '90'];
                })
                ->schema(function () use ($t) {
                    /** @var User $user */
                    $user = Filament::auth()->user();
                    $defs = Scopes::definitions();
                    $grantable = Scopes::grantableBy($user);

                    return [
                        TextInput::make('name')->label($t('token_name'))->placeholder('Claude Code')->required()->maxLength(100),
                        ...self::scopeFields($grantable),
                        ...self::serverFields(fn () => $user->accessibleServers()->orderBy('servers.name')->limit(500)->pluck('servers.name', 'servers.id')->all()),
                        Select::make('expires')->label($t('expires'))
                            ->options(['30' => $t('days_30'), '90' => $t('days_90'), '365' => $t('days_365'), 'never' => $t('never')])
                            ->default('90')->required(),
                    ];
                })
                ->action(function (array $data) {
                    /** @var User $user */
                    $user = Filament::auth()->user();
                    $scopes = array_values(array_intersect($data['scopes'] ?? [], Scopes::grantableBy($user)));

                    $serverIds = null;
                    if (($data['server_access'] ?? 'all') === 'selected') {
                        $serverIds = $user->accessibleServers()->whereIn('servers.id', array_map('intval', $data['servers'] ?? []))->pluck('servers.id')->all();
                    }

                    $expires = ($data['expires'] ?? 'never') === 'never' ? null : now()->addDays((int) $data['expires']);

                    [, $plain] = TokenIssuer::personal($user, $data['name'], $scopes, $serverIds, $expires, self::cleanDisabledTools($data['disabled_tools'] ?? [], $scopes));
                    $this->newToken = $plain;
                }),
        ];
    }

    public function dismissToken(): void
    {
        $this->newToken = null;
    }
}
