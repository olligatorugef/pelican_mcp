<?php

namespace Xolli\PelicanMcp\Mcp;

use RuntimeException;

class JsonRpcException extends RuntimeException
{
    public function __construct(int $code, string $message)
    {
        parent::__construct($message, $code);
    }
}
