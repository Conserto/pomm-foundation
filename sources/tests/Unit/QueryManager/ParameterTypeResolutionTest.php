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
use PommProject\Foundation\Converter\ConverterClient;
use PommProject\Foundation\Converter\ConverterPooler;
use PommProject\Foundation\Converter\PgString;
use PommProject\Foundation\Exception\ConnectionException;
use PommProject\Foundation\Exception\ConverterException;
use PommProject\Foundation\Exception\FoundationException;
use PommProject\Foundation\Exception\SqlException;
use PommProject\Foundation\Internal\ParameterTypes;
use PommProject\Foundation\Internal\TypeCatalog;
use PommProject\Foundation\Session\Connection;
use PommProject\Foundation\Session\ResultHandler;
use PommProject\Foundation\Session\Session;
use PommProject\Foundation\Tester\FoundationSessionTestCase;
use PommProject\Foundation\Tests\Fixture\QueryManager\QueryParameterParser;

/**
 * A $*::type no converter is registered for, under either reading, is asked to PostgreSQL: SQL's aliases and types of
 * several words. A type with a converter asks nothing.
 */
#[CoversClass(ParameterTypes::class)]
#[CoversClass(TypeCatalog::class)]
final class ParameterTypeResolutionTest extends FoundationSessionTestCase
{
    /**
     * The type PostgreSQL reads, the longest words first: character varying is varchar, not bpchar (character); text
     * past the type raises an error, and the shorter words are asked.
     *
     * @param list<string> $expected
     * @throws FoundationException|\ReflectionException
     */
    #[TestWith(['select $*::bigint, $*::BIGINT, $*::double precision', ['int8', 'int8', 'float8']])]
    #[TestWith(['select $*::double precision[], $*::double precision[][]', ['float8[]', 'float8[][]']])]
    #[TestWith(['select $*::character varying(10), $*::character varying', ['varchar', 'varchar']])]
    #[TestWith(['select $*::double precision as x, $*::bigint' . "\n" . 'from t', ['float8', 'int8']])]
    #[TestWith(['select $*::bigint array, $*::bigint[3], $*::bigint [3][]', ['int8[]', 'int8[]', 'int8[][]']])]
    #[TestWith(['select $*::"a$*::INT4"', ['a', 'int4']])]
    public function testTypeAskedToPostgresql(string $sql, array $expected): void
    {
        $this->forgetFoundTypes();

        self::assertSame($expected, $this->parser()->getParametersType($sql));
    }

    /**
     * The values are converted by the converter of the type PostgreSQL reads.
     *
     * @throws FoundationException|\ReflectionException
     */
    public function testValuesConverted(): void
    {
        $this->forgetFoundTypes();

        self::assertSame(
            ['a' => 5, 'b' => 6, 'c' => 1.5, 'd' => [1.5, 2.5], 'e' => [[1.5], [2.5]], 'f' => 'abc', 'g' => 'x'],
            $this->buildSession()->getQueryManager()->query(
                'select $*::bigint as a, $*::BIGINT as b, $*::double precision as c, $*::double precision[] as d, '
                . '$*::double precision[][] as e, $*::character varying(10) as f, $*::text as g',
                [5, 6, 1.5, [1.5, 2.5], [[1.5], [2.5]], 'abc', 'x']
            )->current()
        );
    }

    /**
     * A type of several words ending with [] is asked, though its first word has a converter: timestamp with time
     * zone[] is converted as timestamptz[], where the timestamp converter was given the PHP array.
     *
     * @throws FoundationException|\ReflectionException|\Exception
     */
    public function testTypeOfSeveralWordsEndingWithBrackets(): void
    {
        $this->forgetFoundTypes();
        $session = $this->buildSession();
        $session->getConnection()->executeAnonymousQuery("set time zone 'UTC'");
        $row = $session->getQueryManager()->query(
            'select $*::timestamp with time zone[] as v',
            [[new \DateTimeImmutable('2020-01-01 10:00:00+05:00'), new \DateTimeImmutable('2020-01-02 10:00:00+01:00')]]
        )->current();

        self::assertIsArray($row['v']);
        self::assertSame(
            ['2020-01-01T05:00:00+00:00', '2020-01-02T09:00:00+00:00'],
            array_map(fn (mixed $value): string => $value instanceof \DateTimeInterface ? $value->format(\DATE_ATOM) : '', $row['v'])
        );
    }

