<?php

namespace App\Upstream;

use App\Models\Profile;
use App\Upstream\Contracts\RequestSigner;
use App\Upstream\Contracts\UpstreamDriver;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Memory-bounded HTTP upstream driver. Works identically against the local fake
 * (UPSTREAM_DRIVER=fake) and a real HTTP gateway/upstream (UPSTREAM_DRIVER=live):
 *  - delegates auth/signing headers to RequestSigner (headers only, never URL/logs)
 *  - requests compressed responses (Accept-Encoding: gzip, deflate)
 *  - streams reads up to max_response_bytes (1 MiB) so oversized HTML never OOMs workers
 *  - supports optional HTTP/SOCKS egress proxy (UPSTREAM_PROXY)
 *  - parses Retry-After headers and detects HTML/anti-bot challenge responses
 */
class ProfileClient implements UpstreamDriver
{
    public function __construct(
        private ?RequestSigner $signer = null,
    ) {}

    public function fetch(Profile $profile): UpstreamResponse
    {
        $cfg = config('fansapi.upstream');
        $maxBytes = (int) ($cfg['max_response_bytes'] ?? 1_048_576);
        $pathTemplate = (string) ($cfg['path_template'] ?? '/api2/v2/users/{username}');
        $path = str_replace('{username}', rawurlencode($profile->username), $pathTemplate);
        $url = rtrim((string) $cfg['base_url'], '/').'/'.ltrim($path, '/');

        $signer = $this->signer ?? app(RequestSigner::class);
        $headers = array_merge(
            ['Accept-Encoding' => 'gzip, deflate'],
            $signer->headers('GET', $path, $profile),
        );

        $options = ['stream' => true];
        if (is_string($cfg['proxy'] ?? null) && $cfg['proxy'] !== '') {
            $options['proxy'] = $cfg['proxy'];
        }

        try {
            $response = Http::withHeaders($headers)
                ->acceptJson()
                ->connectTimeout($cfg['connect_timeout'])
                ->timeout($cfg['timeout'])
                ->withOptions($options)
                ->get($url);
        } catch (ConnectionException $e) {
            return new UpstreamResponse(null, '', $e->getMessage());
        }

        $body = $this->readBoundedBody($response, $maxBytes);
        if ($body === null) {
            return new UpstreamResponse(null, '', "response body exceeded {$maxBytes} bytes limit");
        }

        $retryAfter = $this->parseRetryAfter(
            $response->header('Retry-After'),
            (int) ($cfg['retry_after_max_seconds'] ?? 300),
        );
        $isChallenge = $this->isChallengeResponse($response, $body);

        return new UpstreamResponse($response->status(), $body, null, $retryAfter, $isChallenge);
    }

    /** Stream-read up to $maxBytes so a huge upstream payload never loads into worker RAM. */
    private function readBoundedBody(Response $response, int $maxBytes): ?string
    {
        $stream = $response->toPsrResponse()->getBody();
        $contentLength = $response->header('Content-Length');
        if ($contentLength !== '' && ctype_digit($contentLength) && (int) $contentLength > $maxBytes) {
            if (! $stream->isSeekable()) {
                $stream->close();
            }

            return null;
        }

        if ($stream->isSeekable()) {
            $stream->rewind();
        }

        $buffer = '';
        $remaining = $maxBytes + 1;
        while (! $stream->eof() && $remaining > 0) {
            $chunk = $stream->read(min(8192, $remaining));
            if ($chunk === '') {
                break;
            }
            $buffer .= $chunk;
            $remaining -= strlen($chunk);
        }

        // Only close non-seekable network streams; in-memory/fake streams may be reused across calls.
        if (! $stream->isSeekable()) {
            $stream->close();
        }

        return strlen($buffer) > $maxBytes ? null : $buffer;
    }

    /** Detect HTML/CDN challenge pages (e.g. Cloudflare 403/503) so they are not treated as permanent 403s. */
    private function isChallengeResponse(Response $response, string $body): bool
    {
        if (strtolower($response->header('cf-mitigated')) === 'challenge') {
            return true;
        }

        $status = $response->status();
        if (! in_array($status, [403, 503], true)) {
            return false;
        }

        $contentType = strtolower($response->header('Content-Type'));
        $isHtml = str_contains($contentType, 'text/html')
            || str_contains(strtolower(substr(ltrim($body), 0, 200)), '<!doctype html')
            || str_contains(strtolower(substr(ltrim($body), 0, 200)), '<html');

        return $isHtml && (
            str_contains(strtolower($response->header('Server')), 'cloudflare')
            || str_contains($body, 'cf-browser-verification')
            || str_contains($body, 'Just a moment')
            || str_contains($body, 'Attention Required')
        );
    }

    private function parseRetryAfter(string $header, int $maxSeconds): ?int
    {
        $header = trim($header);
        if ($header === '') {
            return null;
        }

        if (ctype_digit($header)) {
            $seconds = (int) $header;

            return $seconds > 0 ? min($seconds, $maxSeconds) : null;
        }

        $ts = strtotime($header);
        if ($ts === false) {
            return null;
        }

        $delta = $ts - time();

        return $delta > 0 ? min($delta, $maxSeconds) : null;
    }
}
