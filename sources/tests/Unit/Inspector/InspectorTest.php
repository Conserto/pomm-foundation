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
            ['int4', 'inspector_test._someone', '_timestamptz'],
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
     * The type name as getTableFieldInformation() reports it, and its category; null for an unknown type.
     *
     * @throws FoundationException from getInspector() / getTypeInformation() / getTypeCategory()
     */
    public function testGetTypeCategory(): void
    {
        $inspector = $this->getInspector();
        $someone = $inspector->getTypeInformation('someone', 'inspector_test');
        self::assertNotNull($someone);

        self::assertSame(['name' => 'int4', 'category' => 'N'], $inspector->getTypeCategory(23));
        self::assertSame(
            ['name' => 'inspector_test.someone', 'category' => 'C'],
            $inspector->getTypeCategory($someone['oid'])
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
