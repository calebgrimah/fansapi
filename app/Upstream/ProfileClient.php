<?php

namespace App\Upstream;

use App\Models\Profile;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * One GET per call. Never throws on HTTP status; transport failures and oversized
 * bodies become a typed response so a misbehaving upstream cannot OOM a worker.
 */
class ProfileClient
{
    public function fetch(Profile $profile): UpstreamResponse
    {
        $cfg = config('fansapi.upstream');
        $maxBytes = (int) ($cfg['max_response_bytes'] ?? 1_048_576);
        $headers = array_merge($cfg['headers'] ?? [], [
            'X-Account-Id' => (string) $profile->account_id,
        ]);

        try {
            $request = Http::withHeaders($headers)
                ->acceptJson()
                ->connectTimeout($cfg['connect_timeout'])
                ->timeout($cfg['timeout'])
                ->withOptions(['stream' => true]);

            if (($cfg['token'] ?? '') !== '') {
                $request = $request->withToken($cfg['token']); // header only, never URL/logs
            }

            $response = $request->get(rtrim($cfg['base_url'], '/').'/api2/v2/users/'.rawurlencode($profile->username));
        } catch (ConnectionException $e) {
            return new UpstreamResponse(null, '', $e->getMessage());
        }

        $body = $this->readBoundedBody($response, $maxBytes);
        if ($body === null) {
            return new UpstreamResponse(null, '', "response body exceeded {$maxBytes} bytes limit");
        }

        $retryAfter = $this->parseRetryAfter($response->header('Retry-After'), (int) ($cfg['retry_after_max_seconds'] ?? 300));

        return new UpstreamResponse($response->status(), $body, null, $retryAfter);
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
