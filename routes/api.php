<?php

use App\Http\Controllers\TerminalController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/tsd')->controller(TerminalController::class)->group(function () {
    Route::post('/login', 'login')->middleware('throttle:10,1');
    Route::get('/lists/{number}', 'sheet')->whereNumber('number')->middleware('throttle:120,1');
    Route::post('/events', 'event')->middleware('throttle:120,1');
    Route::post('/marking/check', 'checkMark')->middleware('throttle:120,1');
    Route::post('/labels', 'label')->middleware('throttle:120,1');
});
