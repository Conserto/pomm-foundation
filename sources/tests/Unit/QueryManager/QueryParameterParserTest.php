<?php

declare(strict_types=1);

/*
 * This file is part of the PommProject/Foundation package.
 *
 * (c) Conserto
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace PommProject\Foundation\Tests\Unit\QueryManager;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PommProject\Foundation\Client\ClientInterface;
use PommProject\Foundation\Client\ClientPooler;
use PommProject\Foundation\Converter\ConverterHolder;
use PommProject\Foundation\Converter\ConverterPooler;
use PommProject\Foundation\Converter\PgString;
use PommProject\Foundation\Exception\FoundationException;
use PommProject\Foundation\Internal\ParameterTypes;
use PommProject\Foundation\Session\Session;
use PommProject\Foundation\Session\SessionBuilder;
use PommProject\Foundation\Tester\FoundationSessionTestCase;
use PommProject\Foundation\Tests\Fixture\QueryManager\QueryParameterParser;

/**
 * The type of a $* parameter is read as PostgreSQL reads it, else as 5.0 read it when only that name has a converter.
 */
#[CoversClass(ParameterTypes::class)]
final class QueryParameterParserTest extends FoundationSessionTestCase
{
    /**
     * An unquoted part is folded to lower case (ASCII letters only), a quoted part kept as written, quotes included; a
     * precision is dropped, each [] or [n] given as [].
     * The converters are registered as PostgreSQL or the Inspector report the names (int4, status, public."my type").
     *
     * @param list<string> $expected
     * @throws FoundationException
     */
    #[TestWith(['select $*::INT4', ['int4']])]
    #[TestWith(['select $*::INTEGER', ['integer']])]
    #[TestWith(['select $*::"_private".my_type, $*::"_private".my_type[]', ['"_private".my_type', '"_private".my_type[]']])]
    #[TestWith(['select $*::Int4, $*::PG_CATALOG.INT4', ['int4', 'pg_catalog.int4']])]
    #[TestWith(['select $*::Status', ['status']])]
    #[TestWith(['select $*::ÉTAT', ['État']])]
    #[TestWith(['select $*::"Status"', ['"Status"']])]
    #[TestWith(['select $*::"public"."Status"', ['"public"."Status"']])]
    #[TestWith(['select $*::public."my type", $*::PUBLIC."my.type"', ['public."my type"', 'public."my.type"']])]
    #[TestWith(['select $*::"say ""hi"""', ['"say ""hi"""']])]
    #[TestWith(['select $*::status$x', ['status$x']])]
    #[TestWith(['select $*::"a$b"', ['"a$b"']])]
    #[TestWith(['select $*::INT4[], $*::INT4[][]', ['int4[]', 'int4[][]']])]
    #[TestWith(['select $*::"Status"[], $*::_INT4, $*::_INT4[]', ['"Status"[]', '_int4', '_int4[]']])]
    #[TestWith(['select $*::numeric(10,2)[], $*::varchar(10)[], $*::numeric ( 10 , 2 )[], $*::NUMERIC(10)', ['numeric[]', 'varchar[]', 'numeric[]', 'numeric']])]
    #[TestWith(['select $*::INT4[3], $*::int4[3][3], $*::int4[][2], $*::Status(1)[]', ['int4[]', 'int4[][]', 'int4[][]', 'status[]']])]
    #[TestWith(['select $*::numeric(10,-2)[], $*::Status(Point, 4326)[], $*::NUMERIC(+5)', ['numeric[]', 'status[]', 'numeric']])]
    #[TestWith(["select $*::Status('x')[], $*::Status(1.5)[], $*::Status(-1e3)[], $*::Status('a$*::INT4')", ['status[]', 'status[]', 'status[]', 'status', 'int4']])]
    #[TestWith(['select $*::numeric(10,2) [], $*::INT4 [], $*::int4[ 3 ], $*::int4[] [ ]', ['numeric[]', 'int4[]', 'int4[]', 'int4[][]']])]
    public function testTypeAsPostgresqlReadsIt(string $sql, array $expected): void
    {
        self::assertSame($expected, $this->parser()->getParametersType($sql));
    }

    /**
     * Without converter for PostgreSQL's reading, the type is given as 5.0 read it: quotes removed, not folded, cut at
     * the first character other than a letter, a digit, '_', '.' or '"' (a space in quotes too).
     *
     * @param list<string> $expected
     * @throws FoundationException
     */
    #[TestWith(['select $*::Zstatus', ['Zstatus']])]
    #[TestWith(['select $*::NOPE, $*::Unknown[]', ['NOPE', 'Unknown[]']])]
    #[TestWith(['select $*::public."other type"', ['public.other']])]
    #[TestWith(['select $*::"x$y"', ['x']])]
    #[TestWith(['select $*::Public.Zstatus', ['Public.Zstatus']])]
    #[TestWith(['select $*::Ébauche, $*::INT4', ['', 'int4']])]
    public function testFormerNameWithoutConverterForPostgresqlReading(string $sql, array $expected): void
    {
        self::assertSame($expected, $this->parser()->getParametersType($sql));
    }

