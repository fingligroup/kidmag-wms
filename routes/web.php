<?php

use App\Http\Controllers\DeploymentController;
use App\Http\Controllers\WarehouseController;
use App\Http\Middleware\RecordManagerActivity;
use Illuminate\Support\Facades\Route;

Route::view('/', 'warehouse');
Route::middleware(['auth', RecordManagerActivity::class])->prefix('wms/deployment')->group(function () {
    Route::get('/', [DeploymentController::class, 'status']);
    Route::post('/', [DeploymentController::class, 'start'])->middleware('throttle:6,1');
});
Route::prefix('wms')->middleware(RecordManagerActivity::class)->controller(WarehouseController::class)->group(function () {
    Route::post('/login', 'managerLogin')->middleware('throttle:10,1');
    Route::middleware('auth')->group(function () {
        Route::get('/workspace', 'workspace');
        Route::put('/settings', 'settings');
        Route::put('/settings/journal', 'journalSettings');
        Route::put('/settings/order-sync', 'orderSyncSettings');
        Route::get('/journal', 'journal');
        Route::put('/catalog', 'catalogSettings');
        Route::post('/catalog/sync', 'catalogSync');
        Route::post('/accounts', 'account');
        Route::put('/accounts/{id}', 'account')->whereNumber('id');
        Route::delete('/accounts/{id}', 'deleteAccount')->whereNumber('id');
        Route::post('/marking-accounts', 'markingAccount');
        Route::put('/marking-accounts/{id}', 'markingAccount')->whereNumber('id');
        Route::get('/marking-accounts/{id}/key', 'markingAccountKey')->whereNumber('id');
        Route::delete('/marking-accounts/{id}', 'deleteMarkingAccount')->whereNumber('id');
        Route::post('/marking-accounts/{id}/check-connection', 'checkMarkingConnection')->whereNumber('id');
        Route::post('/workers', 'worker');
        Route::put('/workers/{id}', 'worker')->whereNumber('id');
        Route::delete('/workers/{id}', 'deleteWorker')->whereNumber('id');
        Route::post('/sync', 'sync');
        Route::post('/lists', 'createList');
        Route::delete('/lists/{number}', 'deleteList')->whereNumber('number');
        Route::put('/lists/{number}/rows/{id}/status', 'setListRowStatus')->whereNumber(['number', 'id']);
        Route::put('/shipments/{id}/barcodes', 'barcodes')->whereNumber('id');
        Route::post('/shipments/{id}/reopen', 'reopen')->whereNumber('id');
        Route::post('/logout', 'logout');
    });
});
