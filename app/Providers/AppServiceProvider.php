<?php

namespace App\Providers;

use App\Upstream\Contracts\RequestSigner;
use App\Upstream\Contracts\UpstreamDriver;
use App\Upstream\HeaderRequestSigner;
use App\Upstream\ProfileClient;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(RequestSigner::class, HeaderRequestSigner::class);
        $this->app->bind(UpstreamDriver::class, ProfileClient::class);
    }

    public function boot(): void
    {
        //
    }
}
