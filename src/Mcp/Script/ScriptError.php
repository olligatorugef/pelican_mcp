<?php

namespace Xolli\PelicanMcp\Mcp\Script;

use RuntimeException;

/** Syntax error, or a limit reached while running a script. Never catchable by the script. */
class ScriptError extends RuntimeException
{
    public function __construct(string $message, public readonly ?int $scriptLine = null)
    {
        parent::__construct($message . ($scriptLine ? " (line $scriptLine)" : ''));
    }
}
