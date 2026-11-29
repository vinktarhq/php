<?php

declare(strict_types=1);

namespace Vinktar\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Vinktar\Client;
use Vinktar\Tests\Support\IngestServer;
use Vinktar\Transport\CurlTransport;
use Vinktar\Version;

/**
 * The cURL transport against a real HTTP server (`php -S`), for what only a socket can show: a
 * redirect not followed, a stalled body cut off at the deadline, headers read back, and the client's
 * close() keeping its bound when ingest hangs.
 */
final class CurlTransportTest extends TestCase
{
    use IngestServer;

    public function testSendsTheBodyAndHeadersAndReadsTheAnswer(): void
    {
        $body = (string) gzencode('{"batch":[{"name":"sent"}]}');
        $response = (new CurlTransport())->send(self::url('ok'), ['Content-Type' => 'application/json', 'X-Vinktar-Key' => 'vnk_sk_curl', 'Content-Encoding' => 'gzip'], $body, 2000);

        self::assertSame(202, $response->status);
        self::assertSame('{"received":1,"rejected":0,"errors":[]}', $response->body);
        self::assertSame('application/json', $response->header('Content-Type'));

        $hits = self::hits();
        self::assertCount(1, $hits);
        self::assertSame('vnk_sk_curl', $hits[0]['key']);
        self::assertSame('gzip', $hits[0]['encoding']);
        self::assertSame(['batch' => [['name' => 'sent']]], $hits[0]['body']);
        // No "Expect: 100-continue" round trip before the body.
        self::assertNull($hits[0]['expect']);
    }

    public function testNeverFollowsARedirect(): void
    {
        $response = (new CurlTransport())->send(self::url('redirect'), ['X-Vinktar-Key' => 'vnk_sk_curl'], '{"batch":[]}', 2000);

        self::assertSame(307, $response->status);
        self::assertSame('/target/v1/batch', $response->header('location'));
        self::assertSame(['/redirect/v1/batch'], array_column(self::hits(), 'uri'));
    }

    public function testReadsTheRateLimitHeaders(): void
    {
        $response = (new CurlTransport())->send(self::url('ratelimit'), [], '{}', 2000);

        self::assertSame(429, $response->status);
        self::assertSame('12', $response->header('Retry-After'));
        self::assertSame('12:event;identify', $response->header('x-ratelimit-categories'));
    }

    public function testAStalledBodyIsNoAnswerOnceTheDeadlinePasses(): void
    {
        $started = microtime(true);
        $response = (new CurlTransport())->send(self::url('stall'), [], '{}', 700);

        self::assertSame(0, $response->status);
        self::assertLessThan(2.0, microtime(true) - $started);
    }

    public function testSlowHeadersAreNoAnswerOnceTheDeadlinePasses(): void
    {
        $started = microtime(true);
        $response = (new CurlTransport())->send(self::url('slow'), [], '{}', 700);

        self::assertSame(0, $response->status);
        self::assertLessThan(2.0, microtime(true) - $started);
    }

    public function testNothingListeningIsNoAnswer(): void
    {
        $started = microtime(true);
        $response = (new CurlTransport())->send('http://127.0.0.1:'.self::freePort().'/v1/batch', [], '{}', 2000);

        self::assertSame(0, $response->status);
        self::assertLessThan(2.0, microtime(true) - $started);
    }

    public function testTheReusedHandleSendsOneRequestAfterAnother(): void
    {
        $transport = new CurlTransport();
        self::assertSame(429, $transport->send(self::url('ratelimit'), [], '{}', 2000)->status);
        self::assertSame(202, $transport->send(self::url('ok'), [], '{"batch":[]}', 2000)->status);
        self::assertSame(307, $transport->send(self::url('redirect'), [], '{}', 2000)->status);
    }

    public function testTheClientCompressesAndDeliversEndToEnd(): void
    {
        // flushAt above the 30 tracked, so everything goes in the one request flush() sends.
        $client = new Client(['writeKey' => 'vnk_sk_curl', 'host' => 'http://127.0.0.1:'.self::$port.'/ok', 'autoFlush' => false, 'flushAt' => 50, 'logger' => static function (): void {}]);
        for ($i = 0; $i < 30; ++$i) {
            $client->track('curl event', ['i' => $i, 'filler' => str_repeat('x', 100)]);
        }

        self::assertTrue($client->flush());
        $hits = self::hits();
        self::assertCount(1, $hits);
        self::assertSame('gzip', $hits[0]['encoding']);
        self::assertSame(Version::LIB.'/'.Version::VERSION, $hits[0]['agent']);
        $body = $hits[0]['body'];
        self::assertIsArray($body);
        self::assertIsArray($body['batch'] ?? null);
        self::assertCount(30, $body['batch']);
    }

    public function testCloseKeepsItsBoundWhenIngestHangs(): void
    {
        $client = new Client(['writeKey' => 'vnk_sk_curl', 'host' => 'http://127.0.0.1:'.self::$port.'/slow', 'autoFlush' => false, 'shutdownTimeout' => 800, 'requestTimeoutMs' => 500, 'logger' => static function (): void {}]);
        $client->track('never answered');

        $started = microtime(true);
        self::assertFalse($client->close());
        self::assertLessThan(2.0, microtime(true) - $started);
    }

    private static function url(string $mode): string
    {
        return 'http://127.0.0.1:'.self::$port.'/'.$mode.'/v1/batch';
    }
}
