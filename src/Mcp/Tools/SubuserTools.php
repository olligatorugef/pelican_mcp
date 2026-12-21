<?php

namespace Xolli\PelicanMcp\Mcp\Tools;

use App\Enums\SubuserPermission;
use App\Models\Server;
use App\Models\Subuser;
use App\Services\Subusers\SubuserCreationService;
use App\Services\Subusers\SubuserDeletionService;
use App\Services\Subusers\SubuserUpdateService;
use Xolli\PelicanMcp\Mcp\ToolContext;
use Xolli\PelicanMcp\Mcp\ToolException;
use Xolli\PelicanMcp\Support\Scopes;

class SubuserTools extends ToolGroup
{
    public function tools(): array
    {
        $perms = ['permissions' => self::strings('Permission keys, e.g. ["control.console","control.start","file.read"]. See list_subuser_permissions.')];
        $who = ['email' => self::str('Email of the subuser.')];

        return [
            $this->tool('list_subuser_permissions', 'List subuser permission keys', 'List every permission key that can be given to a subuser.',
                Scopes::USERS, [], [],
                fn () => ['permissions' => Subuser::allPermissionKeys()], ['readOnly' => true]),

            $this->tool('list_subusers', 'List subusers', 'List the users who have access to a server and their permissions.',
                Scopes::USERS, self::serverProp(), ['server'],
                fn (array $a, ToolContext $ctx) => $this->list($a, $ctx), ['readOnly' => true]),

            $this->tool('add_subuser', 'Add subuser', 'Give another user access to a server (an account is created/invited if the email is unknown). You can only grant permissions you have yourself.',
                Scopes::USERS, self::serverProp() + $who + $perms, ['server', 'email', 'permissions'],
                fn (array $a, ToolContext $ctx) => $this->add($a, $ctx)),

            $this->tool('update_subuser', 'Update subuser permissions', 'Replace the permissions of a subuser.',
                Scopes::USERS, self::serverProp() + $who + $perms, ['server', 'email', 'permissions'],
                fn (array $a, ToolContext $ctx) => $this->update($a, $ctx), ['idempotent' => true]),

            $this->tool('remove_subuser', 'Remove subuser', 'Remove a user\'s access to a server.',
                Scopes::USERS, self::serverProp() + $who, ['server', 'email'],
                fn (array $a, ToolContext $ctx) => $this->remove($a, $ctx), ['destructive' => true]),
        ];
    }

    private static function format(Subuser $s): array
    {
        return ['username' => $s->user?->username, 'email' => $s->user?->email, 'permissions' => array_values($s->permissions ?? [])];
    }

    private function list(array $a, ToolContext $ctx): array
    {
        $server = $ctx->server($a['server'], SubuserPermission::UserRead, false);

        return ['subusers' => $server->subusers()->with('user')->get()->map(fn (Subuser $s) => self::format($s))->values()->all()];
    }

    /** Same rule as the panel: never hand out a permission you do not hold. @return string[] */
    private function cleanPermissions(array $a, Server $server, ToolContext $ctx): array
    {
        $requested = collect(self::stringList($a['permissions'] ?? [], 'permissions'))->intersect(Subuser::allPermissionKeys());

        $denied = $requested->reject(fn ($p) => $ctx->user->can($p, $server))->values();
        if ($denied->isNotEmpty()) {
            throw new ToolException('You cannot grant permissions you do not have: ' . $denied->implode(', '));
        }

        return $requested->push(SubuserPermission::WebsocketConnect->value)->unique()->values()->all();
    }

    private function findSubuser(Server $server, mixed $email): Subuser
    {
        $subuser = $server->subusers()->with('user')->whereHas('user', fn ($q) => $q->where('email', (string) $email))->first();
        if (!$subuser) {
            throw new ToolException("No subuser with email \"$email\" on this server.");
        }

        return $subuser;
    }

    private function add(array $a, ToolContext $ctx): array
    {
        $server = $ctx->server($a['server'], SubuserPermission::UserCreate);
        $email = (string) $a['email'];
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new ToolException('A valid email is required.');
        }

        $subuser = app(SubuserCreationService::class)->handle($server, $email, $this->cleanPermissions($a, $server, $ctx));

        return self::format($subuser->loadMissing('user'));
    }

    private function update(array $a, ToolContext $ctx): array
    {
        $server = $ctx->server($a['server'], SubuserPermission::UserUpdate);
        $subuser = $this->findSubuser($server, $a['email']);

        if ($subuser->user_id === $ctx->user->id) {
            throw new ToolException('You cannot edit your own subuser permissions.');
        }

        app(SubuserUpdateService::class)->handle($subuser, $server, $this->cleanPermissions($a, $server, $ctx));

        return self::format($subuser->refresh()->loadMissing('user'));
    }

    private function remove(array $a, ToolContext $ctx): string
    {
        $server = $ctx->server($a['server'], SubuserPermission::UserDelete);
        $subuser = $this->findSubuser($server, $a['email']);

        if ($subuser->user_id === $ctx->user->id) {
            throw new ToolException('You cannot remove yourself.');
        }

        app(SubuserDeletionService::class)->handle($subuser, $server);

        return "Removed {$a['email']} from {$server->name}.";
    }
}
