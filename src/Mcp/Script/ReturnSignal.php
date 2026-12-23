<?php

namespace Xolli\PelicanMcp\Mcp\Script;

use Exception;

final class ReturnSignal extends Exception
{
    public function __construct(public readonly mixed $value)
    {
        parent::__construct();
    }
}
