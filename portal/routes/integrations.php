<?php

use App\Documents\Application\Ports\DocumentFiles;
use Illuminate\Support\Facades\Route;

Route::get('/mineru/source/{material}/{filename}', function (int $material, string $filename, DocumentFiles $files) {
    $path = $files->signedSource($material, $filename);
    abort_if($path === null, 404);

    return response()->file($path);
})->whereNumber('material')->where('filename', '[a-f0-9-]+\.(pdf|docx)')->middleware('signed')->name('mineru.source');
