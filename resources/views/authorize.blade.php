{{-- Inline styles only: plugin views are not scanned by the panel's Tailwind build. --}}
<x-filament-panels::page.simple>
    @if ($fatalError)
        <x-filament::section icon="tabler-alert-triangle" icon-color="danger">
            {{ $fatalError }}
        </x-filament::section>
        <x-filament::button tag="a" :href="filament()->getPanel('app')->getUrl()" color="gray">
            {{ trans('pelican-mcp::strings.authorize.back') }}
        </x-filament::button>
    @else
        <x-filament::section compact>
            <div style="display:flex;justify-content:space-between;gap:1rem;font-size:.875rem;">
                <span style="opacity:.65">{{ trans('pelican-mcp::strings.authorize.account') }}</span>
                <strong>{{ filament()->auth()->user()->username }}</strong>
            </div>
            <div style="display:flex;justify-content:space-between;gap:1rem;font-size:.875rem;margin-top:.5rem;">
                <span style="opacity:.65">{{ trans('pelican-mcp::strings.authorize.redirect') }}</span>
                <code style="font-size:.8rem">{{ $redirectHost }}</code>
            </div>
            @if ($clientType === 'dynamic')
                <p style="font-size:.75rem;opacity:.65;margin-top:.75rem;">{{ trans('pelican-mcp::strings.authorize.unverified') }}</p>
            @endif
        </x-filament::section>

        <form wire:submit="approve" style="display:grid;gap:1.5rem;">
            {{ $this->form }}

            <p style="font-size:.75rem;opacity:.65;">{{ trans('pelican-mcp::strings.authorize.limits_note') }}</p>

            <div style="display:flex;gap:.75rem;">
                <x-filament::button type="submit" style="flex:1" icon="tabler-check">
                    {{ trans('pelican-mcp::strings.authorize.approve') }}
                </x-filament::button>
                <x-filament::button type="button" color="gray" wire:click="deny" style="flex:1">
                    {{ trans('pelican-mcp::strings.authorize.deny') }}
                </x-filament::button>
            </div>
        </form>
    @endif
</x-filament-panels::page.simple>
