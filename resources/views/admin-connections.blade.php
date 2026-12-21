<x-filament-panels::page>
    <x-filament::section icon="tabler-info-circle" compact>
        <div style="font-size:.875rem;display:grid;gap:.25rem;">
            <div>{{ trans('pelican-mcp::strings.connections.server_url') }} : <code>{{ url('/mcp') }}</code></div>
            <div style="opacity:.75">{{ trans('pelican-mcp::strings.admin.settings_hint') }}</div>
        </div>
    </x-filament::section>

    {{ $this->table }}
</x-filament-panels::page>
