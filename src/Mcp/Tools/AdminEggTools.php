<?php

namespace Xolli\PelicanMcp\Mcp\Tools;

use App\Enums\EggFormat;
use App\Models\Egg;
use App\Models\Mount;
use App\Models\Role;
use App\Models\Server;
use App\Services\Eggs\EggChangerService;
use App\Services\Eggs\Sharing\EggExporterService;
use App\Services\Eggs\Sharing\EggImporterService;
use App\Services\Servers\ReinstallServerService;
use Throwable;
use Xolli\PelicanMcp\Mcp\ToolContext;
use Xolli\PelicanMcp\Mcp\ToolException;
use Xolli\PelicanMcp\Support\Scopes;

/**
 * Eggs, mounts and roles. Admins only, and every call goes through the panel's role policies.
 */
class AdminEggTools extends ToolGroup
{
    public function tools(): array
    {
        $admin = fn (ToolContext $ctx) => $ctx->user->isAdmin();
        $ro = ['readOnly' => true, 'visible' => $admin];
        $egg = ['egg' => self::str('Egg id or exact name (admin_list_eggs).')];

        return [
            $this->tool('admin_get_egg', 'Get egg details', 'Everything about one egg: startup commands, docker images, features, variables with their rules, the config the panel writes, stop command, install script (shortened) and the servers using it.',
                Scopes::ADMIN_READ, $egg + ['full_script' => self::bool('Return the whole install script. Default false (first 60 lines).')], ['egg'],
                fn (array $a, ToolContext $ctx) => $this->getEgg($a, $ctx), $ro),

            $this->tool('admin_export_egg', 'Export egg', 'Export an egg as YAML or JSON, the same file as the panel\'s export button (to share it or keep a copy).',
                Scopes::ADMIN_READ, $egg + ['format' => self::str('File format. Default yaml.', ['enum' => ['yaml', 'json']])], ['egg'],
                fn (array $a, ToolContext $ctx) => $this->exportEgg($a, $ctx), $ro),

            $this->tool('admin_import_egg', 'Import egg', 'Import an egg from a public URL to a .json / .yaml file (e.g. a raw GitHub link from the Pelican eggs repositories) or from the file content. An egg with the same uuid is updated instead of duplicated.',
                Scopes::ADMIN_WRITE, [
                    'url' => self::str('https URL of a .json, .yml or .yaml egg file.'),
                    'content' => self::str('The egg file content, when there is no URL.'),
                    'format' => self::str('Format of "content". Default: detected.', ['enum' => ['yaml', 'json']]),
                ], [],
                fn (array $a, ToolContext $ctx) => $this->importEgg($a, $ctx), ['visible' => $admin]),

            $this->tool('admin_update_egg', 'Update egg from its source', 'Update an egg from its update URL (the link stored in the egg), like the panel\'s update button. Servers keep their variable values.',
                Scopes::ADMIN_WRITE, $egg, ['egg'],
                fn (array $a, ToolContext $ctx) => $this->updateEgg($a, $ctx), ['idempotent' => true, 'visible' => $admin]),

            $this->tool('admin_delete_egg', 'Delete egg', 'Delete an egg. Refused while servers use it or other eggs copy from it. Cannot be undone: confirm with the user first.',
                Scopes::ADMIN_WRITE, $egg + ['confirm_name' => self::str('Must equal the exact egg name, as a safety check.')], ['egg', 'confirm_name'],
                fn (array $a, ToolContext $ctx) => $this->deleteEgg($a, $ctx), ['destructive' => true, 'visible' => $admin]),

            $this->tool('admin_change_server_egg', 'Change server egg', 'Switch a server to another egg (another game or software): docker image and startup command of the new egg, variables with the same name keep their value. Usually followed by a reinstall: confirm with the user first, files may need it.',
                Scopes::ADMIN_WRITE, self::serverProp() + $egg + [
                    'keep_variables' => self::bool('Keep the values of variables with the same name. Default true.'),
                    'reinstall' => self::bool('Run the install script of the new egg afterwards. Default false.'),
                ], ['server', 'egg'],
                fn (array $a, ToolContext $ctx) => $this->changeServerEgg($a, $ctx), ['destructive' => true, 'visible' => $admin]),

            $this->tool('admin_attach_mount', 'Attach / detach mount', 'Attach a mount (shared host folder) to a server or detach it. Takes effect at the next server restart.',
                Scopes::ADMIN_WRITE, self::serverProp() + [
                    'mount' => self::str('Mount id or exact name (admin_list_mounts).'),
                    'action' => self::str('attach or detach.', ['enum' => ['attach', 'detach']]),
                ], ['server', 'mount', 'action'],
                fn (array $a, ToolContext $ctx) => $this->attachMount($a, $ctx), ['idempotent' => true, 'visible' => $admin]),

            $this->tool('admin_list_roles', 'List roles', 'List the admin roles with their permissions, nodes and number of users.',
                Scopes::ADMIN_READ, [], [],
                fn (array $a, ToolContext $ctx) => $this->roles($ctx), $ro),
        ];
    }

