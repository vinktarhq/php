<?php

declare(strict_types=1);

namespace Vinktar\Internal;

/**
 * The ids of the span that is active right now, from OpenTelemetry or from Sentry's SDK, whichever
 * the application runs. Neither is ever autoloaded: a tracer that is in use is already loaded.
 *
 * @internal
 */
final class TraceContext
{
    /**
     * @return array{trace_id: string, span_id: string, flags: int|null}|null
     */
    public static function current(): ?array
    {
        // OpenTelemetry raises a warning when its context is read in a Fiber it does not know.
        $silence = \Fiber::getCurrent() !== null;
        if ($silence) {
            set_error_handler(static fn (): bool => true);
        }
        try {
            return self::openTelemetry() ?? self::sentry();
        } catch (\Throwable) {
            return null;
        } finally {
            if ($silence) {
                restore_error_handler();
            }
        }
    }

    /**
     * @return array{trace_id: string, span_id: string, flags: int|null}|null
     */
    private static function openTelemetry(): ?array
    {
        if (!class_exists(\OpenTelemetry\API\Trace\Span::class, false)) {
            return null;
        }
        $context = \OpenTelemetry\API\Trace\Span::getCurrent()->getContext();

        return $context->isValid() ? self::ids($context->getTraceId(), $context->getSpanId(), $context->getTraceFlags() & 0xFF) : null;
    }

    /**
     * @return array{trace_id: string, span_id: string, flags: int|null}|null
     */
    private static function sentry(): ?array
    {
        if (!class_exists('Sentry\SentrySdk', false)) {
            return null;
        }
        $hub = self::call('Sentry\SentrySdk', 'getCurrentHub');
        $span = \is_object($hub) ? self::call($hub, 'getSpan') : null;
        if (!\is_object($span)) {
            return null;
        }
        $sampled = self::call($span, 'getSampled');

        return self::ids(self::call($span, 'getTraceId'), self::call($span, 'getSpanId'), \is_bool($sampled) ? (int) $sampled : null);
    }

    private static function call(object|string $target, string $method): mixed
    {
        $callable = [$target, $method];

        return \is_callable($callable) ? $callable() : null;
    }

    /**
     * @return array{trace_id: string, span_id: string, flags: int|null}|null
     */
    private static function ids(mixed $trace, mixed $span, ?int $flags): ?array
    {
        $trace = strtolower(Input::text($trace) ?? '');
        $span = strtolower(Input::text($span) ?? '');
        if (preg_match('/^(?!0{32})[0-9a-f]{32}$/D', $trace) !== 1 || preg_match('/^(?!0{16})[0-9a-f]{16}$/D', $span) !== 1) {
            return null;
        }

        return ['trace_id' => $trace, 'span_id' => $span, 'flags' => $flags];
    }
}
