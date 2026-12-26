<?php

declare(strict_types=1);

namespace Anibalealvarezs\KlaviyoApi\Support;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Static, immutable-style builder for Klaviyo JSON:API filter expressions.
 */
final class KlaviyoFilter
{
    public static function equals(string $field, string|int|float|bool|DateTimeInterface $value): string
    {
        return sprintf('equals(%s,%s)', $field, self::formatValue($value));
    }

    public static function greaterThan(string $field, string|int|float|DateTimeInterface $value): string
    {
        return sprintf('greater-than(%s,%s)', $field, self::formatValue($value));
    }

    public static function greaterOrEqual(string $field, string|int|float|DateTimeInterface $value): string
    {
        return sprintf('greater-or-equal(%s,%s)', $field, self::formatValue($value));
    }

    public static function lessThan(string $field, string|int|float|DateTimeInterface $value): string
    {
        return sprintf('less-than(%s,%s)', $field, self::formatValue($value));
    }

    public static function lessOrEqual(string $field, string|int|float|DateTimeInterface $value): string
    {
        return sprintf('less-or-equal(%s,%s)', $field, self::formatValue($value));
    }

    /**
     * @param array<int, string|int|float|bool|DateTimeInterface> $values
     */
    public static function any(string $field, array $values): string
    {
        if ($values === []) {
            throw new InvalidArgumentException('KlaviyoFilter::any() requires at least one value.');
        }

        $formatted = array_map(
            static fn (string|int|float|bool|DateTimeInterface $value): string => self::formatValue($value),
            array_values($values)
        );

        return sprintf('any(%s,[%s])', $field, implode(',', $formatted));
    }

    public static function contains(string $field, string $value): string
    {
        return sprintf('contains(%s,%s)', $field, self::formatValue($value));
    }

    /**
     * Joins filter expressions using Klaviyo's implicit AND comma separator.
     */
    public static function and(string ...$expressions): string
    {
        $filtered = array_values(array_filter(
            array_map('trim', $expressions),
            static fn (string $expr): bool => $expr !== ''
        ));

        return implode(',', $filtered);
    }

    public static function formatValue(string|int|float|bool|DateTimeInterface $value): string
    {
        if ($value instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($value)
                ->setTimezone(new DateTimeZone('UTC'))
                ->format('Y-m-d\TH:i:s\Z');
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        $escaped = str_replace(['\\', "'"], ['\\\\', "\\'"], $value);

        return "'" . $escaped . "'";
    }
}
