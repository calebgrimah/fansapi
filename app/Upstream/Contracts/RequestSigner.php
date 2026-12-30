<?php

namespace App\Upstream\Contracts;

use App\Models\Profile;

/**
 * Produces authentication / signing headers for an outbound upstream request.
 * Implementations can inject static Bearer/session headers or compute dynamic
 * request headers from an external/Redis-backed signing rule set.
 */
interface RequestSigner
{
    /** @return array<string, string> */
    public function headers(string $method, string $path, Profile $profile): array;
}