    /**
     * Words PostgreSQL reads as the rest of the query after a type with a converter keep that type: an SQL alias is
     * not replaced by the type PostgreSQL names (integer by int4), as it is not outside a CAST.
     *
     * @throws FoundationException|\ReflectionException
     */
    public function testCastKeepsTheTypeWithAConverter(): void
    {
        $this->forgetFoundTypes();
        $session = $this->buildSession();
        $statements = $this->statements($session, function () use ($session): void {
            self::assertSame(
                ['integer', 'float'],
                $this->parser($session)->getParametersType('select cast($*::INTEGER as text[]), cast($*::float as text[])')
            );
        });

        self::assertContains("to_regtype('INTEGER')", $statements);
    }

    /**
     * A name PostgreSQL refuses for its bytes (an invalid UTF-8 sequence, a data exception) is skipped, in a
     * transaction too, which stays usable, without a savepoint left.
     *
     * @throws FoundationException|\ReflectionException
     */
    public function testNameWithInvalidBytes(): void
    {
        $this->forgetFoundTypes();
        $session = $this->buildSession();
        $connection = $session->getConnection();
        $connection->executeAnonymousQuery('begin');

        try {
            self::assertSame(["nope"], $this->parser($session)->getParametersType("select \$*::nope\xFF"));
            self::assertSame(\PGSQL_TRANSACTION_INTRANS, $connection->getTransactionStatus());
            $connection->executeAnonymousQuery('release savepoint pomm_find_type');
            self::fail('No savepoint was expected.');
        } catch (SqlException $exception) {
            self::assertSame('3B001', $exception->getSQLErrorState());
        } finally {
            $connection->executeAnonymousQuery('rollback');
        }
    }

    /**
     * A type of several words ending with [] that PostgreSQL reads as a type without converter is asked, then read as
     * before, its first word.
     *
     * @throws FoundationException|\ReflectionException
     */
    public function testTypeOfSeveralWordsWithoutConverter(): void
    {
        $this->forgetFoundTypes();
        $session = $this->buildSession();
        // bit has no converter of its own: one is registered for it, none for bit varying (varbit) nor its array.
        $converterPooler = $session->getPoolerForType('converter');
        self::assertInstanceOf(ConverterPooler::class, $converterPooler);
        $converterPooler->getConverterHolder()->registerConverter('Bit', new PgString(), ['bit']);

        $statements = $this->statements($session, function () use ($session): void {
            self::assertSame(['bit'], $this->parser($session)->getParametersType('select $*::bit varying[]'));
        });

        self::assertContains("to_regtype('bit varying[]')", $statements);
    }

    /**
     * Words taken for a type of several words that PostgreSQL reads as the rest of the query (a CAST to an array type)
     * change nothing: the type is the first word's. They are asked the first time only.
     *
     * @throws FoundationException|\ReflectionException
     */
    public function testCastToAnArrayType(): void
    {
        $this->forgetFoundTypes();
        $session = $this->buildSession();
        $query = fn (): array => array_values(array_filter(
            $this->statements($session, function () use ($session): void {
                self::assertSame(['v' => [1, 2]], $session->getQueryManager()->query('select cast($*::TEXT as int4[]) as v', ['{1,2}'])->current());
            }),
            fn (string $statement): bool => str_starts_with($statement, 'to_regtype(')
        ));

        self::assertSame(
            ["to_regtype('TEXT as int4[]')", "to_regtype('TEXT as int4')", "to_regtype('TEXT as')", "to_regtype('TEXT')"],
            $query()
        );
        self::assertSame(['text'], $this->parser($session)->getParametersType('select cast($*::TEXT as int4[]) as v'));
        self::assertSame([], $query());
    }

