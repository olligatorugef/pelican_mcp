<?php

namespace Xolli\PelicanMcp\Filament\Concerns;

use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\ViewField;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Xolli\PelicanMcp\Mcp\Tool;
use Xolli\PelicanMcp\Mcp\ToolRegistry;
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

    /**
     * Tools of each scope, for the arrow next to every category.
     *
     * @return array<string, array<int, array{name: string, title: string, description: string}>>
     */
    public static function toolsByScope(): array
    {
        $byScope = [];
        foreach (app(ToolRegistry::class)->all() as $tool) {
            /** @var Tool $tool */
            $byScope[$tool->scope][] = ['name' => $tool->name, 'title' => $tool->title, 'description' => $tool->description];
        }

        return $byScope;
    }

    /**
     * Keep only real tools that belong to a granted scope, so the list stays small and meaningful.
     *
     * @param  mixed  $disabled
     * @param  string[]  $scopes
     * @return string[]
     */
    public static function cleanDisabledTools(mixed $disabled, array $scopes): array
    {
        if (!is_array($disabled) || $disabled === []) {
            return [];
        }

        $valid = [];
        foreach (self::toolsByScope() as $scope => $tools) {
            if (in_array($scope, $scopes, true)) {
                array_push($valid, ...array_column($tools, 'name'));
            }
        }

        return array_values(array_intersect($valid, array_map('strval', $disabled)));
    }

    /** @param string[] $scopes @param string[] $grantable @param string[] $disabled */
    public static function presetFor(array $scopes, array $grantable, array $disabled = []): string
    {
        if ($disabled !== []) {
            return 'custom';
        }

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
        $tools = self::toolsByScope();
        $picker = [];
        foreach ($ordered as $s) {
            $picker[$s] = [
                'label' => $defs[$s]['label'],
                'description' => $defs[$s]['description'],
                'warn' => in_array($defs[$s]['risk'], ['high', 'critical'], true),
                'tools' => $tools[$s] ?? [],
            ];
        }

        return [
            Radio::make('preset')
                ->label(trans('pelican-mcp::strings.authorize.permissions'))
                ->options($options)
                ->descriptions($descriptions)
                ->live()
                ->afterStateUpdated(function (?string $state, Set $set) use ($presets) {
                    if ($state !== null && isset($presets[$state])) {
                        $set('scopes', $presets[$state]);
                        $set('disabled_tools', []);
                    }
                }),
            ViewField::make('scopes')
                ->hiddenLabel()
                ->view('pelican-mcp::scope-picker')
                ->viewData(['scopes' => $picker, 'toolsLabel' => trans('pelican-mcp::strings.authorize.choose_tools')])
                ->live()
                ->afterStateUpdated(fn (?array $state, Get $get, Set $set) => $set('preset', self::presetFor($state ?? [], $grantable, (array) ($get('disabled_tools') ?? []))))
                ->required(),
            Hidden::make('disabled_tools')
                ->default([])
                ->live()
                ->afterStateUpdated(fn (?array $state, Get $get, Set $set) => $set('preset', self::presetFor((array) ($get('scopes') ?? []), $grantable, $state ?? []))),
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
