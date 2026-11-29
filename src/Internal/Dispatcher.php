<?php

declare(strict_types=1);

namespace Vinktar\Internal;

use Vinktar\Transport\Response;
use Vinktar\Transport\Transport;
use Vinktar\Version;

/**
 * The send loop: pick a chunk, build a request, send it, act on the answer. The whole policy for a
 * 413, a 429 or a dropped connection lives here once, over a {@see Transport} that only moves bytes.
 *
 * Three queues, three endpoints, one loop. Events, errors and logs are held and retried
 * independently, so a throttled event stream never delays a crash report. Logs come last and go with
 * a key of their own: what is refused there stops logs and nothing else, and a host that did not
 * answer for errors or events is not asked again for logs.
 *
 * Synchronous, and it never sleeps: a hold or a backoff is a time before which nothing in those
 * categories is sent, and a flush during it answers false at once. A deadline bounds a whole flush,
 * which is how `close()` and the shutdown flush keep their promise about time.
 *
 * What `flush()` answers: true only when every record that was queued when it started was accepted
 * by the server. A record still held, retrying, refused, rejected inside a 202, or given up on makes
 * it false. Records queued while it runs are the next flush's business.
 *
 * @internal
 */
final class Dispatcher
{
    public const BATCH_CATEGORIES = ['event', 'identify'];
    public const ERROR_CATEGORIES = ['error'];
    public const LOG_CATEGORIES = ['log'];
    public const GZIP_THRESHOLD_BYTES = 1024;

    private const LOGS = '/v1/logs';
    private const MAX_LOG_RECORDS = 512;
    private const MAX_LOG_REQUEST_BYTES = 1_000_000;
    private const MAX_PENDING_LOGS = 2000;
    private const MAX_PENDING_LOG_BYTES = 8 * 1024 * 1024;
    /** The longest a wait the server asked for holds logs. */
    private const MAX_LOG_HOLD_SECONDS = 60;
    /** How long the rest waits for a host that did not answer. */
    private const UNANSWERED_HOLD_SECONDS = 5;
    /** With less than this left of its deadline a flush starts no request. */
    private const MIN_REQUEST_SECONDS = 0.05;

    public readonly Queue $events;
    public readonly Queue $errors;
    public readonly Queue $logs;
    public readonly Reports $reports;
    public readonly Backoff $backoff;

    private bool $gzip;
    private bool $stopped = false;
    private bool $billingWarned = false;
    private bool $logsStopped = false;
    private bool $sending = false;

    /**
     * @param (callable(): float)|null      $now       milliseconds
     * @param (callable(): float)|null      $random
     * @param (\Closure(string): void)|null $onBilling a monthly cap was reached
     */
    public function __construct(
        private readonly Transport $transport,
        private readonly Logger $logger,
        private readonly string $host,
        private readonly string $writeKey,
        int $maxQueueSize,
        int $maxPendingErrors,
        int $maxQueueBytes,
        int $maxPendingErrorBytes,
        bool $gzip,
        private readonly int $requestTimeoutMs,
        ?callable $now = null,
        ?callable $random = null,
        private readonly ?\Closure $onBilling = null,
        private readonly string $otlpKey = '',
        private readonly string $logResource = '{}',
    ) {
        $this->reports = new Reports();
        $this->events = new Queue($maxQueueSize, $this->reports, $maxQueueBytes);
        $this->errors = new Queue($maxPendingErrors, $this->reports, $maxPendingErrorBytes);
        $this->logs = new Queue(self::MAX_PENDING_LOGS, $this->reports, self::MAX_PENDING_LOG_BYTES);
        $this->backoff = new Backoff($now, $random);
        $this->gzip = $gzip;
    }

    public function isStopped(): bool
    {
        return $this->stopped;
    }

    public function pending(): int
    {
        return $this->events->count() + $this->errors->count() + $this->logs->count();
    }

