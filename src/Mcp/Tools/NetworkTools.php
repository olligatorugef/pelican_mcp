<?php

namespace Xolli\PelicanMcp\Mcp\Tools;

use App\Enums\SubuserPermission;
use App\Facades\Activity;
use App\Models\Allocation;
use App\Models\Server;
use App\Services\Allocations\FindAssignableAllocationService;
use Xolli\PelicanMcp\Mcp\ToolContext;
use Xolli\PelicanMcp\Mcp\ToolException;
use Xolli\PelicanMcp\Support\Scopes;

class NetworkTools extends ToolGroup
{
    public function tools(): array
    {
        $alloc = ['allocation' => self::int('Allocation id (from list_allocations).')];

        return [
            $this->tool('list_allocations', 'List allocations', 'List the IP:port allocations of a server.',
                Scopes::NETWORK, self::serverProp(), ['server'],
                fn (array $a, ToolContext $ctx) => $this->list($a, $ctx), ['readOnly' => true]),

            $this->tool('add_allocation', 'Add allocation', 'Assign one more free port to the server (within its allocation limit).',
                Scopes::NETWORK, self::serverProp(), ['server'],
                fn (array $a, ToolContext $ctx) => $this->add($a, $ctx)),

            $this->tool('set_primary_allocation', 'Set primary allocation', 'Make an allocation the primary (main) address of the server.',
                Scopes::NETWORK, self::serverProp() + $alloc, ['server', 'allocation'],
                fn (array $a, ToolContext $ctx) => $this->primary($a, $ctx), ['idempotent' => true]),

            $this->tool('set_allocation_notes', 'Set allocation notes', 'Set the notes of an allocation (e.g. "query port").',
                Scopes::NETWORK, self::serverProp() + $alloc + ['notes' => self::str('Notes, empty to clear.')], ['server', 'allocation'],
                fn (array $a, ToolContext $ctx) => $this->notes($a, $ctx), ['idempotent' => true]),

            $this->tool('remove_allocation', 'Remove allocation', 'Release an allocation from the server (the primary one cannot be removed).',
                Scopes::NETWORK, self::serverProp() + $alloc, ['server', 'allocation'],
                fn (array $a, ToolContext $ctx) => $this->remove($a, $ctx), ['destructive' => true]),
        ];
    }

    private function find(Server $server, mixed $id): Allocation
    {
        $allocation = $server->allocations()->where('id', (int) $id)->first();
        if (!$allocation) {
            throw new ToolException("Allocation \"$id\" not found on this server. Use list_allocations.");
        }

        return $allocation;
    }

    private static function format(Allocation $al, Server $server): array
    {
        return ['id' => $al->id, 'address' => $al->address, 'ip' => $al->ip, 'alias' => $al->ip_alias, 'port' => $al->port, 'notes' => $al->notes, 'is_primary' => $al->id === $server->allocation_id, 'is_locked' => (bool) $al->is_locked];
    }

    private function list(array $a, ToolContext $ctx): array
    {
        $server = $ctx->server($a['server'], SubuserPermission::AllocationRead, false);

        return [
            'allocation_limit' => $server->allocation_limit,
            'allocations' => $server->allocations()->get()->map(fn (Allocation $al) => self::format($al, $server))->values()->all(),
        ];
    }

    private function add(array $a, ToolContext $ctx): array
    {
        $server = $ctx->server($a['server'], SubuserPermission::AllocationCreate);

        $allocation = Activity::event('server:allocation.create')->transaction(function ($log) use ($server) {
            $server->allocations()->lockForUpdate();
            if ($server->allocations()->count() >= $server->allocation_limit) {
                throw new ToolException('Cannot assign more allocations: the server limit has been reached.');
            }
            $allocation = app(FindAssignableAllocationService::class)->handle($server);
            $log->subject($allocation)->property(['allocation' => $allocation->address, 'via' => 'mcp']);

            return $allocation;
        });

        return self::format($allocation, $server);
    }

    private function primary(array $a, ToolContext $ctx): array
    {
        $server = $ctx->server($a['server'], SubuserPermission::AllocationUpdate);
        $allocation = $this->find($server, $a['allocation']);

        $server->allocation()->associate($allocation);
        $server->save();
        $this->log($ctx, 'server:allocation.primary', ['allocation' => $allocation->address], $allocation);

        return self::format($allocation, $server);
    }

    private function notes(array $a, ToolContext $ctx): array
    {
        $server = $ctx->server($a['server'], SubuserPermission::AllocationUpdate);
        $allocation = $this->find($server, $a['allocation']);
        $old = $allocation->notes;
        $notes = isset($a['notes']) && $a['notes'] !== '' ? mb_substr((string) $a['notes'], 0, 256) : null;

        $allocation->forceFill(['notes' => $notes])->save();
        if ($old !== $notes) {
            $this->log($ctx, 'server:allocation.notes', ['allocation' => $allocation->address, 'old' => $old, 'new' => $notes], $allocation);
        }

        return self::format($allocation, $server);
    }

    private function remove(array $a, ToolContext $ctx): string
    {
        $server = $ctx->server($a['server'], SubuserPermission::AllocationDelete);
        $allocation = $this->find($server, $a['allocation']);

        if ($allocation->id === $server->allocation_id) {
            throw new ToolException('The primary allocation cannot be removed. Set another one as primary first.');
        }
        if ($allocation->is_locked && $ctx->user->cannot('update', $server->node)) {
            throw new ToolException('This allocation is locked by an administrator.');
        }

        $server->releaseAllocations([$allocation->id], keepOne: true);
        $this->log($ctx, 'server:allocation.delete', ['allocation' => $allocation->address], $allocation);

        return "Allocation {$allocation->address} removed.";
    }
}
