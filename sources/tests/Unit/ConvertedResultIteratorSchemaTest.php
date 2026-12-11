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

namespace PommProject\Foundation\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PommProject\Foundation\ConvertedResultIterator;
use PommProject\Foundation\Converter\ConverterInterface;
use PommProject\Foundation\Converter\ConverterPooler;
use PommProject\Foundation\Converter\PgComposite;
use PommProject\Foundation\Converter\PgEnum;
use PommProject\Foundation\Exception\ConnectionException;
use PommProject\Foundation\Exception\FoundationException;
use PommProject\Foundation\Exception\SqlException;
use PommProject\Foundation\Internal\TypeCatalog;
use PommProject\Foundation\Session\Connection;
use PommProject\Foundation\Session\Session;
use PommProject\Foundation\Tester\FoundationSessionTestCase;
use PommProject\Foundation\Tests\Fixture\Enum\BackedEnum;
use PommProject\Foundation\Tests\Fixture\Enum\UnitEnum;

/**
 * A result field is read with the converter registered for its type qualified by its schema, else for its name alone.
 */
#[CoversClass(ConvertedResultIterator::class)]
#[CoversClass(TypeCatalog::class)]
final class ConvertedResultIteratorSchemaTest extends FoundationSessionTestCase
{
    private const string DROP = 'DROP SCHEMA IF EXISTS type_catalog_a, type_catalog_b, type_catalog_c, _type_catalog_d, "Type_Catalog_E", "type_catalog.f" CASCADE';

    /** One session per test, closed afterwards, so that the suite stays below PostgreSQL's connection limit. */
    private Session $session;

    /**
     * @throws ConnectionException|FoundationException|SqlException from buildSession() / executeAnonymousQuery()
     */
    protected function setUp(): void
    {
        $this->session = $this->buildSession();
        $this->session
            ->getConnection()
            ->executeAnonymousQuery(
                // Dropped first, in case an interrupted run left them behind.
                self::DROP . "; CREATE SCHEMA type_catalog_a; CREATE TYPE type_catalog_a.status AS ENUM ('a'); "
                . "CREATE TYPE type_catalog_a._priv AS ENUM ('a'); CREATE TYPE type_catalog_a.pair AS (id int4, label text); "
                . "CREATE SCHEMA type_catalog_b; CREATE TYPE type_catalog_b.status AS ENUM ('Active'); "
                . "CREATE TYPE type_catalog_b.\"UPPER\" AS ENUM ('Active'); "
                . "CREATE SCHEMA type_catalog_c; CREATE TYPE type_catalog_c.mood AS ENUM ('a'); "
                . "CREATE SCHEMA _type_catalog_d; CREATE TYPE _type_catalog_d.status AS ENUM ('a'); "
                . "CREATE SCHEMA \"Type_Catalog_E\"; CREATE TYPE \"Type_Catalog_E\".status AS ENUM ('Active'); "
                . "CREATE TYPE type_catalog_a.\"my.type\" AS ENUM ('Active'); CREATE TYPE type_catalog_c.spelled AS ENUM ('Active'); "
                . "CREATE TYPE type_catalog_a.\"quo\"\"te\" AS ENUM ('a'); "
                . "CREATE SCHEMA \"type_catalog.f\"; CREATE TYPE \"type_catalog.f\".status AS ENUM ('a')"
            );
    }

    /**
     * @throws ConnectionException|FoundationException|SqlException from executeAnonymousQuery()
     */
    protected function tearDown(): void
    {
        // setUp() failed before the session was built: nothing to clean, and the cause stays the reported error.
        if (!isset($this->session)) {
            return;
        }

        $this->session->getConnection()->executeAnonymousQuery(self::DROP);
        $this->session->shutdown();
    }

