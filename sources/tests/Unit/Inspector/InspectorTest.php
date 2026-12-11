<?php

/*
 * This file is part of the Pomm's Foundation package.
 *
 * (c) 2014 - 2015 Grégoire HUBERT <hubert.greg@gmail.com>
 * (c) Conserto
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace PommProject\Foundation\Tests\Unit\Inspector;

use PHPUnit\Framework\Attributes\CoversClass;
use PommProject\Foundation\Converter\PgArray;
use PommProject\Foundation\Converter\PgTypeName;
use PommProject\Foundation\Exception\ConnectionException;
use PommProject\Foundation\Exception\FoundationException;
use PommProject\Foundation\Exception\SqlException;
use PommProject\Foundation\Inspector\Inspector;
use PommProject\Foundation\ResultIterator;
use PommProject\Foundation\Session\Session;
use PommProject\Foundation\Tester\FoundationSessionTestCase;
use PommProject\Foundation\Tests\Fixture\InspectorFixture;

#[CoversClass(Inspector::class)]
final class InspectorTest extends FoundationSessionTestCase
{
    private ?Session $session = null;

    /**
     * @throws ConnectionException|FoundationException|SqlException from the fixture schema setup
     */
    protected function setUp(): void
    {
        $this->getFixture()->createSchema();
    }

    /**
     * @throws ConnectionException|FoundationException|SqlException from the fixture schema teardown
     */
    protected function tearDown(): void
    {
        $this->getFixture()->dropSchema();
    }

    /**
     * @throws FoundationException from getInspector() / getSchemas()
     */
    public function testGetSchemas(): void
    {
        self::assertInstanceOf(ResultIterator::class, $this->getInspector()->getSchemas());
        self::assertContains('inspector_test', $this->getInspector()->getSchemas()->slice('name'));
    }

    /**
     * @throws FoundationException from getInspector() / getTableOid()
     */
    public function testGetTableOid(): void
    {
        $inspector = $this->getInspector();

        self::assertIsInt($inspector->getTableOid('inspector_test', 'no_pk'));
        self::assertNull($inspector->getTableOid('no schema', 'no table'));
        self::assertNull($inspector->getTableOid('inspector_test', 'no table'));
    }

    /**
     * @throws FoundationException from getInspector() / getTableFieldInformation()
     */
    public function testGetTableFieldInformation(): void
    {
        $complexInfo = $this->getInspector()
            ->getTableFieldInformation($this->getTableOid('with_complex_pk'));

        self::assertInstanceOf(ResultIterator::class, $complexInfo);
        self::assertSame(
            ['with_complex_pk_id', 'another_id', 'created_at'],
            $complexInfo->slice('name')
        );
        self::assertSame(['int4', 'int4', 'timestamp'], $complexInfo->slice('type'));
        self::assertSame(['Test comment', null, null], $complexInfo->slice('comment'));
        self::assertSame(
            ['with_complex_pk_id', 'int4', null, true, 'Test comment', 1, true],
            array_values($complexInfo->get(0))
        );

        $simpleInfo = $this->getInspector()
            ->getTableFieldInformation($this->getTableOid('with_simple_pk'));
        self::assertSame(
            ['int4', 'inspector_test.someone[]', '_timestamptz'],
            $simpleInfo->slice('type')
        );
    }

    /**
     * Every field of a table without primary key has is_primary false, not null; the row holds the documented keys.
     *
     * @throws FoundationException from getInspector() / getTableFieldInformation()
     */
    public function testGetTableFieldInformationWithoutPrimaryKey(): void
    {
        $info = $this->getInspector()->getTableFieldInformation($this->getTableOid('no_pk'));

        self::assertNotSame([], $info->slice('name'));
        self::assertSame(array_fill(0, $info->count(), false), $info->slice('is_primary'));
        self::assertSame(
            ['name', 'type', 'default', 'is_notnull', 'comment', 'position', 'is_primary'],
            array_keys($info->get(0))
        );
    }

    /**
     * A relation that does not exist gives an empty iterator, not null.
     *
     * @throws FoundationException from getInspector() / getTableFieldInformation()
     */
    public function testGetTableFieldInformationOfUnknownRelation(): void
    {
        self::assertTrue($this->getInspector()->getTableFieldInformation(0)->isEmpty());
    }

    /**
     * getTableFieldInformation(), getCompositeInformation() and getTypeCategory() report a type name that
     * PgTypeName::quote() writes back as the same type, and PgArray::getSubType() reads as an array only when it is
     * one.
     *
     * @throws ConnectionException|FoundationException|SqlException from executeAnonymousQuery() and the inspector calls
     */
    public function testTypeNames(): void
    {
        $connection = $this->getSession()->getConnection();
        $schemas = [];

        try {
            // SQL type => reported name, and the element type getSubType() gives for an array (null: not an array).
            $types = [
                'int4' => ['int4', null],
                'int4[]' => ['_int4', 'int4'],
                'name' => ['name', null],
                'char' => ['bpchar', null],
                '"char"' => ['"char"', null],
                '"char"[]' => ['"char"[]', '"char"'],
                'inspector_test.someone' => ['inspector_test.someone', null],
                'inspector_test.someone[]' => ['inspector_test.someone[]', 'inspector_test.someone'],
            ];
            $addDomain = static function (
                string $schema,
                string $name,
                string $baseType = 'int4',
            ) use (
                $connection,
                &$schemas,
            ): string {
                $sqlType = sprintf(
                    '%s.%s',
                    $connection->escapeIdentifier($schema),
                    $connection->escapeIdentifier($name)
                );

                if ($schema !== 'inspector_test' && !in_array($schema, $schemas, true)) {
                    // Dropped first, in case an interrupted run left it.
                    $connection->executeAnonymousQuery(sprintf(
                        'drop schema if exists %1$s cascade; create schema %1$s',
                        $connection->escapeIdentifier($schema)
                    ));
                    $schemas[] = $schema;
                }

                $connection->executeAnonymousQuery(sprintf('create domain %s as %s', $sqlType, $baseType));

                return $sqlType;
            };

            // A domain over an array is not an array.
            $sqlType = $addDomain('inspector_test', 'int_list', 'int4[]');
            $types[$sqlType] = ['inspector_test.int_list', null];
            $types["{$sqlType}[]"] = ['inspector_test.int_list[]', 'inspector_test.int_list'];

            // A schema starting with '_' is quoted, not to be read as an array.
            $sqlType = $addDomain('_inspector_test', 'my_type');
            $types[$sqlType] = ['"_inspector_test".my_type', null];
            $types["{$sqlType}[]"] = ['"_inspector_test".my_type[]', '"_inspector_test".my_type'];

            // A part holding a character PgTypeName does not read unquoted is quoted, its double quotes doubled.
            $characters = ['.', '"', ' ', "\t", "\n", "\x01", "\x7F", "'", '(', ')', ':', ';', ',', '[', ']'];

            foreach ($characters as $character) {
                $quoted = sprintf('"a%sb"', str_replace('"', '""', $character));

                $sqlType = $addDomain('inspector_test', "a{$character}b");
                $types[$sqlType] = ["inspector_test.{$quoted}", null];
                $types["{$sqlType}[]"] = ["inspector_test.{$quoted}[]", "inspector_test.{$quoted}"];

                $schema = sprintf('"inspector%stest"', str_replace('"', '""', $character));
                $sqlType = $addDomain("inspector{$character}test", 'my_type');
                $types[$sqlType] = ["{$schema}.my_type", null];
                $types["{$sqlType}[]"] = ["{$schema}.my_type[]", "{$schema}.my_type"];
            }

            // Any other part is not quoted.
            foreach (['MyType', 'a-b', 'a$b', 'a{b', 'État'] as $name) {
                $domains = [
                    [$addDomain('inspector_test', $name), "inspector_test.{$name}"],
                    [$addDomain("inspector_test_{$name}", 'my_type'), "inspector_test_{$name}.my_type"],
                ];

                foreach ($domains as [$sqlType, $reported]) {
                    $types[$sqlType] = [$reported, null];
                    $types["{$sqlType}[]"] = ["{$reported}[]", $reported];
                }
            }
            // A name starting with '_' is not an array, and an array is not always named '_' and its element type.
            $sqlType = $addDomain('inspector_test', '_a');
            $types[$sqlType] = ['inspector_test._a', null];
            $types["{$sqlType}[]"] = ['inspector_test._a[]', 'inspector_test._a'];
            $types["{$addDomain('inspector_test', 'a')}[]"] = ['inspector_test.a[]', 'inspector_test.a'];

            $this->assertTypeNames($types);
        } finally {
            foreach ($schemas as $schema) {
                $connection->executeAnonymousQuery(
                    sprintf('drop schema %s cascade', $connection->escapeIdentifier($schema))
                );
            }
        }
    }

    /**
     * @throws FoundationException from getInspector() / getPrimaryKey() / getTableOid()
     */
    public function testGetPrimaryKey(): void
    {
        $inspector = $this->getInspector();

        self::assertSame([], $inspector->getPrimaryKey($this->getTableOid('no_pk')));
        self::assertSame(
            ['with_simple_pk_id'],
            $inspector->getPrimaryKey($this->getTableOid('with_simple_pk'))
        );
        self::assertSame(
            ['with_complex_pk_id', 'another_id'],
            $inspector->getPrimaryKey($this->getTableOid('with_complex_pk'))
        );
    }

    /**
     * The key columns come in the order the primary key declares them, neither in column order (a, b, c) nor in its
     * reverse (c, b, a).
     *
     * @throws ConnectionException|FoundationException|SqlException from executeAnonymousQuery() and the inspector calls
     */
    public function testGetPrimaryKeyInDeclaredOrder(): void
    {
        $this->getSession()->getConnection()->executeAnonymousQuery(
            'create table inspector_test.with_ordered_pk (a int4, b int4, c int4, primary key (b, a, c))'
        );

        self::assertSame(['b', 'a', 'c'], $this->getInspector()->getPrimaryKey($this->getTableOid('with_ordered_pk')));
    }

    /**
     * Columns a primary key INCLUDEs are not part of it: getPrimaryKey() leaves them out and is_primary is false.
     *
     * @throws ConnectionException|FoundationException|SqlException from executeAnonymousQuery() and the inspector calls
     */
    public function testPrimaryKeyLeavesOutIncludedColumns(): void
    {
        $this->getSession()->getConnection()->executeAnonymousQuery(
            'create table inspector_test.with_include_pk (a int4, b int4, c int4, primary key (c, a) include (b))'
        );
        $oid = $this->getTableOid('with_include_pk');
        $inspector = $this->getInspector();

        self::assertSame(['c', 'a'], $inspector->getPrimaryKey($oid));
        self::assertSame([true, false, true], $inspector->getTableFieldInformation($oid)->slice('is_primary'));
    }

    /**
     * @throws ConnectionException|FoundationException|SqlException from fixture renamePks()
     *         and the getPrimaryKey / getTableOid inspector calls
     */
    public function testChangePrimaryKey(): void
    {
        // Mutate the fixture schema in place: renamed PK columns must round-trip to the
        // same tear-down schema, otherwise the shared teardown (dropSchema) can fail if
        // an assertion throws mid-test and leaves the DB in an inconsistent state.
        $this->getFixture()->renamePks('with_simple_pk', 'with_simple_pk_id', 'with_simple_pk_id_renamed');
        $this->getFixture()->renamePks('with_complex_pk', 'another_id', 'another_id_renamed');

        try {
            $inspector = $this->getInspector();

            self::assertSame([], $inspector->getPrimaryKey($this->getTableOid('no_pk')));
            self::assertSame(
                ['with_simple_pk_id_renamed'],
                $inspector->getPrimaryKey($this->getTableOid('with_simple_pk'))
            );
            self::assertSame(
                ['with_complex_pk_id', 'another_id_renamed'],
                $inspector->getPrimaryKey($this->getTableOid('with_complex_pk'))
            );
        } finally {
            $this->getFixture()->renamePks('with_simple_pk', 'with_simple_pk_id_renamed', 'with_simple_pk_id');
            $this->getFixture()->renamePks('with_complex_pk', 'another_id_renamed', 'another_id');
        }
    }

    /**
     * @throws FoundationException from getInspector() / getSchemaOid()
     */
    public function testGetSchemaOid(): void
    {
        $inspector = $this->getInspector();

        self::assertIsInt($inspector->getSchemaOid('inspector_test'));
        self::assertNull($inspector->getSchemaOid('whatever'));
    }

    /**
     * @throws FoundationException from getInspector() / getSchemaRelations() / getSchemaOid()
     */
    public function testGetSchemaRelations(): void
    {
        $inspector = $this->getInspector();
        $tablesInfo = $inspector->getSchemaRelations($inspector->getSchemaOid('inspector_test'));

        self::assertInstanceOf(ResultIterator::class, $tablesInfo);
        self::assertSame(
            ['no_pk', 'with_complex_pk', 'with_simple_pk'],
            $tablesInfo->slice('name')
        );
        self::assertTrue($inspector->getSchemaRelations(null)->isEmpty());

        $current = $tablesInfo->current();
        self::assertNotNull($current);
        foreach (['name', 'type', 'oid', 'comment'] as $key) {
            self::assertArrayHasKey($key, $current);
        }

        self::assertSame('This table has no primary key', $tablesInfo->get(0)['comment']);
        self::assertNull($tablesInfo->get(1)['comment']);
    }

    /**
     * A table's comment, not the comment on one of its columns: with_complex_pk has only a column comment.
     *
     * @throws ConnectionException|FoundationException|SqlException from executeAnonymousQuery() and the inspector calls
     */
    public function testGetTableComment(): void
    {
        $inspector = $this->getInspector();
        $this->getSession()->getConnection()
            ->executeAnonymousQuery("comment on column inspector_test.no_pk.a_boolean is 'Column comment'");

        self::assertNull($inspector->getTableComment($this->getTableOid('with_simple_pk')));
        self::assertNull($inspector->getTableComment($this->getTableOid('with_complex_pk')));
        self::assertSame(
            'This table has no primary key',
            $inspector->getTableComment($this->getTableOid('no_pk'))
        );
    }

    /**
     * The labels in their declared order, a label added before another included, whatever the order PostgreSQL stores
     * them in; an empty array for an enum without label, null for another type.
     *
     * @throws ConnectionException|FoundationException|SqlException from executeAnonymousQuery() and the inspector calls
     */
    public function testGetTypeEnumValues(): void
    {
        $inspector = $this->getInspector();
        $type = $inspector->getTypeInformation('sponsor_rating', 'inspector_test');
        self::assertNotNull($type);

        self::assertSame(
            ['platinum', 'gold', 'silver', 'bronze', 'aluminium'],
            $inspector->getTypeEnumValues($type['oid'])
        );
        self::assertNull($inspector->getTypeEnumValues(1));

        $this->getSession()->getConnection()
            ->executeAnonymousQuery("alter type inspector_test.sponsor_rating add value 'diamond' before 'platinum'");
        self::assertSame(
            ['diamond', 'platinum', 'gold', 'silver', 'bronze', 'aluminium'],
            $inspector->getTypeEnumValues($type['oid'])
        );

        // An enum without label, which PostgreSQL allows, is told apart from a type that is no enum.
        $this->getSession()->getConnection()->executeAnonymousQuery('create type inspector_test.no_label as enum ()');
        $empty = $inspector->getTypeInformation('no_label', 'inspector_test');
        self::assertNotNull($empty);
        self::assertSame([], $inspector->getTypeEnumValues($empty['oid']));
        self::assertNull($inspector->getTypeEnumValues(23), 'int4 is no enum');
    }

    /**
     * The type name, as testTypeNames() checks it, and category; null for an unknown type.
     *
     * @throws FoundationException from getInspector() / getTypeInformation() / getTypeCategory()
     */
    public function testGetTypeCategory(): void
    {
        $inspector = $this->getInspector();
        $someone = $inspector->getTypeInformation('someone', 'inspector_test');
        $someoneArray = $inspector->getTypeInformation('_someone', 'inspector_test');
        self::assertNotNull($someone);
        self::assertNotNull($someoneArray);

        self::assertSame(['name' => 'int4', 'category' => 'N'], $inspector->getTypeCategory(23));
        self::assertSame(
            ['name' => 'inspector_test.someone', 'category' => 'C'],
            $inspector->getTypeCategory($someone['oid'])
        );
        self::assertSame(
            ['name' => 'inspector_test.someone[]', 'category' => 'A'],
            $inspector->getTypeCategory($someoneArray['oid'])
        );
        self::assertNull($inspector->getTypeCategory(1));
    }

    /**
     * The fields of a composite type, as documented: in order, a dropped field left out, a field added last.
     * PostgreSQL happens to give them so without an order by: the test checks the result, not a plan.
     *
     * @throws ConnectionException|FoundationException|SqlException from executeAnonymousQuery() and the inspector calls
     */
    public function testGetCompositeInformation(): void
    {
        $inspector = $this->getInspector();
        $someone = $inspector->getTypeInformation('someone', 'inspector_test');
        self::assertNotNull($someone);

        self::assertSame(
            [
                ['name' => 'first_names', 'type' => '_varchar'],
                ['name' => 'last_name', 'type' => 'varchar'],
                ['name' => 'age', 'type' => 'int4'],
            ],
            iterator_to_array($inspector->getCompositeInformation($someone['oid']), false)
        );

        $this->getSession()->getConnection()->executeAnonymousQuery(
            'alter type inspector_test.someone drop attribute last_name, add attribute nickname text'
        );
        self::assertSame(
            [
                ['name' => 'first_names', 'type' => '_varchar'],
                ['name' => 'age', 'type' => 'int4'],
                ['name' => 'nickname', 'type' => 'text'],
            ],
            iterator_to_array($inspector->getCompositeInformation($someone['oid']), false)
        );
    }

    /**
     * Without schema, the type the search_path finds, whatever the order PostgreSQL stores the types in.
     *
     * @throws ConnectionException|FoundationException|SqlException from executeAnonymousQuery() and the inspector calls
     */
    public function testGetTypeInformationWithoutSchema(): void
    {
        $connection = $this->getSession()->getConnection();
        // inspector_test.zz_status has the lower oid, and comes first in pg_type's index (its schema is the older): the
        // search_path, which finds inspector_test_other.zz_status, must win. The other schema is the test's own,
        // dropped first in case an interrupted run left it behind.
        $connection->executeAnonymousQuery(
            'create type inspector_test.zz_status as (a int4); create type inspector_test.text as (a int4); '
            . 'drop schema if exists inspector_test_other cascade; create schema inspector_test_other; '
            . 'create type inspector_test_other.zz_status as (a int4)'
        );

        try {
            $connection->executeAnonymousQuery('set search_path = inspector_test_other, inspector_test');
            $inspector = $this->getInspector();
            $text = $inspector->getTypeInformation('text');
            self::assertNotNull($text);
            self::assertSame(25, $text['oid'], 'pg_catalog.text, searched first');

            $status = $inspector->getTypeInformation('zz_status');
            self::assertNotNull($status);
            self::assertSame($inspector->getTypeInformation('zz_status', 'inspector_test_other'), $status);
        } finally {
            $connection->executeAnonymousQuery('reset search_path; drop schema if exists inspector_test_other cascade');
        }
    }

    /**
     * Without schema, another session's temporary type is left out, the session's own is found.
     *
     * @throws ConnectionException|FoundationException|SqlException from executeAnonymousQuery() and the inspector calls
     */
    public function testGetTypeInformationLeavesOutOtherSessionsTemporaryType(): void
    {
        // Kept until the end: once freed, the other session closes and its temporary type is dropped.
        $otherSession = $this->buildSession();
        $otherSession->getConnection()
            ->executeAnonymousQuery('create type pg_temp.inspector_test_temp as (a int4)');
        $this->getSession()->getConnection()
            ->executeAnonymousQuery('create type pg_temp.inspector_test_own_temp as (a int4)');
        $inspector = $this->getInspector();

        self::assertNull($inspector->getTypeInformation('inspector_test_temp'));
        self::assertNotNull($inspector->getTypeInformation('inspector_test_own_temp'));
    }

    /**
     * The inspector calls the pg_catalog functions, not those of the same name in a schema the search_path puts first.
     *
     * @throws ConnectionException|FoundationException|SqlException from executeAnonymousQuery() and the inspector calls
     */
    public function testCatalogFunctionsAreNotShadowed(): void
    {
        $connection = $this->getSession()->getConnection();
        $inspector = $this->getInspector();
        $rating = $inspector->getTypeInformation('sponsor_rating', 'inspector_test');
        self::assertNotNull($rating);
        // Each function gives a wrong result if called: replace() 'shadowed', array_agg() {}, unnest() no row,
        // count() -1. replace() quotes a part holding a double quote, as both parts of
        // "inspector_test_shadow""q"."a""b".
        $connection->executeAnonymousQuery(<<<SQL
            drop schema if exists inspector_test_shadow cascade;
            create schema inspector_test_shadow;
            create function inspector_test_shadow.replace(text, text, text) returns text
                language sql as \$\$select 'shadowed'\$\$;
            drop schema if exists "inspector_test_shadow""q" cascade;
            create schema "inspector_test_shadow""q";
            create domain "inspector_test_shadow""q"."a""b" as int4;
            create function inspector_test_shadow.keep_names(name[], name) returns name[]
                language sql as \$\$select \$1\$\$;
            create aggregate inspector_test_shadow.array_agg(name)
                (sfunc = inspector_test_shadow.keep_names, stype = name[], initcond = '{}');
            create function inspector_test_shadow.unnest(int2[]) returns setof int2
                language sql as \$\$select 1::int2 where false\$\$;
            create function inspector_test_shadow.keep_count(int8, pg_catalog.pg_class) returns int8
                language sql as \$\$select \$1\$\$;
            create aggregate inspector_test_shadow.count(pg_catalog.pg_class)
                (sfunc = inspector_test_shadow.keep_count, stype = int8, initcond = '-1');
            SQL);

        try {
            $quoted = $inspector->getTypeInformation('a"b', 'inspector_test_shadow"q');
            self::assertNotNull($quoted);
            $connection->executeAnonymousQuery('set search_path = inspector_test_shadow, pg_catalog');

            $relations = [];
            foreach ($inspector->getSchemas() as $schema) {
                $relations[$schema['name']] = $schema['relations'];
            }
            self::assertSame(3, $relations['inspector_test'] ?? null, 'count()');
            self::assertSame(
                ['name' => '"inspector_test_shadow""q"."a""b"', 'category' => 'N'],
                $inspector->getTypeCategory($quoted['oid']),
                'replace()'
            );
            self::assertSame(
                ['with_complex_pk_id', 'another_id'],
                $inspector->getPrimaryKey($this->getTableOid('with_complex_pk')),
                'array_agg() or unnest()'
            );
            self::assertSame(
                ['platinum', 'gold', 'silver', 'bronze', 'aluminium'],
                $inspector->getTypeEnumValues($rating['oid']),
                'array_agg()'
            );
        } finally {
            $connection->executeAnonymousQuery(
                'reset search_path; drop schema if exists inspector_test_shadow, "inspector_test_shadow""q" cascade'
            );
        }
    }

    /**
     * A domain over an enum gives the enum's labels, through every domain level; a domain over another type null.
     *
     * @throws ConnectionException|FoundationException|SqlException from executeAnonymousQuery() and the inspector calls
     */
    public function testGetTypeEnumValuesOfDomain(): void
    {
        $this->getSession()->getConnection()->executeAnonymousQuery(
            'create domain inspector_test.rating as inspector_test.sponsor_rating; '
            . 'create domain inspector_test.top_rating as inspector_test.rating; '
            . 'create domain inspector_test.positive as int4 check (value > 0)'
        );
        $inspector = $this->getInspector();
        $labels = ['platinum', 'gold', 'silver', 'bronze', 'aluminium'];

        foreach (['rating', 'top_rating'] as $domain) {
            $type = $inspector->getTypeInformation($domain, 'inspector_test');
            self::assertNotNull($type);
            self::assertSame($labels, $inspector->getTypeEnumValues($type['oid']), $domain);
        }

        $positive = $inspector->getTypeInformation('positive', 'inspector_test');
        self::assertNotNull($positive);
        self::assertNull($inspector->getTypeEnumValues($positive['oid']));
        self::assertNull($inspector->getTypeEnumValues(0), 'no type');
    }

    /**
     * A domain over a composite type gives the composite's fields, through every domain level; a domain over another
     * type no field.
     *
     * @throws ConnectionException|FoundationException|SqlException from executeAnonymousQuery() and the inspector calls
     */
    public function testGetCompositeInformationOfDomain(): void
    {
        $this->getSession()->getConnection()->executeAnonymousQuery(
            'create domain inspector_test.patron as inspector_test.someone; '
            . 'create domain inspector_test.main_patron as inspector_test.patron; '
            . 'create domain inspector_test.positive as int4 check (value > 0)'
        );
        $inspector = $this->getInspector();
        $fields = [
            ['name' => 'first_names', 'type' => '_varchar'],
            ['name' => 'last_name', 'type' => 'varchar'],
            ['name' => 'age', 'type' => 'int4'],
        ];

        foreach (['patron', 'main_patron'] as $domain) {
            $type = $inspector->getTypeInformation($domain, 'inspector_test');
            self::assertNotNull($type);
            self::assertSame(
                $fields,
                iterator_to_array($inspector->getCompositeInformation($type['oid']), false),
                $domain
            );
        }

        $positive = $inspector->getTypeInformation('positive', 'inspector_test');
        self::assertNotNull($positive);
        self::assertTrue($inspector->getCompositeInformation($positive['oid'])->isEmpty());
        self::assertTrue($inspector->getCompositeInformation(23)->isEmpty(), 'int4');
        self::assertTrue($inspector->getCompositeInformation(0)->isEmpty(), 'no type');
    }

    /**
     * @throws FoundationException from getInspector() / getVersion()
     */
    public function testGetVersion(): void
    {
        self::assertSame(1, version_compare($this->getInspector()->getVersion(), '9.1.0'));
    }

    /**
     * @throws FoundationException from registerClient()
     */
    protected function initializeSession(Session $session): void
    {
        $session->registerClient(new InspectorFixture());
    }

    /**
     * @throws FoundationException from buildSession()
     */
    private function getSession(): Session
    {
        $this->session ??= $this->buildSession();

        return $this->session;
    }

    /**
     * @throws FoundationException from getSession() / getInspector()
     */
    private function getInspector(): Inspector
    {
        return $this->getSession()->getInspector();
    }

    /**
     * @throws FoundationException from getSession() / getClient() — also when the fixture client
     *         is absent so we surface a clear message rather than a NullPointerException downstream
     */
    private function getFixture(): InspectorFixture
    {
        $fixture = $this->getSession()->getClient('fixture', 'inspector');

        if (!$fixture instanceof InspectorFixture) {
            throw new FoundationException("Unable to get client 'fixture'::'inspector' from the session's client pool.");
        }

        return $fixture;
    }

    /**
     * Each type, given as SQL type => [reported name, element type getSubType() gives or null], is reported by its name
     * by the three methods; the name, quoted by PgTypeName, is the type, and getSubType() reads it as expected.
     *
     * @param array<string, array{string, ?string}> $types
     *
     * @throws ConnectionException|FoundationException|SqlException from executeAnonymousQuery() and the inspector calls
     */
    private function assertTypeNames(array $types): void
    {
        $columns = [];
        $expectedFields = [];
        foreach (array_values($types) as $position => [$name]) {
            $columns[] = sprintf('c%d %s', $position, array_keys($types)[$position]);
            $expectedFields["c{$position}"] = $name;
        }
        $this->getSession()->getConnection()->executeAnonymousQuery(
            sprintf('create table inspector_test.type_names (%s)', implode(', ', $columns))
        );

        $inspector = $this->getInspector();
        $tableOid = $this->getTableOid('type_names');
        $composite = $inspector->getCompositeInformation($this->queryOid(
            sprintf('select reltype as oid from pg_catalog.pg_class where oid = %d', $tableOid)
        ));

        self::assertSame(array_values($expectedFields), $inspector->getTableFieldInformation($tableOid)->slice('type'));

        $compositeFields = [];
        foreach ($composite as $field) {
            $compositeFields[$field['name']] = $field['type'];
        }
        self::assertSame($expectedFields, $compositeFields);

        foreach (array_values($types) as $position => [$name, $subType]) {
            $typeOid = $this->queryOid(sprintf(
                "select atttypid as oid from pg_catalog.pg_attribute where attrelid = %d and attname = 'c%d'",
                $tableOid,
                $position
            ));

            self::assertSame($name, $inspector->getTypeCategory($typeOid)['name'] ?? null);
            self::assertSame(
                $typeOid,
                $this->queryOid(sprintf('select pg_typeof(NULL::%s)::oid as oid', PgTypeName::quote($name))),
                $name
            );
            self::assertSame($subType ?? $name, PgArray::getSubType($name));
        }
    }

    /**
     * The oid the query gives in its oid column.
     *
     * @throws FoundationException from getSession() / the query
     */
    private function queryOid(string $sql): int
    {
        $oid = $this->getSession()->getQueryManager()->query($sql)->current()['oid'] ?? null;
        self::assertIsInt($oid);

        return $oid;
    }

    /**
     * @throws FoundationException from getInspector() / getTableOid()
     */
    private function getTableOid(string $tableName): int
    {
        $oid = $this->getInspector()->getTableOid('inspector_test', $tableName);
        self::assertNotNull($oid, sprintf("Table 'inspector_test.%s' not found.", $tableName));

        return $oid;
    }

    /**
     * @throws FoundationException from buildSession() / getPoolerForType()
     */
    public function testInspectorPoolerRejectsNonClientClass(): void
    {
        $pooler = $this->buildSession()->getPoolerForType('inspector');

        $this->expectException(FoundationException::class);
        $this->expectExceptionMessage("Inspector 'stdClass' must extend");
        $pooler->getClient(\stdClass::class);
    }
}