    /**
     * Text after '::' that is not a type name followed by the end of the type is read as 5.0 read it. A $* is always
     * another parameter, as orderParameters() numbers it: an unclosed quote stops there, and so does a name (INT4$*),
     * which PostgreSQL would read on ($1::INT4$2 is the type int4$2). numeric(10,2) gives numeric, timestamp with time
     * zone gives timestamp, which have a converter (PostgreSQL is not asked).
     *
     * @param list<string> $expected
     * @throws FoundationException
     */
    #[TestWith(['select $*::numeric(10,2), $*::timestamp with time zone', ['numeric', 'timestamp']])]
    #[TestWith(['select $*::a.b.c, $*::"a"b, $*::1abc, $*::Status.', ['a.b.c', 'ab', '1abc', 'Status.']])]
    #[TestWith(['select $*::"abc, $*::INT4 ", 1', ['abc', 'int4']])]
    #[TestWith(['select $*::"a$*::int4"', ['a', 'int4']])]
    #[TestWith(['select $*::INT4$*::INT4', ['int4', 'int4']])]
    #[TestWith(['select $*::int4[', ['int4']])]
    #[TestWith(['select $*::Status$x.a.b', ['Status']])]
    public function testOtherTextReadAsBefore(string $sql, array $expected): void
    {
        self::assertSame($expected, $this->parser()->getParametersType($sql));
    }

    /**
     * A type of several words ending with [] after an unquoted name without schema, as SQL's keywords are, is marked
     * by PATTERN (<incomplete>) and asked to PostgreSQL, though its first word has a converter: it reads the type, or
     * the words as the rest of the query (a CAST to an array type). Not after a subscript ([1]) or another name.
     *
     * @throws FoundationException|\ReflectionException
     */
    public function testTypeOfSeveralWordsEndingWithBrackets(): void
    {
        $sql = 'select $*::TIMESTAMP WITH TIME ZONE[], $*::Double Precision[], $*::character varying(10)[], '
            . '$*::Timestamp(3) with time zone[], $*::INTERVAL DAY TO SECOND(3)[], $*::TIMESTAMP WITH TIME ZONE [ ], '
            . '$*::TIMESTAMP WITH TIME ZONE[][], cast($*::TEXT as int4[]), $*::INT4 and arr[1], $*::INT4[] and arr[], '
            . 'cast($*::"Status" as text[]), cast($*::PG_CATALOG.INT4 as text[]), $*::Timestamp with time zone';

        self::assertSame(
            ['timestamptz[]', 'float8[]', 'varchar[]', 'timestamptz[]', 'interval[]', 'timestamptz[]', 'timestamptz[][]', 'text', 'int4', 'int4[]', '"Status"', 'pg_catalog.int4', 'timestamp'],
            $this->parser()->getParametersType($sql)
        );

        $pattern = new \ReflectionClassConstant(ParameterTypes::class, 'PATTERN')->getValue();
        self::assertIsString($pattern);
        preg_match_all(
            $pattern,
            $sql,
            $matches,
            PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL
        );
        self::assertSame(
            [true, true, true, true, true, true, true, true, false, false, false, false, false],
            array_map(fn (array $match): bool => $match['incomplete'] !== null, $matches)
        );
    }

    /**
     * A type read with a precision or a size, before [], reads differently from 5.0: without converter for its element
     * type, the type is given as 5.0 read it; without session, the session is asked and fails.
     *
     * @throws FoundationException
     */
    public function testPrecisionAndSizeReadDifferentlyFrom50(): void
    {
        self::assertSame(
            ['numeric', 'int4'],
            ParameterTypes::read('select $*::numeric(10,2)[], $*::int4[3]', fn (): ConverterHolder => new ConverterHolder())
        );

        foreach (['select $*::numeric(10,2)[]', 'select $*::int4[3]', 'select $*::int4 []'] as $sql) {
            try {
                new QueryParameterParser(null)->getParametersType($sql);
                self::fail('A FoundationException was expected.');
            } catch (FoundationException $exception) {
                self::assertSame('No session.', $exception->getMessage());
            }
        }
    }

