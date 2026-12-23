<?php

namespace Xolli\PelicanMcp\Mcp\Script;

/** Variable scope. Objects so closures share it by reference. */
final class Scope
{
    /** @var array<string, mixed> */
    public array $vars = [];

    public function __construct(public readonly ?Scope $parent = null) {}

    public function owner(string $name): ?Scope
    {
        for ($s = $this; $s !== null; $s = $s->parent) {
            if (array_key_exists($name, $s->vars)) {
                return $s;
            }
        }

        return null;
    }
}
