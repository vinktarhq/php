<?php

declare(strict_types=1);

namespace Vinktar\OpenTelemetry;

use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Trace\ExtendedSpanProcessorInterface;
use OpenTelemetry\SDK\Trace\ReadableSpanInterface;
use OpenTelemetry\SDK\Trace\ReadWriteSpanInterface;
use Vinktar\Client;

/**
 * Puts the scope's user, device and session on every span. Needs open-telemetry/sdk 1.10 or later.
 *
 * Set again as a span ends, because a request's root span starts before anyone has signed in, and because that keeps no reference to a span a worker could leak.
 */
final class IdentitySpanProcessor implements ExtendedSpanProcessorInterface
{
    public function __construct(private readonly Client $client)
    {
    }

    public function onStart(ReadWriteSpanInterface $span, ContextInterface $parentContext): void
    {
        $this->identify($span);
    }

    public function onEnding(ReadWriteSpanInterface $span): void
    {
        $this->identify($span);
    }

    public function onEnd(ReadableSpanInterface $span): void
    {
    }

    public function forceFlush(?CancellationInterface $cancellation = null): bool
    {
        return true;
    }

    public function shutdown(?CancellationInterface $cancellation = null): bool
    {
        return true;
    }

    private function identify(ReadWriteSpanInterface $span): void
    {
        foreach ($this->client->scope()->identity() as $key => $value) {
            $span->setAttribute($key, $value);
        }
    }
}
