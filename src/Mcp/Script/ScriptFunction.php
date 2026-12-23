<?php

namespace Xolli\PelicanMcp\Mcp\Script;

/** A function written in the script (function / arrow). */
final class ScriptFunction
{
    public function __construct(public readonly array $node, public readonly Scope $scope) {}
}