    public function logsStopped(): bool
    {
        return $this->logsStopped;
    }

    public function logsFull(): bool
    {
        return $this->logs->count() >= self::MAX_PENDING_LOGS || $this->logs->bytes() >= self::MAX_PENDING_LOG_BYTES;
    }

    /** A whole request's worth of logs is waiting, and nothing says to wait longer. */
    public function logsDue(): bool
    {
        return ($this->logs->count() >= self::MAX_LOG_RECORDS || $this->logs->bytes() >= self::MAX_LOG_REQUEST_BYTES)
            && !$this->logsStopped && !$this->backoff->isHeld(self::LOG_CATEGORIES);
    }

    /** Whether a flush is running, and with it whatever the transport does. */
    public function isSending(): bool
    {
        return $this->sending;
    }

    /** Nothing else will ever be sent. */
    public function stop(): void
    {
        $this->stopped = true;
    }

    /** Give up on everything queued, counted under $reason. */
    public function abandon(string $reason): int
    {
        return $this->errors->discardAll($reason) + $this->events->discardAll($reason) + $this->logs->discardAll($reason);
    }

    /**
     * @param float|null $deadline unix seconds after which no further request is started
     */
    public function flush(?float $deadline = null): bool
    {
        $outer = $this->sending;
        $this->sending = true;
        try {
            return $this->drain($deadline);
        } catch (\Throwable $error) {
            $this->logger->warn('flush failed unexpectedly', ['error' => $error->getMessage()]);

            return false;
        } finally {
            $this->sending = $outer;
        }
    }

    private function drain(?float $deadline): bool
    {
        if ($this->stopped) {
            return false;
        }
        $owedErrors = $this->errors->peek();
        $owedEvents = $this->events->peek();
        $owedLogs = $this->logs->peek();

        // Nothing queued, but drops to report: a run where every error was a suppressed repeat is
        // exactly the run whose counts matter. They go out on their own.
        if ($owedErrors === [] && $owedEvents === []) {
            $logs = $this->drainLogs($owedLogs, $deadline);
            if (!$this->reports->isEmpty() && !$this->backoff->isHeld(self::LOG_CATEGORIES)) {
                $this->sendReport($deadline);
            }

            return $logs;
        }

        // Errors first: they are rarer, smaller, and the thing someone is paged about.
        $errors = $this->drainQueue($this->errors, $owedErrors, '/v1/errors', self::ERROR_CATEGORIES, Limits::MAX_ERROR_ITEMS, $deadline);
        $events = $this->drainQueue($this->events, $owedEvents, '/v1/batch', self::BATCH_CATEGORIES, Limits::MAX_BATCH_ITEMS, $deadline);

        $logs = $this->drainLogs($owedLogs, $deadline);

        // A refused key or a redirect during this flush stops everything, whatever was accepted before it.
        return $errors && $events && $logs && !$this->isStopped();
    }

    /**
     * @param list<Entry> $owed
     */
    private function drainLogs(array $owed, ?float $deadline): bool
    {
        if ($owed === [] || $this->logsStopped) {
            return $owed === [];
        }

        return $this->drainQueue($this->logs, $owed, self::LOGS, self::LOG_CATEGORIES, self::MAX_LOG_RECORDS, $deadline);
    }

    /** A request carrying only the client report. */
    private function sendReport(?float $deadline): void
    {
        if ($this->backoff->isHeld(self::BATCH_CATEGORIES) || self::expired($deadline)) {
            return;
        }
        $built = $this->build('/v1/batch', [], true);
        $delivery = $this->send('/v1/batch', $built['body'], $this->gzip, $deadline);
        if ($delivery['status'] >= 200 && $delivery['status'] < 300 && $built['taken'] !== null) {
            $this->reports->commit($built['taken']);
        }
        if ($delivery['status'] === 0) {
            $this->unanswered([], $deadline);
        }
    }

