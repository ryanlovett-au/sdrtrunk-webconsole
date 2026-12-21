<?php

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
    Route::view('dashboard', 'dashboard')->name('dashboard');
});

Route::middleware(['auth', 'verified', 'can:admin'])->prefix('admin')->name('admin.')->group(function () {
    Route::livewire('users', Users::class)->name('users');
    Route::livewire('sdrtrunk', Instances::class)->name('instances');
    Route::livewire('talkgroups', Talkgroups::class)->name('talkgroups');
});

require __DIR__.'/settings.php';
