<?php

namespace Xolli\PelicanMcp\Support;

use App\Models\User;

/**
 * Scopes are what the user lets the AI do. They never widen the user's own rights:
 * every tool also checks the user's real panel permission on the target server.
 */
final class Scopes
{
    public const SERVERS_READ = 'servers:read';
    public const POWER = 'servers:power';
    public const CONSOLE = 'servers:console';
    public const FILES_READ = 'files:read';
    public const FILES_WRITE = 'files:write';
    public const BACKUPS = 'backups';
    public const DATABASES = 'databases';
    public const SCHEDULES = 'schedules';
    public const SETTINGS = 'settings';
    public const NETWORK = 'network';
    public const USERS = 'users';
    public const ADMIN_READ = 'admin:read';
    public const ADMIN_WRITE = 'admin:write';

    /** Granted when the client asks for nothing specific. */
    public const DEFAULT = [self::SERVERS_READ, self::FILES_READ];

    /** @return array<string, array{label: string, description: string, admin: bool, risk: string}> */
    public static function definitions(): array
    {
        $d = fn (string $key) => trans("pelican-mcp::strings.scopes.$key");

        return [
            self::SERVERS_READ => ['label' => $d('servers_read'), 'description' => $d('servers_read_desc'), 'admin' => false, 'risk' => 'low'],
            self::POWER => ['label' => $d('power'), 'description' => $d('power_desc'), 'admin' => false, 'risk' => 'medium'],
            self::CONSOLE => ['label' => $d('console'), 'description' => $d('console_desc'), 'admin' => false, 'risk' => 'high'],
            self::FILES_READ => ['label' => $d('files_read'), 'description' => $d('files_read_desc'), 'admin' => false, 'risk' => 'low'],
            self::FILES_WRITE => ['label' => $d('files_write'), 'description' => $d('files_write_desc'), 'admin' => false, 'risk' => 'high'],
            self::BACKUPS => ['label' => $d('backups'), 'description' => $d('backups_desc'), 'admin' => false, 'risk' => 'medium'],
            self::DATABASES => ['label' => $d('databases'), 'description' => $d('databases_desc'), 'admin' => false, 'risk' => 'medium'],
            self::SCHEDULES => ['label' => $d('schedules'), 'description' => $d('schedules_desc'), 'admin' => false, 'risk' => 'medium'],
            self::SETTINGS => ['label' => $d('settings'), 'description' => $d('settings_desc'), 'admin' => false, 'risk' => 'high'],
            self::NETWORK => ['label' => $d('network'), 'description' => $d('network_desc'), 'admin' => false, 'risk' => 'medium'],
            self::USERS => ['label' => $d('users'), 'description' => $d('users_desc'), 'admin' => false, 'risk' => 'high'],
            self::ADMIN_READ => ['label' => $d('admin_read'), 'description' => $d('admin_read_desc'), 'admin' => true, 'risk' => 'medium'],
            self::ADMIN_WRITE => ['label' => $d('admin_write'), 'description' => $d('admin_write_desc'), 'admin' => true, 'risk' => 'critical'],
        ];
    }

    /** @return string[] */
    public static function all(): array
    {
        return [
            self::SERVERS_READ, self::POWER, self::CONSOLE, self::FILES_READ, self::FILES_WRITE,
            self::BACKUPS, self::DATABASES, self::SCHEDULES, self::SETTINGS, self::NETWORK, self::USERS,
            self::ADMIN_READ, self::ADMIN_WRITE,
        ];
    }

    /** Scopes this user may grant at all. @return string[] */
    public static function grantableBy(User $user): array
    {
        $adminAllowed = config('pelican-mcp.allow_admin_scopes', true) && $user->isAdmin();

        return array_values(array_filter(self::all(), fn ($s) => $adminAllowed || !in_array($s, [self::ADMIN_READ, self::ADMIN_WRITE], true)));
    }

    /**
     * Parse a space separated scope string, keep only known ones.
     *
     * @return string[]
     */
    public static function parse(?string $scope): array
    {
        if ($scope === null || trim($scope) === '') {
            return [];
        }

        $requested = preg_split('/\s+/', trim($scope)) ?: [];

        // Convenience alias some clients send.
        if (in_array('*', $requested, true) || in_array('all', $requested, true)) {
            return self::all();
        }

        return array_values(array_intersect(self::all(), $requested));
    }
}
