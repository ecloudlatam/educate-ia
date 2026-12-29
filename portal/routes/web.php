<?php

use Illuminate\Support\Facades\Route;

require __DIR__.'/public.php';
require __DIR__.'/integrations.php';
require __DIR__.'/oral.php';
require __DIR__.'/practices.php';

Route::middleware('auth')->group(function () {
    require __DIR__.'/administration.php';
    require __DIR__.'/students.php';
    require __DIR__.'/evaluations.php';
    require __DIR__.'/documents.php';
});
