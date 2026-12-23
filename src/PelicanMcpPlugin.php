<?php

namespace Xolli\PelicanMcp;

use App\Contracts\Plugins\HasPluginSettings;
use App\Traits\EnvironmentWriterTrait;
use Filament\Actions\Action;
use Filament\Contracts\Plugin;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Panel;
use Illuminate\Support\Facades\Route;
use Xolli\PelicanMcp\Filament\Admin\Pages\McpAdminConnections;
use Xolli\PelicanMcp\Filament\App\Pages\AuthorizeMcp;
use Xolli\PelicanMcp\Filament\App\Pages\McpConnections;

class PelicanMcpPlugin implements HasPluginSettings, Plugin
{
    use EnvironmentWriterTrait;

    public function getId(): string
    {
        return 'pelican-mcp';
    }

    public function register(Panel $panel): void
    {
        if ($panel->getId() === 'app') {
            $panel->pages([McpConnections::class]);

            // Consent screen: behind the panel's login and multi-factor checks.
            $panel->authenticatedRoutes(fn () => Route::get('/mcp-authorize', AuthorizeMcp::class)->name('mcp-authorize'));

            $panel->userMenuItems([
                'pelican-mcp' => Action::make('pelican-mcp')
                    ->label(fn () => trans('pelican-mcp::strings.nav.connections'))
                    ->icon('tabler-robot')
                    ->url(fn () => McpConnections::getUrl(panel: 'app')),
            ]);
        }

        if ($panel->getId() === 'admin') {
            $panel->pages([McpAdminConnections::class]);
        }
    }

    public function boot(Panel $panel): void {}

    public function getSettingsFormData(): array
    {
        return config('pelican-mcp');
    }

    public function getSettingsForm(): array
    {
        $t = fn (string $k) => trans("pelican-mcp::strings.settings.$k");

        return [
            Toggle::make('enabled')->label($t('enabled'))->helperText($t('enabled_help'))->inline(false),
            Select::make('tool_mode')->label($t('tool_mode'))->helperText($t('tool_mode_help'))->required()->selectablePlaceholder(false)
                ->options(['compact' => $t('mode_compact'), 'full' => $t('mode_full'), 'all' => $t('mode_all')]),
            Toggle::make('allow_dynamic_registration')->label($t('dcr'))->helperText($t('dcr_help'))->inline(false),
            Toggle::make('allow_client_metadata_documents')->label($t('cimd'))->helperText($t('cimd_help'))->inline(false),
            Toggle::make('allow_personal_tokens')->label($t('personal'))->helperText($t('personal_help'))->inline(false),
            Toggle::make('allow_admin_scopes')->label($t('admin_scopes'))->helperText($t('admin_scopes_help'))->inline(false),
            TextInput::make('access_token_ttl')->label($t('access_ttl'))->numeric()->minValue(300)->maxValue(86400)->suffix('s')->required(),
            TextInput::make('refresh_token_ttl_days')->label($t('refresh_ttl'))->numeric()->minValue(1)->maxValue(365)->suffix($t('days'))->required(),
            TextInput::make('rate_limit')->label($t('rate_limit'))->numeric()->minValue(10)->maxValue(10000)->suffix('/min')->required(),
            TextInput::make('script_max_calls')->label($t('script_max_calls'))->helperText($t('script_max_calls_help'))->numeric()->minValue(1)->maxValue(500)->required(),
            TextInput::make('max_file_read')->label($t('max_file_read'))->numeric()->minValue(1024)->suffix('bytes')->required(),
        ];
    }

    public function saveSettings(array $data): void
    {
        $bool = fn ($v) => $v ? 'true' : 'false';

        $this->writeToEnvironment([
            'PELICAN_MCP_ENABLED' => $bool($data['enabled'] ?? true),
            'PELICAN_MCP_TOOL_MODE' => in_array($data['tool_mode'] ?? '', ['compact', 'full', 'all'], true) ? $data['tool_mode'] : 'compact',
            'PELICAN_MCP_SCRIPT_MAX_CALLS' => (int) ($data['script_max_calls'] ?? 50),
            'PELICAN_MCP_ALLOW_DCR' => $bool($data['allow_dynamic_registration'] ?? true),
            'PELICAN_MCP_ALLOW_CIMD' => $bool($data['allow_client_metadata_documents'] ?? true),
            'PELICAN_MCP_ALLOW_PERSONAL_TOKENS' => $bool($data['allow_personal_tokens'] ?? true),
            'PELICAN_MCP_ALLOW_ADMIN_SCOPES' => $bool($data['allow_admin_scopes'] ?? true),
            'PELICAN_MCP_ACCESS_TTL' => (int) $data['access_token_ttl'],
            'PELICAN_MCP_REFRESH_TTL_DAYS' => (int) $data['refresh_token_ttl_days'],
            'PELICAN_MCP_RATE_LIMIT' => (int) $data['rate_limit'],
            'PELICAN_MCP_MAX_FILE_READ' => (int) $data['max_file_read'],
        ]);

        Notification::make()->title(trans('pelican-mcp::strings.settings.saved'))->success()->send();
    }
}
