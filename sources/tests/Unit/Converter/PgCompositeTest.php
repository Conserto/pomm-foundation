<?php

declare(strict_types=1);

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
use PHPUnit\Framework\Attributes\TestWith;
use PommProject\Foundation\Converter\ConverterPooler;
use PommProject\Foundation\Converter\PgComposite;
use PommProject\Foundation\Exception\ConnectionException;
use PommProject\Foundation\Exception\ConverterException;
use PommProject\Foundation\Exception\FoundationException;
use PommProject\Foundation\Exception\SqlException;
use PommProject\Foundation\Session\ResultHandler;
use PommProject\Foundation\Session\Session;

#[CoversClass(PgComposite::class)]
final class PgCompositeTest extends BaseConverterTestCase
{
    private const array STRUCTURE = ['a' => 'int4', 'b' => 'varchar[]', 'c' => 'text'];

    /**
     * @throws ConnectionException|FoundationException|SqlException from buildSession() / executeAnonymousQuery()
     */
    protected function setUp(): void
    {
        $this->buildSession()
            ->getConnection()
            ->executeAnonymousQuery('create type test_type as (a int4, b varchar[], c text)');
    }

    /**
     * @throws ConnectionException|FoundationException|SqlException from buildSession() / executeAnonymousQuery()
     */
    protected function tearDown(): void
    {
        $this->buildSession()
            ->getConnection()
            ->executeAnonymousQuery('drop type test_type cascade');
    }

    /**
     * @throws FoundationException
     */
    public function testFromPg(): void
    {
        $session = $this->buildSession();
        $converter = new PgComposite(self::STRUCTURE);

        self::assertSame(
            ['a' => 3, 'b' => ['pika', 'chu'], 'c' => 'close)'],
            $converter->fromPg('(3,"{pika,chu}","close)")', 'test_type', $session)
        );
        self::assertNull($converter->fromPg(null, 'test_type', $session));
        // An empty field is SQL NULL (it used to be read ''), "" is an empty string.
        self::assertSame(
            ['a' => null, 'b' => [], 'c' => null],
            $converter->fromPg('(,{},)', 'test_type', $session)
        );
        self::assertSame(
            ['a' => null, 'b' => null, 'c' => ''],
            $converter->fromPg('(,,"")', 'test_type', $session)
        );
    }

    /**
     * @throws FoundationException
     */
    public function testToPg(): void
    {
        $session = $this->buildSession();
        $converter = new PgComposite(self::STRUCTURE);

        self::assertSame(
            "ROW(int4 '3',ARRAY[varchar 'pika',varchar 'chu']::varchar[],text 'close)')::test_type",
            $converter->toPg(['a' => 3, 'b' => ['pika', 'chu'], 'c' => 'close)'], 'test_type', $session)
        );
        self::assertSame(
            'ROW(NULL::int4,ARRAY[]::varchar[],NULL::text)::test_type',
            $converter->toPg(['a' => null, 'b' => []], 'test_type', $session)
        );
        self::assertSame('NULL::test_type', $converter->toPg(null, 'test_type', $session));
    }

    /**
     * @throws FoundationException
     */
    public function testToPgStandardFormat(): void
    {
        $session = $this->buildSession();
        $converter = new PgComposite(self::STRUCTURE);
        $data = ['a' => 3, 'b' => ['pika', 'chu'], 'c' => 'close)'];

        self::assertSame(
            '(3,"{pika,chu}","close)")',
            $converter->toPgStandardFormat($data, 'test_type', $session)
        );
        self::assertSame(
            '(,{},)',
            $converter->toPgStandardFormat(['a' => null, 'b' => [], 'c' => null], 'test_type', $session)
        );
        self::assertNull($converter->toPgStandardFormat(null, 'test_type', $session));
        self::assertSame($data, $this->sendToPostgres($data, 'test_type', $session));
    }

    /**
     * A field with a quote or a backslash is quoted and escaped: unquoted, PostgreSQL misreads it.
     *
     * @throws FoundationException
     */
    public function testEscapesQuotesAndBackslashes(): void
    {
        $session = $this->buildSession();
        $converter = new PgComposite(self::STRUCTURE);

        self::assertSame('(1,,"a\\\\b")', $converter->toPgStandardFormat(['a' => 1, 'c' => 'a\\b'], 'test_type', $session));
        self::assertSame('(1,,"a\\"b")', $converter->toPgStandardFormat(['a' => 1, 'c' => 'a"b'], 'test_type', $session));

        // Checked on PostgreSQL's side, and read back by fromPg().
        foreach (['a\\b', 'a"b', '"', '\\', 'a\\"b c'] as $text) {
            $data = ['a' => 1, 'b' => ['p"q', 'r\\s'], 'c' => $text];
            $json = $session->getQueryManager()
                ->query('select row_to_json($*::test_type)::text as j', [$data])
                ->current();
            self::assertSame(['j' => json_encode($data)], $json, $text);
            self::assertSame($data, $this->sendToPostgres($data, 'test_type', $session), $text);
        }
    }

    /**
     * A field holding quotes, commas, parentheses or backslashes is read back as it was stored, without changing the
     * other fields. It used to be split on its commas.
     *
     * @throws FoundationException
     */
    public function testReadsBackEveryField(): void
    {
        $session = $this->buildSession();

        foreach (['a\\"",x,"', '","', '),(', '\\', '""', 'NULL', ' ', '{a,b}', "a\nb"] as $text) {
            $data = ['a' => 2, 'b' => [$text, null, 'NULL'], 'c' => $text];
            self::assertSame($data, $this->sendToPostgres($data, 'test_type', $session), $text);
        }

        $data = ['a' => null, 'b' => null, 'c' => ''];
        self::assertSame($data, $this->sendToPostgres($data, 'test_type', $session));
    }

    /**
     * A composite type without fields is written '()'.
     *
     * @throws FoundationException
     */
    public function testEmptyComposite(): void
    {
        $session = $this->buildSession();
        $session->getConnection()->executeAnonymousQuery('create type pg_temp.empty_type as ()');
        $converter = new PgComposite([]);

        self::assertSame([], $converter->fromPg('()', 'empty_type', $session));
        $row = $session->getConnection()->executeAnonymousQuery("select '()'::pg_temp.empty_type::text as t");
        self::assertInstanceOf(ResultHandler::class, $row);
        self::assertSame(['t' => '()'], $row->fetchRow(0));
    }

    /**
     * @throws FoundationException
     */
    #[TestWith(['(1,{})'])]
    #[TestWith(['(1,{},a,b)'])]
    public function testRefusesWrongFieldCount(string $literal): void
    {
        $this->expectException(ConverterException::class);
        $this->expectExceptionMessage('Composite type "test_type": ');
        new PgComposite(self::STRUCTURE)->fromPg($literal, 'test_type', $this->buildSession());
    }

    /**
     * @throws FoundationException
     */
    public function testRefusesMalformedLiteral(): void
    {
        $this->expectException(ConverterException::class);
        $this->expectExceptionMessage('Malformed composite literal at offset 8.');
        new PgComposite(self::STRUCTURE)->fromPg('(1,{},"x', 'test_type', $this->buildSession());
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
            ->registerConverter('MyComposite', new PgComposite(self::STRUCTURE), ['test_type']);
    }
}