    /**
     * Two types of the same name in two schemas, registered qualified with different converters and without schema
     * with a third one, as elements and as arrays: each is read with its own converter.
     *
     * @throws FoundationException
     */
    public function testTypesOfTheSameNameInTwoSchemas(): void
    {
        self::assertSame(
            ['a' => BackedEnum::A, 'b' => UnitEnum::Active, 'arr_a' => [BackedEnum::A, null], 'arr_b' => [UnitEnum::Active]],
            $this->row(
                "select 'a'::type_catalog_a.status as a, 'Active'::type_catalog_b.status as b, "
                . "array['a', null]::type_catalog_a.status[] as arr_a, array['Active']::type_catalog_b.status[] as arr_b"
            )
        );
    }

    /**
     * A qualified name holding upper case letters is found registered as the Inspector reports it, case kept.
     *
     * @throws FoundationException
     */
    public function testQualifiedNameNeedingQuotes(): void
    {
        self::assertSame(
            ['u' => UnitEnum::Active, 'us' => [UnitEnum::Active], 'e' => UnitEnum::Active, 'es' => [UnitEnum::Active]],
            $this->row(
                "select 'Active'::type_catalog_b.\"UPPER\" as u, array['Active']::type_catalog_b.\"UPPER\"[] as us, "
                . "'Active'::\"Type_Catalog_E\".status as e, array['Active']::\"Type_Catalog_E\".status[] as es"
            )
        );
    }

    /**
     * A type whose name starts with '_', which the converters would read as an array, is read by its converter when
     * registered with its schema, as an element and as an array.
     *
     * @throws FoundationException
     */
    public function testTypeNameStartingWithAnUnderscore(): void
    {
        self::assertSame(
            ['p' => BackedEnum::A, 'ps' => [BackedEnum::A]],
            $this->row("select 'a'::type_catalog_a._priv as p, array['a']::type_catalog_a._priv[] as ps")
        );
    }

    /**
     * A composite type outside public, as an element and as an array.
     *
     * @throws FoundationException
     */
    public function testCompositeType(): void
    {
        self::assertSame(
            ['c' => ['id' => 1, 'label' => 'a'], 'cs' => [['id' => 2, 'label' => null]]],
            $this->row(
                "select row(1, 'a')::type_catalog_a.pair as c, array[row(2, null)::type_catalog_a.pair] as cs"
            )
        );
    }

    /**
     * A type under a schema whose name starts with '_' is read by the converter registered with its schema: quoted,
     * the qualified name is not read as an array.
     *
     * @throws FoundationException
     */
    public function testSchemaStartingWithAnUnderscore(): void
    {
        self::assertSame(
            ['s' => BackedEnum::A, 'ss' => [BackedEnum::A]],
            $this->row("select 'a'::_type_catalog_d.status as s, array['a']::_type_catalog_d.status[] as ss")
        );
    }

    /**
     * A converter registered with a part of the name quoted is found.
     *
     * @throws FoundationException
     */
    public function testNameRegisteredQuoted(): void
    {
        self::assertSame(
            ['s' => UnitEnum::Active, 'ss' => [UnitEnum::Active]],
            $this->row("select 'Active'::type_catalog_c.spelled as s, array['Active']::type_catalog_c.spelled[] as ss")
        );
    }

    /**
     * A type registered as the Inspector reports it is read by its converter, as an element and as an array: a type
     * name or a schema name holding a dot, a schema name starting with '_', a type name holding a double quote.
     *
     * @throws FoundationException
     */
    #[TestWith(['type_catalog_a."my.type"', 'Active', UnitEnum::Active])]
    #[TestWith(['"type_catalog.f".status', 'a', BackedEnum::A])]
    #[TestWith(['_type_catalog_d.status', 'a', BackedEnum::A])]
    #[TestWith(['type_catalog_a."quo""te"', 'a', BackedEnum::A])]
    public function testNameAsTheInspectorReportsIt(string $type, string $label, \UnitEnum $case): void
    {
        $oid = $this->row(sprintf("select '%s'::regtype::oid::int8 as oid", $type))['oid'];
        self::assertIsInt($oid);
        $reported = $this->session->getInspector()->getTypeCategory($oid)['name'] ?? null;
        self::assertIsString($reported);

        $session = $this->buildSession('inspector');
        $converterPooler = $session->getPoolerForType('converter');
        self::assertInstanceOf(ConverterPooler::class, $converterPooler);
        $converterPooler->getConverterHolder()
            ->registerConverter('Reported', new PgEnum($case::class), [$reported]);

        self::assertSame(
            ['v' => $case, 'vs' => [$case]],
            $this->row(sprintf("select '%1\$s'::%2\$s as v, array['%1\$s']::%2\$s[] as vs", $label, $type), $session)
        );
    }

