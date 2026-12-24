<?php

use App\Http\Controllers\HoldController;
use App\Http\Controllers\ShowController;
use App\Http\Middleware\IdentifyVisitor;
use Illuminate\Support\Facades\Route;

Route::pattern('show', '[0-9]{1,9}');
Route::pattern('hold', '[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}');

// Shared by all visitors, so no cookie: a CDN can cache these.
Route::get('/shows/{show}', [ShowController::class, 'layout']);
Route::get('/shows/{show}/availability', [ShowController::class, 'availability']);

Route::middleware(IdentifyVisitor::class)->group(function () {
    Route::get('/shows/{show}/mine', [ShowController::class, 'mine']);
    Route::post('/shows/{show}/holds', [HoldController::class, 'store']);
    Route::get('/holds/{hold}', [HoldController::class, 'show']);
    Route::delete('/holds/{hold}', [HoldController::class, 'destroy']);
    Route::post('/holds/{hold}/pay', [HoldController::class, 'pay']);
});
