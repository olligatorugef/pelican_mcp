<?php

namespace Xolli\PelicanMcp\Filament\App\Pages;

use App\Models\User;
use Filament\Facades\Filament;
use Filament\Pages\SimplePage;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Xolli\PelicanMcp\Filament\Concerns\ScopeFields;
use Xolli\PelicanMcp\Http\Controllers\MetadataController;
use Xolli\PelicanMcp\Models\McpAuthCode;
use Xolli\PelicanMcp\Models\McpToken;
use Xolli\PelicanMcp\Support\ClientResolver;
use Xolli\PelicanMcp\Support\RedirectUri;
use Xolli\PelicanMcp\Support\Scopes;
use Xolli\PelicanMcp\Support\TokenIssuer;

/**
 * OAuth 2.1 authorization endpoint + consent screen (GET /mcp-authorize).
 */
class AuthorizeMcp extends SimplePage
{
    use ScopeFields;

    protected string $view = 'pelican-mcp::authorize';

    #[Locked]
    public ?string $fatalError = null;

    #[Locked]
    public string $clientId = '';

    #[Locked]
    public string $clientName = '';

    #[Locked]
    public string $clientType = 'dynamic';

    #[Locked]
    public string $redirectUri = '';

    #[Locked]
    public string $redirectHost = '';

    #[Locked]
    public ?string $state = null;

    #[Locked]
    public string $codeChallenge = '';

    #[Locked]
    public ?string $resource = null;

    /** @var string[] */
    #[Locked]
    public array $requestedScopes = [];

    public ?array $data = [];

    public function mount(): void
    {
        if (!config('pelican-mcp.enabled', true)) {
            $this->fatalError = trans('pelican-mcp::strings.authorize.disabled');

            return;
        }

        $q = request()->query();
        $client = ClientResolver::find(is_string($q['client_id'] ?? null) ? $q['client_id'] : null);
        $redirect = is_string($q['redirect_uri'] ?? null) ? $q['redirect_uri'] : '';

        // Never redirect to an unverified URI: show the error here instead.
        if (!$client) {
            $this->fatalError = trans('pelican-mcp::strings.authorize.unknown_client');

            return;
        }

        if ($redirect === '' && count($client->redirect_uris) === 1) {
            $redirect = $client->redirect_uris[0];
        }

        if ($redirect === '' || !$client->allowsRedirect($redirect)) {
            $this->fatalError = trans('pelican-mcp::strings.authorize.bad_redirect');

            return;
        }

        $this->clientId = $client->id;
        $this->clientName = $client->name;
        $this->clientType = $client->registration_type;
        $this->redirectUri = $redirect;
        $this->redirectHost = (string) (parse_url($redirect, PHP_URL_HOST) ?: parse_url($redirect, PHP_URL_SCHEME) . '://');
        $this->state = is_string($q['state'] ?? null) ? mb_substr($q['state'], 0, 1024) : null;
        $this->resource = is_string($q['resource'] ?? null) ? $q['resource'] : null;

        if (($q['response_type'] ?? null) !== 'code') {
            $this->redirectWithError('unsupported_response_type', 'Only response_type=code is supported.');

            return;
        }

        $challenge = is_string($q['code_challenge'] ?? null) ? $q['code_challenge'] : '';
        if (($q['code_challenge_method'] ?? 'plain') !== 'S256' || !preg_match('/^[A-Za-z0-9\-._~]{43,128}$/', $challenge)) {
            $this->redirectWithError('invalid_request', 'PKCE with code_challenge_method=S256 is required.');

            return;
        }
        $this->codeChallenge = $challenge;

        if ($this->resource !== null && rtrim($this->resource, '/') !== rtrim(url('/mcp'), '/') && rtrim($this->resource, '/') !== rtrim(url('/'), '/')) {
            $this->redirectWithError('invalid_target', 'Unknown resource.');

            return;
        }

        /** @var User $user */
        $user = Filament::auth()->user();
        $grantable = Scopes::grantableBy($user);
        $requested = Scopes::parse(is_string($q['scope'] ?? null) ? $q['scope'] : null);

        // Every scope the user may grant is offered: the user decides, whatever the client asked.
        $this->requestedScopes = $grantable;

        // Reconnecting the same app: start from what was granted last time.
        $previous = McpToken::query()->where('user_id', $user->id)->where('client_id', $client->id)->latest('id')->first();
        $presets = self::scopePresets($grantable);

        if ($previous) {
            $scopes = array_values(array_intersect($previous->scopes ?? [], $grantable));
            $disabled = self::cleanDisabledTools($previous->disabled_tools, $scopes);
        } elseif ($requested !== [] && $requested !== Scopes::all()) {
            $scopes = array_values(array_intersect($requested, $grantable));
        } else {
            $scopes = $presets['manage'] ?? $presets['full'];
        }

        $disabled ??= [];

        $this->form->fill([
            'preset' => self::presetFor($scopes, $grantable, $disabled),
            'scopes' => $scopes,
            'disabled_tools' => $disabled,
            'server_access' => $previous?->server_ids !== null && $previous ? 'selected' : 'all',
            'servers' => $previous?->server_ids ? array_map('strval', $previous->server_ids) : [],
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            ...self::scopeFields($this->requestedScopes),
            ...self::serverFields(fn () => Filament::auth()->user()?->accessibleServers()->orderBy('servers.name')->limit(500)->pluck('servers.name', 'servers.id')->all() ?? []),
        ]);
    }