    /**
     * A host that did not answer is not asked again for logs, nor, once the deadline went on waiting, for anything: the flush at shutdown must not wait for it a second time.
     *
     * @param list<string> $held categories that already wait for longer
     */
    private function unanswered(array $held, ?float $deadline): void
    {
        $rest = self::expired($deadline) ? [...self::ERROR_CATEGORIES, ...self::BATCH_CATEGORIES, ...self::LOG_CATEGORIES] : self::LOG_CATEGORIES;
        $this->backoff->hold(array_values(array_diff($rest, $held)), self::UNANSWERED_HOLD_SECONDS);
    }

    /**
     * @param list<Entry>  $owed
     * @param list<string> $categories
     */
    private function drainQueue(Queue $queue, array $owed, string $endpoint, array $categories, int $maxItems, ?float $deadline): bool
    {
        if ($owed === []) {
            return true;
        }
        // Counted by id: a queue of logs is thousands long, and this runs in the application's own request.
        $waiting = [];
        foreach ($owed as $entry) {
            $waiting[spl_object_id($entry)] = true;
        }
        $limit = $maxItems;

        while (!$this->stopped && !$this->backoff->isHeld($categories) && !self::expired($deadline)) {
            $remaining = array_values(array_filter($queue->peek(), static fn (Entry $entry): bool => isset($waiting[spl_object_id($entry)])));
            if ($remaining === []) {
                break;
            }
            $chunk = self::fitBytes(\array_slice($remaining, 0, $limit), $endpoint === self::LOGS ? self::MAX_LOG_REQUEST_BYTES : Limits::MAX_REQUEST_BYTES);
            $result = $this->sendChunk($queue, $chunk, $endpoint, $categories, $deadline);

            if ($result['kind'] === 'answered') {
                foreach ($result['accepted'] as $entry) {
                    unset($waiting[spl_object_id($entry)]);
                }
                $limit = $maxItems;
                continue;
            }
            if ($result['kind'] === 'split') {
                if (\count($chunk) === 1) {
                    // One record that will never fit. Nothing to halve; let it go, and say so.
                    $queue->remove($chunk);
                    $this->reports->record('invalid', $chunk[0]->category);
                    $this->logger->warn("dropped one {$endpoint} record the server refused as too large");
                    $limit = $maxItems;
                    continue;
                }
                $limit = max(1, intdiv(\count($chunk), 2));
                continue;
            }
            // Held, backing off, or stopped: whatever is left is not delivered by this flush.
            break;
        }

        return $waiting === [];
    }

