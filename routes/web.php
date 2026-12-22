<?php

use App\Http\Controllers\ConsoleController;
use App\Http\Controllers\ConsoleLayoutController;
use App\Livewire\Admin\ImportConfiguration;
use App\Livewire\Admin\Instances;
use App\Livewire\Admin\Talkgroups;
use App\Livewire\Admin\Users;
use App\Livewire\Auth\AcceptInvitation;
use Illuminate\Support\Facades\Route;

Route::redirect('/', 'dashboard')->name('home');

Route::livewire('invitation/{token}', AcceptInvitation::class)
    ->middleware('guest')
    ->name('invitation.accept');

Route::middleware(['auth', 'verified'])->group(function () {
    // Where people land after signing in. The path /console itself belongs to the relay.
    Route::get('dashboard', [ConsoleController::class, 'show'])->name('dashboard');
    Route::controller(ConsoleLayoutController::class)->prefix('console')->name('console.')->group(function () {
        Route::get('layout', 'show')->name('layout');
        Route::get('talkgroups', 'talkgroups')->name('talkgroups');
        // Counted apart from the tickets, which a console needs to connect again
        Route::middleware('throttle:120,1,console-settings')->group(function () {
            Route::post('layouts', 'store')->name('layouts.store');
            Route::put('layouts/{id}', 'update')->name('layouts.update');
            Route::delete('layouts/{id}', 'destroy')->name('layouts.destroy');
            Route::patch('settings', 'settings')->name('settings');
        });
    });
    Route::post('console/ticket', [ConsoleController::class, 'ticket'])->middleware('throttle:60,1')->name('console.ticket');
});

Route::middleware(['auth', 'verified', 'can:admin'])->prefix('admin')->name('admin.')->group(function () {
    Route::livewire('users', Users::class)->name('users');
    Route::livewire('sdrtrunk', Instances::class)->name('instances');
    Route::livewire('sdrtrunk/{instance}/import', ImportConfiguration::class)->name('instances.import');
    Route::livewire('talkgroups', Talkgroups::class)->name('talkgroups');
});

require __DIR__.'/settings.php';
