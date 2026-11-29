<?php

declare(strict_types=1);

namespace Vinktar\Tests\Support;

/**
 * `tests/Fixtures/ingest-router.php` under `php -S`, for the length of one test class.
 */
trait IngestServer
{
    /** @var resource|null */
    private static $server;
    private static int $port = 0;
    private static string $log = '';

    public static function setUpBeforeClass(): void
    {
        self::$port = self::freePort();
        $log = tempnam(sys_get_temp_dir(), 'vinktar-router-');
        self::assertIsString($log);
        self::$log = $log;

        $env = getenv();
        $env['VINKTAR_TEST_LOG'] = self::$log;
        // Several workers, so a stalled request does not hold up the next test's.
        $env['PHP_CLI_SERVER_WORKERS'] = '4';
        $server = proc_open(
            [\PHP_BINARY, '-S', '127.0.0.1:'.self::$port, __DIR__.'/../Fixtures/ingest-router.php'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            $env,
        );
        self::assertIsResource($server);
        self::$server = $server;

        $until = microtime(true) + 5;
        while (microtime(true) < $until) {
            $socket = @fsockopen('127.0.0.1', self::$port, $errno, $error, 0.1);
            if (\is_resource($socket)) {
                fclose($socket);

                return;
            }
            usleep(50_000);
        }
        self::fail('the test server did not start');
    }

    public static function tearDownAfterClass(): void
    {
        if (\is_resource(self::$server)) {
            // The built-in server's workers are children of the process proc_open started, and outlive
            // it when only the parent is stopped.
            $pid = proc_get_status(self::$server)['pid'];
            exec('pkill -TERM -P '.(int) $pid);
            proc_terminate(self::$server);
            proc_close(self::$server);
        }
        if (is_file(self::$log)) {
            unlink(self::$log);
        }
    }

    protected function setUp(): void
    {
        file_put_contents(self::$log, '');
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function hits(): array
    {
        $hits = [];
        foreach (file(self::$log, \FILE_IGNORE_NEW_LINES | \FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $hit = json_decode($line, true, 512, \JSON_THROW_ON_ERROR);
            self::assertIsArray($hit);
            /** @var array<string, mixed> $hit */
            $hits[] = $hit;
        }

        return $hits;
    }
}