    /**
     * timestamp(3) with time zone is read as timestamp, as before: its converter sends the offset, PostgreSQL casts
     * the value to timestamptz.
     *
     * @throws FoundationException|\Exception
     */
    public function testTimestampWithTimeZoneUnchanged(): void
    {
        $session = $this->buildSession();
        $session->getConnection()->executeAnonymousQuery("set time zone 'UTC'");
        $row = $session->getQueryManager()
            ->query('select $*::timestamp(3) with time zone as v', [new \DateTimeImmutable('2020-01-01 10:00:00+05:00')])
            ->current();

        self::assertInstanceOf(\DateTimeInterface::class, $row['v']);
        self::assertSame('2020-01-01T05:00:00+00:00', $row['v']->format(\DATE_ATOM));
    }

    /**
     * A type with a converter asks nothing: the query is the only statement sent.
     *
     * @throws FoundationException|\ReflectionException
     */
    public function testTypeWithConverterAsksNothing(): void
    {
        $this->forgetFoundTypes();
        $session = $this->buildSession();
        $sql = 'select $*::int4 as a, $*::INT4 as b, $*::text as label, $*::timestamp(3) with time zone as c, '
            . '$*::numeric(10,2) as d, $*::_int4 as e, $* as f, $*::numeric(10,2)[] as g, $*::int4[3] as h, '
            . '$*::INT4 + (array[1])[1] as i, $*::INT4[] || array[]::int4[] as j';

        $statements = $this->statements($session, function () use ($session, $sql): void {
            $session->getQueryManager()
                ->query($sql, [1, 2, 'x', new \DateTimeImmutable('2020-01-01'), 1.5, [1], 'y', [1.5], [1], 1, [1]])
                ->current();
        });

        self::assertSame([$this->ordered($sql)], $statements);
    }

    /**
     * In a transaction, each candidate is asked in a savepoint, rolled back to when it raises an error and released:
     * the transaction is still usable, and no savepoint is left.
     *
     * @throws FoundationException|\ReflectionException
     */
    public function testAskedInATransaction(): void
    {
        $this->forgetFoundTypes();
        $session = $this->buildSession();
        $connection = $session->getConnection();
        $connection->executeAnonymousQuery('begin; create temporary table resolution_rows (v int4); insert into resolution_rows values (1)');

        $statements = $this->statements($session, function () use ($session): void {
            self::assertSame(['v' => 1.5], $session->getQueryManager()->query('select $*::double precision as v', [1.5])->current());
        });

        self::assertSame(
            [
                'savepoint pomm_find_type',
                "to_regtype('double precision as v')",
                'rollback to savepoint pomm_find_type; release savepoint pomm_find_type',
                'savepoint pomm_find_type',
                "to_regtype('double precision as')",
                'rollback to savepoint pomm_find_type; release savepoint pomm_find_type',
                'savepoint pomm_find_type',
                "to_regtype('double precision')",
                'release savepoint pomm_find_type',
            ],
            array_values(array_filter($statements, fn (string $statement): bool => !str_starts_with($statement, 'select ')))
        );
        self::assertSame(\PGSQL_TRANSACTION_INTRANS, $connection->getTransactionStatus());
        self::assertSame(['count' => 1], $session->getQueryManager()->query('select count(*)::int4 as count from resolution_rows')->current());

        try {
            $connection->executeAnonymousQuery('release savepoint pomm_find_type');
            self::fail('No savepoint was expected.');
        } catch (SqlException $exception) {
            self::assertSame('3B001', $exception->getSQLErrorState());
        } finally {
            $connection->executeAnonymousQuery('rollback');
        }
    }

    /**
     * In an aborted transaction, PostgreSQL is not asked: the query fails as before.
     *
     * @throws FoundationException|\ReflectionException
     */
    public function testNotAskedInAnAbortedTransaction(): void
    {
        $this->forgetFoundTypes();
        $session = $this->buildSession();
        $connection = $session->getConnection();
        $connection->executeAnonymousQuery('begin');

        try {
            $connection->executeAnonymousQuery('select 1/0');
        } catch (SqlException) {
        }

        $statements = $this->statements($session, function () use ($session): void {
            try {
                $session->getQueryManager()->query('select $*::bigint as v', [1]);
                self::fail('A ConverterException was expected.');
            } catch (ConverterException $exception) {
                self::assertSame("No converter registered for type 'bigint'.", $exception->getMessage());
            }
        });

        self::assertSame([], $statements);
        self::assertSame(\PGSQL_TRANSACTION_INERROR, $connection->getTransactionStatus());
        $connection->executeAnonymousQuery('rollback');
    }

