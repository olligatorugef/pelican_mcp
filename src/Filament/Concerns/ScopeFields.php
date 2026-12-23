<?php

namespace Xolli\PelicanMcp\Filament\Concerns;

use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Xolli\PelicanMcp\Support\Scopes;

/**
 * Permission picker shared by the consent screen, personal tokens and "Edit permissions":
 * one-click presets (read only / manage / everything) plus the detailed checkboxes.
 */
trait ScopeFields
{
    /**
     * @param  string[]  $grantable
     * @return array<string, string[]>
     */
    public static function scopePresets(array $grantable): array
    {
        $admin = [Scopes::ADMIN_READ, Scopes::ADMIN_WRITE];

        $presets = [
            'read' => array_values(array_intersect([Scopes::SERVERS_READ, Scopes::FILES_READ], $grantable)),
            'manage' => array_values(array_diff($grantable, $admin)),
            'full' => array_values($grantable),
        ];

        // Without admin scopes, "manage" and "full" are the same thing.
        if ($presets['manage'] === $presets['full']) {
            unset($presets['manage']);
        }

        return $presets;
    }

    /** @param string[] $scopes @param string[] $grantable */
    public static function presetFor(array $scopes, array $grantable): string
    {
        sort($scopes);
        foreach (self::scopePresets($grantable) as $key => $preset) {
            sort($preset);
            if ($preset === $scopes) {
                return $key;
            }
        }

        return 'custom';
    }

    /**
     * @param  string[]  $grantable
     * @return array<int, mixed>
     */
    protected static function scopeFields(array $grantable): array
    {
        $defs = Scopes::definitions();
        $t = fn (string $k) => trans("pelican-mcp::strings.presets.$k");
        $presets = self::scopePresets($grantable);

        $options = [];
        $descriptions = [];
        foreach (array_keys($presets) as $key) {
            $options[$key] = $t($key);
            $descriptions[$key] = $t($key . '_desc');
        }
        $options['custom'] = $t('custom');
        $descriptions['custom'] = $t('custom_desc');

        $ordered = array_values(array_intersect(Scopes::all(), $grantable));

        return [
            Radio::make('preset')
                ->label(trans('pelican-mcp::strings.authorize.permissions'))
                ->options($options)
                ->descriptions($descriptions)
                ->live()
                ->afterStateUpdated(function (?string $state, Set $set) use ($presets) {
                    if ($state !== null && isset($presets[$state])) {
                        $set('scopes', $presets[$state]);
                    }
                }),
            CheckboxList::make('scopes')
                ->hiddenLabel()
                ->options(collect($ordered)->mapWithKeys(fn ($s) => [$s => $defs[$s]['label'] . (in_array($defs[$s]['risk'], ['high', 'critical'], true) ? ' ⚠' : '')])->all())
                ->descriptions(collect($ordered)->mapWithKeys(fn ($s) => [$s => $defs[$s]['description']])->all())
                ->columns(2)
                ->bulkToggleable()
                ->live()
                ->afterStateUpdated(fn (?array $state, Set $set) => $set('preset', self::presetFor($state ?? [], $grantable)))
                ->required(),
        ];
    }

    /** "All my servers" / "Only selected servers" + the server picker. */
    protected static function serverFields(\Closure $serverOptions): array
    {
        return [
            Radio::make('server_access')
                ->label(trans('pelican-mcp::strings.authorize.server_access'))
                ->options([
                    'all' => trans('pelican-mcp::strings.authorize.all_servers'),
                    'selected' => trans('pelican-mcp::strings.authorize.selected_servers'),
                ])
                ->live()
                ->required(),
            Select::make('servers')
                ->label(trans('pelican-mcp::strings.authorize.servers'))
                ->multiple()
                ->searchable()
                ->options($serverOptions)
                ->visible(fn (Get $get) => $get('server_access') === 'selected')
                ->required(fn (Get $get) => $get('server_access') === 'selected'),
        ];
    }
}
