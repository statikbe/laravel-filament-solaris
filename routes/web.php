<?php

use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;
use Statikbe\FilamentSolaris\Http\Controllers\BatchFailureDownloadController;
use Statikbe\FilamentSolaris\Http\Controllers\ReviewFileController;
use Statikbe\FilamentSolaris\Support\Batch\BatchFailureReport;
use Statikbe\FilamentSolaris\Support\Batch\ReviewFile;

Route::middleware(['signed', SubstituteBindings::class])
    ->get('filament-solaris/batch-failures/{run}', BatchFailureDownloadController::class)
    ->name(BatchFailureReport::ROUTE);

// `signed` first, so a request without a valid signature touches nothing;
// `web` for the session, as the controller asks who is signed in.
Route::middleware(['signed', 'web', SubstituteBindings::class])
    ->get('filament-solaris/review-files/{run}/{index}', ReviewFileController::class)
    ->whereNumber('index')
    ->name(ReviewFile::ROUTE);
