<?php

use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});


// Photos : servies depuis le volume persistant, sinon depuis les photos livrées avec le code
\Illuminate\Support\Facades\Route::get('/storage/{path}', function (string $path) {
    $roots = [config('filesystems.disks.public.root'), database_path('seed-storage/public')];
    foreach ($roots as $root) {
        $base = realpath($root);
        $file = $base ? realpath($base . DIRECTORY_SEPARATOR . $path) : false;
        if ($file && str_starts_with($file, $base . DIRECTORY_SEPARATOR) && is_file($file)) {
            return response()->file($file, ['Cache-Control' => 'public, max-age=86400']);
        }
    }
    abort(404);
})->where('path', '.*');