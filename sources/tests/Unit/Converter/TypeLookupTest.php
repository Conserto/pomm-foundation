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
use PommProject\Foundation\Converter\ConverterHolder;
use PommProject\Foundation\Converter\ConverterPooler;
use PommProject\Foundation\Converter\PgEnum;
use PommProject\Foundation\Exception\ConnectionException;
use PommProject\Foundation\Exception\FoundationException;
use PommProject\Foundation\Exception\SqlException;
use PommProject\Foundation\Session\Session;
use PommProject\Foundation\Tests\Fixture\Enum\BackedEnum;

/**
 * A converter registered under the name PostgreSQL reports is found under the name written in SQL.
 */
#[CoversClass(ConverterHolder::class)]
final class TypeLookupTest extends BaseConverterTestCase
{
    private const string DROP = 'DROP TYPE IF EXISTS "Status" CASCADE';

    /** One session per test, closed afterwards, so that the suite stays below PostgreSQL's connection limit. */
    private Session $session;

    private PgEnum $converter;

    /**
     * @throws ConnectionException|FoundationException|SqlException from buildSession() / executeAnonymousQuery()
     */
    protected function setUp(): void
    {
        $this->converter = new PgEnum(BackedEnum::class);
        $this->session = $this->buildSession();
        $this->session
            ->getConnection()
            // Dropped first, in case an interrupted run left it behind.
            ->executeAnonymousQuery(self::DROP . "; CREATE TYPE \"Status\" AS ENUM ('a','b')");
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
     * Registered as Status, the type created as "Status" is found as "Status" through the session's converter pooler,
     * alone or as an array element, and the value it writes reads back.
     *
     * @throws FoundationException
     */
    public function testQuotedNameFindsTheRegisteredName(): void
    {
        $session = $this->session;
        $client = $session->getConverter('"Status"');

        self::assertSame($this->converter, $client->getConverter());

        $result = $session->getQueryManager()
            ->query(sprintf('select %s as status', $client->toPg(BackedEnum::A, '"Status"')))
            ->current();

        self::assertSame(BackedEnum::A, $result['status']);

        // An array: PgArray looks up its element type, "Status", through the pooler.
        $result = $session->getQueryManager()
            ->query(sprintf('select %s as statuses', $session->getConverter('"Status"[]')->toPg([BackedEnum::A], '"Status"[]')))
            ->current();

        self::assertSame([BackedEnum::A], $result['statuses']);
    }

    /**
     * @throws FoundationException from getPoolerForType() / registerConverter()
     */
    protected function initializeSession(Session $session): void
    {
        parent::initializeSession($session);

        $converterPooler = $session->getPoolerForType('converter');
        self::assertInstanceOf(ConverterPooler::class, $converterPooler);
        $converterPooler->getConverterHolder()->registerConverter('Status', $this->converter, ['Status']);
    }
}
