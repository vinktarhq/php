<?php

declare(strict_types=1);

namespace Vinktar\OpenTelemetry;

use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\SDK\Common\Attribute\Attributes;
use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Logs\LogRecordProcessorInterface;
use OpenTelemetry\SDK\Logs\ReadableLogRecord;
use OpenTelemetry\SDK\Logs\ReadWriteLogRecord;
use Vinktar\Client;

/**
 * Puts the scope's user, device and session on every OpenTelemetry log record. Add it before the
 * processor that exports.
 */
final class IdentityLogRecordProcessor implements LogRecordProcessorInterface
{
    public function __construct(private readonly Client $client)
    {
    }

    public function onEmit(ReadWriteLogRecord $record, ?ContextInterface $context = null): void
    {
        $identity = $this->client->scope()->identity();
        if ($identity === []) {
            return;
        }
        $record->setAttributes($identity);
        try {
            self::addConverted($record, $identity);
        } catch (\Throwable) {
            // Another shape of record: what setAttributes() did is all there is.
        }
    }

    /**
     * The SDK converts a record's attributes before its processors run and exports only those, so one set here never left the process.
     *
     * @param array<string, string> $identity
     */
    private static function addConverted(ReadWriteLogRecord $record, array $identity): void
    {
        $property = new \ReflectionProperty(ReadableLogRecord::class, 'convertedAttributes');
        $converted = $record->getAttributes();
        if (array_diff_assoc($identity, array_filter($converted->toArray(), \is_string(...))) !== []) {
            $property->setValue($record, new Attributes($identity + $converted->toArray(), $converted->getDroppedAttributesCount()));
        }
    }

    public function forceFlush(?CancellationInterface $cancellation = null): bool
    {
        return true;
    }

    public function shutdown(?CancellationInterface $cancellation = null): bool
    {
        return true;
    }
}
