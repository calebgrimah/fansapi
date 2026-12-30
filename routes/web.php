<?php

use App\Http\Controllers\FakeUpstreamController;
use App\Http\Controllers\ProfilesController;
use Illuminate\Support\Facades\Route;

Route::get('/', ProfilesController::class);

if (config('fansapi.fake_upstream_enabled') ?? app()->environment('local', 'testing')) {
    Route::get('/fake-upstream/api2/v2/users/{username}', FakeUpstreamController::class);
}
