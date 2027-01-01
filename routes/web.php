<?php

use App\Http\Controllers\LegalPageController;
use Illuminate\Support\Facades\Route;

Route::get('/terms', [LegalPageController::class, 'terms']);
Route::get('/privacy', [LegalPageController::class, 'privacy']);

Route::get('/{any?}', function () {
    return view('app');
})->where('any', '^(?!api|up).*$');
