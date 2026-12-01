<?php

use App\Http\Controllers\Api\PhotoController;
use App\Http\Controllers\SiteController;
use Illuminate\Support\Facades\Route;

Route::get('/', [SiteController::class, 'home'])->name('home');
Route::get('legal/{doc}', [SiteController::class, 'legal'])->name('legal');

// Signed, expiring photo URLs (see Photo::urlFor). No session needed.
Route::get('media/photos/{photo}/{size}', [PhotoController::class, 'serve'])
    ->whereIn('size', ['thumb', 'medium', 'full'])
    ->middleware('signed')
    ->name('media.photo');
