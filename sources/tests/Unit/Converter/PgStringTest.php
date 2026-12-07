<?php

/*
 * This file is part of the PommProject/Foundation package.
 *
 * (c) 2014 - 2015 Grégoire HUBERT <hubert.greg@gmail.com>
 * (c) Conserto
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace PommProject\Foundation\Tests\Unit\Converter;

use PHPUnit\Framework\Attributes\CoversClass;
use PommProject\Foundation\Converter\ConverterClient;
use PommProject\Foundation\Converter\PgArray;
use PommProject\Foundation\Converter\PgString;
use PommProject\Foundation\Exception\ConverterException;
use PommProject\Foundation\Exception\FoundationException;
use PommProject\Foundation\Tests\Fixture\Enum\BackedEnum;
use PommProject\Foundation\Tests\Fixture\Enum\IntBackedEnum;
use PommProject\Foundation\Tests\Fixture\Enum\UnitEnum;

#[CoversClass(PgString::class)]
final class PgStringTest extends BaseConverterTestCase
{
    /**
     * @throws FoundationException
     */
    public function testFromPg(): void
    {
        $session = $this->buildSession();
        $converter = new PgString();
        // fromPg is a passthrough for text types: whatever Postgres emitted should come
        // back byte-for-byte, including embedded backslashes, single quotes and CRs.
        $string = <<<_
            \\" ''\r
            _;

        self::assertSame("\\\" ''\r", $converter->fromPg($string, 'text', $session));
        self::assertNull($converter->fromPg(null, 'text', $session));
        self::assertSame(' ', $converter->fromPg(' ', 'text', $session));
        self::assertSame('', $converter->fromPg('', 'text', $session));
    }

    /**
     * @throws FoundationException
     */
    public function testToPg(): void
    {
        $session = $this->buildSession();
        $converter = new PgString();
        $string = <<<_
            \\"	!'
            _;

        self::assertSame("varchar  E'\\\\\"\t!'''", $converter->toPg($string, 'varchar', $session));
        self::assertSame('NULL::varchar', $converter->toPg(null, 'varchar', $session));
        self::assertSame("bpchar ''", $converter->toPg('', 'bpchar', $session));
        self::assertSame("inet '10.2.3.4'", $converter->toPg('10.2.3.4', 'inet', $session));
        self::assertSame("varchar 'a'", $converter->toPg(BackedEnum::A, 'varchar', $session));
        self::assertSame("varchar 'Active'", $converter->toPg(UnitEnum::Active, 'varchar', $session));

        try {
            $converter->toPg(IntBackedEnum::TWO, 'varchar', $session);
            self::fail('Expected FoundationException was not thrown.');
        } catch (FoundationException $e) {
            self::assertSame(
                sprintf("Enum '%s' is not compatible with Pg type 'varchar'.", IntBackedEnum::class),
                $e->getMessage()
            );
        }
    }

    /**
     * PostgreSQL's internal "char" type, as the Inspector reports it, finds PgString, registered under char, its name
     * in pg_type: its values and arrays are written under that name; results, which libpq names char and _char, are
     * read too.
     *
     * @throws FoundationException
     */
    public function testInternalCharType(): void
    {
        $session = $this->buildSession();

        $char = $session->getClientUsingPooler('converter', '"char"');
        self::assertInstanceOf(ConverterClient::class, $char);

        self::assertSame("\"char\" 'x'", $char->toPg('x'));
        // PgArray looks up the converter of its element type, "char".
        self::assertSame("ARRAY[\"char\" 'p',\"char\" 'q']::\"char\"[]", new PgArray()->toPg(['p', 'q'], '"char"[]', $session));
        self::assertSame(
            ['t' => '"char"', 'c' => 'x', 'a' => ['p', 'q'], 'f' => 'z', 'fa' => ['p', 'q']],
            $session->getQueryManager()->query(
                'select pg_catalog.pg_typeof($*::"char")::text as t, $*::"char" as c, $*::"char"[] as a, '
                . '\'z\'::"char" as f, array[\'p\', \'q\']::"char"[] as fa',
                ['x', 'x', ['p', 'q']]
            )->current()
        );
    }

    /**
     * @throws FoundationException
     */
    public function testToPgStandardFormat(): void
    {
        $session = $this->buildSession();
        $converter = new PgString();
        $string = <<<_
            \\"\t!'\n
            _;

        self::assertSame($string, $converter->toPgStandardFormat($string, 'varchar', $session));
        self::assertNull($converter->toPgStandardFormat(null, 'varchar', $session));
        self::assertSame('', $converter->toPgStandardFormat('', 'bpchar', $session));
        self::assertSame('10.2.3.4', $converter->toPgStandardFormat('10.2.3.4', 'inet', $session));
        self::assertSame('a', $converter->toPgStandardFormat(BackedEnum::A, 'varchar', $session));
        self::assertSame('Active', $converter->toPgStandardFormat(UnitEnum::Active, 'varchar', $session));

        try {
            $converter->toPgStandardFormat(IntBackedEnum::TWO, 'varchar', $session);
            self::fail('Expected FoundationException was not thrown.');
        } catch (FoundationException $e) {
            self::assertSame(
                sprintf("Enum '%s' is not compatible with Pg type 'varchar'.", IntBackedEnum::class),
                $e->getMessage()
            );
        }
    }

    /**
     * Scalars are converted as before; values that used to raise a TypeError raise a ConverterException.
     *
     * @throws FoundationException
     */
    public function testNonStringValues(): void
    {
        $session = $this->buildSession();
        $converter = new PgString();

        self::assertSame('42', $converter->toPgStandardFormat(42, 'text', $session));
        self::assertSame('1', $converter->toPgStandardFormat(true, 'text', $session));
        self::assertSame("text '1.5'", $converter->toPg(1.5, 'text', $session));

        $this->expectException(ConverterException::class);
        $this->expectExceptionMessage("Cannot convert a 'array' value to a string.");
        $converter->toPg([1], 'text', $session);
    }
}
