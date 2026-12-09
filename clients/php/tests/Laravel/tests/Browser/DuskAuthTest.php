<?php

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Dusk\Browser;

test('logging in and out', function () {
    // The served app reads the SQLite file, not PHPUnit's in-memory database.
    config(['database.connections.sqlite.database' => database_path('database.sqlite')]);
    DB::purge('sqlite');

    $user = User::firstOrCreate(['email' => 'dusk@example.com'], ['name' => 'Dusk', 'password' => bcrypt('password')]);

    $this->browse(function (Browser $browser) use ($user) {
        $browser->visit('/s1')
            ->assertGuest()
            ->loginAs($user)
            ->assertAuthenticated()
            ->assertAuthenticatedAs($user)
            ->logout()
            ->assertGuest();
    });
});

test('the first browser keeps its login across browse calls, as in Dusk', function () {
    config(['database.connections.sqlite.database' => database_path('database.sqlite')]);
    DB::purge('sqlite');

    $this->browse(fn (Browser $browser) => $browser->visit('/s1')->loginAs(User::where('email', 'dusk@example.com')->first()));

    $this->browse(fn (Browser $browser) => $browser->visit('/s1')->assertAuthenticated());
});

test('and across tests in the same class', function () {
    $this->browse(fn (Browser $browser) => $browser->visit('/s1')->assertAuthenticated()->logout());
});

test('while extra browsers start fresh', function () {
    $this->browse(function (Browser $first, Browser $second) {
        $first->visit('/s1')->assertGuest();
        $second->visit('/s1')->assertGuest();
    });
});
