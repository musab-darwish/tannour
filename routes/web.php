<?php

use App\Http\Controllers\Auth\LogoutController;
use App\Livewire\Auth\Login;
use App\Livewire\Home;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function (): void {
    Route::livewire('/login', Login::class)->name('login');
});

// Everything else requires a signed-in user.
Route::middleware('auth')->group(function (): void {
    Route::livewire('/', Home::class)->name('home');

    Route::post('/logout', LogoutController::class)->name('logout');
});
