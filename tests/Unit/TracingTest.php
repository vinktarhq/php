<?php

declare(strict_types=1);

namespace Vinktar\Tests\Unit;

use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\SDK\Logs\Exporter\InMemoryExporter as LogExporter;
use OpenTelemetry\SDK\Logs\LoggerProvider;
use OpenTelemetry\SDK\Logs\Processor\SimpleLogRecordProcessor;
use OpenTelemetry\SDK\Logs\ReadableLogRecord;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\TestCase;
use Vinktar\Client;
use Vinktar\OpenTelemetry\IdentityLogRecordProcessor;
use Vinktar\OpenTelemetry\IdentitySpanProcessor;
use Vinktar\Tests\Support\RecordingTransport;

/**
 * Logs and errors carry the ids of the active span, and spans and OpenTelemetry logs carry the
 * scope's identity.
 */
final class TracingTest extends TestCase
{
    private RecordingTransport $transport;

    private function client(): Client
    {
        $this->transport = new RecordingTransport();

        return new Client(['writeKey' => 'vnk_pk_events', 'otlpKey' => 'vnk_sk_logs', 'transport' => $this->transport, 'autoFlush' => false, 'logger' => static function (): void {}]);
    }

    public function testLogsAndErrorsCarryTheActiveSpan(): void
    {
        $client = $this->client();
        $tracer = (new TracerProvider(new SimpleSpanProcessor(new InMemoryExporter())))->getTracer('test');
        $span = $tracer->spanBuilder('GET /checkout')->startSpan();
        $scope = $span->activate();
        try {
            $client->log('info', 'inside');
            $client->captureException(new \RuntimeException('inside'));
        } finally {
            $scope->detach();
            $span->end();
        }
        $client->log('info', 'outside');
        $client->captureException(new \LogicException('outside'));
        self::assertTrue($client->flush());

        $ids = [$span->getContext()->getTraceId(), $span->getContext()->getSpanId()];
        [$inside, $outside] = $this->logs();
        self::assertSame([...$ids, $span->getContext()->getTraceFlags()], [$inside['traceId'], $inside['spanId'], $inside['flags']]);
        self::assertSame([], array_intersect_key($outside, ['traceId' => 1, 'spanId' => 1, 'flags' => 1]));
        [$inside, $outside] = $this->transport->records('/v1/errors', 'errors');
        self::assertSame($ids, [$inside['trace_id'], $inside['span_id']]);
        self::assertSame([], array_intersect_key($outside, ['trace_id' => 1, 'span_id' => 1]));
    }

    public function testAFiberOpenTelemetryDoesNotKnowRaisesNothingInTheHost(): void
    {
        $client = $this->client();
        $scope = (new TracerProvider(new SimpleSpanProcessor(new InMemoryExporter())))->getTracer('test')->spanBuilder('main')->startSpan()->activate();
        $raised = [];
        set_error_handler(static function (int $type, string $message) use (&$raised): bool {
            $raised[] = $message;

            return true;
        });
        try {
            (new \Fiber(static fn () => $client->log('info', 'in a fiber')))->start();
        } finally {
            restore_error_handler();
            $scope->detach();
        }
        self::assertSame([], $raised);
        self::assertTrue($client->flush());
        self::assertCount(1, $this->logs());
    }

    public function testASentrySpanIsReadWhenThereIsNoOpenTelemetry(): void
    {
        $command = [\PHP_BINARY, '-d', 'display_errors=stderr', __DIR__.'/../Fixtures/sentry-span.php'];
        $process = proc_open($command, [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        self::assertSame(0, proc_close($process));
        self::assertSame([
            'log' => ['0af7651916cd43dd8448eb211c80319c', 'b7ad6b7169203331', 1],
            'error' => ['0af7651916cd43dd8448eb211c80319c', 'b7ad6b7169203331'],
        ], json_decode($output, true));
    }

    public function testSpansCarryWhoTheyWereFor(): void
    {
        $client = $this->client();
        $exporter = new InMemoryExporter();
        $tracer = (new TracerProvider([new IdentitySpanProcessor($client), new SimpleSpanProcessor($exporter)]))->getTracer('test');

        foreach (['alice', null, 'bob'] as $user) {
            $client->withScope(static function () use ($client, $tracer, $user): void {
                $root = $tracer->spanBuilder('request')->startSpan();
                // Authentication runs inside the request, after its root span started.
                if ($user !== null) {
                    $client->scopeFromHeaders(['X-Vinktar-Device-Id' => "dev-{$user}", 'X-Vinktar-Session-Id' => "ses-{$user}"]);
                    $client->setUser(['id' => $user]);
                }
                $tracer->spanBuilder('query')->setParent($root->storeInContext(\OpenTelemetry\Context\Context::getRoot()))->startSpan()->end();
                $root->end();
            });
        }

        $seen = array_map(static function (mixed $span): array {
            self::assertInstanceOf(SpanDataInterface::class, $span);

            return [$span->getName(), $span->getAttributes()->toArray()];
        }, $exporter->getSpans());
        $of = static fn (string $user): array => ['vinktar.user_id' => $user, 'vinktar.device_id' => "dev-{$user}", 'vinktar.session_id' => "ses-{$user}"];
        self::assertSame([['query', $of('alice')], ['request', $of('alice')], ['query', []], ['request', []], ['query', $of('bob')], ['request', $of('bob')]], $seen);
    }

    public function testTheSpanProcessorKeepsNoSpan(): void
    {
        $client = $this->client();
        $tracer = (new TracerProvider(new IdentitySpanProcessor($client)))->getTracer('test');
        $client->setUser(['id' => 'alice']);
        $span = $tracer->spanBuilder('abandoned')->startSpan();
        $reference = \WeakReference::create($span);
        unset($span);
        gc_collect_cycles();
        self::assertNull($reference->get());
        self::assertFalse(Span::getCurrent()->getContext()->isValid());
    }

    public function testOpenTelemetryLogsCarryWhoTheyWereFor(): void
    {
        $client = $this->client();
        $exporter = new LogExporter();
        $logger = LoggerProvider::builder()
            ->addLogRecordProcessor(new IdentityLogRecordProcessor($client))
            ->addLogRecordProcessor(new SimpleLogRecordProcessor($exporter))
            ->build()->getLogger('test');
        $client->withScope(static function () use ($client, $logger): void {
            $client->setUser(['id' => 'alice']);
            $logger->emit((new \OpenTelemetry\API\Logs\LogRecord('inside'))->setAttribute('order_id', 1));
        });
        $logger->emit(new \OpenTelemetry\API\Logs\LogRecord('outside'));

        $seen = [];
        foreach ($exporter->getStorage() as $record) {
            self::assertInstanceOf(ReadableLogRecord::class, $record);
            $seen[] = $record->getAttributes()->toArray();
        }
        self::assertSame([['vinktar.user_id' => 'alice', 'order_id' => 1], []], $seen);
    }

    /**
     * @return list<array<array-key, mixed>>
     */
    private function logs(): array
    {
        $out = [];
        foreach ($this->transport->records('/v1/logs', 'resourceLogs') as $resource) {
            self::assertIsArray($resource['scopeLogs']);
            self::assertIsArray($resource['scopeLogs'][0]);
            self::assertIsArray($resource['scopeLogs'][0]['logRecords']);
            foreach ($resource['scopeLogs'][0]['logRecords'] as $record) {
                self::assertIsArray($record);
                $out[] = $record;
            }
        }

        return $out;
    }
}
