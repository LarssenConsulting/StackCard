<?php

use App\Filament\Resources\Servers\Pages\ListServers;
use App\Filament\Resources\Sites\Pages\ListSites;
use Livewire\Livewire;

/** The number of rows per page is kept on the account, list by list, not only in the session. */
it('remembers the rows per page on the account, across sessions', function () {
    $me = adminUser();
    $this->actingAs($me, 'web');

    Livewire::test(ListServers::class)->set('tableRecordsPerPage', 50);

    expect($me->refresh()->table_preferences)->toBe(['servers' => ['per_page' => 50]]);

    session()->flush(); // another browser, or after logging out
    Livewire::test(ListServers::class)->assertSet('tableRecordsPerPage', 50);
});

it('remembers the choice sent by the browser, whose select gives a string', function () {
    $me = adminUser();
    $this->actingAs($me, 'web');

    Livewire::test(ListServers::class)->set('tableRecordsPerPage', '50');

    expect($me->refresh()->table_preferences)->toBe(['servers' => ['per_page' => 50]]);

    session()->flush();
    Livewire::test(ListServers::class)->assertSet('tableRecordsPerPage', 50);
});

it('applies a choice already saved as a string', function () {
    $me = adminUser();
    $me->forceFill(['table_preferences' => ['servers' => ['per_page' => '50']]])->save();
    $this->actingAs($me, 'web');

    Livewire::test(ListServers::class)->assertSet('tableRecordsPerPage', 50);
});

it('keeps one choice per list and per account', function () {
    $me = adminUser();
    $other = plainUser();
    $this->actingAs($me, 'web');
    Livewire::test(ListServers::class)->set('tableRecordsPerPage', 25);

    session()->flush();
    Livewire::test(ListServers::class)->assertSet('tableRecordsPerPage', 25);
    Livewire::test(ListSites::class)->assertSet('tableRecordsPerPage', 10);

    $this->actingAs($other, 'web');
    session()->flush();
    Livewire::test(ListServers::class)->assertSet('tableRecordsPerPage', 10);
});

it('falls back to the default when the saved choice is no longer offered', function () {
    $me = adminUser();
    $me->forceFill(['table_preferences' => ['servers' => ['per_page' => 37]]])->save();
    $this->actingAs($me, 'web');

    Livewire::test(ListServers::class)->assertSet('tableRecordsPerPage', 10);
});