    private function findEgg(mixed $value): Egg
    {
        $value = trim((string) $value);
        $egg = Egg::query()->where('name', $value)->orWhere('uuid', $value)
            ->when(ctype_digit($value), fn ($q) => $q->orWhere('id', (int) $value))->first();
        if (!$egg) {
            throw new ToolException("Egg \"$value\" not found. Use admin_list_eggs.");
        }

        return $egg;
    }

    private function getEgg(array $a, ToolContext $ctx): array
    {
        $egg = $this->findEgg($a['egg']);
        $this->authorize($ctx, 'view', $egg);

        $script = (string) ($egg->copy_script_install ?? '');
        $lines = explode("\n", str_replace("\r\n", "\n", $script));
        $short = empty($a['full_script']) && count($lines) > 60;

        return [
            'id' => $egg->id,
            'uuid' => $egg->uuid,
            'name' => $egg->name,
            'author' => $egg->author,
            'description' => $egg->description,
            'tags' => $egg->tags ?? [],
            'update_url' => $egg->update_url,
            'features' => $egg->inherit_features ?? [],
            'docker_images' => $egg->docker_images,
            'startup_commands' => $egg->startup_commands,
            'stop_command' => $egg->inherit_config_stop,
            'config_files' => json_decode((string) $egg->inherit_config_files, true),
            'config_startup' => json_decode((string) $egg->inherit_config_startup, true),
            'file_denylist' => $egg->inherit_file_denylist ?? [],
            'variables' => $egg->variables()->orderBy('sort')->get()->map(fn ($v) => [
                'name' => $v->name, 'env_variable' => $v->env_variable, 'description' => $v->description,
                'default' => $v->default_value, 'user_viewable' => (bool) $v->user_viewable, 'user_editable' => (bool) $v->user_editable,
                'rules' => $v->rules,
            ])->values()->all(),
            'install' => [
                'container' => $egg->copy_script_container,
                'entrypoint' => $egg->copy_script_entry,
                'script' => $short ? implode("\n", array_slice($lines, 0, 60)) . "\n... (" . (count($lines) - 60) . ' more lines, use full_script)' : $script,
            ],
            'servers' => $egg->servers()->pluck('name')->all(),
        ];
    }

    private function exportEgg(array $a, ToolContext $ctx): array
    {
        $egg = $this->findEgg($a['egg']);
        $this->authorize($ctx, 'view', $egg);
        $format = ($a['format'] ?? 'yaml') === 'json' ? EggFormat::JSON : EggFormat::YAML;

        return [
            'egg' => $egg->name,
            'file_name' => 'egg-' . $egg->getKebabName() . '.' . $format->value,
            'content' => app(EggExporterService::class)->handle($egg->id, $format),
        ];
    }

    private function importEgg(array $a, ToolContext $ctx): array
    {
        $this->authorize($ctx, 'create', Egg::class);
        $importer = app(EggImporterService::class);

        try {
            if (!empty($a['url'])) {
                $url = (string) $a['url'];
                if (!preg_match('#^https?://#i', $url)) {
                    throw new ToolException('The URL must start with https://.');
                }
                $egg = $importer->fromUrl($url);
            } elseif (!empty($a['content'])) {
                $content = (string) $a['content'];
                $format = match ($a['format'] ?? null) {
                    'json' => EggFormat::JSON,
                    'yaml' => EggFormat::YAML,
                    default => str_starts_with(ltrim($content), '{') ? EggFormat::JSON : EggFormat::YAML,
                };
                $egg = $importer->fromContent($content, $format);
            } else {
                throw new ToolException('Give "url" or "content".');
            }
        } catch (ToolException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new ToolException('The egg could not be imported: ' . self::reason($e));
        }

        $this->log($ctx, 'egg:import', ['name' => $egg->name], $egg);

        return ['id' => $egg->id, 'name' => $egg->name, 'author' => $egg->author, 'variables' => $egg->variables()->count(), 'updated_existing' => !$egg->wasRecentlyCreated];
    }

    private function updateEgg(array $a, ToolContext $ctx): array
    {
        $egg = $this->findEgg($a['egg']);
        $this->authorize($ctx, 'update', $egg);

        if (empty($egg->update_url)) {
            throw new ToolException("{$egg->name} has no update URL. Import the new version with admin_import_egg instead.");
        }

        try {
            $egg = app(EggImporterService::class)->fromUrl($egg->update_url, $egg);
        } catch (Throwable $e) {
            throw new ToolException('The egg could not be updated: ' . self::reason($e));
        }

        $this->log($ctx, 'egg:update', ['name' => $egg->name], $egg);

        return ['id' => $egg->id, 'name' => $egg->name, 'updated_from' => $egg->update_url, 'variables' => $egg->variables()->count()];
    }

