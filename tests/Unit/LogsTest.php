<?php

declare(strict_types=1);

namespace Vinktar\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Vinktar\Client;
use Vinktar\Internal\LogRecord;
use Vinktar\Tests\Support\RecordingTransport;
use Vinktar\Tests\Support\StallingTransport;
use Vinktar\Transport\Transport;
use Vinktar\Version;

/**
 * log(): the OTLP record it makes, its own queue and holds, and that nothing it meets reaches events
 * or errors.
 */
final class LogsTest extends TestCase
{
    /** @var list<string> */
    private array $lines = [];

    protected function setUp(): void
    {
        putenv('VINKTAR_KEY');
        putenv('VINKTAR_OTLP_KEY');
        putenv('OTEL_SERVICE_NAME');
        $this->lines = [];
    }

    /**
     * @param array<string, mixed> $options
     */
    private function client(Transport $transport, array $options = []): Client
    {
        return new Client([
            'writeKey' => 'vnk_pk_events',
            'otlpKey' => 'vnk_sk_logs',
            'transport' => $transport,
            'autoFlush' => false,
            'logger' => function (string $level, string $message): void {
                $this->lines[] = "{$level}: {$message}";
            },
            ...$options,
        ]);
    }

    public function testTheRequestIsAnOtlpExportWithTheSecretKey(): void
    {
        $transport = new RecordingTransport();
        $client = $this->client($transport, ['service' => 'shop', 'release' => '1.4.0', 'environment' => 'staging', 'serverName' => 'web-1']);
        $client->log('notice', 'order {order_id} placed', ['order_id' => 42]);
        $client->log('debug', 'queued', [], ['channel' => 'mail']);
        $client->track('order_created');
        self::assertTrue($client->flush());

        self::assertSame(['/v1/batch', '/v1/logs'], array_column($transport->requests, 'path'));
        self::assertSame('vnk_pk_events', $transport->requests[0]['headers']['x-vinktar-key'] ?? null);
        $request = $transport->requests[1];
        self::assertSame('vnk_sk_logs', $request['headers']['x-vinktar-key'] ?? null);
        self::assertSame('application/json', $request['headers']['content-type'] ?? null);
        self::assertSame(['resourceLogs'], array_keys($request['body']));

        $resource = self::at($request['body'], 'resourceLogs', 0, 'resource');
        self::assertSame([
            'service.name' => ['stringValue' => 'shop'],
            'service.version' => ['stringValue' => '1.4.0'],
            'deployment.environment.name' => ['stringValue' => 'staging'],
            'host.name' => ['stringValue' => 'web-1'],
            'process.runtime.version' => ['stringValue' => \PHP_VERSION],
            'telemetry.sdk.name' => ['stringValue' => 'vinktar'],
            'telemetry.sdk.language' => ['stringValue' => 'php'],
            'telemetry.sdk.version' => ['stringValue' => Version::VERSION],
        ], self::attributes($resource));

        self::assertSame(Version::LIB, self::at($request['body'], 'resourceLogs', 0, 'scopeLogs', 0, 'scope', 'name'));
        self::assertSame('mail', self::at($request['body'], 'resourceLogs', 0, 'scopeLogs', 1, 'scope', 'name'));
        $record = self::at($request['body'], 'resourceLogs', 0, 'scopeLogs', 0, 'logRecords', 0);
        self::assertIsArray($record);
        self::assertSame(10, $record['severityNumber']);
        self::assertSame('NOTICE', $record['severityText']);
        self::assertSame(['stringValue' => 'order 42 placed'], $record['body']);
        self::assertSame(['order_id' => ['intValue' => '42']], self::attributes($record));
        self::assertIsString($record['timeUnixNano']);
        self::assertMatchesRegularExpression('/^\d{19}$/', $record['timeUnixNano']);
        self::assertSame($record['timeUnixNano'], $record['observedTimeUnixNano']);
        self::assertEqualsWithDelta(microtime(true), (float) $record['timeUnixNano'] / 1e9, 5);
    }

