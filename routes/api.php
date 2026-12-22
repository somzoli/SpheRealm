<?php

use App\Http\Controllers\AgentController;
use Illuminate\Support\Facades\Route;

// The agents of the computers. Enrolling needs the token of an installer, the rest a signed JWT.
Route::prefix('agent')->controller(AgentController::class)->group(function () {
    Route::post('enroll', 'enroll')->middleware('throttle:60,1');
    Route::post('check-in', 'checkIn');
    Route::post('data', 'data');
    Route::get('files/{kind}', 'file')->whereIn('kind', ['agent', 'python']);
});
