<?php

namespace Xolli\PelicanMcp\Mcp;

use Xolli\PelicanMcp\Mcp\Tools\AdminEggTools;
use Xolli\PelicanMcp\Mcp\Tools\AdminTools;
use Xolli\PelicanMcp\Mcp\Tools\BackupTools;
use Xolli\PelicanMcp\Mcp\Tools\DatabaseTools;
use Xolli\PelicanMcp\Mcp\Tools\FileTools;
use Xolli\PelicanMcp\Mcp\Tools\NetworkTools;
use Xolli\PelicanMcp\Mcp\Tools\ScheduleTools;
use Xolli\PelicanMcp\Mcp\Tools\ServerTools;
use Xolli\PelicanMcp\Mcp\Tools\SettingsTools;
use Xolli\PelicanMcp\Mcp\Tools\SubuserTools;

final class ToolRegistry
{
    /** @var array<string, Tool>|null */
    private ?array $tools = null;

    /** @var array<int, class-string> Other plugins may append their own groups. */
    public static array $groups = [
        ServerTools::class,
        FileTools::class,
        BackupTools::class,
        DatabaseTools::class,
        ScheduleTools::class,
        SettingsTools::class,
        NetworkTools::class,
        SubuserTools::class,
        AdminTools::class,
        AdminEggTools::class,
    ];

    /** @return array<string, Tool> */
    public function all(): array
    {
        if ($this->tools === null) {
            $this->tools = [];
            foreach (self::$groups as $group) {
                foreach (app($group)->tools() as $tool) {
                    $this->tools[$tool->name] = $tool;
                }
            }
        }

        return $this->tools;
    }

    public function find(string $name): ?Tool
    {
        return $this->all()[$name] ?? null;
    }

    /**
     * Only list what this connection can actually use, so the model is not tempted by the rest.
     *
     * @return Tool[]
     */
    public function available(ToolContext $ctx): array
    {
        return array_values(array_filter($this->all(), fn (Tool $t) => $ctx->allows($t) && (!$t->visible || ($t->visible)($ctx))));
    }
}