    public function testEveryLevelHasItsSeverity(): void
    {
        $transport = new RecordingTransport();
        $client = $this->client($transport);
        foreach ([...array_keys(LogRecord::SEVERITY), 'WARNING', 'verbose'] as $level) {
            $client->log($level, 'line');
        }
        $client->flush();

        self::assertSame([5, 9, 10, 13, 17, 18, 19, 21, 13, 9], array_column(self::records($transport), 'severityNumber'));
        self::assertSame(['DEBUG', 'INFO', 'NOTICE', 'WARNING', 'ERROR', 'CRITICAL', 'ALERT', 'EMERGENCY', 'WARNING', 'INFO'], array_column(self::records($transport), 'severityText'));
        self::assertSame(['warning: [vinktar] log(): "verbose" is not a PSR-3 level; sent as info'], $this->lines);
    }

    public function testAttributesAreTypedAndBounded(): void
    {
        $long = str_repeat('é', 4000);
        $record = $this->sent('warning', 'values', [
            'text' => 'a', 'int' => 7, 'float' => 1.0, 'bool' => false, 'none' => null,
            'list' => [1, 'two', null], 'map' => ['a' => 1.5], 'password' => 'hunter2',
            'long' => $long, 'wide' => array_fill(0, 500, 'some text'), 'bad' => str_repeat("\xFF", 5000),
        ]);
        $attributes = self::attributes($record);

        self::assertSame(['stringValue' => 'a'], $attributes['text']);
        self::assertSame(['intValue' => '7'], $attributes['int']);
        self::assertSame(['doubleValue' => 1.0], $attributes['float']);
        self::assertSame(['boolValue' => false], $attributes['bool']);
        self::assertArrayNotHasKey('none', $attributes);
        self::assertSame(['arrayValue' => ['values' => [['intValue' => '1'], ['stringValue' => 'two'], []]]], $attributes['list']);
        self::assertSame(['kvlistValue' => ['values' => [['key' => 'a', 'value' => ['doubleValue' => 1.5]]]]], $attributes['map']);
        self::assertSame(['stringValue' => '[redacted]'], $attributes['password']);
        self::assertSame(['stringValue' => str_repeat('é', 1024)], $attributes['long']);
        self::assertIsArray($attributes['wide']);
        self::assertIsString($attributes['wide']['stringValue'] ?? null);
        self::assertSame(2048, \strlen($attributes['wide']['stringValue']));
        self::assertSame(['stringValue' => str_repeat("\u{FFFD}", 682)], $attributes['bad']);

        $many = $this->sent('info', 'many', array_fill_keys(array_map(static fn (int $i): string => "k{$i}", range(1, 200)), 1));
        self::assertIsArray($many['attributes']);
        self::assertCount(128, $many['attributes']);
        self::assertSame(72, $many['droppedAttributesCount']);
    }

    public function testTheBodyIsInterpolatedMaskedAndCut(): void
    {
        self::assertSame('a 1 true {list} {missing} [redacted]', self::body($this->sent('info', '{s} {i} {b} {list} {missing} {api_key}', ['s' => 'a', 'i' => 1, 'b' => true, 'list' => [1], 'api_key' => 'sk_live_abcdefgh1234'])));
        self::assertSame('charging [Filtered]', self::body($this->sent('info', 'charging 4242 4242 4242 4242')));
        self::assertSame(str_repeat('é', 16_384), self::body($this->sent('info', str_repeat('é', 40_000))));
        self::assertSame("broken \u{FFFD} text", self::body($this->sent('info', "broken \xFF text")));
    }