    /**
     * A type PostgreSQL does not know, or one without converter, fails as before, naming the type as written.
     *
     * @throws FoundationException|\ReflectionException
     */
    #[TestWith(['select $*::nope as v', 'nope'])]
    #[TestWith(['select $*::PG_LSN as v', 'PG_LSN'])]
    public function testTypeWithoutConverter(string $sql, string $type): void
    {
        $this->forgetFoundTypes();
        $this->expectException(ConverterException::class);
        $this->expectExceptionMessage(sprintf("No converter registered for type '%s'.", $type));

        $this->buildSession()->getQueryManager()->query($sql, ['0/0']);
    }

    /**
     * A type found is kept per database: the same query, from this session or another one, asks nothing more. A type
     * not found is asked again: it may have been created since.
     *
     * @throws FoundationException|\ReflectionException
     */
    public function testTypeFoundKeptPerDatabase(): void
    {
        $this->forgetFoundTypes();
        $session = $this->buildSession();
        $ask = fn (Session $session, string $sql): array => array_values(array_filter(
            $this->statements($session, function () use ($session, $sql): void {
                $this->parser($session)->getParametersType($sql);
            }),
            fn (string $statement): bool => str_starts_with($statement, 'to_regtype(')
        ));

        self::assertSame(["to_regtype('bigint as x')", "to_regtype('bigint as')", "to_regtype('bigint')"], $ask($session, 'select $*::bigint as x'));
        self::assertSame([], $ask($session, 'select $*::bigint as x'));
        self::assertSame([], $ask($this->buildSession(), 'select $*::bigint as x'));
        self::assertSame(["to_regtype('nope')"], $ask($session, 'select $*::nope'));
        // The same type, in another query.
        self::assertSame(["to_regtype('nope')"], $ask($session, 'select 1, $*::nope'));
    }

    /**
     * The words are read up to eight, the most first; no candidate starts or ends with a dot, or stops before one.
     *
     * @throws FoundationException|\ReflectionException
     */
    public function testCandidates(): void
    {
        $this->forgetFoundTypes();
        $session = $this->buildSession();
        $candidates = fn (string $sql): array => array_values(array_filter(
            $this->statements($session, function () use ($session, $sql): void {
                $this->parser($session)->getParametersType($sql);
            }),
            fn (string $statement): bool => str_starts_with($statement, 'to_regtype(')
        ));

        self::assertSame(
            [
                "to_regtype('bigint a b c d e f g')",
                "to_regtype('bigint a b c d e f')",
                "to_regtype('bigint a b c d e')",
                "to_regtype('bigint a b c d')",
                "to_regtype('bigint a b c')",
                "to_regtype('bigint a b')",
                "to_regtype('bigint a')",
                "to_regtype('bigint')",
            ],
            $candidates('select $*::bigint a b c d e f g h i')
        );
        self::assertSame(
            ["to_regtype('nope.x  [] y')", "to_regtype('nope.x  []')", "to_regtype('nope.x')"],
            $candidates('select $*::nope.x  [] y')
        );
        // The words before a dot are a schema: text is not asked.
        self::assertSame(["to_regtype('text.x')"], $candidates('select $*::text.x'));
        // A quoted part holds a character at least, as in PATTERN.
        self::assertSame([], $candidates('select $*::a.""'));
        // A word after the eighth is read to know whether the last candidate stops before a dot; two dots drop one.
        self::assertSame(
            ["to_regtype('nope b c d e f g')", "to_regtype('nope b c d e f')", "to_regtype('nope b c d e')", "to_regtype('nope b c d')", "to_regtype('nope b c')", "to_regtype('nope b')", "to_regtype('nope')"],
            $candidates('select $*::nope b c d e f g h.x')
        );
        self::assertSame(["to_regtype('nope x . . y')", "to_regtype('nope')"], $candidates('select $*::nope x . . y'));
        self::assertSame(
            ["to_regtype('\"No Pe\"(1)')", "to_regtype('\"No Pe\"')"],
            $candidates('select $*::"No Pe"(1)')
        );
        self::assertSame([], $candidates('select $*::.nope'));
    }

