<?php

namespace Xolli\PelicanMcp\Mcp\Script;

/** A built-in function or namespace (Math, JSON...), or a panel tool. */
final class NativeFunction
{
    public function __construct(public readonly string $name) {}
}