    public function testAnExceptionBecomesAttributesAndNeverAnErrorReport(): void
    {
        $transport = new RecordingTransport();
        $client = $this->client($transport);
        $fail = static function (string $secret): never {
            throw new \DomainException('declined', 0, new \RuntimeException('gateway timed out'));
        };
        try {
            $fail('argument-value');
        } catch (\DomainException $e) {
            $client->log('error', 'failed: {exception}', ['exception' => $e, 'order_id' => 'o-1']);
        }
        self::assertTrue($client->flush());

        self::assertSame(['/v1/logs'], array_column($transport->requests, 'path'));
        $record = self::records($transport)[0];
        $attributes = self::attributes($record);
        self::assertSame('failed: declined', self::body($record));
        self::assertSame(['exception.type', 'exception.message', 'exception.stacktrace', 'order_id'], array_keys($attributes));
        self::assertSame(['stringValue' => 'DomainException'], $attributes['exception.type']);
        self::assertSame(['stringValue' => 'declined'], $attributes['exception.message']);
        $stack = \is_array($attributes['exception.stacktrace']) ? $attributes['exception.stacktrace']['stringValue'] : '';
        self::assertIsString($stack);
        self::assertStringStartsWith('DomainException: declined in '.__FILE__.':', $stack);
        self::assertStringContainsString("\n#0 ".__FILE__.'(', $stack);
        self::assertStringContainsString("\nCaused by: RuntimeException: gateway timed out in ", $stack);
        self::assertStringNotContainsString('argument-value', $stack);

        try {
            self::deep(1000);
        } catch (\RuntimeException $e) {
            $stack = self::attributes($this->sent('error', 'deep', ['exception' => $e]))['exception.stacktrace'];
        }
        self::assertIsArray($stack);
        self::assertIsString($stack['stringValue'] ?? null);
        self::assertSame(16_384, \strlen($stack['stringValue']));
    }

    public function testIdentityComesFromTheScopeTheLineWasLoggedIn(): void
    {
        $transport = new RecordingTransport();
        $client = $this->client($transport);
        foreach (['alice', 'bob'] as $user) {
            $client->withScope(static function () use ($client, $user): void {
                $client->scopeFromHeaders(['X-Vinktar-Device-Id' => "dev-{$user}", 'X-Vinktar-Session-Id' => "ses-{$user}"]);
                $client->setUser(['id' => $user]);
                $client->log('info', 'inside', ['vinktar.user_id' => 'someone-else']);
            });
        }
        $client->log('info', 'outside');
        $client->flush();

        $sent = array_map(self::attributes(...), self::records($transport));
        $expected = static fn (string $user): array => ['vinktar.user_id' => ['stringValue' => $user], 'vinktar.device_id' => ['stringValue' => "dev-{$user}"], 'vinktar.session_id' => ['stringValue' => "ses-{$user}"]];
        self::assertSame([$expected('alice'), $expected('bob'), []], $sent);
    }

    public function testWithoutAnOtlpKeyItDoesNothingAndSaysSoOnceToDebug(): void
    {
        $transport = new RecordingTransport();
        $client = $this->client($transport, ['otlpKey' => '', 'debug' => true]);
        $client->log('error', 'nowhere to go');
        $client->log('error', 'nowhere to go');
        self::assertTrue($client->flush());

        self::assertSame([], $transport->requests);
        self::assertSame(['debug: [vinktar] log(): no OTLP key, so no logs are sent; pass ["otlpKey" => ...] or set VINKTAR_OTLP_KEY'], $this->lines);
    }

    public function testTheKeyAndTheServiceNameComeFromTheEnvironmentToo(): void
    {
        putenv('VINKTAR_OTLP_KEY=vnk_sk_env');
        putenv('OTEL_SERVICE_NAME=billing');
        $transport = new RecordingTransport();
        $client = $this->client($transport, ['otlpKey' => null]);
        $client->log('info', 'line');
        self::assertTrue($client->flush());

        self::assertSame('vnk_sk_env', $transport->requests[0]['headers']['x-vinktar-key'] ?? null);
        self::assertSame(['stringValue' => 'billing'], self::attributes(self::at($transport->requests[0]['body'], 'resourceLogs', 0, 'resource'))['service.name']);
        putenv('VINKTAR_OTLP_KEY');
        putenv('OTEL_SERVICE_NAME');
    }