    /**
     * A type registered without its schema only is read as before, as an element and as an array.
     *
     * @throws FoundationException
     */
    public function testTypeRegisteredWithoutSchema(): void
    {
        self::assertSame(
            ['mood' => BackedEnum::A, 'moods' => [BackedEnum::A]],
            $this->row("select 'a'::type_catalog_c.mood as mood, array['a']::type_catalog_c.mood[] as moods")
        );
    }

    /**
     * The types of pg_catalog are read by their name without schema, even if a converter is registered with it.
     *
     * @throws FoundationException
     */
    public function testCatalogTypes(): void
    {
        self::assertSame(
            ['i' => 1, 'ints' => [1, 2], 'p' => 'a'],
            $this->row("select 1::int4 as i, array[1, 2]::int4[] as ints, 'a'::text as p")
        );
    }

    /**
     * A name given to several fields is read as the first one's type, as it always was.
     *
     * @throws FoundationException
     */
    public function testDuplicateFieldName(): void
    {
        self::assertSame(['x' => '1'], $this->row("select 'a'::text as x, 1::int4 as x"));
    }

    /**
     * A type created after the catalog was read is found: the catalog is read again.
     *
     * @throws FoundationException
     */
    public function testTypeCreatedLater(): void
    {
        self::assertSame(['a' => BackedEnum::A], $this->row("select 'a'::type_catalog_a.status as a"));

        $this->session->getConnection()
            ->executeAnonymousQuery("CREATE TYPE type_catalog_c.late AS ENUM ('a')");

        self::assertSame(
            ['late' => BackedEnum::A, 'lates' => [BackedEnum::A]],
            $this->row("select 'a'::type_catalog_c.late as late, array['a']::type_catalog_c.late[] as lates")
        );
    }

    /**
     * A field whose type no longer exists, here dropped by a rollback, is reported.
     *
     * @throws FoundationException
     */
    public function testTypeNotInTheCatalog(): void
    {
        $connection = $this->session->getConnection();
        $connection->executeAnonymousQuery("BEGIN; CREATE TYPE type_catalog_c.gone AS ENUM ('a')");
        $result = $connection->sendQueryWithParameters("select 'a'::type_catalog_c.gone as gone");
        $connection->executeAnonymousQuery('ROLLBACK');

        $this->expectException(FoundationException::class);
        $this->expectExceptionMessageMatches('/^The type of oid \d+ is not in the catalog the connection sees: /');
        new ConvertedResultIterator($result, $this->session);
    }

    /**
     * The catalog is read once for a database, by the first connection that needs it: another connection to it reads
     * it only for a type created since, as pg_field_type() did.
     *
     * @throws FoundationException
     */
    public function testCatalogSharedByTheConnectionsToTheDatabase(): void
    {
        $this->row("select 'a'::type_catalog_a.status as a");

        $session = $this->buildSession();

        try {
            self::assertSame(
                ["select 'Active'::type_catalog_b.status as b"],
                $this->statements($session, fn (): array => $this->row("select 'Active'::type_catalog_b.status as b", $session))
            );

            $session->getConnection()->executeAnonymousQuery("CREATE TYPE type_catalog_c.late AS ENUM ('a')");
            $statements = $this->statements($session, fn (): array => $this->row("select 'a'::type_catalog_c.late as l", $session));
            self::assertCount(2, $statements);
            self::assertSame("select 'a'::type_catalog_c.late as l", $statements[0]);
            self::assertStringContainsString('from pg_catalog.pg_type', $statements[1]);
        } finally {
            $session->shutdown();
        }
    }

