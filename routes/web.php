<?php

use App\Http\Controllers\AgentAppController;
use Illuminate\Support\Facades\Route;

// Opened by phones without signing in: the Android agent, and how to connect it.
Route::get('/agent-app', [AgentAppController::class, 'show'])->name('agent-app');
Route::get('/agent-app/download', [AgentAppController::class, 'download'])->middleware('throttle:30,1')->name('agent-app.download');

/*Route::get('/', function () {
    return view('welcome');
});*/
