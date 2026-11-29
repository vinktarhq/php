<?php

declare(strict_types=1);

namespace Vinktar\Tests\Unit;

use Monolog\Handler\FingersCrossedHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Vinktar\Client;
use Vinktar\Monolog\VinktarHandler;
use Vinktar\Tests\Support\RecordingTransport;

final class MonologHandlerTest extends TestCase
{
    private RecordingTransport $transport;

    private function client(): Client
    {
        $this->transport = new RecordingTransport();

        return new Client(['writeKey' => 'vnk_pk_events', 'otlpKey' => 'vnk_sk_logs', 'transport' => $this->transport, 'autoFlush' => false, 'logger' => static function (): void {}]);
    }

    public function testARecordKeepsItsChannelLevelContextExtraAndTime(): void
    {
        $client = $this->client();
        $logger = new Logger('checkout', [new VinktarHandler($client)]);
        $logger->pushProcessor(static function (mixed $record): mixed {
            // An array in Monolog 2, a LogRecord in 3.
            self::assertTrue(\is_array($record) || $record instanceof \ArrayAccess);
            $record['extra'] = ['request_id' => 'r-1'];

            return $record;
        });
        $logger->error('order {order_id} failed', ['order_id' => 'o-1', 'exception' => new \DomainException('declined')]);
        $client->track('order_failed');
        self::assertTrue($client->flush());

        self::assertSame(['/v1/batch', '/v1/logs'], array_column($this->transport->requests, 'path'));
        $sent = $this->sent();
        self::assertCount(1, $sent);
        self::assertSame(['checkout', 'ERROR', 17, 'order o-1 failed'], \array_slice($sent[0], 0, 4));
        $attributes = $sent[0][4];
        self::assertSame(['exception.type', 'exception.message', 'exception.stacktrace', 'order_id', 'extra.request_id'], array_keys($attributes));
        self::assertSame(['stringValue' => 'DomainException'], $attributes['exception.type']);
        self::assertSame(['stringValue' => 'r-1'], $attributes['extra.request_id']);
    }

    public function testTheLevelAndTheBubbleAreMonologs(): void
    {
        $client = $this->client();
        $logger = new Logger('app', [new VinktarHandler($client, 'warning')]);
        $logger->info('below');
        $logger->warning('at');
        self::assertTrue($client->flush());
        self::assertSame(['at'], array_column($this->sent(), 3));

        // A wrong level is not a reason to fail the container that builds the handler.
        $logger = new Logger('app', [new VinktarHandler($client, 'no such level')]);
        $logger->debug('sent');
        self::assertTrue($client->flush());
        self::assertSame(['at', 'sent'], array_column($this->sent(), 3));

        $first = $this->client();
        $firstTransport = $this->transport;
        $logger = new Logger('app', [new VinktarHandler($client = $this->client(), 'debug', false), new VinktarHandler($first)]);
        $logger->info('stops here');
        self::assertTrue($client->flush() && $first->flush());
        self::assertSame(['stops here'], array_column($this->sent(), 3));
        self::assertSame([], $firstTransport->requests);
    }

    public function testABufferingHandlerDeliversWhatItHeld(): void
    {
        $client = $this->client();
        $logger = new Logger('app', [new FingersCrossedHandler(new VinktarHandler($client), 'error')]);
        $logger->debug('before');
        $logger->error('the trigger');
        self::assertTrue($client->flush());
        self::assertSame(['before', 'the trigger'], array_column($this->sent(), 3));
    }

    public function testHostileContextNeverReachesTheApplication(): void
    {
        $client = $this->client();
        $logger = new Logger('app', [new VinktarHandler($client)]);
        $throws = new class implements \JsonSerializable {
            public function jsonSerialize(): mixed
            {
                throw new \RuntimeException('jsonSerialize() throws');
            }
        };
        $cycle = [];
        $cycle['again'] = &$cycle;
        $logger->info('hostile', ['throws' => $throws, 'cycle' => $cycle, 'resource' => fopen('php://memory', 'r'), "\xFF" => "\xFF", 'nan' => \NAN]);
        self::assertTrue($client->flush());
        self::assertSame(['stringValue' => '[Unreadable]'], $this->sent()[0][4]['throws']);
    }

    public function testAClientThatLogsThroughTheSameLoggerDoesNotFeedItself(): void
    {
        $transport = new RecordingTransport();
        $logger = new Logger('app');
        $client = new Client(['writeKey' => 'vnk_pk_events', 'otlpKey' => 'vnk_sk_logs', 'transport' => $transport, 'autoFlush' => false, 'logger' => $logger, 'debug' => true]);
        $logger->pushHandler(new VinktarHandler($client));
        $transport->respond(429, ['message' => 'slow down']);
        $logger->info('the only line');
        $client->track('');
        self::assertFalse($client->flush());
        self::assertFalse($client->flush());
        $client->close();
        $logger->info('after close');

        $this->transport = $transport;
        self::assertSame(['the only line'], array_column($this->sent(), 3));
    }

    /**
     * @return list<array{mixed, mixed, mixed, mixed, array<string, mixed>}> channel, severity, number, body, attributes
     */
    private function sent(): array
    {
        $out = [];
        foreach ($this->transport->records('/v1/logs', 'resourceLogs') as $resource) {
            foreach (self::list($resource['scopeLogs'] ?? null) as $scope) {
                foreach (self::list($scope['logRecords'] ?? null) as $record) {
                    $attributes = [];
                    foreach (self::list($record['attributes'] ?? null) as $pair) {
                        self::assertIsString($pair['key']);
                        $attributes[$pair['key']] = $pair['value'];
                    }
                    $name = \is_array($scope['scope']) ? $scope['scope']['name'] ?? null : null;
                    $body = \is_array($record['body']) ? $record['body']['stringValue'] ?? null : null;
                    $out[] = [$name, $record['severityText'], $record['severityNumber'], $body, $attributes];
                }
            }
        }

        return $out;
    }

    /**
     * @return list<array<array-key, mixed>>
     */
    private static function list(mixed $value): array
    {
        return \is_array($value) ? array_values(array_filter($value, \is_array(...))) : [];
    }
}
