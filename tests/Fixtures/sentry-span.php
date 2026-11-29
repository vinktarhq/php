<?php

declare(strict_types=1);

/*
 * An application that traces with Sentry's SDK and has no OpenTelemetry, run in its own process by
 * TracingTest. The classes are stand-ins with the methods the SDK reads.
 */

namespace Sentry {
    final class SentrySdk
    {
        public static function getCurrentHub(): Hub
        {
            return new Hub();
        }
    }

    final class Hub
    {
        public function getSpan(): Span
        {
            return new Span();
        }
    }

    final class Span
    {
        public function getTraceId(): Id
        {
            return new Id('0AF7651916CD43DD8448EB211C80319C');
        }

        public function getSpanId(): Id
        {
            return new Id('b7ad6b7169203331');
        }

        public function getSampled(): bool
        {
            return true;
        }
    }

    final class Id implements \Stringable
    {
        public function __construct(private readonly string $value)
        {
        }

        public function __toString(): string
        {
            return $this->value;
        }
    }
}

namespace {
    spl_autoload_register(static function (string $class): void {
        if (str_starts_with($class, 'Vinktar\\')) {
            $path = str_starts_with($class, 'Vinktar\\Tests\\') ? __DIR__.'/../'.substr($class, 14) : __DIR__.'/../../src/'.substr($class, 8);
            require strtr($path, '\\', '/').'.php';
        }
    });

    $transport = new Vinktar\Tests\Support\RecordingTransport();
    $client = new Vinktar\Client(['writeKey' => 'vnk_pk_events', 'otlpKey' => 'vnk_sk_logs', 'transport' => $transport, 'autoFlush' => false]);
    $client->log('info', 'inside');
    $client->captureException(new RuntimeException('inside'));
    $client->flush();

    /** @var array{errors: array{array<string, mixed>}} $errors */
    $errors = $transport->requests[0]['body'];
    /** @var array{resourceLogs: array{array{scopeLogs: array{array{logRecords: array{array<string, mixed>}}}}}} $logs */
    $logs = $transport->requests[1]['body'];
    $record = $logs['resourceLogs'][0]['scopeLogs'][0]['logRecords'][0];
    echo json_encode([
        'log' => [$record['traceId'] ?? null, $record['spanId'] ?? null, $record['flags'] ?? null],
        'error' => [$errors['errors'][0]['trace_id'] ?? null, $errors['errors'][0]['span_id'] ?? null],
    ]);
}
