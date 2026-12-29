<?php

use App\Http\Controllers\AdministrationController;
use Illuminate\Support\Facades\Route;

Route::get('/dashboard', [AdministrationController::class, 'index'])->name('dashboard');