    private function deleteEgg(array $a, ToolContext $ctx): string
    {
        $egg = $this->findEgg($a['egg']);
        $this->authorize($ctx, 'delete', $egg);

        if ((string) $a['confirm_name'] !== $egg->name) {
            throw new ToolException("confirm_name must be exactly \"{$egg->name}\".");
        }

        try {
            $egg->delete();
        } catch (Throwable $e) {
            throw new ToolException($e->getMessage());
        }
        $this->log($ctx, 'egg:delete', ['name' => $egg->name]);

        return "Egg \"{$egg->name}\" deleted.";
    }

    private function changeServerEgg(array $a, ToolContext $ctx): array
    {
        $server = $ctx->server($a['server'], null, false);
        $this->authorize($ctx, 'update', $server);
        $egg = $this->findEgg($a['egg']);
        $this->authorize($ctx, 'view', $egg);

        $old = $server->egg?->name;
        if ($server->egg_id === $egg->id) {
            throw new ToolException("{$server->name} already uses {$egg->name}.");
        }

        app(EggChangerService::class)->handle($server, $egg, ($a['keep_variables'] ?? true) !== false);
        $server->refresh();
        $this->log($ctx, 'server:startup.egg', ['old' => $old, 'new' => $egg->name]);

        $reinstalled = false;
        if (!empty($a['reinstall'])) {
            app(ReinstallServerService::class)->handle($server);
            $this->log($ctx, 'server:settings.reinstall');
            $reinstalled = true;
        }

        return [
            'server' => $server->name,
            'old_egg' => $old,
            'new_egg' => $egg->name,
            'docker_image' => $server->image,
            'startup' => $server->startup,
            'reinstalled' => $reinstalled,
            'hint' => $reinstalled ? 'Installing: check with diagnose_server when done.' : 'Check the variables with get_startup, then reinstall_server if the files must change.',
        ];
    }

    private function attachMount(array $a, ToolContext $ctx): array
    {
        $server = $ctx->server($a['server'], null, false);
        $this->authorize($ctx, 'update', $server);

        $value = trim((string) $a['mount']);
        $mount = Mount::query()->where('name', $value)->orWhere('uuid', $value)
            ->when(ctype_digit($value), fn ($q) => $q->orWhere('id', (int) $value))->first();
        if (!$mount) {
            throw new ToolException("Mount \"$value\" not found. Use admin_list_mounts.");
        }
        $this->authorize($ctx, 'update', $mount);

        if ($a['action'] === 'detach') {
            $server->mounts()->detach($mount->id);
        } else {
            if ($mount->eggs()->exists() && !$mount->eggs()->whereKey($server->egg_id)->exists()) {
                throw new ToolException("This mount is not allowed for the egg of {$server->name}.");
            }
            if ($mount->nodes()->exists() && !$mount->nodes()->whereKey($server->node_id)->exists()) {
                throw new ToolException("This mount is not allowed on the node of {$server->name}.");
            }
            $server->mounts()->syncWithoutDetaching([$mount->id]);
        }

        return [
            'server' => $server->name,
            'mount' => $mount->name,
            'attached' => $server->mounts()->whereKey($mount->id)->exists(),
            'note' => 'Restart the server to apply.',
        ];
    }

    private function roles(ToolContext $ctx): array
    {
        $this->authorize($ctx, 'viewAny', Role::class);

        return ['roles' => Role::query()->with(['permissions:id,name', 'nodes:id,name'])->withCount('users')->orderBy('name')->get()->map(fn (Role $r) => [
            'id' => $r->id,
            'name' => $r->name,
            'is_root_admin' => $r->isRootAdmin(),
            'users' => $r->users_count,
            'nodes' => $r->nodes->pluck('name')->all() ?: 'all',
            'permissions' => $r->isRootAdmin() ? 'all' : $r->permissions->pluck('name')->values()->all(),
        ])->values()->all()];
    }

    /** A short reason, without the SQL the database put in its message. */
    private static function reason(Throwable $e): string
    {
        $message = $e->getMessage();
        if (str_contains($message, 'uuid_unique')) {
            return 'another egg of this panel already has the uuid of this file (a duplicate egg?). Use admin_list_eggs to find it.';
        }

        return mb_substr(preg_replace('/\s*\(Connection: .*$/s', '', $message) ?? $message, 0, 300);
    }

    private function authorize(ToolContext $ctx, string $ability, mixed $target): void
    {
        if (!$ctx->user->can($ability, $target)) {
            throw new ToolException('Your admin role does not allow this action.');
        }
    }
}
