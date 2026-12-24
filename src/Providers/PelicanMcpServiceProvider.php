<?php

namespace Xolli\PelicanMcp\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Xolli\PelicanMcp\Http\Controllers\McpController;
use Xolli\PelicanMcp\Http\Controllers\MetadataController;
use Xolli\PelicanMcp\Http\Controllers\RegistrationController;
use Xolli\PelicanMcp\Http\Controllers\TokenController;
use Xolli\PelicanMcp\Http\Middleware\AuthenticateMcpToken;
use Xolli\PelicanMcp\Http\Middleware\McpCors;
use Xolli\PelicanMcp\Mcp\McpServer;
use Xolli\PelicanMcp\Mcp\ToolRegistry;
use Xolli\PelicanMcp\Support\McpActivity;
use Xolli\PelicanMcp\Support\McpRevocation;

class PelicanMcpServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(ToolRegistry::class);
        $this->app->singleton(McpServer::class);
    }

    public function boot(): void
    {
        // What an AI does through MCP is marked in the activity log.
        McpActivity::register();

        // Connections end when the password changes or the server access is removed.
        McpRevocation::register();

        RateLimiter::for('pelican-mcp', function (Request $request) {
            $key = $request->bearerToken() ? 't:' . hash('sha256', $request->bearerToken()) : 'ip:' . $request->ip();

            return Limit::perMinute(max(10, (int) config('pelican-mcp.rate_limit', 120)))->by($key);
        });

        RateLimiter::for('pelican-mcp-oauth', fn (Request $request) => [
            Limit::perMinute(30)->by('oauth:' . $request->ip()),
            Limit::perHour(300)->by('oauth-h:' . $request->ip()),
        ]);

        // No session, no CSRF: these endpoints only accept bearer tokens or OAuth client credentials.
        Route::middleware([McpCors::class])->group(function () {
            Route::middleware('throttle:pelican-mcp-oauth')->group(function () {
                foreach (['/.well-known/oauth-protected-resource', '/.well-known/oauth-protected-resource/mcp'] as $i => $path) {
                    Route::match(['GET', 'OPTIONS'], $path, [MetadataController::class, 'protectedResource'])->name('pelican-mcp.prm' . $i);
                }
                foreach (['/.well-known/oauth-authorization-server', '/.well-known/openid-configuration'] as $i => $path) {
                    Route::match(['GET', 'OPTIONS'], $path, [MetadataController::class, 'authorizationServer'])->name('pelican-mcp.asm' . $i);
                }

                Route::match(['POST', 'OPTIONS'], '/oauth/mcp/register', [RegistrationController::class, 'register'])->name('pelican-mcp.register');
                Route::match(['POST', 'OPTIONS'], '/oauth/mcp/token', [TokenController::class, 'token'])->name('pelican-mcp.token');
                Route::match(['POST', 'OPTIONS'], '/oauth/mcp/revoke', [TokenController::class, 'revoke'])->name('pelican-mcp.revoke');
            });

            Route::options('/mcp', fn () => response('', 204));
            Route::middleware([AuthenticateMcpToken::class, 'throttle:pelican-mcp'])->group(function () {
                Route::post('/mcp', [McpController::class, 'post'])->name('pelican-mcp.endpoint');
                Route::get('/mcp', [McpController::class, 'get']);
                Route::delete('/mcp', [McpController::class, 'delete']);
            });
        });

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->command('pelican-mcp:prune')->daily()->withoutOverlapping();
        });
    }
}
