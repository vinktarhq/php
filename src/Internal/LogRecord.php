<?php

declare(strict_types=1);

namespace Vinktar\Internal;

use Vinktar\Version;

/**
 * One log line as an OpenTelemetry LogRecord, in the OTLP/JSON encoding: 64-bit integers are
 * decimal strings, ids are lowercase hex, and every attribute is a typed value.
 *
 * Context goes through the {@see Normalizer} first, so a cycle, a throwing serialiser or a huge
 * value costs that value and never the line. Placeholders are filled from what came out of it: a
 * value masked as an attribute is masked in the message too.
 *
 * @internal
 */
final class LogRecord
{
    public const MAX_BODY_BYTES = 32_768;
    public const MAX_STACK_BYTES = 16_384;
    public const MAX_VALUE_BYTES = 2048;
    public const MAX_ATTRIBUTES = 128;
    public const MAX_KEY_BYTES = 255;

    public const SEVERITY = ['debug' => 5, 'info' => 9, 'notice' => 10, 'warning' => 13, 'error' => 17, 'critical' => 18, 'alert' => 19, 'emergency' => 21];

    private const MAX_NODES = 1000;
    private const MAX_PLACEHOLDERS = 128;
    private const MAX_CAUSES = 5;
    private const JSON = \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_PRESERVE_ZERO_FRACTION | \JSON_INVALID_UTF8_SUBSTITUTE;

    private readonly Normalizer $normalizer;

    /**
     * @param list<string> $redactedKeys
     * @param list<string> $propertyDenylist
     */
    public function __construct(int $maxDepth, array $redactedKeys = [], array $propertyDenylist = [])
    {
        $this->normalizer = new Normalizer(self::MAX_VALUE_BYTES, $maxDepth, self::MAX_ATTRIBUTES, $redactedKeys, $propertyDenylist, self::MAX_NODES);
    }

    /**
     * @param key-of<self::SEVERITY>                                         $level
     * @param array<string, mixed>                                           $context
     * @param array<string, string>                                          $identity
     * @param array{trace_id: string, span_id: string, flags: int|null}|null $trace
     *
     * @return array<string, mixed>
     */
    public function build(string $level, string $message, array $context, array $identity, ?array $trace, ?\DateTimeInterface $time): array
    {
        $attributes = $identity;
        $exception = $context['exception'] ?? null;
        if ($exception instanceof \Throwable) {
            unset($context['exception']);
            $attributes += self::exception($exception);
        }

        $dropped = 0;
        $values = $this->normalizer->normalize($context, static function (string $key, string $reason) use (&$dropped): void {
            $dropped += $reason === 'too_many_properties' ? 1 : 0;
        });
        $list = [];
        foreach ($attributes + $values as $key => $value) {
            $key = self::text((string) $key, self::MAX_KEY_BYTES);
            if ($key === '' || $value === null) {
                continue;
            }
            if (\count($list) >= self::MAX_ATTRIBUTES) {
                ++$dropped;
                continue;
            }
            $list[] = ['key' => $key, 'value' => self::attribute($key, $value)];
        }

        $observed = self::now();
        $record = [
            'timeUnixNano' => self::nanos($time) ?? $observed,
            'observedTimeUnixNano' => $observed,
            'severityNumber' => self::SEVERITY[$level],
            'severityText' => strtoupper($level),
            'body' => ['stringValue' => self::text(Scrub::capped(self::interpolate($message, $attributes, $values), self::MAX_BODY_BYTES), self::MAX_BODY_BYTES)],
            'attributes' => $list,
        ];
        if ($dropped > 0) {
            $record['droppedAttributesCount'] = $dropped;
        }
        if ($trace !== null) {
            $record['traceId'] = $trace['trace_id'];
            $record['spanId'] = $trace['span_id'];
            if ($trace['flags'] !== null) {
                $record['flags'] = $trace['flags'];
            }
        }

        return $record;
    }

    /** The resource every record of one client belongs to, as JSON. */
    public static function resource(Options $o): string
    {
        $attributes = [];
        foreach ([
            'service.name' => $o->service,
            'service.version' => $o->release,
            'deployment.environment.name' => $o->environment,
            'host.name' => $o->serverName,
            'process.runtime.version' => \PHP_VERSION,
            'telemetry.sdk.name' => 'vinktar',
            'telemetry.sdk.language' => 'php',
            'telemetry.sdk.version' => Version::VERSION,
        ] as $key => $value) {
            if ($value !== '') {
                $attributes[] = ['key' => $key, 'value' => ['stringValue' => self::text($value, self::MAX_VALUE_BYTES)]];
            }
        }

        return json_encode(['attributes' => $attributes], self::JSON);
    }

