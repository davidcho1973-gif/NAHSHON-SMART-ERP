<?php

use App\Http\Controllers\CadCaptureController;
use Illuminate\Support\Facades\Route;

Route::prefix('admin-api/cad/{drawing}/capture')->whereNumber('drawing')->controller(CadCaptureController::class)->group(function (): void {
    Route::get('/', 'context');
    Route::get('/photos/{photo}/image', 'image')->whereUuid('photo');
    Route::get('/photos/{photo}/original', 'original')->whereUuid('photo');
    Route::get('/segments/{segment}/history', 'history')->whereUuid('segment');
    Route::middleware('throttle:30,1,cad-capture')->group(function (): void {
        Route::post('/points', 'point');
        Route::post('/segments', 'segment');
        Route::post('/photos', 'upload');
        Route::put('/segments/{segment}', 'observe')->whereUuid('segment');
    });
});
