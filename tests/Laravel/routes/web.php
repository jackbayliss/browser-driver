<?php

use App\Http\Controllers\ScenarioController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::view('/s1', 'scenarios.s1');
Route::view('/s3', 'scenarios.s3');
Route::get('/s3/search', [ScenarioController::class, 'search']);
Route::view('/s4', 'scenarios.s4');
Route::view('/s6', 'scenarios.s6');
Route::post('/s6', [ScenarioController::class, 'submit']);
Route::view('/s7', 'scenarios.s7');
Route::view('/s8', 'scenarios.s8');
Route::view('/s9', 'scenarios.s9');
Route::view('/api', 'scenarios.api');
Route::view('/assertions', 'scenarios.assertions')->name('assertions');
Route::view('/waits', 'scenarios.waits');
Route::view('/actions', 'scenarios.actions');
Route::get('/slow', fn () => '<h1>Worth the wait</h1><img src="/slow/image">');
Route::get('/slow/image', function () {
    sleep(6);

    return response()->noContent();
});
Route::view('/coverage', 'scenarios.coverage')->name('coverage');
Route::view('/coverage/{tab}', 'scenarios.coverage')->name('coverage.tab');
