<?php

namespace Xolli\PelicanMcp\Mcp;

use Closure;

final class Tool
{
    /**
     * @param  array<string, mixed>  $properties  JSON Schema properties
     * @param  string[]  $required
     * @param  Closure(array<string, mixed>, ToolContext): mixed  $handler
     * @param  Closure(ToolContext): bool|null  $visible  extra visibility check (e.g. admin only)
     */
    public function __construct(
        public readonly string $name,
        public readonly string $title,
        public readonly string $description,
        public readonly string $scope,
        public readonly array $properties,
        public readonly array $required,
        public readonly Closure $handler,
        public readonly bool $readOnly = false,
        public readonly bool $destructive = false,
        public readonly bool $idempotent = false,
        public readonly ?Closure $visible = null,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'title' => $this->title,
            'description' => $this->description,
            'inputSchema' => [
                'type' => 'object',
                'properties' => (object) $this->properties,
                'required' => $this->required,
                'additionalProperties' => false,
            ],
            'annotations' => [
                'title' => $this->title,
                'readOnlyHint' => $this->readOnly,
                'destructiveHint' => $this->destructive,
                'idempotentHint' => $this->idempotent,
                'openWorldHint' => false,
            ],
        ];
    }
}
