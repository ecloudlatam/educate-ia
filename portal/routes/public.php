<?php

use App\Http\Controllers\RepresentativeInvitationController;
use Illuminate\Support\Facades\Route;

Route::view('/', 'landing')->name('landing');
Route::redirect('/login', '/admin/login')->name('login');
Route::get('/representantes/{user}/activar/{token}', [RepresentativeInvitationController::class, 'show']);
