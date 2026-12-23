<?php

namespace Xolli\PelicanMcp\Mcp\Script;

/** A method looked up on a value ("abc".toUpperCase), called later. */
final class BoundMethod
{
    public function __construct(public readonly mixed $target, public readonly string $name) {}
}
