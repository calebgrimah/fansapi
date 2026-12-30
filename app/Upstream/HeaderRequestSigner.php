<?php

namespace App\Upstream;

use App\Models\Profile;
use App\Upstream\Contracts\RequestSigner;

/**
 * Default signer: injects configured upstream headers (token, session/gateway headers,
 * User-Agent, and X-Account-Id) strictly via HTTP headers, never URL query strings.
 */
class HeaderRequestSigner implements RequestSigner
{
    public function headers(string $method, string $path, Profile $profile): array
    {
        $cfg = config('fansapi.upstream');
        $headers = array_merge($cfg['headers'] ?? [], [
            'X-Account-Id' => (string) $profile->account_id,
        ]);

        if (($cfg['token'] ?? '') !== '') {
            $headers['Authorization'] = 'Bearer '.$cfg['token'];
        }

        return $headers;
    }
}
