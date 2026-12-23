{{-- Inline styles only: plugin views are not scanned by the panel's Tailwind build. --}}
<x-filament-panels::page>
    <div x-data="{
        copied: null,
        copyText(text, key) {
            const done = () => { this.copied = key; setTimeout(() => { if (this.copied === key) this.copied = null }, 1500) };
            if (navigator.clipboard && window.isSecureContext) {
                navigator.clipboard.writeText(text).then(done, () => this.fallback(text, done));
            } else {
                this.fallback(text, done);
            }
        },
        fallback(text, done) {
            const area = document.createElement('textarea');
            area.value = text;
            area.setAttribute('readonly', '');
            area.style.position = 'fixed';
            area.style.opacity = '0';
            document.body.appendChild(area);
            area.select();
            try { document.execCommand('copy'); done(); } catch (e) {}
            area.remove();
        },
    }" style="display:grid;gap:1.5rem;">
    @if ($newToken)
        <x-filament::section icon="tabler-key" icon-color="success" :heading="trans('pelican-mcp::strings.connections.token_created')">
            <p style="font-size:.875rem;margin-bottom:.75rem;">{{ trans('pelican-mcp::strings.connections.token_once') }}</p>
            <div style="display:flex;gap:.5rem;align-items:center;flex-wrap:wrap;">
                <code x-ref="tok" style="flex:1;min-width:16rem;padding:.5rem .75rem;border-radius:.375rem;background:rgba(127,127,127,.12);font-size:.8rem;word-break:break-all;">{{ $newToken }}</code>
                <x-filament::button size="xs" color="gray" icon="tabler-copy" type="button" x-on:click="copyText($refs.tok.innerText.trim(), 'tok')">
                    <span x-text="copied === 'tok' ? @js(trans('pelican-mcp::strings.connections.copied')) : @js(trans('pelican-mcp::strings.connections.copy'))"></span>
                </x-filament::button>
                <x-filament::button size="xs" color="gray" wire:click="dismissToken">OK</x-filament::button>
            </div>
        </x-filament::section>
    @endif

    <x-filament::section icon="tabler-plug" :heading="trans('pelican-mcp::strings.connections.how_heading')" collapsible>
        <div style="display:grid;gap:1rem;font-size:.875rem;">
            <div>
                <strong>{{ trans('pelican-mcp::strings.connections.server_url') }}</strong>
                <div style="display:flex;gap:.5rem;align-items:center;margin-top:.25rem;flex-wrap:wrap;">
                    <code x-ref="url" style="padding:.25rem .5rem;border-radius:.375rem;background:rgba(127,127,127,.12)">{{ $this->mcpUrl() }}</code>
                    <x-filament::button size="xs" color="gray" icon="tabler-copy" type="button" x-on:click="copyText($refs.url.innerText.trim(), 'url')">
                    <span x-text="copied === 'url' ? @js(trans('pelican-mcp::strings.connections.copied')) : @js(trans('pelican-mcp::strings.connections.copy'))"></span>
                </x-filament::button>
                </div>
            </div>
            <div>
                <strong>Claude.ai / Claude Desktop / ChatGPT</strong>
                <p style="opacity:.75">{{ trans('pelican-mcp::strings.connections.how_oauth') }}</p>
            </div>
            <div>
                <div style="display:flex;justify-content:space-between;align-items:center;gap:.5rem;">
                    <strong>Claude Code</strong>
                    <x-filament::button size="xs" color="gray" icon="tabler-copy" type="button" x-on:click="copyText($refs.cc.innerText.trim(), 'cc')">
                    <span x-text="copied === 'cc' ? @js(trans('pelican-mcp::strings.connections.copied')) : @js(trans('pelican-mcp::strings.connections.copy'))"></span>
                </x-filament::button>
                </div>
                <pre x-ref="cc" style="margin-top:.25rem;padding:.5rem .75rem;border-radius:.375rem;background:rgba(127,127,127,.12);overflow-x:auto;font-size:.75rem;">claude mcp add --transport http pelican {{ $this->mcpUrl() }}</pre>
                <div style="display:flex;justify-content:space-between;align-items:center;gap:.5rem;margin-top:.5rem;">
                    <span style="opacity:.75">{{ trans('pelican-mcp::strings.connections.or_token') }}</span>
                    <x-filament::button size="xs" color="gray" icon="tabler-copy" type="button" x-on:click="copyText($refs.cct.innerText.trim(), 'cct')">
                    <span x-text="copied === 'cct' ? @js(trans('pelican-mcp::strings.connections.copied')) : @js(trans('pelican-mcp::strings.connections.copy'))"></span>
                </x-filament::button>
                </div>
                <pre x-ref="cct" style="margin-top:.25rem;padding:.5rem .75rem;border-radius:.375rem;background:rgba(127,127,127,.12);overflow-x:auto;font-size:.75rem;">claude mcp add --transport http pelican {{ $this->mcpUrl() }} --header "Authorization: Bearer {{ $newToken ?: 'pmcp_...' }}"</pre>
            </div>
            <div>
                <div style="display:flex;justify-content:space-between;align-items:center;gap:.5rem;">
                    <strong>Cursor / VS Code / {{ trans('pelican-mcp::strings.connections.other_clients') }}</strong>
                    <x-filament::button size="xs" color="gray" icon="tabler-copy" type="button" x-on:click="copyText($refs.json.innerText.trim(), 'json')">
                    <span x-text="copied === 'json' ? @js(trans('pelican-mcp::strings.connections.copied')) : @js(trans('pelican-mcp::strings.connections.copy'))"></span>
                </x-filament::button>
                </div>
                <pre x-ref="json" style="margin-top:.25rem;padding:.5rem .75rem;border-radius:.375rem;background:rgba(127,127,127,.12);overflow-x:auto;font-size:.75rem;">{
  "mcpServers": {
    "pelican": {
      "url": "{{ $this->mcpUrl() }}",
      "headers": { "Authorization": "Bearer {{ $newToken ?: 'pmcp_...' }}" }
    }
  }
}</pre>
            </div>
            <p style="opacity:.75">{{ trans('pelican-mcp::strings.authorize.limits_note') }}</p>
        </div>
    </x-filament::section>
    </div>

    {{ $this->table }}
</x-filament-panels::page>
