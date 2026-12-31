<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\V1\UserController;

Route::get('/', function () {
    return response()->json(['message' => 'Yo Salon API']);
});

Route::get('/login', function () {
    return response()->json(['message' => 'Use POST /api/v1/auth/login']);
})->name('login');

Route::get('/email/verify/{id}/{hash}', [UserController::class, 'verifyEmail'])
    ->middleware(['signed', 'throttle:10,1'])
    ->name('verification.verify');
