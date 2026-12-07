<?php

declare(strict_types=1);

/*
 * This file is part of PommProject's Foundation package.
 *
 * (c) 2014 - 2015 Grégoire HUBERT <hubert.greg@gmail.com>
 * (c) Conserto
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace PommProject\Foundation\Tests\Unit\Converter;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PommProject\Foundation\Converter\PgTimestamp;
use PommProject\Foundation\Exception\ConverterException;
use PommProject\Foundation\Exception\FoundationException;
use PommProject\Foundation\Exception\SqlException;

#[CoversClass(PgTimestamp::class)]
final class PgTimestampTest extends BaseConverterTestCase
{
    private const string PG_TS = '2014-09-27 18:51:35.678406+00';
    private const string PG_STANDARD = '2014-09-27 18:51:35.678406+00:00';

    /**
     * @throws FoundationException
     */
    public function testFromPg(): void
    {
        $session = $this->buildSession();
        $converter = new PgTimestamp();

        $date = $converter->fromPg(self::PG_TS, 'timestamptz', $session);
        self::assertInstanceOf(\DateTime::class, $date);
        self::assertSame('2014-09-27 18:51:35.678406', $date->format('Y-m-d H:i:s.u'));

        self::assertNull($converter->fromPg(null, 'timestamptz', $session));
    }

    /**
     * @throws FoundationException
     */
    public function testToPg(): void
    {
        $session = $this->buildSession();
        $converter = new PgTimestamp();

        self::assertSame(
            sprintf("timestamptz '%s'", self::PG_STANDARD),
            $converter->toPg(new \DateTime(self::PG_TS), 'timestamptz', $session)
        );
        self::assertSame(
            sprintf("timestamptz '%s'", self::PG_STANDARD),
            $converter->toPg(new \DateTimeImmutable(self::PG_TS), 'timestamptz', $session)
        );
        self::assertSame('NULL::timestamptz', $converter->toPg(null, 'timestamptz', $session));
    }

    /**
     * @throws FoundationException
     */
    public function testToPgStandardFormat(): void
    {
        $session = $this->buildSession();
        $converter = new PgTimestamp();
        $dateTime = new \DateTime(self::PG_TS);
        $dateTimeImmutable = new \DateTimeImmutable(self::PG_TS);

        self::assertSame(
            self::PG_STANDARD,
            $converter->toPgStandardFormat($dateTime, 'timestamptz', $session)
        );
        self::assertSame(
            self::PG_STANDARD,
            $converter->toPgStandardFormat($dateTimeImmutable, 'timestamptz', $session)
        );
        self::assertNull($converter->toPgStandardFormat(null, 'timestamptz', $session));

        $roundTripMutable = $this->sendToPostgres($dateTime, 'timestamptz', $session);
        self::assertInstanceOf(\DateTime::class, $roundTripMutable);
        self::assertEquals($dateTime, $roundTripMutable);

        $roundTripImmutable = $this->sendToPostgres($dateTimeImmutable, 'timestamptz', $session);
        self::assertInstanceOf(\DateTime::class, $roundTripImmutable);
        self::assertEquals($dateTimeImmutable, $roundTripImmutable);
    }

    /**
     * A time with time zone is written as a timestamp, whose date PostgreSQL ignores, as a literal, a parameter or in
     * an array, and read as a DateTime of that time and offset.
     *
     * @throws FoundationException
     */
    public function testTimeWithTimeZone(): void
    {
        $session = $this->buildSession();

        $written = new \DateTimeImmutable('2024-01-02 03:04:05.123+02:00');
        $time = $this->sendToPostgres($written, 'timetz', $session);
        self::assertInstanceOf(\DateTime::class, $time);
        self::assertSame('03:04:05.123000+02:00', $time->format('H:i:s.uP'));

        $qualified = $this->sendToPostgres($written, 'pg_catalog.timetz', $session);
        self::assertInstanceOf(\DateTime::class, $qualified);
        self::assertSame('03:04:05.123000+02:00', $qualified->format('H:i:s.uP'));

        $times = $this->sendToPostgres([$written, null], 'timetz[]', $session);
        self::assertIsArray($times);
        self::assertInstanceOf(\DateTime::class, $times[0]);
        self::assertSame('03:04:05.123000+02:00', $times[0]->format('H:i:s.uP'));
        self::assertNull($times[1]);

        $literal = new PgTimestamp()->toPg($written, 'timetz', $session);
        self::assertSame("timetz '2024-01-02 03:04:05.123000+02:00'", $literal);
        $read = $session->getQueryManager()->query(sprintf('select %s::text as t', $literal))->current();
        self::assertSame(['t' => '03:04:05.123+02'], $read);

        $result = $session->getQueryManager()
            ->query("select '23:59:59-05'::timetz as one, null::timetz as none, array['00:00:01+00']::timetz[] as many")
            ->current();
        self::assertInstanceOf(\DateTime::class, $result['one']);
        self::assertSame('23:59:59-05:00', $result['one']->format('H:i:sP'));
        self::assertNull($result['none']);
        self::assertIsArray($result['many']);
        self::assertInstanceOf(\DateTime::class, $result['many'][0]);
        self::assertSame('00:00:01+00:00', $result['many'][0]->format('H:i:sP'));
    }

    /**
     * The UTC offset is written with its seconds when it has some (PHP's 'P' format drops them), unchanged otherwise,
     * for a fixed offset or a named time zone at a local mean time; PostgreSQL reads the same instant from the literal
     * and from the parameter.
     *
     * @throws FoundationException
     */
    #[TestWith(['2024-01-02 03:04:05.123456+05:30:15', null, '2024-01-02 03:04:05.123456+05:30:15'])]
    #[TestWith(['2024-01-02 03:04:05.123456-05:30:15', null, '2024-01-02 03:04:05.123456-05:30:15'])]
    #[TestWith(['2024-01-02 03:04:05.123456-00:00:15', null, '2024-01-02 03:04:05.123456-00:00:15'])]
    #[TestWith(['1900-01-01 00:00:00', 'Europe/Paris', '1900-01-01 00:00:00.000000+00:09:21'])]
    #[TestWith(['1800-01-01 00:00:00', 'America/New_York', '1800-01-01 00:00:00.000000-04:56:02'])]
    #[TestWith(['2024-01-02 03:04:05.123456+05:30', null, '2024-01-02 03:04:05.123456+05:30'])]
    #[TestWith(['2024-01-02 03:04:05.123456-03:00', null, '2024-01-02 03:04:05.123456-03:00'])]
    #[TestWith(['2024-01-02 03:04:05.123456Z', null, '2024-01-02 03:04:05.123456+00:00'])]
    #[TestWith(['2024-07-01 12:00:00', 'Europe/Paris', '2024-07-01 12:00:00.000000+02:00'])]
    public function testWritesOffsetSeconds(string $input, ?string $zone, string $expected): void
    {
        $session = $this->buildSession();
        $converter = new PgTimestamp();
        $date = new \DateTimeImmutable($input, $zone === null ? null : new \DateTimeZone($zone));

        self::assertSame($expected, $converter->toPgStandardFormat($date, 'timestamptz', $session));
        $literal = $converter->toPg($date, 'timestamptz', $session);
        self::assertSame(sprintf("timestamptz '%s'", $expected), $literal);

        $fromParameter = $this->sendToPostgres($date, 'timestamptz', $session);
        self::assertInstanceOf(\DateTime::class, $fromParameter);
        self::assertSame($date->format('U.u'), $fromParameter->format('U.u'));

        $fromLiteral = $session->getQueryManager()->query(sprintf('select %s as v', $literal))->current()['v'] ?? null;
        self::assertInstanceOf(\DateTime::class, $fromLiteral);
        self::assertSame($date->format('U.u'), $fromLiteral->format('U.u'));
    }

    /**
     * The types without a time zone, also converted by PgTimestamp, accept an offset with seconds and keep the local
     * date and time.
     *
     * @throws FoundationException
     */
    #[TestWith(['timestamp', '1900-01-01 12:34:56.5'])]
    #[TestWith(['date', '1900-01-01'])]
    #[TestWith(['time', '12:34:56.5'])]
    public function testWritesOffsetSecondsToLocalTypes(string $type, string $expected): void
    {
        $session = $this->buildSession();
        $converter = new PgTimestamp();
        $date = new \DateTimeImmutable('1900-01-01 12:34:56.5', new \DateTimeZone('Europe/Paris'));

        $fromParameter = $session->getQueryManager()
            ->query(sprintf('select $*::%s::text as v', $type), [$date])
            ->current()['v'] ?? null;
        self::assertSame($expected, $fromParameter);

        $fromLiteral = $session->getQueryManager()
            ->query(sprintf('select %s::text as v', $converter->toPg($date, $type, $session)))
            ->current()['v'] ?? null;
        self::assertSame($expected, $fromLiteral);
    }

    /**
     * A time with time zone keeps the offset seconds it is written with, as a parameter or a literal, and is read
     * back with them.
     *
     * @throws FoundationException
     */
    public function testWritesOffsetSecondsToTimeWithTimeZone(): void
    {
        $session = $this->buildSession();
        $date = new \DateTimeImmutable('1900-01-01 12:34:56.5', new \DateTimeZone('Europe/Paris'));

        $fromParameter = $session->getQueryManager()
            ->query('select $*::timetz::text as v, $*::timetz as t', [$date, $date])
            ->current();
        self::assertSame('12:34:56.5+00:09:21', $fromParameter['v'] ?? null);
        self::assertInstanceOf(\DateTime::class, $fromParameter['t']);
        self::assertSame(561, $fromParameter['t']->getOffset());
        self::assertSame('12:34:56.500000', $fromParameter['t']->format('H:i:s.u'));

        $fromLiteral = $session->getQueryManager()
            ->query(sprintf('select %s::text as v', new PgTimestamp()->toPg($date, 'timetz', $session)))
            ->current()['v'] ?? null;
        self::assertSame('12:34:56.5+00:09:21', $fromLiteral);
    }

    /**
     * A time zone with a local mean time offset ('+00:09:21' in Europe/Paris until 1911): a timestamptz read from
     * PostgreSQL is written back as the same instant, not 21 seconds off.
     *
     * @throws FoundationException
     */
    public function testRoundTripsLocalMeanTime(): void
    {
        $session = $this->buildSession();
        $session->getConnection()->executeAnonymousQuery("set time zone 'Europe/Paris'");
        $converter = new PgTimestamp();

        $date = $session->getQueryManager()
            ->query("select '1900-01-01 00:00:00'::timestamptz as v")
            ->current()['v'] ?? null;
        self::assertInstanceOf(\DateTime::class, $date);
        self::assertSame(561, $date->getOffset());

        $fromParameter = $session->getQueryManager()
            ->query('select $*::timestamptz::text as v', [$date])
            ->current()['v'] ?? null;
        self::assertSame('1900-01-01 00:00:00+00:09:21', $fromParameter);

        $fromLiteral = $session->getQueryManager()
            ->query(sprintf('select %s::text as v', $converter->toPg($date, 'timestamptz', $session)))
            ->current()['v'] ?? null;
        self::assertSame('1900-01-01 00:00:00+00:09:21', $fromLiteral);
    }

    /**
     * 'infinity' has no DateTime equivalent: a ConverterException instead of PHP's DateMalformedStringException.
     *
     * @throws FoundationException
     */
    public function testInfinityFromPostgres(): void
    {
        $session = $this->buildSession();

        $this->expectException(ConverterException::class);
        $this->expectExceptionMessage("Cannot convert PostgreSQL value 'infinity' to a DateTime.");
        $session->getQueryManager()->query("select 'infinity'::timestamp as v")->current();
    }

    /**
     * Strings are passed unchanged, PostgreSQL reads them by its own rules.
     *
     * @throws FoundationException
     */
    #[TestWith(['2024-01-02', 'date', '2024-01-02'])]
    #[TestWith(['2024-01-02 12:00:00+02:00', 'timestamptz', '2024-01-02'])]
    #[TestWith(['19940623', 'date', '1994-06-23'])]
    #[TestWith(['2050/03/29', 'date', '2050-03-29'])]
    #[TestWith(['epoch', 'date', '1970-01-01'])]
    public function testPostgresReadsDates(string $input, string $type, string $day): void
    {
        $session = $this->buildSession();

        self::assertSame($input, new PgTimestamp()->toPgStandardFormat($input, $type, $session));
        $date = $this->sendToPostgres($input, $type, $session);
        self::assertInstanceOf(\DateTimeInterface::class, $date);
        self::assertSame($day, $date->format('Y-m-d'));
    }

    /**
     * Values PHP used to silently turn into "now" or another date are rejected by PostgreSQL.
     *
     * @throws FoundationException
     */
    #[TestWith([''])]
    #[TestWith(['2024-02-30'])]
    #[TestWith(['+1 day'])]
    #[TestWith(['t'])]
    #[TestWith(['12.7'])]
    #[TestWith(['32-13-25'])]
    #[TestWith(['03:04:05'])]
    public function testPostgresRejectsInvalidDates(string $input): void
    {
        $this->expectException(SqlException::class);
        $this->sendToPostgres($input, 'date', $this->buildSession());
    }

    /**
     * Booleans and numbers (PostgreSQL does not store them into a date column; false used to become now), arrays and
     * non DateTime objects are rejected before reaching PostgreSQL.
     *
     * @throws FoundationException
     */
    public function testRejectsBooleansAndNumbers(): void
    {
        $session = $this->buildSession();
        $converter = new PgTimestamp();

        foreach ([false, true, 20240101, 1.5, NAN, ['2024-01-02'], new \stdClass()] as $input) {
            try {
                $converter->toPgStandardFormat($input, 'date', $session);
                self::fail(sprintf("A ConverterException was expected for a '%s' value.", get_debug_type($input)));
            } catch (ConverterException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /**
     * A DateTime with __toString() (Carbon...) is Stringable: it is still formatted, its string form could lose the
     * time zone or the microseconds.
     *
     * @throws FoundationException
     */
    public function testFormatsStringableDateTime(): void
    {
        $date = new class ('2024-01-02 03:04:05.123456+09:00') extends \DateTime {
            public function __toString(): string
            {
                return $this->format('Y-m-d H:i:s');
            }
        };

        self::assertSame(
            '2024-01-02 03:04:05.123456+09:00',
            new PgTimestamp()->toPgStandardFormat($date, 'timestamptz', $this->buildSession())
        );
    }
}