    public function testRequestsHoldAtMost512RecordsAndAMegabyte(): void
    {
        $transport = new RecordingTransport();
        $client = $this->client($transport);
        for ($i = 0; $i < 1100; ++$i) {
            $client->log('info', "line {$i}");
        }
        // Two requests' worth went on the way; the rest is this flush's.
        self::assertCount(2, $transport->requests);
        self::assertTrue($client->flush());
        self::assertSame([512, 512, 76], self::counts($transport));

        $transport = new RecordingTransport();
        $client = $this->client($transport, ['gzip' => false]);
        for ($i = 0; $i < 100; ++$i) {
            $client->log('info', str_repeat('x', 32_768));
        }
        self::assertTrue($client->flush());
        self::assertSame(100, array_sum(self::counts($transport)));
        foreach ($transport->requests as $request) {
            self::assertLessThanOrEqual(1024 * 1024, \strlen(json_encode($request['body'], \JSON_THROW_ON_ERROR)));
        }
    }

    public function testAFullQueueDropsTheOldestAndCountsThem(): void
    {
        $transport = new RecordingTransport();
        $client = $this->client($transport);
        $transport->respond(503);
        for ($i = 0; $i < 2300; ++$i) {
            $client->log('info', "line {$i}");
        }
        self::assertCount(1, $transport->requests, 'one attempt, and no more while logs are held');
        $client->track('still sent');
        self::assertFalse($client->flush());

        $batch = $transport->requests[1];
        self::assertSame('/v1/batch', $batch['path']);
        self::assertSame(['discarded' => [['reason' => 'queue_overflow', 'category' => 'log', 'quantity' => 300]]], $batch['body']['client_report'] ?? null);
        self::assertContains('warning: [vinktar] the log queue is full; the oldest lines are dropped until the server takes some', $this->lines);
    }

    public function testAThrottledLogStreamHoldsLogsOnly(): void
    {
        foreach ([429, 503] as $status) {
            $transport = new RecordingTransport();
            $client = $this->client($transport);
            $transport->respond($status, ['code' => 8, 'message' => 'slow down'], ['retry-after' => '1e30']);
            $client->log('info', 'held');
            self::assertFalse($client->flush());

            $client->log('info', 'held too');
            $client->track('order_created');
            $client->captureMessage('still reported');
            self::assertFalse($client->flush());
            self::assertSame(['/v1/logs', '/v1/errors', '/v1/batch'], array_column($transport->requests, 'path'));
        }
    }

    public function testTheHoldIsAMinuteAtMostWhateverTheServerAsks(): void
    {
        $now = 0.0;
        $transport = new RecordingTransport();
        $dispatcher = new \Vinktar\Internal\Dispatcher($transport, new \Vinktar\Internal\Logger(static function (): void {}), 'https://in.example', 'vnk_pk_x', 10, 10, 1000, 1000, false, 500, static function () use (&$now): float {
            return $now;
        }, otlpKey: 'vnk_sk_x');
        foreach ([429, 503] as $status) {
            $transport->respond($status, ['message' => 'monthly_cap_exceeded'], ['retry-after' => '86400']);
            $dispatcher->logs->push('log', ['body' => ['stringValue' => 'line']]);
            self::assertFalse($dispatcher->flush());
            $now += 59_000;
            self::assertTrue($dispatcher->backoff->isHeld(['log']));
            self::assertFalse($dispatcher->backoff->isHeld(['event', 'identify', 'error']));
            $now += 1_001;
            self::assertFalse($dispatcher->backoff->isHeld(['log']));
            self::assertTrue($dispatcher->flush());
        }
    }

    public function testARefusedKeyStopsLogsOnlyAndIsSaidOnce(): void
    {
        foreach ([401, 403] as $status) {
            $this->lines = [];
            $transport = new RecordingTransport();
            $client = $this->client($transport);
            $transport->respond($status, ['message' => 'invalid key']);
            $client->log('info', 'refused');
            self::assertFalse($client->flush());
            $client->log('info', 'ignored');
            $client->track('order_created');
            $client->captureMessage('still reported');
            self::assertTrue($client->flush());

            // The refused line is counted: a report of its own, as there was nothing else for it to ride on.
            self::assertSame(['/v1/logs', '/v1/batch', '/v1/errors', '/v1/batch'], array_column($transport->requests, 'path'));
            self::assertSame(['error: [vinktar] the OTLP key was refused (invalid key); no more logs will be sent'], $this->lines);
            self::assertTrue($client->close());
        }
    }