    /**
     * A type outside pg_catalog is named by its schema and its name, quoted; an array by its element type, with as
     * many [] as written, one at least.
     *
     * @throws FoundationException|\ReflectionException
     */
    public function testTypeOutsidePgCatalog(): void
    {
        $this->forgetFoundTypes();
        $session = $this->buildSession();
        $connection = $session->getConnection();
        $connection->executeAnonymousQuery("create type pg_temp.resolution_mood as enum ('a')");
        $schema = $this->temporarySchema($session);
        $converterPooler = $session->getPoolerForType('converter');
        self::assertInstanceOf(ConverterPooler::class, $converterPooler);
        $converterPooler->getConverterHolder()->registerConverter('Mood', new PgString(), [$schema . '.resolution_mood']);

        self::assertSame(
            [sprintf('"%s"."resolution_mood"', $schema), sprintf('"%s"."resolution_mood"[]', $schema), sprintf('"%s"."resolution_mood"[][]', $schema), sprintf('"%s"."resolution_mood"[]', $schema)],
            $this->parser($session)->getParametersType(
                'select $*::resolution_mood, $*::resolution_mood[], $*::resolution_mood[][], $*::resolution_mood array'
            )
        );
        self::assertSame(
            ['m' => 'a', 'ms' => '{a}'],
            $session->getQueryManager()
                ->query('select $*::resolution_mood::text as m, $*::resolution_mood[]::text as ms', ['a', ['a']])
                ->current()
        );
    }

    /**
     * A type outside pg_catalog whose converter is registered under its name alone is named so, as a result field is;
     * registered under its qualified name too, it is named qualified.
     *
     * @throws FoundationException|\ReflectionException
     */
    public function testTypeRegisteredUnderItsNameAlone(): void
    {
        $this->forgetFoundTypes();
        $session = $this->buildSession();
        $session->getConnection()->executeAnonymousQuery("create type pg_temp.resolution_alone as enum ('a')");
        $converterPooler = $session->getPoolerForType('converter');
        self::assertInstanceOf(ConverterPooler::class, $converterPooler);
        $converterPooler->getConverterHolder()->registerConverter('Alone', new PgString(), ['resolution_alone']);

        self::assertSame(
            ['resolution_alone', 'resolution_alone[]'],
            $this->parser($session)->getParametersType('select $*::pg_temp.resolution_alone, $*::pg_temp.resolution_alone[]')
        );

        // Registered under both names: qualified first, as a result field is.
        $this->forgetFoundTypes();
        $schema = $this->temporarySchema($session);
        $converterPooler->getConverterHolder()->registerConverter('Qualified', new PgString(), [$schema . '.resolution_alone']);

        self::assertSame(
            [sprintf('"%s"."resolution_alone"', $schema)],
            $this->parser($session)->getParametersType('select $*::pg_temp.resolution_alone')
        );
    }

    /**
     * The types found are kept up to a bound, the oldest dropped first.
     *
     * @throws FoundationException|\ReflectionException
     */
    public function testTypesFoundBounded(): void
    {
        $found = new \ReflectionProperty(TypeCatalog::class, 'found');
        $found->setValue(null, array_fill_keys(array_map(fn (int $i): string => 'key' . $i, range(1, 1000)), ['int8', 20]));

        self::assertSame(['int8'], $this->parser()->getParametersType('select $*::bigint'));

        $kept = $found->getValue();
        self::assertIsArray($kept);
        self::assertCount(1000, $kept);
        self::assertArrayNotHasKey('key1', $kept);
        self::assertArrayHasKey('key2', $kept);
    }

    /**
     * A prepared query is converted by the type PostgreSQL reads too.
     *
     * @throws FoundationException|\ReflectionException
     */
    public function testPreparedQuery(): void
    {
        $this->forgetFoundTypes();
        $session = $this->buildSession();
        $query = $session->getPreparedQuery('select $*::bigint as a, $*::double precision[] as b');

        self::assertSame(['a' => '5', 'b' => '{1.5,2.5}'], $query->execute([5, [1.5, 2.5]])->fetchRow(0));
    }

