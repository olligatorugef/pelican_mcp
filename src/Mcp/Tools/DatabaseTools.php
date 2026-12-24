<?php

namespace Xolli\PelicanMcp\Mcp\Tools;

use App\Enums\SubuserPermission;
use App\Facades\Activity;
use App\Models\Database;
use App\Models\Server;
use App\Services\Databases\DatabaseManagementService;
use App\Services\Databases\DeployServerDatabaseService;
use Illuminate\Support\Facades\DB;
use Xolli\PelicanMcp\Mcp\ToolContext;
use Xolli\PelicanMcp\Mcp\ToolException;
use Xolli\PelicanMcp\Support\Scopes;

class DatabaseTools extends ToolGroup
{
    public function tools(): array
    {
        $db = ['database' => self::str('Database id or name (from list_databases).')];

        return [
            $this->tool('list_databases', 'List databases', 'List the SQL databases of a server, with host and username. Passwords are left out unless include_passwords is true (needs the "view password" permission).',
                Scopes::DATABASES, self::serverProp() + ['include_passwords' => self::bool('Also return the passwords. Default false. Needs the database "view password" permission.')], ['server'],
                fn (array $a, ToolContext $ctx) => $this->list($a, $ctx), ['readOnly' => true]),

            $this->tool('create_database', 'Create database', 'Create a new SQL database for a server.',
                Scopes::DATABASES, self::serverProp() + ['name' => self::str('Database name (letters, numbers, underscores).'), 'remote' => self::str('Allowed connection source, default "%" (anywhere).')], ['server', 'name'],
                fn (array $a, ToolContext $ctx) => $this->create($a, $ctx)),

            $this->tool('rotate_database_password', 'Rotate database password', 'Generate a new password for a database. Apps using the old one will lose access.',
                Scopes::DATABASES, self::serverProp() + $db, ['server', 'database'],
                fn (array $a, ToolContext $ctx) => $this->rotate($a, $ctx), ['destructive' => true]),

            $this->tool('delete_database', 'Delete database', 'Permanently delete a database and all its data. Cannot be undone.',
                Scopes::DATABASES, self::serverProp() + $db, ['server', 'database'],
                fn (array $a, ToolContext $ctx) => $this->delete($a, $ctx), ['destructive' => true]),
        ];
    }

    private function find(Server $server, mixed $id): Database
    {
        $id = (string) $id;
        $db = $server->databases()->where(fn ($q) => $q->where('database', $id)->orWhere('id', ctype_digit($id) ? (int) $id : 0))->first();

        if (!$db) {
            throw new ToolException("Database \"$id\" not found on this server. Use list_databases.");
        }

        return $db;
    }

    private static function format(Database $d, bool $withPassword): array
    {
        $d->loadMissing('host');

        return array_filter([
            'id' => $d->id,
            'database' => $d->database,
            'username' => $d->username,
            'remote' => $d->remote,
            'host' => $d->host ? $d->host->host . ':' . $d->host->port : null,
            'password' => $withPassword ? $d->password : null,
        ], fn ($v) => $v !== null);
    }

    private function list(array $a, ToolContext $ctx): array
    {
        $server = $ctx->server($a['server'], SubuserPermission::DatabaseRead, false);
        $pw = false;
        if (!empty($a['include_passwords'])) {
            if (!$ctx->user->can(SubuserPermission::DatabaseViewPassword, $server)) {
                throw new ToolException('You are missing the database "view password" permission on this server.');
            }
            $pw = true;
        }

        return [
            'database_limit' => $server->database_limit,
            'databases' => $server->databases()->with('host')->get()->map(fn (Database $d) => self::format($d, $pw))->values()->all(),
        ];
    }

    private function create(array $a, ToolContext $ctx): array
    {
        $server = $ctx->server($a['server'], SubuserPermission::DatabaseCreate);
        $name = (string) $a['name'];

        if (!preg_match('/^[\w\-]{1,48}$/', $name)) {
            throw new ToolException('The name may only contain letters, numbers, dashes and underscores (max 48).');
        }

        $remote = (string) ($a['remote'] ?? '%');
        if (!preg_match('/^[\w\-\/.%:]+$/', $remote)) {
            throw new ToolException('Invalid "remote" value.');
        }

        $database = DB::transaction(function () use ($server, $name, $remote) {
            $server->newQuery()->whereKey($server->getKey())->lockForUpdate()->value('id');

            return app(DeployServerDatabaseService::class)->handle($server, ['database' => $name, 'remote' => $remote]);
        });

        // Same rule as the panel: the password is only shown to users allowed to see it.
        return ['message' => 'Database created.', 'database' => self::format($database, $ctx->user->can(SubuserPermission::DatabaseViewPassword, $server))];
    }

    private function rotate(array $a, ToolContext $ctx): array
    {
        $server = $ctx->server($a['server'], SubuserPermission::DatabaseUpdate);
        $database = $this->find($server, $a['database']);

        Activity::event('server:database.rotate-password')->subject($database)
            ->property(['name' => $database->database, 'via' => 'mcp'])
            ->transaction(fn () => app(DatabaseManagementService::class)->rotatePassword($database));

        return self::format($database->refresh(), $ctx->user->can(SubuserPermission::DatabaseViewPassword, $server));
    }

    private function delete(array $a, ToolContext $ctx): string
    {
        $server = $ctx->server($a['server'], SubuserPermission::DatabaseDelete);
        $database = $this->find($server, $a['database']);
        $name = $database->database;

        app(DatabaseManagementService::class)->delete($database);

        return "Database \"$name\" deleted.";
    }
}
