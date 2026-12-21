<?php

namespace Xolli\PelicanMcp\Mcp\Tools;

use App\Enums\SubuserPermission;
use App\Models\ServerVariable;
use App\Services\Servers\ReinstallServerService;
use App\Services\Servers\StartupCommandService;
use Illuminate\Support\Facades\Validator;
use Xolli\PelicanMcp\Mcp\ToolContext;
use Xolli\PelicanMcp\Mcp\ToolException;
use Xolli\PelicanMcp\Support\Scopes;

class SettingsTools extends ToolGroup
{
    public function tools(): array
    {
        return [
            $this->tool('rename_server', 'Rename server', 'Change the display name of a server.',
                Scopes::SETTINGS, self::serverProp() + ['name' => self::str('New name (max 191).')], ['server', 'name'],
                fn (array $a, ToolContext $ctx) => $this->renameServer($a, $ctx), ['idempotent' => true]),

            $this->tool('set_server_description', 'Set server description', 'Change the description of a server.',
                Scopes::SETTINGS, self::serverProp() + ['description' => self::str('New description.')], ['server'],
                fn (array $a, ToolContext $ctx) => $this->description($a, $ctx), ['idempotent' => true]),

            $this->tool('update_startup_variable', 'Update startup variable', 'Change the value of an editable startup variable (see get_startup). Usually needs a restart to apply.',
                Scopes::SETTINGS, self::serverProp() + ['key' => self::str('env_variable name, e.g. "SERVER_JARFILE".'), 'value' => self::str('New value.')], ['server', 'key'],
                fn (array $a, ToolContext $ctx) => $this->variable($a, $ctx), ['idempotent' => true]),

            $this->tool('set_docker_image', 'Set docker image', 'Switch the docker image (e.g. Java version) among the images allowed by the egg (see get_startup).',
                Scopes::SETTINGS, self::serverProp() + ['image' => self::str('Docker image, exactly as listed in available_docker_images.')], ['server', 'image'],
                fn (array $a, ToolContext $ctx) => $this->image($a, $ctx), ['idempotent' => true]),

            $this->tool('reinstall_server', 'Reinstall server', 'Run the egg install script again. Depending on the egg this can overwrite or delete files. Confirm with the user first.',
                Scopes::SETTINGS, self::serverProp(), ['server'],
                fn (array $a, ToolContext $ctx) => $this->reinstall($a, $ctx), ['destructive' => true]),
        ];
    }

    private function renameServer(array $a, ToolContext $ctx): string
    {
        $server = $ctx->server($a['server'], SubuserPermission::SettingsRename);
        $name = trim((string) $a['name']);
        if ($name === '' || mb_strlen($name) > 191) {
            throw new ToolException('The name must be 1 to 191 characters.');
        }

        $old = $server->name;
        $server->update(['name' => $name]);
        if ($server->wasChanged('name')) {
            $this->log($ctx, 'server:settings.rename', ['old' => $old, 'new' => $name]);
        }

        return "Server renamed from \"$old\" to \"$name\".";
    }

    private function description(array $a, ToolContext $ctx): string
    {
        $server = $ctx->server($a['server'], SubuserPermission::SettingsDescription);
        if (!config('panel.editable_server_descriptions')) {
            throw new ToolException('Server descriptions are not editable on this panel.');
        }

        $old = $server->description;
        $new = (string) ($a['description'] ?? '');
        $server->update(['description' => $new]);
        if ($server->wasChanged('description')) {
            $this->log($ctx, 'server:settings.description', ['old' => $old, 'new' => $new]);
        }

        return 'Description updated.';
    }

    private function variable(array $a, ToolContext $ctx): array
    {
        $server = $ctx->server($a['server'], SubuserPermission::StartupUpdate);
        $variable = $server->variables()->where('env_variable', (string) $a['key'])->first();

        if (!$variable || !$variable->user_viewable) {
            throw new ToolException('This startup variable does not exist. Use get_startup.');
        }
        if (!$variable->user_editable) {
            throw new ToolException('This startup variable is read-only.');
        }

        $value = isset($a['value']) ? (string) $a['value'] : null;
        Validator::make(['value' => $value], ['value' => $variable->rules])->validate();

        $original = $variable->server_value;
        $new = $value ?? '';

        ServerVariable::query()->updateOrCreate(['server_id' => $server->id, 'variable_id' => $variable->id], ['variable_value' => $new]);

        if ($original !== $new) {
            $this->log($ctx, 'server:startup.edit', ['variable' => $variable->env_variable, 'old' => $original, 'new' => $new], $variable);
        }

        return [
            'variable' => $variable->env_variable,
            'old' => $original,
            'new' => $new,
            'startup_command' => app(StartupCommandService::class)->handle($server->refresh()),
            'note' => 'Restart the server to apply.',
        ];
    }

    private function image(array $a, ToolContext $ctx): string
    {
        $server = $ctx->server($a['server'], SubuserPermission::StartupDockerImage);
        $images = $server->egg->docker_images ?? [];

        if (!in_array($server->image, $images, true)) {
            throw new ToolException("This server's docker image was set manually by an administrator and cannot be changed here.");
        }
        if (!in_array((string) $a['image'], $images, true)) {
            throw new ToolException('Image not allowed. Choose one of: ' . implode(', ', array_values($images)));
        }

        $old = $server->image;
        $server->forceFill(['image' => (string) $a['image']])->saveOrFail();
        if ($old !== $server->image) {
            $this->log($ctx, 'server:startup.image', ['old' => $old, 'new' => $server->image]);
        }

        return "Docker image set to {$server->image}. Restart the server to apply.";
    }

    private function reinstall(array $a, ToolContext $ctx): string
    {
        $server = $ctx->server($a['server'], SubuserPermission::SettingsReinstall);
        app(ReinstallServerService::class)->handle($server);
        $this->log($ctx, 'server:reinstall');

        return "Reinstall started for {$server->name}.";
    }
}
