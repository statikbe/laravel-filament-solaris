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

// `web` for the session: the controller asks who is signed in.
Route::middleware(['web', 'signed', SubstituteBindings::class])
    ->get('filament-solaris/review-files/{run}/{index}', ReviewFileController::class)
    ->whereNumber('index')
    ->name(ReviewFile::ROUTE);