    /**
     * The words a query gives for several parameters are asked once.
     *
     * @throws FoundationException|\ReflectionException
     */
    public function testWordsAskedOncePerQuery(): void
    {
        $this->forgetFoundTypes();
        $session = $this->buildSession();

        $statements = $this->statements($session, function () use ($session): void {
            self::assertSame(['nope', 'nope', 'int8'], $this->parser($session)->getParametersType('select $*::nope, $*::nope, $*::bigint'));
        });

        self::assertSame(["to_regtype('nope')", "to_regtype('bigint')"], $statements);
    }

    /**
     * A converter client registered in the session is found as the query finds it: PostgreSQL is not asked, and the
     * type is not read as another one.
     *
     * @throws FoundationException|\ReflectionException
     */
    public function testConverterClientRegisteredInTheSession(): void
    {
        $this->forgetFoundTypes();
        $session = $this->buildSession();
        $session->registerClient(new ConverterClient('bigint', new PgString()));

        $statements = $this->statements($session, function () use ($session): void {
            self::assertSame(['bigint'], $this->parser($session)->getParametersType('select $*::bigint'));
        });

        self::assertSame([], $statements);
    }

    /**
     * A converter client registered in the session under PostgreSQL's reading counts as a converter for it, though the
     * ConverterHolder has none: PostgreSQL is not asked, and its reading is given, the type the query finds the client
     * under (bigint for BIGINT, which has none).
     *
     * @throws FoundationException|\ReflectionException
     */
    public function testConverterClientForPostgresqlReading(): void
    {
        $this->forgetFoundTypes();
        $session = $this->buildSession();
        $session->registerClient(new ConverterClient('bigint', new PgString()));

        $statements = $this->statements($session, function () use ($session): void {
            self::assertSame(['bigint'], $this->parser($session)->getParametersType('select $*::BIGINT'));
        });

        self::assertSame([], $statements);
        self::assertSame(['v' => 5], $session->getQueryManager()->query('select $*::BIGINT as v', [5])->current());
    }

    /**
     * The types found are kept per database: another one asks again.
     *
     * @throws FoundationException|\ReflectionException
     */
    public function testTypeFoundForAnotherDatabase(): void
    {
        $this->forgetFoundTypes();
        /** @var array{dsn: string} $configuration */
        $configuration = $GLOBALS['pomm_db1'];
        $other = new class ($configuration['dsn']) extends Connection {
            #[\Override]
            public function getTypeCatalogKey(): string
            {
                return 'another database';
            }
        };

        try {
            $other->getClientEncoding(); // Opens the connection, as getTypeCatalogKey() does.
            self::assertSame(['bigint', 20], TypeCatalog::findType($other, ['bigint']));
        } finally {
            $other->close();
        }

        $session = $this->buildSession();
        $statements = $this->statements($session, function () use ($session): void {
            self::assertSame(['int8'], $this->parser($session)->getParametersType('select $*::bigint'));
        });

        self::assertSame(["to_regtype('bigint')"], $statements);
    }

    /**
     * A type found, then dropped and created again, is still converted, by its name.
     *
     * @throws FoundationException|\ReflectionException
     */
    public function testTypeDroppedAndCreatedAgain(): void
    {
        $this->forgetFoundTypes();
        $session = $this->buildSession();
        $connection = $session->getConnection();
        $schema = $this->temporarySchema($session);
        $converterPooler = $session->getPoolerForType('converter');
        self::assertInstanceOf(ConverterPooler::class, $converterPooler);
        $converterPooler->getConverterHolder()->registerConverter('Mood', new PgString(), [$schema . '.resolution_mood']);
        // The same words after '::' (resolution_mood), the type found for the first query kept for the second one.
        $query = fn (string $field): array => $session->getQueryManager()
            ->query(sprintf('select $*::resolution_mood::text as %s', $field), ['a'])
            ->current();

        $connection->executeAnonymousQuery("create type pg_temp.resolution_mood as enum ('a')");
        self::assertSame(['m' => 'a'], $query('m'));
        $connection->executeAnonymousQuery("drop type pg_temp.resolution_mood; create type pg_temp.resolution_mood as enum ('a')");
        self::assertSame(['n' => 'a'], $query('n'));
    }

