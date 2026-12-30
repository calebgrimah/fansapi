<?php

namespace App\Logging;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
use Throwable;

/**
 * Keeps credentials out of logs: masks values under sensitive keys, scrubs Throwable
 * instances in context, and strips any occurrence of configured secrets inside strings.
 */
class RedactSecrets implements ProcessorInterface
{
    private const SENSITIVE_KEY = '/token|authorization|secret|password|cookie|api[_-]?key|x[-_]bc|\bsign\b/i';

    public function __invoke(LogRecord $record): LogRecord
    {
        return $record->with(
            message: $this->scrub($record->message),
            context: $this->walk($record->context),
            extra: $this->walk($record->extra),
        );
    }

    private function walk(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && preg_match(self::SENSITIVE_KEY, $key)) {
                $data[$key] = '[redacted]';
            } elseif ($value instanceof Throwable) {
                $data[$key] = [
                    'class' => $value::class,
                    'message' => $this->scrub($value->getMessage()),
                    'code' => $value->getCode(),
                    'file' => $value->getFile(),
                    'line' => $value->getLine(),
                ];
            } elseif (is_array($value)) {
                $data[$key] = $this->walk($value);
            } elseif (is_string($value)) {
                $data[$key] = $this->scrub($value);
            }
        }

        return $data;
    }

    private function scrub(string $text): string
    {
        $secrets = array_filter([
            (string) config('fansapi.upstream.token'),
            (string) config('fansapi.upstream.headers.Cookie', ''),
            (string) config('fansapi.upstream.headers.app-token', ''),
            (string) config('fansapi.upstream.headers.x-bc', ''),
        ], fn (string $s) => $s !== '');

        foreach ($secrets as $secret) {
            $text = str_replace($secret, '[redacted]', $text);
        }

        return preg_replace('/(Bearer\s+)[A-Za-z0-9._\-]+/i', '$1[redacted]', $text) ?? $text;
    }
}
