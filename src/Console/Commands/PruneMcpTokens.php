<?php

namespace Xolli\PelicanMcp\Console\Commands;

use Illuminate\Console\Command;
use Xolli\PelicanMcp\Models\McpAuthCode;
use Xolli\PelicanMcp\Models\McpClient;
use Xolli\PelicanMcp\Models\McpToken;

class PruneMcpTokens extends Command
{
    protected $signature = 'pelican-mcp:prune';

    protected $description = 'Delete expired authorization codes, dead MCP tokens and unused registered clients.';

    public function handle(): int
    {
        $codes = McpAuthCode::where('expires_at', '<', now())->delete();

        // Revoked or expired for more than 7 days.
        $tokens = McpToken::where(function ($q) {
            $q->where('revoked_at', '<', now()->subDays(7))
                ->orWhere('refresh_expires_at', '<', now()->subDays(7))
                ->orWhere(fn ($q) => $q->whereNull('refresh_token_hash')->where('access_expires_at', '<', now()->subDays(7)));
        })->delete();

        // Registered but never used for 30 days, or idle for a year, and holding no token.
        $clients = McpClient::whereDoesntHave('tokens')
            ->where(fn ($q) => $q->where(fn ($q) => $q->whereNull('last_used_at')->where('created_at', '<', now()->subDays(30)))
                ->orWhere('last_used_at', '<', now()->subYear()))
            ->delete();

        $this->info("Pruned $codes code(s), $tokens token(s), $clients client(s).");

        return self::SUCCESS;
    }
}
