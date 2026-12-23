<?php

namespace Xolli\PelicanMcp\Http\Middleware;

use App\Facades\LogTarget;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;
use Xolli\PelicanMcp\Models\McpToken;
use Xolli\PelicanMcp\Support\TokenIssuer;

class AuthenticateMcpToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $bearer = $request->bearerToken();

        if (!$bearer) {
            return $this->unauthorized('invalid_request', 'Missing bearer token.');
        }

        /** @var McpToken|null $token */
        $token = McpToken::with('user', 'client')->where('access_token_hash', TokenIssuer::hash($bearer))->first();

        if (!$token || $token->revoked_at !== null) {
            return $this->unauthorized('invalid_token', 'The access token is invalid or has been revoked.');
        }

        if ($token->access_expires_at !== null && $token->access_expires_at->isPast()) {
            return $this->unauthorized('invalid_token', 'The access token has expired.');
        }

        if ($token->isPersonal() && !config('pelican-mcp.allow_personal_tokens', true)) {
            return $this->unauthorized('invalid_token', 'Personal tokens are disabled on this panel.');
        }

        $user = $token->user;
        if (!$user) {
            return $this->unauthorized('invalid_token', 'The user of this token no longer exists.');
        }

        // Throttled bookkeeping: one write per minute at most.
        if ($token->last_used_at === null || $token->last_used_at->lt(now()->subMinute())) {
            $token->forceFill(['last_used_at' => now(), 'last_used_ip' => $request->ip()])->saveQuietly();
            $token->client?->forceFill(['last_used_at' => now()])->saveQuietly();
        }

        // Make the user the actor for the panel's own activity log and policies.
        Auth::setUser($user);
        LogTarget::setActor($user);

        $request->attributes->set('mcp_token', $token);
        $request->setUserResolver(fn () => $user);

        return $next($request);
    }

    private function unauthorized(string $error, string $description): JsonResponse
    {
        $metadata = url('/.well-known/oauth-protected-resource/mcp');
        // Advertise every scope: clients request what is listed here, and the user picks on the consent screen.
        $scope = implode(' ', \Xolli\PelicanMcp\Support\Scopes::all());

        return new JsonResponse(['error' => $error, 'error_description' => $description], 401, [
            'WWW-Authenticate' => sprintf('Bearer resource_metadata="%s", scope="%s", error="%s", error_description="%s"', $metadata, $scope, $error, $description),
        ]);
    }
}