    public function testPartialSuccessIsCountedAndNotSentAgain(): void
    {
        $transport = new RecordingTransport();
        $client = $this->client($transport);
        $transport->respond(200, ['partialSuccess' => ['rejectedLogRecords' => '1', 'errorMessage' => 'too old']]);
        $client->log('info', 'one');
        $client->log('info', 'two');
        self::assertFalse($client->flush());
        self::assertSame(['warning: [vinktar] the server rejected 1 of 2 log record(s): too old'], $this->lines);

        self::assertTrue($client->flush());
        self::assertSame(['/v1/logs', '/v1/batch'], array_column($transport->requests, 'path'));
        self::assertSame(['discarded' => [['reason' => 'invalid', 'category' => 'log', 'quantity' => 1]]], $transport->requests[1]['body']['client_report'] ?? null);
    }

    public function testABodyItDoesNotKnowIsAnAcceptance(): void
    {
        foreach (['hello', ['partialSuccess' => 'yes'], ['partialSuccess' => ['rejectedLogRecords' => []]], ['errors' => [['index' => 0]]], null] as $body) {
            $transport = new RecordingTransport();
            $client = $this->client($transport);
            $transport->respond(200, $body);
            $client->log('info', 'line');
            self::assertTrue($client->flush());
        }
        self::assertSame([], $this->lines);
    }

    public function testLogsNeverAddASecondWaitToAHostThatDoesNotAnswer(): void
    {
        $transport = new StallingTransport();
        $client = $this->client($transport, ['requestTimeoutMs' => 500, 'shutdownTimeout' => 300]);
        $client->captureMessage('an error');
        $client->log('error', 'a line');

        $started = microtime(true);
        self::assertFalse($client->flush());
        self::assertFalse($client->flush());
        self::assertFalse($client->close());
        self::assertLessThan(0.8, microtime(true) - $started);
        self::assertSame(1, $transport->attempts);
    }

    public function testAFlushAndWhatFollowsItShareOneBudgetWhenTheHostDoesNotAnswer(): void
    {
        $transport = new StallingTransport();
        $client = $this->client($transport, ['requestTimeoutMs' => 5000, 'shutdownTimeout' => 300]);
        $client->captureMessage('an error');
        $client->track('an_event');
        $client->log('info', 'a line');

        $started = microtime(true);
        self::assertFalse($client->flush());
        self::assertFalse($client->flush());
        self::assertFalse($client->close());
        self::assertLessThan(0.5, microtime(true) - $started);
        self::assertSame(1, $transport->attempts);
    }

    public function testADeadlineSpentWaitingHoldsTheRestAndLosesNothing(): void
    {
        $now = 0.0;
        $stalling = new StallingTransport();
        $answering = new RecordingTransport();
        $transport = new class($stalling, $answering) implements Transport {
            public bool $down = true;

            public function __construct(private readonly Transport $stalling, private readonly Transport $answering)
            {
            }

            public function send(string $url, array $headers, string $body, int $timeoutMs): \Vinktar\Transport\Response
            {
                return ($this->down ? $this->stalling : $this->answering)->send($url, $headers, $body, $timeoutMs);
            }
        };
        $dispatcher = new \Vinktar\Internal\Dispatcher($transport, new \Vinktar\Internal\Logger(static function (): void {}), 'https://in.example', 'vnk_pk_x', 10, 10, 10_000, 10_000, false, 5000, static function () use (&$now): float {
            return $now;
        }, otlpKey: 'vnk_sk_x');
        $dispatcher->events->push('event', ['event' => 'kept']);
        $dispatcher->logs->push('log', ['body' => ['stringValue' => 'kept']]);
        // The third failure drops the error, and holds the rest like the two before it.
        for ($round = 1; $round <= 3; ++$round) {
            if ($round === 1) {
                $dispatcher->errors->push('error', ['message' => 'dropped']);
            }
            self::assertFalse($dispatcher->flush(microtime(true) + 0.2));
            self::assertFalse($dispatcher->flush(microtime(true) + 0.2));
            self::assertSame($round, $stalling->attempts);
            $now += 60_000;
        }
        $transport->down = false;
        self::assertTrue($dispatcher->flush(microtime(true) + 0.2));
        self::assertSame(['/v1/batch', '/v1/logs'], array_column($answering->requests, 'path'));
    }

