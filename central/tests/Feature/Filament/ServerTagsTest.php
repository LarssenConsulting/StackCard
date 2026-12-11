<?php

use App\Filament\Resources\Servers\Pages\EditServer;
use App\Filament\Resources\Servers\Pages\ListServers;
use App\Filament\Resources\Servers\Pages\ViewServer;
use App\Models\Server;
use App\Models\Tag;
use Livewire\Livewire;

beforeEach(function () {
    $this->prod = Tag::create(['name' => 'Production', 'slug' => 'prod']);
    $this->web = Tag::create(['name' => 'Web', 'slug' => 'web']);
});

it('lets an admin set tags on a server', function () {
    $server = Server::create(['name' => 'web01']);
    $this->actingAs(adminUser(), 'web');

    Livewire::test(EditServer::class, ['record' => $server->getKey()])
        ->fillForm(['tags' => [$this->prod->id, $this->web->id]])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($server->tags()->pluck('slug')->all())->toBe(['prod', 'web']);
});

it('ignores tags sent by a plain user', function () {
    $server = Server::create(['name' => 'web01']);
    $server->tags()->attach($this->web);
    $this->actingAs(plainUser(), 'web');

    Livewire::test(EditServer::class, ['record' => $server->getKey()])
        ->assertFormFieldDisabled('tags')
        ->fillForm(['name' => 'web01b', 'tags' => [$this->prod->id]])
        ->call('save');

    expect($server->refresh()->name)->toBe('web01b')
        ->and($server->tags()->pluck('slug')->all())->toBe(['web']);
});

it('adds and removes tags on several servers at once', function () {
    $one = Server::create(['name' => 'web01']);
    $two = Server::create(['name' => 'web02']);
    $one->tags()->attach($this->prod);
    $this->actingAs(adminUser(), 'web');

    Livewire::test(ListServers::class)
        ->callTableBulkAction('attachTags', [$one, $two], ['tags' => [$this->prod->id, $this->web->id]])
        ->assertHasNoTableBulkActionErrors();

    expect($one->tags()->pluck('slug')->all())->toBe(['prod', 'web'])
        ->and($two->tags()->pluck('slug')->all())->toBe(['prod', 'web']);

    Livewire::test(ListServers::class)
        ->callTableBulkAction('detachTags', [$one], ['tags' => [$this->prod->id]]);

    expect($one->tags()->pluck('slug')->all())->toBe(['web'])
        ->and($two->tags()->pluck('slug')->all())->toBe(['prod', 'web']);
});

// Filament refuses to mount a hidden action, and the action checks isAdmin() again before writing.
it('hides the bulk actions from a plain user', function () {
    $this->actingAs(plainUser(), 'web');

    Livewire::test(ListServers::class)
        ->assertTableBulkActionHidden('attachTags')
        ->assertTableBulkActionHidden('detachTags');
});

it('filters the server list by tag', function () {
    $tagged = Server::create(['name' => 'web01']);
    $other = Server::create(['name' => 'db01']);
    $tagged->tags()->attach($this->prod);
    $this->actingAs(plainUser(), 'web');

    Livewire::test(ListServers::class)
        ->assertSee('Production')
        ->filterTable('tags', [$this->prod->id])
        ->assertCanSeeTableRecords([$tagged])
        ->assertCanNotSeeTableRecords([$other]);
});

it('shows the tags on the server sheet', function () {
    $server = Server::create(['name' => 'web01']);
    $server->tags()->attach($this->web);
    $this->actingAs(plainUser(), 'web');

    Livewire::test(ViewServer::class, ['record' => $server->getKey()])->assertSee('Web');
});
