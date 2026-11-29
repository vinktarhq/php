<?php

declare(strict_types=1);

namespace Vinktar\Monolog;

use Monolog\Handler\AbstractProcessingHandler;
use Monolog\LogRecord;
use Vinktar\Client;

/**
 * Sends what Monolog logs to Vinktar, through {@see Client::log()}. Works with Monolog 2.9 and 3.
 *
 * It never creates an error report: an exception in the context travels as attributes of the line.
 */
final class VinktarHandler extends AbstractProcessingHandler
{
    /**
     * @param int|string|\Monolog\Level $level an unknown level means every line
     */
    public function __construct(private readonly Client $client, mixed $level = 'debug', bool $bubble = true)
    {
        try {
            parent::__construct($level, $bubble); // @phpstan-ignore argument.type
        } catch (\Throwable) {
            parent::__construct('debug', $bubble);
        }
    }

    /**
     * The parent formats every record into text first, which nothing here reads and which runs the
     * context's own code without the SDK's bounds around it.
     *
     * @param LogRecord|array<string, mixed> $record an array in Monolog 2
     */
    public function handle(array|LogRecord $record): bool
    {
        if (!$this->isHandling($record)) { // @phpstan-ignore argument.type
            return false;
        }
        if ($this->processors !== []) {
            $record = $this->processRecord($record); // @phpstan-ignore argument.type
        }
        $this->write($record);

        return $this->bubble === false;
    }

    /**
     * @param LogRecord|array<string, mixed> $record read as an array in both
     */
    protected function write(array|LogRecord $record): void
    {
        $attributes = \is_array($record['context'] ?? null) ? $record['context'] : [];
        foreach (\is_array($record['extra'] ?? null) ? $record['extra'] : [] as $key => $value) {
            $attributes['extra.'.$key] ??= $value;
        }

        $options = ['channel' => $record['channel'] ?? null, 'timestamp' => $record['datetime'] ?? null];
        $this->client->log($record['level_name'] ?? 'info', $record['message'] ?? '', $attributes, $options); // @phpstan-ignore argument.type, argument.type, argument.type, argument.type
    }
}
