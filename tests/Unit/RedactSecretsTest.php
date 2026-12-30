<?php

namespace Tests\Unit;

use App\Logging\RedactSecrets;
use DateTimeImmutable;
use Monolog\Level;
use Monolog\LogRecord;
use Tests\TestCase;

class RedactSecretsTest extends TestCase
{
    public function test_token_never_survives_in_message_context_or_nested_values(): void
    {
        $token = config('fansapi.upstream.token');
        $this->assertNotSame('', $token);

        $record = new LogRecord(new DateTimeImmutable, 'app', Level::Info,
            "GET http://x/?t=$token failed",
            ['Authorization' => "Bearer $token", 'nested' => ['api_key' => 'abc', 'note' => "url had $token"], 'ok' => 'fine']);

        $out = json_encode(((new RedactSecrets)($record))->toArray());

        $this->assertStringNotContainsString($token, $out);
        $this->assertStringNotContainsString('abc', $out);
        $this->assertStringContainsString('fine', $out);
    }

    public function test_throwable_in_context_is_scrubbed_and_never_leaks_secrets(): void
    {
        $token = config('fansapi.upstream.token');
        $exception = new \RuntimeException("Upstream failed with Authorization: Bearer $token");

        $record = new LogRecord(new DateTimeImmutable, 'app', Level::Error, 'request error', [
            'exception' => $exception,
            'x-bc' => 'secret-browser-cookie-id',
        ]);

        $out = json_encode(((new RedactSecrets)($record))->toArray());

        $this->assertStringNotContainsString($token, $out);
        $this->assertStringNotContainsString('secret-browser-cookie-id', $out);
        $this->assertStringContainsString('[redacted]', $out);
    }
}
