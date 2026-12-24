<?php

namespace Xolli\PelicanMcp\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Xolli\PelicanMcp\Models\McpAuthCode;
use Xolli\PelicanMcp\Models\McpClient;
use Xolli\PelicanMcp\Models\McpToken;
use Xolli\PelicanMcp\Support\ClientResolver;
use Xolli\PelicanMcp\Support\Scopes;
use Xolli\PelicanMcp\Support\TokenIssuer;

class TokenController extends Controller
{
    public function token(Request $request): JsonResponse
    {
        $input = $this->input($request);

        [$client, $error] = $this->authenticateClient($request, $input);
        if ($error) {
            return $error;
        }

        return match ($input['grant_type'] ?? null) {
            'authorization_code' => $this->authorizationCode($client, $input),
            'refresh_token' => $this->refreshToken($client, $input),
            default => $this->error('unsupported_grant_type', 'Supported grants: authorization_code, refresh_token.'),
        };
    }

    /** RFC 7009: always 200, even for unknown tokens. */
    public function revoke(Request $request): JsonResponse
    {
        $input = $this->input($request);
        [$client, $error] = $this->authenticateClient($request, $input);
        if ($error) {
            return $error;
        }

        $hash = TokenIssuer::hash((string) ($input['token'] ?? ''));
        McpToken::where('client_id', $client->id)
            ->where(fn ($q) => $q->where('access_token_hash', $hash)->orWhere('refresh_token_hash', $hash))
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now()]);

        return response()->json([], 200, ['Cache-Control' => 'no-store']);
    }

    private function authorizationCode(McpClient $client, array $input): JsonResponse
    {
        $code = (string) ($input['code'] ?? '');
        $verifier = (string) ($input['code_verifier'] ?? '');

        if ($code === '' || $verifier === '') {
            return $this->error('invalid_request', 'code and code_verifier are required (PKCE is mandatory).');
        }

        return DB::transaction(function () use ($client, $input, $code, $verifier) {
            /** @var McpAuthCode|null $auth */
            $auth = McpAuthCode::where('code_hash', TokenIssuer::hash($code))->lockForUpdate()->first();

            if (!$auth) {
                return $this->error('invalid_grant', 'Unknown or already used authorization code.');
            }

            // Single use, whatever happens next.
            $auth->delete();

            if ($auth->expires_at->isPast()) {
                return $this->error('invalid_grant', 'The authorization code has expired.');
            }

            if (!hash_equals($auth->client_id, $client->id)) {
                return $this->error('invalid_grant', 'The authorization code was issued to another client.');
            }

            if (isset($input['redirect_uri']) && !hash_equals($auth->redirect_uri, (string) $input['redirect_uri'])) {
                return $this->error('invalid_grant', 'redirect_uri does not match the authorization request.');
            }

            $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
            if (!hash_equals($auth->code_challenge, $challenge)) {
                return $this->error('invalid_grant', 'PKCE verification failed.');
            }

            $user = \App\Models\User::find($auth->user_id);
            if (!$user) {
                return $this->error('invalid_grant', 'The user no longer exists.');
            }

            // Re-check in case the user's admin status changed meanwhile.
            $scopes = array_values(array_intersect($auth->scopes, Scopes::grantableBy($user)));

            $issued = TokenIssuer::oauth($user, $client, $scopes, $auth->server_ids, $auth->disabled_tools ?? []);

            return $this->tokenResponse($issued['access_token'], $issued['refresh_token'], $scopes);
        });
    }

    private function refreshToken(McpClient $client, array $input): JsonResponse
    {
        $refresh = (string) ($input['refresh_token'] ?? '');
        if ($refresh === '') {
            return $this->error('invalid_request', 'refresh_token is required.');
        }

        return DB::transaction(function () use ($client, $refresh) {
            $hash = TokenIssuer::hash($refresh);

            /** @var McpToken|null $token */
            $token = McpToken::with('user')->where('refresh_token_hash', $hash)->lockForUpdate()->first();

            if (!$token && ($reused = McpToken::where('previous_refresh_token_hash', $hash)->whereNull('revoked_at')->lockForUpdate()->first())) {
                // Right after a rotation the client may retry with the old token: refuse without punishing it.
                if ($reused->refreshed_at !== null && $reused->refreshed_at->gt(now()->subSeconds(TokenIssuer::REFRESH_REUSE_GRACE))) {
                    return $this->error('invalid_grant', 'This refresh token was just used. Use the new one.');
                }

                // Later, an old refresh token means someone else holds a copy: end the connection for everyone.
                $reused->revoke();

                return $this->error('invalid_grant', 'This refresh token was already used: the connection has been revoked for safety. Please reconnect.');
            }

            if (!$token || $token->revoked_at !== null || $token->client_id !== $client->id) {
                return $this->error('invalid_grant', 'The refresh token is invalid or has been revoked.');
            }

            if ($token->refresh_expires_at !== null && $token->refresh_expires_at->isPast()) {
                return $this->error('invalid_grant', 'The refresh token has expired. Please reconnect.');
            }

            if (!$token->user) {
                $token->revoke();

                return $this->error('invalid_grant', 'The user no longer exists.');
            }

            $scopes = array_values(array_intersect($token->scopes, Scopes::grantableBy($token->user)));
            if ($scopes !== $token->scopes) {
                $token->forceFill(['scopes' => $scopes])->save();
            }

            $issued = TokenIssuer::rotate($token);

            return $this->tokenResponse($issued['access_token'], $issued['refresh_token'], $scopes);
        });
    }

    /** @return array{0: McpClient|null, 1: JsonResponse|null} */
    private function authenticateClient(Request $request, array $input): array
    {
        $clientId = $input['client_id'] ?? null;
        $secret = $input['client_secret'] ?? null;

        // client_secret_basic
        if ($request->getUser() !== null) {
            $clientId = urldecode((string) $request->getUser());
            $secret = urldecode((string) $request->getPassword());
        }

        $client = ClientResolver::find(is_string($clientId) ? $clientId : null);
        if (!$client) {
            return [null, $this->error('invalid_client', 'Unknown client.', 401)];
        }

        if ($client->isConfidential() && (!is_string($secret) || !hash_equals($client->secret_hash, TokenIssuer::hash($secret)))) {
            return [null, $this->error('invalid_client', 'Client authentication failed.', 401)];
        }

        return [$client, null];
    }

    private function input(Request $request): array
    {
        return $request->isJson() ? $request->json()->all() : $request->request->all();
    }

    /** @param string[] $scopes */
    private function tokenResponse(string $access, string $refresh, array $scopes): JsonResponse
    {
        return response()->json([
            'access_token' => $access,
            'token_type' => 'Bearer',
            'expires_in' => TokenIssuer::accessTtl(),
            'refresh_token' => $refresh,
            'scope' => implode(' ', $scopes),
        ], 200, ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache']);
    }

    private function error(string $error, string $description, int $status = 400): JsonResponse
    {
        return response()->json(['error' => $error, 'error_description' => $description], $status, ['Cache-Control' => 'no-store']);
    }
}
