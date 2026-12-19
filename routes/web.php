<?php

use App\Http\Controllers\Admin\AlarmRuleController;
use App\Http\Controllers\Admin\ChatController;
use App\Http\Controllers\Admin\ContactController;
use App\Http\Controllers\AlarmController;
use App\Http\Controllers\Admin\DeviceController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\MapController;
use App\Http\Controllers\NocApiController;
use App\Http\Controllers\ReportController;
use Illuminate\Support\Facades\Route;

Route::get('/login', [AuthController::class, 'show'])->name('login')->middleware('guest');
Route::post('/login', [AuthController::class, 'login'])->middleware('guest');
Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

Route::middleware(['auth', 'papel:admin,tecnico,visualizador'])->group(function () {
    Route::view('/', 'dashboard')->name('dashboard');
    Route::get('alarmes', [AlarmController::class, 'index'])->name('alarms');
    Route::get('relatorios', [ReportController::class, 'index'])->name('reports');
    Route::get('relatorios/{tipo}.csv', [ReportController::class, 'csv'])->name('reports.csv');
    Route::get('mapas', [MapController::class, 'index'])->name('maps');
    Route::get('mapas/{map}', [MapController::class, 'show'])->name('maps.show')->whereNumber('map');
    Route::get('api/mapas/{map}', [MapController::class, 'data'])->name('maps.data')->whereNumber('map');

    Route::prefix('api')->controller(NocApiController::class)->group(function () {
        Route::get('devices', 'devices');
        Route::get('overview', 'overview');
        Route::get('series', 'series');
        Route::get('pppoe', 'pppoe');
        Route::get('onus', 'onus');
        Route::get('usage', 'usage');
        Route::get('events', 'events');
    });
});

Route::post('api/layout', [NocApiController::class, 'saveLayout'])->middleware(['auth', 'papel:admin,tecnico', 'throttle:30,1']);
Route::post('api/colors', [NocApiController::class, 'saveColor'])->middleware(['auth', 'papel:admin,tecnico', 'throttle:60,1']);
Route::post('api/link-meta', [NocApiController::class, 'saveLinkMeta'])->middleware(['auth', 'papel:admin,tecnico', 'throttle:30,1']);

// Mapas: criar, salvar, refazer e apagar (admin e técnico)
Route::middleware(['auth', 'papel:admin,tecnico', 'throttle:60,1'])->group(function () {
    Route::post('mapas', [MapController::class, 'store'])->name('maps.store');
    Route::put('api/mapas/{map}', [MapController::class, 'save'])->name('maps.save')->whereNumber('map');
    Route::post('mapas/{map}/gerar', [MapController::class, 'generate'])->name('maps.generate')->whereNumber('map');
    Route::delete('mapas/{map}', [MapController::class, 'destroy'])->name('maps.destroy')->whereNumber('map');
});

Route::post('alarmes/{alarm}', [AlarmController::class, 'update'])->name('alarms.update')
    ->middleware(['auth', 'papel:admin,tecnico', 'throttle:60,1']);

// Administração
Route::prefix('admin')->name('admin.')->middleware('auth')->group(function () {
    Route::middleware('papel:admin,tecnico')->group(function () {
        Route::redirect('/', '/admin/equipamentos');
        Route::get('equipamentos', [DeviceController::class, 'index'])->name('devices.index');
        Route::get('equipamentos/novo', [DeviceController::class, 'create'])->name('devices.create');
        Route::post('equipamentos', [DeviceController::class, 'store'])->name('devices.store');
        Route::get('equipamentos/{device}/editar', [DeviceController::class, 'edit'])->name('devices.edit');
        Route::put('equipamentos/{device}', [DeviceController::class, 'update'])->name('devices.update');
        Route::delete('equipamentos/{device}', [DeviceController::class, 'destroy'])->name('devices.destroy');
        Route::post('equipamentos/{device}/testar', [DeviceController::class, 'test'])->name('devices.test')->middleware('throttle:10,1');

        Route::get('regras-de-alarme', [AlarmRuleController::class, 'index'])->name('rules.index');
        Route::put('regras-de-alarme', [AlarmRuleController::class, 'update'])->name('rules.update');
        Route::post('regras-de-alarme/padrao', [AlarmRuleController::class, 'reset'])->name('rules.reset');

        Route::get('notificacoes', [ContactController::class, 'index'])->name('contacts.index');
        Route::get('notificacoes/chat', [ChatController::class, 'state'])->name('chat.state');
        Route::post('notificacoes/chat', [ChatController::class, 'save'])->name('chat.save');
        Route::post('notificacoes/chat/teste', [ChatController::class, 'test'])->name('chat.test')->middleware('throttle:6,1');
        Route::get('notificacoes/nova', [ContactController::class, 'create'])->name('contacts.create');
        Route::post('notificacoes', [ContactController::class, 'store'])->name('contacts.store');
        Route::get('notificacoes/{contact}/editar', [ContactController::class, 'edit'])->name('contacts.edit');
        Route::put('notificacoes/{contact}', [ContactController::class, 'update'])->name('contacts.update');
        Route::delete('notificacoes/{contact}', [ContactController::class, 'destroy'])->name('contacts.destroy');
        Route::post('notificacoes/teste', [ContactController::class, 'test'])->name('contacts.test_all')->middleware('throttle:6,1');
        Route::post('notificacoes/{contact}/teste', [ContactController::class, 'test'])->name('contacts.test')->middleware('throttle:6,1');
    });
    Route::middleware('papel:admin')->group(function () {
        Route::get('usuarios', [UserController::class, 'index'])->name('users.index');
        Route::get('usuarios/novo', [UserController::class, 'create'])->name('users.create');
        Route::post('usuarios', [UserController::class, 'store'])->name('users.store');
        Route::get('usuarios/{user}/editar', [UserController::class, 'edit'])->name('users.edit');
        Route::put('usuarios/{user}', [UserController::class, 'update'])->name('users.update');
        Route::delete('usuarios/{user}', [UserController::class, 'destroy'])->name('users.destroy');
    });
});
