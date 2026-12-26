<?php

declare(strict_types=1);

namespace Anibalealvarezs\KlaviyoApi\Enums;

enum AggregatedMeasurement: string
{
    case count = 'count';
    case unique = 'unique';
    case sum_value = 'sum_value';

    public static function fromName(string $name): ?self
    {
        return self::tryFrom($name);
    }

    public function getLabel(): string
    {
        return match ($this) {
            self::count => 'Count events',
            self::unique => 'Unique customers',
            self::sum_value => 'Sum Value',
        };
    }
}