    /**
     * An untyped parameter gives ''.
     *
     * @throws FoundationException
     */
    public function testUntypedParameters(): void
    {
        self::assertSame(
            ['', '', '', 'int4', ''],
            $this->parser()->getParametersType('select $*, $*::, $*::"", $*::int4, $*::[]')
        );
        self::assertSame([], $this->parser()->getParametersType('select 1'));
    }

    /**
     * Without a converter pooler to ask, the type is given as PostgreSQL reads it.
     *
     * @throws FoundationException
     */
    public function testPostgresqlReadingWithoutConverterPooler(): void
    {
        /** @var array{dsn: string} $configuration */
        $configuration = $GLOBALS['pomm_db1'];
        $session = new SessionBuilder($configuration)->buildSession();

        self::assertSame(['zstatus'], new QueryParameterParser($session)->getParametersType('select $*::Zstatus'));
    }

    /**
     * A pooler registered as converter that is not a ConverterPooler is not asked: the type is given as PostgreSQL
     * reads it.
     *
     * @throws FoundationException
     */
    public function testPostgresqlReadingWithAnotherConverterPooler(): void
    {
        $session = $this->buildSession();
        $session->registerClientPooler(new class () extends ClientPooler {
            public function getPoolerType(): string
            {
                return 'converter';
            }

            protected function createClient(string $identifier): ClientInterface
            {
                throw new \LogicException('Not asked.');
            }
        });

        self::assertSame(['zstatus'], new QueryParameterParser($session)->getParametersType('select $*::Zstatus'));
    }

    /**
     * Without session, the converters are needed only for a type 5.0 read otherwise: a parser without session still
     * reads the other ones, without asking PostgreSQL.
     *
     * @throws FoundationException
     */
    public function testSessionAskedOnlyWhenTheReadingsDiffer(): void
    {
        $parser = new QueryParameterParser(null);

        self::assertSame(['int4[]', 'public.my_type', ''], $parser->getParametersType('select $*::int4[], $*::public.my_type, $*'));
        // PostgreSQL is not asked either: the types are read as in 5.0.
        self::assertSame(['bigint', 'double'], $parser->getParametersType('select $*::bigint, $*::double precision'));

        $this->expectException(FoundationException::class);
        $parser->getParametersType('select $*::INT4');
    }

    /**
     * The converters are looked up once at most for a query, however many types read differently from 5.0.
     *
     * @throws FoundationException
     */
    public function testConvertersLookedUpOnce(): void
    {
        $calls = 0;
        $holder = $this->converterHolder($this->buildSession());
        $types = ParameterTypes::read('select $*::INT4, $*::Status, $*::"Status", $*::int4', function () use (&$calls, $holder): ConverterHolder {
            ++$calls;

            return $holder;
        });

        self::assertSame(['int4', 'status', '"Status"', 'int4'], $types);
        self::assertSame(1, $calls);
    }

    /**
     * A long name is read whole, without exhausting the PCRE stack; a query PCRE fails to read raises an exception
     * instead of dropping the types of the next parameters.
     *
     * @throws FoundationException
     */
    public function testLongNamesAndPcreFailure(): void
    {
        $parser = $this->parser();
        $name = str_repeat('A', 100000);

        self::assertSame([$name, 'int4'], $parser->getParametersType(sprintf('select $*::%s, $*::INT4', $name)));
        self::assertSame([strtolower($name), 'int4'], $parser->getParametersType(sprintf('select $*::"%s, $*::INT4', strtolower($name))));

        $limit = ini_set('pcre.backtrack_limit', '10');

        try {
            $this->expectException(FoundationException::class);
            $this->expectExceptionMessage('Cannot read the parameter types of the query: Backtrack limit exhausted.');
            $parser->getParametersType(sprintf('select $*::"%s", $*::INT4', str_repeat('a""', 100)));
        } finally {
            ini_set('pcre.backtrack_limit', (string) $limit);
        }
    }

    protected function initializeSession(Session $session): void
    {
        $this->converterHolder($session)->registerConverter(
            'Test',
            new PgString(),
            ['status', 'État', 'Status', 'public.Status', 'Zstatus', 'Public.Zstatus', '"_private".my_type', 'public."my type"', 'public."my.type"', '"say ""hi"""', 'status$x', 'a$b']
        );
    }

    /** @throws FoundationException */
    private function parser(): QueryParameterParser
    {
        return new QueryParameterParser($this->buildSession());
    }

    /** @throws FoundationException */
    private function converterHolder(Session $session): ConverterHolder
    {
        $pooler = $session->getPoolerForType('converter');
        self::assertInstanceOf(ConverterPooler::class, $pooler);

        return $pooler->getConverterHolder();
    }
}
