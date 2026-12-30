<?php

namespace App\Upstream\Contracts;

use App\Models\Profile;
use App\Upstream\UpstreamResponse;

/**
 * Abstraction over how a profile document is retrieved from upstream.
 * Allows swapping between the local incident fake and a live HTTP gateway/upstream
 * without touching validation, persistence, or queue-isolation code.
 */
interface UpstreamDriver
{
    public function fetch(Profile $profile): UpstreamResponse;
}
