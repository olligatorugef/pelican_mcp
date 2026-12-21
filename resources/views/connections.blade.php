{{-- Inline styles only: plugin views are not scanned by the panel's Tailwind build. --}}
<x-filament-panels::page>
    @if ($newToken)
        <x-filament::section icon="tabler-key" icon-color="success" :heading="trans('pelican-mcp::strings.connections.token_created')">
            <p style="font-size:.875rem;margin-bottom:.75rem;">{{ trans('pelican-mcp::strings.connections.token_once') }}</p>
            <div x-data="{ copied: false }" style="display:flex;gap:.5rem;align-items:center;">
                <x-filament::input.wrapper style="flex:1">
                    <x-filament::input type="text" readonly :value="$newToken" style="font-family:monospace" x-ref="tok" />
                </x-filament::input.wrapper>
                <x-filament::button color="gray" icon="tabler-copy" x-on:click="navigator.clipboard.writeText($refs.tok.value); copied = true">
                    <span x-text="copied ? '✓' : @js(trans('pelican-mcp::strings.connections.copy'))"></span>
                </x-filament::button>
                <x-filament::button color="gray" wire:click="dismissToken">OK</x-filament::button>
            </div>
        </x-filament::section>
    @endif

    <x-filament::section icon="tabler-plug" :heading="trans('pelican-mcp::strings.connections.how_heading')" collapsible>
        <div style="display:grid;gap:1rem;font-size:.875rem;">
            <div>
                <strong>{{ trans('pelican-mcp::strings.connections.server_url') }}</strong>
                <div x-data style="display:flex;gap:.5rem;align-items:center;margin-top:.25rem;">
                    <code style="padding:.25rem .5rem;border-radius:.375rem;background:rgba(127,127,127,.12)">{{ $this->mcpUrl() }}</code>
                    <x-filament::icon-button icon="tabler-copy" color="gray" size="sm" x-on:click="navigator.clipboard.writeText(@js($this->mcpUrl()))" />
                </div>
            </div>
            <div>
                <strong>Claude.ai / Claude Desktop / ChatGPT</strong>
                <p style="opacity:.75">{{ trans('pelican-mcp::strings.connections.how_oauth') }}</p>
            </div>
            <div>
                <strong>Claude Code</strong>
                <pre style="margin-top:.25rem;padding:.5rem .75rem;border-radius:.375rem;background:rgba(127,127,127,.12);overflow-x:auto;font-size:.75rem;">claude mcp add --transport http pelican {{ $this->mcpUrl() }}
# {{ trans('pelican-mcp::strings.connections.or_token') }}
claude mcp add --transport http pelican {{ $this->mcpUrl() }} --header "Authorization: Bearer pmcp_..."</pre>
            </div>
            <div>
                <strong>Cursor / VS Code / {{ trans('pelican-mcp::strings.connections.other_clients') }}</strong>
                <pre style="margin-top:.25rem;padding:.5rem .75rem;border-radius:.375rem;background:rgba(127,127,127,.12);overflow-x:auto;font-size:.75rem;">{
  "mcpServers": {
    "pelican": {
      "url": "{{ $this->mcpUrl() }}",
      "headers": { "Authorization": "Bearer pmcp_..." }
    }
  }
}</pre>
            </div>
            <p style="opacity:.75">{{ trans('pelican-mcp::strings.authorize.limits_note') }}</p>
        </div>
    </x-filament::section>

    {{ $this->table }}
</x-filament-panels::page>
