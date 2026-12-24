@php
    $statePath = $getStatePath();
    $offPath = preg_replace('/scopes$/', 'disabled_tools', $statePath);
@endphp
<div
    x-data="{
        state: $wire.$entangle(@js($statePath)).live,
        off: $wire.$entangle(@js($offPath)).live,
        tools: @js(collect($scopes)->map(fn ($i) => array_column($i['tools'], 'name'))->all()),
        open: {},
        has(scope) { return Array.isArray(this.state) && this.state.includes(scope) },
        isOff(tool) { return Array.isArray(this.off) && this.off.includes(tool) },
        offList() { return Array.isArray(this.off) ? [...this.off] : [] },
        toggleScope(scope) {
            let s = Array.isArray(this.state) ? [...this.state] : [];
            let all = this.tools[scope] || [];
            if (s.includes(scope)) { this.state = s.filter(x => x !== scope); }
            else { this.state = [...s, scope]; }
            // Checking or unchecking a whole category resets its tools to all on.
            this.off = this.offList().filter(t => !all.includes(t));
        },
        toggleTool(scope, tool) {
            let all = this.tools[scope] || [];
            let o = this.offList();
            if (!this.has(scope)) {
                this.state = [...(Array.isArray(this.state) ? this.state : []), scope];
                o = o.filter(t => !all.includes(t)).concat(all.filter(t => t !== tool));
            } else if (o.includes(tool)) {
                o = o.filter(t => t !== tool);
            } else {
                o.push(tool);
                if (all.every(t => o.includes(t))) {
                    o = o.filter(t => !all.includes(t));
                    this.state = this.state.filter(x => x !== scope);
                }
            }
            this.off = o;
        },
        count(scope) { return this.has(scope) ? (this.tools[scope] || []).filter(t => !this.isOff(t)).length : 0 },
    }"
    class="mcp-sp"
>
    <style>
        .mcp-sp{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:.5rem}
        @media (max-width:768px){.mcp-sp{grid-template-columns:1fr}}
        .mcp-sp-item{border:1px solid rgba(127,127,127,.25);border-radius:.6rem;padding:.55rem .7rem;align-self:start}
        .mcp-sp-head{display:flex;align-items:flex-start;gap:.6rem}
        .mcp-sp-head input{margin-top:.2rem}
        .mcp-sp-text{flex:1;min-width:0;cursor:pointer}
        .mcp-sp-label{font-weight:600;font-size:.875rem}
        .mcp-sp-desc{font-size:.78rem;opacity:.7;margin-top:.1rem}
        .mcp-sp-arrow{display:inline-flex;align-items:center;gap:.25rem;font-size:.72rem;opacity:.75;padding:.15rem .35rem;border-radius:.4rem;white-space:nowrap}
        .mcp-sp-arrow:hover{opacity:1;background:rgba(127,127,127,.15)}
        .mcp-sp-arrow svg{width:.9rem;height:.9rem;transition:transform .15s}
        .mcp-sp-arrow.is-open svg{transform:rotate(90deg)}
        .mcp-sp-tools{margin:.5rem 0 0 1.6rem;display:grid;gap:.3rem}
        .mcp-sp-tool{display:flex;align-items:center;gap:.5rem;font-size:.8rem;cursor:pointer}
        .mcp-sp-tool code{font-size:.72rem;opacity:.6}
        .mcp-sp-tool.is-disabled{opacity:.45}
    </style>
    @foreach ($scopes as $scope => $info)
        @php($names = array_column($info['tools'], 'name'))
        <div class="mcp-sp-item" wire:key="mcp-scope-{{ $scope }}">
            <div class="mcp-sp-head">
                <input type="checkbox" class="fi-checkbox-input" :checked="has(@js($scope))" x-on:change="toggleScope(@js($scope))">
                <div class="mcp-sp-text" x-on:click="toggleScope(@js($scope))">
                    <div class="mcp-sp-label">{{ $info['label'] }}@if ($info['warn']) ⚠@endif</div>
                    <div class="mcp-sp-desc">{{ $info['description'] }}</div>
                </div>
                @if (count($names))
                    <button type="button" class="mcp-sp-arrow" :class="{ 'is-open': open[@js($scope)] }"
                            x-on:click="open[@js($scope)] = !open[@js($scope)]"
                            :title="@js($toolsLabel)">
                        <span x-text="count(@js($scope)) + '/' + {{ count($names) }}"></span>
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M9 6l6 6-6 6"/></svg>
                    </button>
                @endif
            </div>
            @if (count($names))
                <div class="mcp-sp-tools" x-show="open[@js($scope)]" x-cloak>
                    @foreach ($info['tools'] as $tool)
                        <label class="mcp-sp-tool" :class="{ 'is-disabled': !has(@js($scope)) }" title="{{ $tool['description'] }}">
                            <input type="checkbox" class="fi-checkbox-input"
                                   :checked="has(@js($scope)) && !isOff(@js($tool['name']))"
                                   x-on:change="toggleTool(@js($scope), @js($tool['name']))">
                            <span>{{ $tool['title'] }}</span>
                            <code>{{ $tool['name'] }}</code>
                        </label>
                    @endforeach
                </div>
            @endif
        </div>
    @endforeach
</div>