    /**
     * A type created after the snapshot of a REPEATABLE READ transaction, which the catalog it reads cannot name, is
     * not found: the error is the same as before.
     *
     * @throws FoundationException|\ReflectionException
     */
    public function testTypeCreatedAfterTheSnapshot(): void
    {
        $this->forgetFoundTypes();
        $session = $this->buildSession();
        $other = $this->buildSession();
        $connection = $session->getConnection();
        $connection->executeAnonymousQuery('begin isolation level repeatable read; select 1');

        try {
            $other->getConnection()->executeAnonymousQuery("create type public.resolution_later as enum ('a')");
            self::assertSame(['resolution_later'], $this->parser($session)->getParametersType('select $*::resolution_later'));
        } finally {
            $connection->executeAnonymousQuery('rollback');
            $other->getConnection()->executeAnonymousQuery('drop type if exists public.resolution_later');
        }
    }

    /**
     * A connection failing while a type is asked in a transaction leaves no savepoint, and its error is the one
     * raised, even when rolling back to the savepoint fails too.
     *
     * @throws FoundationException|\ReflectionException
     */
    public function testNoSavepointLeftOnAConnectionError(): void
    {
        $this->forgetFoundTypes();
        /** @var array{dsn: string} $configuration */
        $configuration = $GLOBALS['pomm_db1'];
        $connection = new class ($configuration['dsn']) extends Connection {
            #[\Override]
            public function sendQueryWithParameters(string $query, array $parameters = []): ResultHandler
            {
                throw new ConnectionException('Failing.');
            }
        };
        $connection->executeAnonymousQuery('begin');

        try {
            TypeCatalog::findType($connection, ['bigint']);
            self::fail('A ConnectionException was expected.');
        } catch (ConnectionException $exception) {
            self::assertSame('Failing.', $exception->getMessage());
        }

        $failing = new class ($configuration['dsn']) extends Connection {
            #[\Override]
            public function sendQueryWithParameters(string $query, array $parameters = []): ResultHandler
            {
                throw new ConnectionException('Failing.');
            }

            #[\Override]
            public function executeAnonymousQuery(string $sql): ResultHandler|array
            {
                return str_starts_with($sql, 'rollback') ? throw new ConnectionException('Failing again.') : parent::executeAnonymousQuery($sql);
            }
        };
        $failing->executeAnonymousQuery('begin');

        try {
            TypeCatalog::findType($failing, ['bigint']);
            self::fail('A ConnectionException was expected.');
        } catch (ConnectionException $exception) {
            // The first error, not the one rolling back to the savepoint.
            self::assertSame('Failing.', $exception->getMessage());
        } finally {
            $failing->close();
        }

        try {
            $connection->executeAnonymousQuery('release savepoint pomm_find_type');
            self::fail('No savepoint was expected.');
        } catch (SqlException $exception) {
            self::assertSame('3B001', $exception->getSQLErrorState());
        } finally {
            $connection->close();
        }
    }

