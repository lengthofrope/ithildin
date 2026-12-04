<?php

use App\Http\Controllers\Auth\FactorSetupController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\LogoutController;
use App\Http\Controllers\Auth\SecondStepController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'create'])->name('login');
    Route::post('/login', [LoginController::class, 'store'])->name('login.store');
    Route::get('/login/verify', [SecondStepController::class, 'create'])->name('login.verify');
    Route::get('/login/setup', [FactorSetupController::class, 'create'])->name('login.setup');
});

Route::post('/logout', [LogoutController::class, 'destroy'])->name('logout');
