<?php

declare(strict_types=1);

namespace Tests\Support;

use Anibalealvarezs\KlaviyoApi\Support\KlaviyoFilter;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class KlaviyoFilterTest extends TestCase
{
    public function testQuotesAndEscapesStrings(): void
    {
        $this->assertSame("equals(name,'O\\'Reilly\\\\Books')", KlaviyoFilter::equals('name', "O'Reilly\\Books"));
        $this->assertSame("contains(name,'Summer')", KlaviyoFilter::contains('name', 'Summer'));
    }

    public function testFormatsDateTimesAsUnquotedUtcIso8601(): void
    {
        $dt = new DateTimeImmutable('2026-06-15 10:30:00', new DateTimeZone('America/New_York'));
        $this->assertSame('greater-or-equal(datetime,2026-06-15T14:30:00Z)', KlaviyoFilter::greaterOrEqual('datetime', $dt));
        $this->assertSame('less-than(datetime,2026-06-15T14:30:00Z)', KlaviyoFilter::lessThan('datetime', $dt));
        $this->assertSame('greater-than(datetime,2026-06-15T14:30:00Z)', KlaviyoFilter::greaterThan('datetime', $dt));
        $this->assertSame('less-or-equal(datetime,2026-06-15T14:30:00Z)', KlaviyoFilter::lessOrEqual('datetime', $dt));
    }

    public function testFormatsBooleansAndNumbers(): void
    {
        $this->assertSame('equals(active,true)', KlaviyoFilter::equals('active', true));
        $this->assertSame('equals(active,false)', KlaviyoFilter::equals('active', false));
        $this->assertSame('equals(value,42)', KlaviyoFilter::equals('value', 42));
        $this->assertSame('greater-than(value,9.5)', KlaviyoFilter::greaterThan('value', 9.5));
    }

    public function testAnyAndAndJoin(): void
    {
        $this->assertSame("any(id,['A','B'])", KlaviyoFilter::any('id', ['A', 'B']));
        $this->assertSame(
            "equals(messages.channel,'email'),greater-or-equal(created_at,2026-01-01T00:00:00Z)",
            KlaviyoFilter::and(
                KlaviyoFilter::equals('messages.channel', 'email'),
                '',
                KlaviyoFilter::greaterOrEqual('created_at', new DateTimeImmutable('2026-01-01T00:00:00Z'))
            )
        );
    }

    public function testAnyThrowsOnEmptyValues(): void
    {
        $this->expectException(InvalidArgumentException::class);
        KlaviyoFilter::any('id', []);
    }
}
