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

namespace PommProject\Foundation\Tests\Unit\Converter;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PommProject\Foundation\Converter\ConverterPooler;
use PommProject\Foundation\Converter\PgArray;
use PommProject\Foundation\Converter\PgComposite;
use PommProject\Foundation\Converter\PgEnum;
use PommProject\Foundation\Converter\PgTypeName;
use PommProject\Foundation\Exception\ConnectionException;
use PommProject\Foundation\Exception\FoundationException;
use PommProject\Foundation\Exception\SqlException;
use PommProject\Foundation\Session\Session;
use PommProject\Foundation\Tests\Fixture\Enum\BackedEnum;

/**
 * Types named as PostgreSQL reports them, whose names need quotes for another reason than mixed case: the SQL written
 * by the converters must quote them.
 */
#[CoversClass(PgTypeName::class)]
final class QuotedTypeNameTest extends BaseConverterTestCase
{
    private const string DROP = 'DROP TABLE IF EXISTS public."quoted-row"; DROP TYPE IF EXISTS public."quoted-status", public."QUOTED_STATUS"; '
        . 'DROP SCHEMA IF EXISTS "placing" CASCADE';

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
                self::DROP . '; CREATE TABLE public."quoted-row" (id int4, label text); '
                . "CREATE TYPE public.\"quoted-status\" AS ENUM ('a','b'); "
                . "CREATE TYPE public.\"QUOTED_STATUS\" AS ENUM ('a','b'); CREATE SCHEMA \"placing\"; "
                . "CREATE TYPE \"placing\".account AS ENUM ('a','b')"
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
     * A relation whose name holds a hyphen, as an element and as an array.
     *
     * @throws FoundationException
     */
    public function testCompositeOfAQuotedRelation(): void
    {
        $session = $this->session;
        $row = ['id' => 1, 'label' => 'x'];

        self::assertSame(
            'ARRAY[ROW(int4 \'1\',text \'x\')::"public"."quoted-row"]::"public"."quoted-row"[]',
            new PgArray()->toPg([$row], 'public.quoted-row[]', $session)
        );
        self::assertSame('(1,x)', $this->selectText($this->composite()->toPg($row, 'public.quoted-row', $session)));
        self::assertSame('{"(1,x)"}', $this->selectText(new PgArray()->toPg([$row], 'public.quoted-row[]', $session)));
        self::assertNull($this->selectText(new PgArray()->toPg(null, 'public.quoted-row[]', $session)));
    }

    /**
     * A type under a reserved schema name, a type whose name holds a hyphen, with or without its schema, and a type
     * created quoted in upper case, as elements and as arrays.
     *
     * @throws FoundationException
     */
    #[TestWith(['placing.account'])]
    #[TestWith(['public.quoted-status'])]
    #[TestWith(['quoted-status'])]
    #[TestWith(['public.QUOTED_STATUS'])]
    public function testEnum(string $type): void
    {
        $session = $this->session;
        $converter = new PgEnum(BackedEnum::class);

        self::assertSame('a', $this->selectText($converter->toPg(BackedEnum::A, $type, $session)));
        self::assertNull($this->selectText($converter->toPg(null, $type, $session)));
        self::assertSame('{a,NULL}', $this->selectText(new PgArray()->toPg([BackedEnum::A, null], $type . '[]', $session)));
        self::assertNull($this->selectText(new PgArray()->toPg(null, $type . '[]', $session)));
    }

    private function composite(): PgComposite
    {
        return new PgComposite(['id' => 'int4', 'label' => 'text']);
    }

    /**
     * The value written, read back as text: the reading of these types is not what is tested here.
     *
     * @throws FoundationException|SqlException from getQueryManager() / QueryManager::query()
     */
    private function selectText(string $sql): ?string
    {
        $result = $this->session->getQueryManager()
            ->query(sprintf('select (%s)::text as my_test', $sql))
            ->current();

        $text = $result['my_test'];
        self::assertTrue($text === null || is_string($text));

        return $text;
    }

    /**
     * @throws FoundationException from getPoolerForType() / registerConverter()
     */
    protected function initializeSession(Session $session): void
    {
        parent::initializeSession($session);

        $converterPooler = $session->getPoolerForType('converter');
        self::assertInstanceOf(ConverterPooler::class, $converterPooler);
        $converterPooler
            ->getConverterHolder()
            ->registerConverter('QuotedRow', $this->composite(), ['public.quoted-row'])
            ->registerConverter('QuotedEnum', new PgEnum(BackedEnum::class), ['placing.account', 'public.quoted-status', 'quoted-status', 'public.QUOTED_STATUS']);
    }
}
