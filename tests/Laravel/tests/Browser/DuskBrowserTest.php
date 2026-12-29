<?php

use Illuminate\Support\Facades\DB;
use Laravel\Dusk\Browser;
use Symfony\Component\VarDumper\VarDumper;
use Tests\Browser\Components\Late;

// The methods that are about the browser itself, more than the page in it.

test('components', function () {
    $this->browse(function (Browser $browser) {
        $browser->visit('/waits')->press('Start')->waitFor('#late');

        $browser->component(new Late)->assertSee('Arrived late')->assertDontSee('Waits');
    });
});

test('macros', function () {
    Browser::macro('pressStart', fn () => $this->press('Start')->waitFor('#late'));

    $this->browse(fn (Browser $browser) => $browser->visit('/waits')->pressStart()->assertSee('Arrived late'));
});

test('dump shows the page source', function () {
    $dumped = [];
    $previous = VarDumper::setHandler(function (mixed $value) use (&$dumped) {
        $dumped[] = $value;
    });

    try {
        $this->browse(fn (Browser $browser) => $browser->visit('/waits')->dump());
    } finally {
        VarDumper::setHandler($previous);
    }

    expect($dumped[0])->toContain('<h1>Waits</h1>');
});

test('login as the default user', function () {
    config(['database.connections.sqlite.database' => database_path('database.sqlite')]);
    DB::purge('sqlite');

    $user = App\Models\User::firstOrCreate(['email' => 'dusk@example.com'], ['name' => 'Dusk', 'password' => bcrypt('password')]);
    Browser::$userResolver = fn () => $user;

    $this->browse(fn (Browser $browser) => $browser->visit('/s1')->login()->assertAuthenticatedAs($user)->logout());
});

test('an extra browser can be quit on its own', function () {
    $this->browse(function (Browser $first, Browser $second) {
        $first->visit('/waits');
        $second->visit('/actions');

        $second->quit();

        $first->assertSee('Waits')->press('Start')->waitFor('#late');
    });
});

test('visiting and refreshing a URL with a fragment', function () {
    $this->browse(function (Browser $browser) {
        $browser->visit('/assertions#section')
            ->type('name', 'Changed')
            // Going to where the browser already is only scrolls, so what was typed stays.
            ->visit('/assertions#section')
            ->assertInputValue('name', 'Changed')
            ->refresh()
            ->assertInputValue('name', 'Taylor')
            ->assertFragmentIs('section');
    });
});