    public function testWhatTheSdkItselfCausesToBeLoggedIsNeverSent(): void
    {
        $inner = new RecordingTransport();
        /** @var \ArrayObject<int, Client> $clients */
        $clients = new \ArrayObject();
        $log = static function (string $message) use ($clients): void {
            foreach ($clients as $client) {
                $client->log('error', $message);
            }
        };
        $transport = new class($inner, $log) implements Transport {
            /** @param \Closure(string): void $log */
            public function __construct(private readonly RecordingTransport $inner, private readonly \Closure $log)
            {
            }

            public function send(string $url, array $headers, string $body, int $timeoutMs): \Vinktar\Transport\Response
            {
                ($this->log)('the HTTP client logs every request');

                return $this->inner->send($url, $headers, $body, $timeoutMs);
            }
        };
        $value = new class($log) implements \JsonSerializable {
            /** @param \Closure(string): void $log */
            public function __construct(private readonly \Closure $log)
            {
            }

            public function jsonSerialize(): mixed
            {
                ($this->log)('a value that logs when it is read');

                return 'value';
            }
        };
        $client = $this->client($transport, ['debug' => true, 'logger' => static fn (string $level, string $message) => $log($message)]);
        $clients->append($client);
        $inner->respond(429, ['message' => 'slow down'], ['retry-after' => '1']);
        $client->log('info', 'the only line', ['v' => $value]);
        $client->track('');
        $client->flush();
        $client->flush();

        self::assertSame(['the only line'], array_map(self::body(...), self::records($inner)));
    }

    private static function deep(int $n): never
    {
        $n > 0 ? self::deep($n - 1) : throw new \RuntimeException('deep');
    }

    /**
     * The one record a call sends.
     *
     * @param array<string, mixed> $attributes
     *
     * @return array<array-key, mixed>
     */
    private function sent(string $level, string $message, array $attributes = []): array
    {
        $transport = new RecordingTransport();
        $client = $this->client($transport);
        $client->log($level, $message, $attributes);
        self::assertTrue($client->flush());
        $records = self::records($transport);
        self::assertCount(1, $records);

        return $records[0];
    }

    /**
     * @return list<array<array-key, mixed>>
     */
    private static function records(RecordingTransport $transport): array
    {
        $out = [];
        foreach ($transport->records('/v1/logs', 'resourceLogs') as $resource) {
            foreach (\is_array($resource['scopeLogs'] ?? null) ? $resource['scopeLogs'] : [] as $scope) {
                foreach (\is_array($scope) && \is_array($scope['logRecords'] ?? null) ? $scope['logRecords'] : [] as $record) {
                    self::assertIsArray($record);
                    $out[] = $record;
                }
            }
        }

        return $out;
    }

    /**
     * @return list<int> records in each log request
     */
    private static function counts(RecordingTransport $transport): array
    {
        return array_map(static function (array $request): int {
            $records = self::at($request['body'], 'resourceLogs', 0, 'scopeLogs', 0, 'logRecords');

            return \is_array($records) ? \count($records) : 0;
        }, $transport->requests);
    }

    private static function body(mixed $record): mixed
    {
        return self::at($record, 'body', 'stringValue');
    }

    private static function at(mixed $value, string|int ...$path): mixed
    {
        foreach ($path as $key) {
            self::assertIsArray($value);
            self::assertArrayHasKey($key, $value);
            $value = $value[$key];
        }

        return $value;
    }

    /**
     * @return array<string, mixed>
     */
    private static function attributes(mixed $owner): array
    {
        $list = self::at($owner, 'attributes');
        self::assertIsArray($list);
        $out = [];
        foreach ($list as $pair) {
            $key = self::at($pair, 'key');
            self::assertIsString($key);
            self::assertArrayNotHasKey($key, $out);
            $out[$key] = self::at($pair, 'value');
        }

        return $out;
    }
}