    /**
     * @param list<Entry>  $entries
     * @param list<string> $categories
     *
     * @return array{kind: 'answered', accepted: list<Entry>}|array{kind: 'split'|'retry'|'stop'}
     */
    private function sendChunk(Queue $queue, array $entries, string $endpoint, array $categories, ?float $deadline): array
    {
        // Split before sending when the chunk is over the byte ceiling: a 413 costs a round trip.
        if (\count($entries) > 1 && array_sum(array_map(static fn (Entry $e): int => $e->bytes(), $entries)) > Limits::MAX_REQUEST_BYTES) {
            return ['kind' => 'split'];
        }

        $logs = $endpoint === self::LOGS;
        $queue->lease($entries);
        try {
            $built = $this->build($endpoint, $entries, true);
            $gzip = $this->gzip;

            while (true) {
                $delivery = $this->send($endpoint, $built['body'], $gzip, $deadline);
                $decision = $delivery['status'] === 0
                    ? ResponsePolicy::networkFailure()
                    : ResponsePolicy::decide($delivery['status'], $delivery['body'], $delivery['retryAfter'], $delivery['categories']);

                $wait = $logs ? min($decision->wait, self::MAX_LOG_HOLD_SECONDS) : $decision->wait;

                switch ($decision->action) {
                    case Decision::DROP:
                        $this->backoff->succeeded($categories);
                        $queue->remove($entries);
                        if ($decision->code === 'ok') {
                            if ($logs) {
                                return ['kind' => 'answered', 'accepted' => $this->logsRejected($delivery['body'], \count($entries)) ? [] : $entries];
                            }
                            if ($built['taken'] !== null) {
                                $this->reports->commit($built['taken']);
                            }
                            foreach (Diagnostics::lines($delivery['body']) as $line) {
                                $this->logger->warn($line);
                            }
                            $rejected = self::rejectedEntries($endpoint, $entries, $delivery['body']);
                            foreach ($rejected as $entry) {
                                $this->reports->record('invalid', $entry->category);
                            }

                            return ['kind' => 'answered', 'accepted' => array_values(array_filter($entries, static fn (Entry $e): bool => !\in_array($e, $rejected, true)))];
                        }
                        // Refused outright. The report rode in the refused body, so it is not committed.
                        $this->refused($endpoint, $decision->code, $entries);

                        return ['kind' => 'answered', 'accepted' => []];

                    case Decision::DEGRADE:
                        if ($gzip) {
                            $this->logger->warn('the server could not inflate a compressed request; compression is off for this client');
                            $this->gzip = false;
                            $gzip = false;
                            continue 2;
                        }
                        // Already uncompressed and still "invalid gzip": the body is the problem.
                        $this->backoff->succeeded($categories);
                        $queue->remove($entries);
                        $this->refused($endpoint, $decision->code, $entries);

                        return ['kind' => 'answered', 'accepted' => []];

                    case Decision::SHUTDOWN:
                        if ($logs) {
                            $this->stopLogs($decision->code, $delivery['status']);

                            return ['kind' => 'stop'];
                        }
                        $this->stopped = true;
                        if ($decision->code === 'redirect') {
                            $this->logger->error("the ingest host answered with a redirect ({$delivery['status']}); it was not followed, and nothing more will be sent from this client. Point host at the ingest URL itself");
                        } else {
                            $this->logger->error("the write key was refused ({$decision->code}); nothing more will be sent");
                            // A refused key will never work, so its queue can never be delivered.
                            $this->abandon('send_error');
                        }

                        return ['kind' => 'stop'];

                    case Decision::SPLIT:
                        return ['kind' => 'split'];

                    case Decision::HOLD:
                        $held = ResponsePolicy::holdCategories($categories, $decision->categories);
                        $this->backoff->hold($held, $wait);
                        if ($logs) {
                            $this->logger->warn('the server asked for fewer logs ('.Bytes::truncate($decision->code, 128).'); sending them is paused');
                        } elseif ($decision->billing) {
                            if (!$this->billingWarned) {
                                $this->billingWarned = true;
                                $this->logger->error("the monthly cap was reached ({$decision->code}); sending pauses, and is tried again at most every six hours");
                                if ($this->onBilling !== null) {
                                    ($this->onBilling)($decision->code);
                                }
                            }
                        } else {
                            $this->logger->debug("rate limited on {$endpoint} ({$decision->code}); holding ".implode(', ', $held));
                        }

                        return ['kind' => 'retry'];

                    default: // Decision::RETRY
                        $network = $decision->code === 'network';
                        $attempts = 0;
                        foreach ($entries as $entry) {
                            ++$entry->attempts;
                            $attempts = max($attempts, $entry->attempts);
                        }
                        $budget = $network ? Backoff::MAX_NETWORK_ATTEMPTS : Backoff::MAX_ATTEMPTS;
                        if ($attempts >= $budget) {
                            $this->logger->warn($network
                                ? \count($entries)." record(s) dropped after {$attempts} attempts with no answer from the server"
                                : \count($entries)." record(s) dropped after {$attempts} failed attempts ({$decision->code})");
                            foreach ($entries as $entry) {
                                $this->reports->record('send_error', $entry->category);
                            }
                            $queue->remove($entries);
                            $this->backoff->succeeded($categories);
                            if ($network) {
                                $this->unanswered([], $deadline);
                            }

                            return ['kind' => 'answered', 'accepted' => []];
                        }
                        $this->backoff->hold($categories, $wait, floor: true);
                        if ($network) {
                            $this->unanswered($categories, $deadline);
                        }

                        return ['kind' => 'retry'];
                }
            }
        } finally {
            $queue->release($entries);
        }
    }