    /**
     * @param array<string, string>   $attributes
     * @param array<array-key, mixed> $values
     */
    private static function interpolate(string $message, array $attributes, array $values): string
    {
        $message = Bytes::truncate($message, self::MAX_BODY_BYTES * 2);
        if (!str_contains($message, '{')) {
            return $message;
        }
        $filled = preg_replace_callback('/\{([A-Za-z0-9_.]{1,64})\}/', static function (array $match) use ($attributes, $values): string {
            $value = $match[1] === 'exception' ? ($attributes['exception.message'] ?? $values['exception'] ?? $match[0]) : ($values[$match[1]] ?? $match[0]);

            return match (true) {
                \is_bool($value) => $value ? 'true' : 'false',
                \is_scalar($value) => (string) $value,
                default => $match[0],
            };
        }, $message, self::MAX_PLACEHOLDERS);

        return $filled ?? $message;
    }

    /**
     * @return array<string, string>
     */
    private static function exception(\Throwable $error): array
    {
        return [
            'exception.type' => self::type($error),
            'exception.message' => Scrub::capped($error->getMessage(), self::MAX_VALUE_BYTES),
            'exception.stacktrace' => self::stacktrace($error),
        ];
    }

    /** Causes included, arguments never: PHP's own trace text prints the start of every string argument. */
    private static function stacktrace(\Throwable $error): string
    {
        $text = '';
        for ($i = 0, $current = $error; $current !== null && $i < self::MAX_CAUSES; $current = $current->getPrevious(), ++$i) {
            $text .= ($i > 0 ? "\nCaused by: " : '').self::type($current).': '.Bytes::truncate($current->getMessage(), self::MAX_VALUE_BYTES).' in '.$current->getFile().':'.$current->getLine();
            foreach ($current->getTrace() as $n => $call) {
                if (\strlen($text) > self::MAX_STACK_BYTES) {
                    break 2;
                }
                $at = isset($call['file']) ? $call['file'].'('.($call['line'] ?? 0).')' : '[internal function]';
                $text .= "\n#{$n} {$at}: ".($call['class'] ?? '').($call['type'] ?? '').$call['function'].'()';
            }
        }

        return Scrub::capped($text, self::MAX_STACK_BYTES);
    }

    /** An anonymous class's name carries a NUL byte and the path it was declared at. */
    private static function type(\Throwable $error): string
    {
        return explode("\0", $error::class, 2)[0];
    }

    /**
     * @return array<string, mixed>|\stdClass
     */
    private static function attribute(string $key, mixed $value): array|\stdClass
    {
        if (\is_array($value)) {
            $json = json_encode($value, self::JSON);
            if (\strlen($json) > self::MAX_VALUE_BYTES) {
                return ['stringValue' => Bytes::truncate($json, self::MAX_VALUE_BYTES)];
            }
        }

        return self::value($value, $key === 'exception.stacktrace' ? self::MAX_STACK_BYTES : self::MAX_VALUE_BYTES);
    }

    /**
     * @return array<string, mixed>|\stdClass
     */
    private static function value(mixed $value, int $maxBytes = self::MAX_VALUE_BYTES): array|\stdClass
    {
        if (\is_array($value)) {
            if (array_is_list($value)) {
                return ['arrayValue' => ['values' => array_map(static fn (mixed $v): array|\stdClass => self::value($v), $value)]];
            }
            $pairs = [];
            foreach ($value as $key => $item) {
                $pairs[] = ['key' => (string) $key, 'value' => self::value($item)];
            }

            return ['kvlistValue' => ['values' => $pairs]];
        }

        return match (true) {
            \is_string($value) => ['stringValue' => self::text($value, $maxBytes)],
            \is_int($value) => ['intValue' => (string) $value],
            \is_bool($value) => ['boolValue' => $value],
            \is_float($value) => ['doubleValue' => $value],
            default => new \stdClass(),
        };
    }

    /** Valid UTF-8 of at most $maxBytes. An invalid byte grows when it is replaced, so that comes before the cut. */
    private static function text(string $value, int $maxBytes): string
    {
        $value = Bytes::truncate($value, $maxBytes);
        if (preg_match('//u', $value) !== 1) {
            $clean = json_decode(json_encode($value, self::JSON), false, 2, \JSON_THROW_ON_ERROR);
            $value = Bytes::truncate(\is_string($clean) ? $clean : '', $maxBytes);
        }

        return $value;
    }

    private static function now(): string
    {
        [$fraction, $seconds] = explode(' ', microtime());

        return $seconds.substr($fraction, 2, 6).'000';
    }

    private static function nanos(?\DateTimeInterface $time): ?string
    {
        $nanos = $time === null ? '' : ltrim($time->format('Uu').'000', '0');

        return $nanos !== '' && ctype_digit($nanos) ? $nanos : null;
    }
}
