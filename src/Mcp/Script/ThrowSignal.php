<?php

namespace Xolli\PelicanMcp\Mcp\Script;

use Exception;

/** Value thrown by the script (throw, tool error or runtime error). Catchable with try/catch. */
final class ThrowSignal extends Exception
{
    public function __construct(public readonly mixed $value, public readonly ?int $scriptLine = null)
    {
        $message = is_array($value) ? (string) ($value['message'] ?? 'Error') : Interpreter::toStr($value);
        parent::__construct($message);
    }
}