    /** A 200 whose partialSuccess says some records were not kept. OTLP does not say which, and they are not sent again. */
    private function logsRejected(mixed $body, int $sent): bool
    {
        $partial = \is_array($body) ? ($body['partialSuccess'] ?? null) : null;
        if (!\is_array($partial)) {
            return false;
        }
        $count = $partial['rejectedLogRecords'] ?? 0;
        $rejected = is_numeric($count) ? (int) max(0, min($sent, (float) $count)) : 0;
        $message = \is_string($partial['errorMessage'] ?? null) ? Bytes::truncate($partial['errorMessage'], 512) : '';
        if ($rejected > 0) {
            $this->reports->record('invalid', 'log', $rejected);
            $this->logger->warn("the server rejected {$rejected} of {$sent} log record(s)".($message === '' ? '' : ": {$message}"));
        } elseif ($message !== '') {
            $this->logger->warn("the server accepted the logs, and says: {$message}");
        }

        return $rejected > 0;
    }

    /** Logs alone: the key they are sent with is not the one events and errors use. */
    private function stopLogs(string $code, int $status): void
    {
        $this->logsStopped = true;
        if ($code === 'redirect') {
            $this->logger->error("the ingest host answered a log request with a redirect ({$status}); it was not followed, and no more logs will be sent from this client");
        } else {
            $this->logger->error("the OTLP key was refused ({$code}); no more logs will be sent");
            $this->logs->discardAll('send_error');
        }
    }

    /**
     * @param list<Entry> $entries
     */
    private function refused(string $endpoint, string $code, array $entries): void
    {
        $this->logger->warn("the server refused a {$endpoint} request ({$code}); ".\count($entries).' record(s) dropped');
        foreach ($entries as $entry) {
            $this->reports->record('invalid', $entry->category);
        }
    }