    /**
     * A connection whose snapshot is older (REPEATABLE READ) reads the catalog again for a type of its own: the types
     * another connection read since, which it cannot see in pg_type, are kept.
     *
     * @throws FoundationException
     */
    public function testCatalogReadAgainUnderAnOlderSnapshot(): void
    {
        $session = $this->buildSession();
        $connection = $session->getConnection();

        try {
            $connection->executeAnonymousQuery('BEGIN ISOLATION LEVEL REPEATABLE READ; SELECT 1');

            $this->session->getConnection()->executeAnonymousQuery("CREATE TYPE type_catalog_c.late AS ENUM ('a')");
            self::assertSame(['l' => BackedEnum::A], $this->row("select 'a'::type_catalog_c.late as l"));

            $connection->executeAnonymousQuery("CREATE TYPE type_catalog_c.own AS ENUM ('a')");
            self::assertSame(['o' => BackedEnum::A], $this->row("select 'a'::type_catalog_c.own as o", $session));
            self::assertSame(['l' => BackedEnum::A], $this->row("select 'a'::type_catalog_c.late as l", $session));
        } finally {
            // Its transaction would hold the schema that tearDown() drops.
            $session->shutdown();
        }
    }

    /**
     * A type moved to another schema since it was read keeps its former name until the catalog is read again, as with
     * pg_field_type().
     *
     * @throws FoundationException
     */
    public function testTypeMovedSinceRead(): void
    {
        self::assertSame(['a' => BackedEnum::A], $this->row("select 'a'::type_catalog_a.status as a"));

        $this->session->getConnection()->executeAnonymousQuery('ALTER TYPE type_catalog_a.status SET SCHEMA type_catalog_c');
        self::assertSame(['a' => BackedEnum::A], $this->row("select 'a'::type_catalog_c.status as a"));

        $this->session->getConnection()->executeAnonymousQuery("CREATE TYPE type_catalog_c.late AS ENUM ('a')");
        self::assertSame(['l' => BackedEnum::A], $this->row("select 'a'::type_catalog_c.late as l"));
        // Registered under its former name only: read by its name alone.
        self::assertSame(['a' => 'a'], $this->row("select 'a'::type_catalog_c.status as a"));
    }

    /**
     * The converter is given the qualified name, both parts quoted, kept in ConvertedResultIterator::$types:
     * "b"."status", "b"."status"[] for an array, which the array converter gives its elements as "b"."status".
     *
     * @throws FoundationException
     */
    public function testTypeGivenToTheConverter(): void
    {
        self::assertSame(
            ['b' => '"type_catalog_b"."status"', 'bs' => ['"type_catalog_b"."status"'], 'm' => 'mood', 'ms' => ['mood']],
            $this->row(
                "select 'Active'::type_catalog_b.status as b, array['Active']::type_catalog_b.status[] as bs, "
                . "'a'::type_catalog_c.mood as m, array['a']::type_catalog_c.mood[] as ms",
                $this->buildSession('types')
            )
        );
    }

    /**
     * A result without fields, as a command gives, does not read the catalog.
     *
     * @throws FoundationException|\ReflectionException
     */
    public function testResultWithoutFields(): void
    {
        // As in a new process: the catalog is not read yet.
        new \ReflectionProperty(TypeCatalog::class, 'types')->setValue(null, []);

        self::assertSame(
            ['select from generate_series(1, 2)'],
            $this->statements($this->session, fn (): array => iterator_to_array(
                $this->session->getQueryManager()->query('select from generate_series(1, 2)')
            ))
        );
    }

