<?php

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

// What a browser may load for the screens. Only scripts from our own files: one that got in through text or a link does not run.
$policy = implode('; ', [
    "default-src 'self'",
    "style-src 'self' 'unsafe-inline' https://fonts.googleapis.com", // inline: messages and barcodes set their own styles
    "font-src 'self' https://fonts.gstatic.com",
    "img-src 'self' data: blob: https:", // https: menu photos may be links to other sites
    "object-src 'none'",
    "base-uri 'none'",
    "form-action 'self'",
    "frame-ancestors 'self'",
]);

// The screens, when they are installed next to the API: every address that is not a file or the API is a page in the app.
Route::get('{page?}', function (string $page = '') use ($policy) {
    $screens = public_path('screens/index.html');
    abort_if(Str::startsWith($page, ['screens/', 'storage/']) || ! is_file($screens), 404, "Route not found: $page");

    return response()->file($screens, ['Cache-Control' => 'no-cache', 'Content-Security-Policy' => $policy]);
})->where('page', '(?!api(/|$)).*')->fallback();