    /**
     * An error that is not the name's (a statement cancelled) is raised, not taken for a name PostgreSQL refuses; a
     * name refused whose savepoint cannot be rolled back to raises that error.
     *
     * @throws FoundationException|\ReflectionException
     */
    public function testErrorsNotTheName(): void
    {
        $this->forgetFoundTypes();
        /** @var array{dsn: string} $configuration */
        $configuration = $GLOBALS['pomm_db1'];
        // Sends this query in place of the one asking the type.
        $connection = fn (string $sql): Connection => new class ($configuration['dsn'], $sql) extends Connection {
            public function __construct(string $dsn, private readonly string $sql)
            {
                parent::__construct($dsn);
            }

            #[\Override]
            public function sendQueryWithParameters(string $query, array $parameters = []): ResultHandler
            {
                return parent::sendQueryWithParameters(str_contains($query, 'to_regtype') ? $this->sql : $query);
            }

            #[\Override]
            public function executeAnonymousQuery(string $sql): ResultHandler|array
            {
                return str_starts_with($sql, 'rollback') ? throw new ConnectionException('Failing again.') : parent::executeAnonymousQuery($sql);
            }
        };

        $cancelled = $connection('select pg_catalog.pg_cancel_backend(pg_catalog.pg_backend_pid())');

        try {
            TypeCatalog::findType($cancelled, ['bigint']);
            self::fail('An SqlException was expected.');
        } catch (SqlException $exception) {
            self::assertSame('57014', $exception->getSQLErrorState());
        } finally {
            $cancelled->close();
        }

        $refused = $connection('select 1/0');
        $refused->executeAnonymousQuery('begin');

        try {
            TypeCatalog::findType($refused, ['bigint']);
            self::fail('A ConnectionException was expected.');
        } catch (ConnectionException $exception) {
            self::assertSame('Failing again.', $exception->getMessage());
        } finally {
            $refused->close();
        }
    }

    protected function initializeSession(Session $session): void
    {
    }

    /** @throws FoundationException */
    private function parser(?Session $session = null): QueryParameterParser
    {
        return new QueryParameterParser($session ?? $this->buildSession());
    }

    /**
     * The name of the session's temporary schema.
     *
     * @throws FoundationException
     */
    private function temporarySchema(Session $session): string
    {
        $session->getConnection()->executeAnonymousQuery('create temporary table if not exists resolution_temporary ()');
        $schema = $session->getQueryManager()->query('select nspname from pg_namespace where oid = pg_my_temp_schema()')->current()['nspname'];
        self::assertIsString($schema);

        return $schema;
    }

    /** As in a new process: no type found yet. */
    private function forgetFoundTypes(): void
    {
        new \ReflectionProperty(TypeCatalog::class, 'found')->setValue(null, []);
    }

    /** The query as sent, its $* numbered. */
    private function ordered(string $sql): string
    {
        $number = 0;

        return (string) preg_replace_callback('/\$\*/', function () use (&$number): string {
            return '$' . ++$number;
        }, $sql);
    }

    /**
     * The statements the session's connection sends while running the closure, once the catalog of the types is read:
     * a simple query as sent, a statement by the extended protocol as parsed, to_regtype('<candidate>') for the query
     * asking a type.
     *
     * @return list<string>
     * @throws FoundationException
     */
    private function statements(Session $session, \Closure $run): array
    {
        $connection = $session->getConnection();
        TypeCatalog::getTypes($connection, [23]); // Opens the connection and reads the catalog.
        $handler = new \ReflectionProperty(Connection::class, 'handler')->getValue($connection);
        self::assertInstanceOf(\PgSql\Connection::class, $handler);
        $client = pg_version($handler)['client'];
        self::assertIsString($client);

        if (version_compare($client, '14', '<')) {
            self::markTestSkipped('The statements are read in the trace format of libpq 14 and later.');
        }

        $trace = tempnam(sys_get_temp_dir(), 'pomm-trace');
        self::assertIsString($trace);

        try {
            pg_trace($trace, 'w', $handler);
            $run();
        } finally {
            pg_untrace($handler);
            $log = file_get_contents($trace);
            unlink($trace);
        }

        self::assertIsString($log);
        preg_match_all(
            '/\tF\t\d+\t(?:Query\t "(?<query>.*?)"|Parse\t "[^"]*" "(?<parse>.*?)" \d+|Bind\t "[^"]*" "[^"]*" \d+ 1 \d+ \'(?<bind>.*?)\' 1 0)$/ms',
            $log,
            $matches,
            PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL
        );
        $statements = [];

        foreach ($matches as $match) {
            if ($match['query'] !== null) {
                $statements[] = $match['query'];
            } elseif ($match['parse'] !== null) {
                $statements[] = $match['parse'];
            } elseif ($match['bind'] !== null && end($statements) === 'select pg_catalog.to_regtype($1)::oid as oid') {
                $statements[array_key_last($statements)] = sprintf("to_regtype('%s')", $match['bind']);
            }
        }

        return $statements;
    }
}