    /**
     * One attempt, bounded, never throwing.
     *
     * @return array{status: int, body: mixed, retryAfter: int, categories: string|null}
     */
    private function send(string $endpoint, string $body, bool $gzip, ?float $deadline): array
    {
        $timeout = $this->requestTimeoutMs;
        if ($deadline !== null) {
            $timeout = (int) max(1, min($timeout, floor(($deadline - microtime(true)) * 1000)));
        }
        $headers = [
            'Content-Type' => 'application/json',
            'X-Vinktar-Key' => $endpoint === self::LOGS ? $this->otlpKey : $this->writeKey,
            'User-Agent' => Version::LIB.'/'.Version::VERSION,
        ];
        if ($gzip && \strlen($body) >= self::GZIP_THRESHOLD_BYTES && \function_exists('gzencode')) {
            $compressed = gzencode($body, 6);
            if (\is_string($compressed)) {
                $body = $compressed;
                $headers['Content-Encoding'] = 'gzip';
            }
        }

        try {
            $response = $this->transport->send($this->host.$endpoint, $headers, $body, $timeout);
        } catch (\Throwable $error) {
            $this->logger->debug('the transport threw; treated as no answer', ['error' => $error->getMessage()]);
            $response = Response::none();
        }

        $parsed = null;
        if ($response->body !== '') {
            try {
                $parsed = json_decode($response->body, true, 64, \JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                $parsed = null;
            }
        }

        return [
            'status' => $response->status,
            'body' => $parsed,
            'retryAfter' => ResponsePolicy::parseRetryAfter($response->header('retry-after')),
            'categories' => $response->header('x-ratelimit-categories'),
        ];
    }

    /**
     * @param list<Entry> $entries
     *
     * @return array{body: string, taken: array<string, int>|null}
     */
    private function build(string $endpoint, array $entries, bool $withReport): array
    {
        if ($endpoint === self::LOGS) {
            return ['body' => $this->logsBody($entries), 'taken' => null];
        }
        $parts = [];
        if ($endpoint === '/v1/batch') {
            $batch = [];
            $identify = [];
            foreach ($entries as $entry) {
                if ($entry->category === 'identify') {
                    $identify[] = $entry->json;
                } else {
                    $batch[] = $entry->json;
                }
            }
            $parts[] = '"batch":['.implode(',', $batch).']';
            if ($identify !== []) {
                $parts[] = '"identify":['.implode(',', $identify).']';
            }
        } else {
            $parts[] = '"errors":['.implode(',', array_map(static fn (Entry $e): string => $e->json, $entries)).']';
        }

        // Who sent the request. The server files the client report under it, and without it every
        // count this SDK reports lands under an empty library name.
        $parts[] = '"context":'.json_encode(['$lib' => Version::LIB, '$lib_version' => Version::VERSION], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES);

        $taken = null;
        if ($withReport) {
            $report = $this->reports->snapshot();
            if ($report !== null) {
                $parts[] = '"client_report":'.json_encode($report['body'], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES);
                $taken = $report['taken'];
            }
        }

        return ['body' => '{'.implode(',', $parts).'}', 'taken' => $taken];
    }

    /**
     * An OTLP/JSON ExportLogsServiceRequest: one resource, and a scope for each channel.
     *
     * @param list<Entry> $entries
     */
    private function logsBody(array $entries): string
    {
        $channels = [];
        foreach ($entries as $entry) {
            $channels[$entry->channel][] = $entry->json;
        }
        $scopes = [];
        foreach ($channels as $name => $records) {
            $scopes[] = '{"scope":{"name":'.json_encode((string) $name, \JSON_THROW_ON_ERROR | \JSON_INVALID_UTF8_SUBSTITUTE).'},"logRecords":['.implode(',', $records).']}';
        }

        return '{"resourceLogs":[{"resource":'.$this->logResource.',"scopeLogs":['.implode(',', $scopes).']}]}';
    }

    private static function expired(?float $deadline): bool
    {
        return $deadline !== null && microtime(true) >= $deadline - self::MIN_REQUEST_SECONDS;
    }

    /**
     * At most as many leading entries as fit $max bytes, and always at least one.
     *
     * @param list<Entry> $entries
     *
     * @return list<Entry>
     */
    private static function fitBytes(array $entries, int $max): array
    {
        $bytes = 0;
        $count = 0;
        foreach ($entries as $entry) {
            if ($count > 0 && $bytes + $entry->bytes() > $max) {
                break;
            }
            $bytes += $entry->bytes();
            ++$count;
        }

        return \array_slice($entries, 0, $count);
    }

    /**
     * The entries a 202 says were not kept. `errors[].index` counts positions in the body's `batch`
     * array (identify entries are reported separately) or its `errors` array.
     *
     * @param list<Entry> $entries
     *
     * @return list<Entry>
     */
    private static function rejectedEntries(string $endpoint, array $entries, mixed $body): array
    {
        if (!\is_array($body) || !\is_array($body['errors'] ?? null)) {
            return [];
        }
        $positional = $endpoint === '/v1/batch'
            ? array_values(array_filter($entries, static fn (Entry $e): bool => $e->category !== 'identify'))
            : $entries;
        $out = [];
        foreach ($body['errors'] as $rejection) {
            $index = \is_array($rejection) ? ($rejection['index'] ?? null) : null;
            if (\is_int($index) && isset($positional[$index]) && !\in_array($positional[$index], $out, true)) {
                $out[] = $positional[$index];
            }
        }

        return $out;
    }
}
