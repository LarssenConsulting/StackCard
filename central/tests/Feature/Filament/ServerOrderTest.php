<?php

use App\Filament\Resources\Servers\Pages\ListServers;
use App\Models\Server;
use Livewire\Livewire;

/** Servers ordered by hand (sort_order), the same for everyone; a header sort is only temporary. */
function orderedNames(): array
{
    return Server::query()->orderBy('sort_order')->pluck('name')->all();
}

it('puts a new server at the end of the list', function () {
    Server::create(['name' => 'web02']);
    Server::create(['name' => 'web01']);
    Server::create(['name' => 'db01']);

    expect(Server::query()->orderBy('id')->pluck('sort_order')->all())->toBe([1, 2, 3])
        ->and(orderedNames())->toBe(['web02', 'web01', 'db01']);
});

it('shows the servers in their saved order by default', function () {
    $c = Server::create(['name' => 'c']);
    $a = Server::create(['name' => 'a']);
    $b = Server::create(['name' => 'b']);
    $this->actingAs(plainUser(), 'web');

    Livewire::test(ListServers::class)->assertCanSeeTableRecords([$c, $a, $b], inOrder: true);
});

it('lets an admin reorder the servers for everyone', function () {
    [$a, $b, $c] = [Server::create(['name' => 'a']), Server::create(['name' => 'b']), Server::create(['name' => 'c'])];
    $this->actingAs(adminUser(), 'web');

    Livewire::test(ListServers::class)
        ->call('toggleTableReordering')
        ->call('reorderTable', [(string) $c->id, (string) $a->id, (string) $b->id]);

    expect(orderedNames())->toBe(['c', 'a', 'b']);

    $this->actingAs(plainUser(), 'web');
    Livewire::test(ListServers::class)->assertCanSeeTableRecords([$c, $a, $b], inOrder: true);
});

it('does not let a plain user reorder the servers', function () {
    [$a, $b] = [Server::create(['name' => 'a']), Server::create(['name' => 'b'])];
    $this->actingAs(plainUser(), 'web');

    Livewire::test(ListServers::class)
        ->call('reorderTable', [(string) $b->id, (string) $a->id]);

    expect(orderedNames())->toBe(['a', 'b']);
});

it('sorts by a column without touching the saved order', function () {
    $old = Server::create(['name' => 'old', 'agent_version' => '0.5.0']);
    $new = Server::create(['name' => 'new', 'agent_version' => '0.9.0']);
    $this->actingAs(plainUser(), 'web');

    Livewire::test(ListServers::class)
        ->sortTable('agent_version', 'desc')
        ->assertCanSeeTableRecords([$new, $old], inOrder: true)
        ->sortTable('os')
        ->sortTable('primary_ip')
        ->sortTable('updates')
        ->sortTable('php')
        ->sortTable('apache')
        ->sortTable('status')
        ->sortTable('slug')
        ->assertSuccessful();

    expect(orderedNames())->toBe(['old', 'new']);
});

it('reorders a filtered subset inside the places it held, leaving the others where they were', function () {
    $tag = \App\Models\Tag::create(['name' => 'Prod', 'slug' => 'prod']);
    [$a, $b, $c, $d] = collect(['a', 'b', 'c', 'd'])->map(fn ($name) => Server::create(['name' => $name]))->all();
    $b->tags()->attach($tag);
    $d->tags()->attach($tag);
    $this->actingAs(adminUser(), 'web');

    // The list shows b and d only; the admin puts d before b.
    Livewire::test(ListServers::class)
        ->filterTable('tags', [$tag->id])
        ->call('toggleTableReordering')
        ->call('reorderTable', [(string) $d->id, (string) $b->id]);

    expect(orderedNames())->toBe(['a', 'd', 'c', 'b'])
        ->and(Server::query()->orderBy('sort_order')->pluck('sort_order')->all())->toBe([1, 2, 3, 4]);
});

it('shows the new order at once after a move button', function () {
    [$a, $b, $c] = [Server::create(['name' => 'a']), Server::create(['name' => 'b']), Server::create(['name' => 'c'])];
    $this->actingAs(adminUser(), 'web');

    Livewire::test(ListServers::class)
        ->call('toggleTableReordering')
        ->call('moveTableRecord', (string) $a->id, 'down')
        ->assertCanSeeTableRecords([$b, $a, $c], inOrder: true);

    expect(orderedNames())->toBe(['b', 'a', 'c']);
});
