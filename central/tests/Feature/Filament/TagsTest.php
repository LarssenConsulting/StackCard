<?php

use App\Filament\Resources\Tags\Pages\CreateTag;
use App\Filament\Resources\Tags\Pages\EditTag;
use App\Filament\Resources\Tags\Pages\ListTags;
use App\Filament\Resources\Tags\TagResource;
use App\Models\Server;
use App\Models\Tag;
use Filament\Actions\DeleteAction;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function () {
    $this->actingAs(adminUser(), 'web');
});

it('creates a tag with a slug proposed from its name', function () {
    Livewire::test(CreateTag::class)
        ->fillForm(['name' => 'Client X — Prod'])
        ->assertSchemaStateSet(['slug' => 'client_x_prod'])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Tag::sole()->only(['name', 'slug']))->toBe(['name' => 'Client X — Prod', 'slug' => 'client_x_prod']);
});

it('derives a group-safe slug from any name', function (string $name, string $slug) {
    expect(Tag::slugFrom($name))->toBe($slug);
})->with([
    ['Production', 'production'],
    ['  Équipe  Web / API ', 'equipe_web_api'],
    ['__a--b__', 'a_b'],
    [str_repeat('x', 60), str_repeat('x', 48)],
    ['{{ lookup }}', 'lookup'],
]);

it('rejects an invalid or taken slug', function (string $slug) {
    Tag::create(['name' => 'Prod', 'slug' => 'prod']);

    Livewire::test(CreateTag::class)
        ->fillForm(['name' => 'Autre', 'slug' => $slug])
        ->call('create')
        ->assertHasFormErrors(['slug']);

    expect(Tag::count())->toBe(1);
})->with(['Bad-Slug', 'prod', '_prod', 'a__b', '']);

it('never changes the slug of an existing tag', function () {
    $tag = Tag::create(['name' => 'Prod', 'slug' => 'prod']);

    Livewire::test(EditTag::class, ['record' => $tag->getRouteKey()])
        ->assertFormFieldDisabled('slug')
        ->fillForm(['name' => 'Production', 'slug' => 'other'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($tag->refresh()->only(['name', 'slug']))->toBe(['name' => 'Production', 'slug' => 'prod'])
        ->and(fn () => $tag->update(['slug' => 'other']))->toThrow(LogicException::class);
});

it('lets only admins reach the tags page', function () {
    $tag = Tag::create(['name' => 'Prod', 'slug' => 'prod']);
    $this->actingAs(plainUser(), 'web');

    $this->get(TagResource::getUrl())->assertForbidden();
    $this->get(TagResource::getUrl('create'))->assertForbidden();
    $this->get(TagResource::getUrl('edit', ['record' => $tag]))->assertForbidden();
});

it('lists tags with their Ansible group and server count', function () {
    $tag = Tag::create(['name' => 'Prod', 'slug' => 'prod']);
    Server::create(['name' => 'web01'])->tags()->attach($tag);

    Livewire::test(ListTags::class)
        ->assertCanSeeTableRecords([$tag])
        ->assertSee('tag_prod');
});

it('deletes a tag and detaches it from its servers', function () {
    $tag = Tag::create(['name' => 'Prod', 'slug' => 'prod']);
    $server = Server::create(['name' => 'web01']);
    $server->tags()->attach($tag);

    Livewire::test(EditTag::class, ['record' => $tag->getRouteKey()])
        ->callAction(DeleteAction::class);

    expect(Tag::count())->toBe(0)
        ->and($server->tags()->count())->toBe(0)
        ->and(DB::table('server_tag')->count())->toBe(0);
});

it('refuses a slug that is not a safe group name, whatever the entry point', function (string $slug) {
    expect(fn () => Tag::create(['name' => 'X', 'slug' => $slug]))->toThrow(InvalidArgumentException::class)
        ->and(Tag::count())->toBe(0);
})->with(['a b', '{{ x }}', 'Prod', '', str_repeat('a', 49)]);
