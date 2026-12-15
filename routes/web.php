<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\NocApiController;
use Illuminate\Support\Facades\Route;

Route::get('/login', [AuthController::class, 'show'])->name('login')->middleware('guest');
Route::post('/login', [AuthController::class, 'login'])->middleware('guest');
Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

Route::middleware('auth')->group(function () {
    Route::view('/', 'dashboard')->name('dashboard');

    Route::prefix('api')->controller(NocApiController::class)->group(function () {
        Route::get('overview', 'overview');
        Route::get('series', 'series');
        Route::get('pppoe', 'pppoe');
        Route::get('onus', 'onus');
        Route::get('usage', 'usage');
        Route::get('events', 'events');
    });
});