    /**
     * An array type has its element type; a fixed-length type read by subscript (point, name) has none.
     *
     * @throws FoundationException
     */
    public function testArrayTypes(): void
    {
        $oids = $this->row(
            "select 'type_catalog_a.status[]'::regtype::oid::int8 as status_array, 'int4[]'::regtype::oid::int8 as int4_array, "
            . "'point'::regtype::oid::int8 as point, 'name'::regtype::oid::int8 as name"
        );
        self::assertContainsOnlyInt($oids);

        self::assertSame(
            [
                $oids['status_array'] => ['schema' => 'type_catalog_a', 'name' => '_status', 'element' => ['schema' => 'type_catalog_a', 'name' => 'status']],
                $oids['int4_array'] => ['schema' => 'pg_catalog', 'name' => '_int4', 'element' => ['schema' => 'pg_catalog', 'name' => 'int4']],
                $oids['point'] => ['schema' => 'pg_catalog', 'name' => 'point', 'element' => null],
                $oids['name'] => ['schema' => 'pg_catalog', 'name' => 'name', 'element' => null],
            ],
            TypeCatalog::getTypes($this->session->getConnection(), array_values($oids))
        );
    }

    /**
     * The first row of the query, converted.
     *
     * @return array<string, mixed>
     * @throws FoundationException
     */
    private function row(string $sql, ?Session $session = null): array
    {
        return ($session ?? $this->session)->getQueryManager()->query($sql)->current();
    }

    /**
     * The statements the session's connection sends while running the closure.
     *
     * @return list<string>
     * @throws FoundationException
     */
    private function statements(Session $session, \Closure $run): array
    {
        $connection = $session->getConnection();
        $connection->getClientEncoding(); // Opens the connection.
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

        // A statement sent by the extended protocol: Parse "statement name" "query" parameter count.
        preg_match_all('/\tF\t\d+\tParse\t "[^"]*" "(.*?)" \d+$/ms', $log, $matches);

        return $matches[1];
    }

    /**
     * @throws FoundationException from getPoolerForType() / registerConverter() / addTypeToConverter()
     */
    protected function initializeSession(Session $session): void
    {
        $converterPooler = $session->getPoolerForType('converter');
        self::assertInstanceOf(ConverterPooler::class, $converterPooler);

        if ($session->getStamp() === 'inspector') {
            // Only the converter the test registers.
            return;
        }

        if ($session->getStamp() === 'types') {
            // Reads a value as the type the converter is given.
            $converterPooler
                ->getConverterHolder()
                ->registerConverter('Type', new class () implements ConverterInterface {
                    public function fromPg(?string $data, string $type, Session $session): string
                    {
                        return $type;
                    }

                    public function toPg(mixed $data, string $type, Session $session): string
                    {
                        throw new \LogicException('Not written.');
                    }

                    public function toPgStandardFormat(mixed $data, string $type, Session $session): ?string
                    {
                        throw new \LogicException('Not written.');
                    }
                }, ['type_catalog_b.status', 'mood']);

            return;
        }

        $converterPooler
            ->getConverterHolder()
            ->registerConverter('StatusA', new PgEnum(BackedEnum::class), ['type_catalog_a.status', 'type_catalog_c.late', 'type_catalog_c.own'])
            ->registerConverter('StatusB', new PgEnum(UnitEnum::class), ['type_catalog_b.status', 'type_catalog_b.UPPER', 'Type_Catalog_E.status', '"type_catalog_c".spelled'])
            ->registerConverter('StatusD', new PgEnum(BackedEnum::class), ['_type_catalog_d.status', 'type_catalog_a._priv'])
            ->registerConverter('Pair', new PgComposite(['id' => 'int4', 'label' => 'text']), ['type_catalog_a.pair'])
            ->registerConverter('Mood', new PgEnum(BackedEnum::class), ['mood'])
            ->addTypeToConverter('String', 'status')
            ->addTypeToConverter('String', 'pg_catalog.int4');
    }
}