    public function approve(): void
    {
        if ($this->fatalError) {
            return;
        }

        $state = $this->form->getState();
        /** @var User $user */
        $user = Filament::auth()->user();

        $scopes = array_values(array_intersect($state['scopes'] ?? [], $this->requestedScopes, Scopes::grantableBy($user)));
        if ($scopes === []) {
            return;
        }

        $serverIds = null;
        if (($state['server_access'] ?? 'all') === 'selected') {
            $serverIds = $user->accessibleServers()->whereIn('servers.id', array_map('intval', $state['servers'] ?? []))->pluck('servers.id')->map(fn ($id) => (int) $id)->all();
            if ($serverIds === []) {
                return;
            }
        }

        $code = Str::random(64);
        McpAuthCode::create([
            'code_hash' => TokenIssuer::hash($code),
            'client_id' => $this->clientId,
            'user_id' => $user->id,
            'scopes' => $scopes,
            'server_ids' => $serverIds,
            'disabled_tools' => self::cleanDisabledTools($state['disabled_tools'] ?? [], $scopes) ?: null,
            'redirect_uri' => $this->redirectUri,
            'code_challenge' => $this->codeChallenge,
            'resource' => $this->resource,
            'expires_at' => now()->addMinutes(10),
        ]);

        $this->redirect(RedirectUri::withParams($this->redirectUri, array_filter([
            'code' => $code,
            'state' => $this->state,
            'iss' => MetadataController::issuer(),
        ], fn ($v) => $v !== null)));
    }

    public function deny(): void
    {
        if ($this->fatalError) {
            return;
        }

        $this->redirectWithError('access_denied', 'The user denied the request.');
    }

    private function redirectWithError(string $error, string $description): void
    {
        $this->redirect(RedirectUri::withParams($this->redirectUri, array_filter([
            'error' => $error,
            'error_description' => $description,
            'state' => $this->state,
            'iss' => MetadataController::issuer(),
        ], fn ($v) => $v !== null)));
    }

    public function getTitle(): string|Htmlable
    {
        return trans('pelican-mcp::strings.authorize.title');
    }

    public function getHeading(): string|Htmlable|null
    {
        return $this->fatalError ? trans('pelican-mcp::strings.authorize.error_heading') : trans('pelican-mcp::strings.authorize.heading', ['client' => $this->clientName]);
    }

    public function getSubheading(): string|Htmlable|null
    {
        return $this->fatalError ? null : trans('pelican-mcp::strings.authorize.subheading', ['panel' => config('app.name', 'Pelican')]);
    }

    public function getMaxWidth(): Width|string|null
    {
        return Width::ExtraLarge;
    }

    protected function getLayoutData(): array
    {
        return [...parent::getLayoutData(), 'hasDatabaseNotifications' => false];
    }
}
