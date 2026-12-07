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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PommProject\Foundation\Converter\ConverterPooler;
use PommProject\Foundation\Converter\PgArray;
use PommProject\Foundation\Converter\PgString;
use PommProject\Foundation\Converter\Type\Box;
use PommProject\Foundation\Exception\ConverterException;
use PommProject\Foundation\Exception\FoundationException;
use PommProject\Foundation\Exception\SqlException;
use PommProject\Foundation\Session\ResultHandler;
use PommProject\Foundation\Session\Session;

#[CoversClass(PgArray::class)]
final class PgArrayTest extends BaseConverterTestCase
{
    /**
     * An array type name ends with [] or starts with _; a line break is read as any other character, in a quoted part
     * as at the end of the name: a name ending with [] then a line break is no array, one starting with _ is.
     */
    #[TestWith(['int4[]', 'int4'])]
    #[TestWith(['_int4', 'int4'])]
    #[TestWith(['int4[][]', 'int4[]'])]
    #[TestWith(["public.\"a\nb\"[]", "public.\"a\nb\""])]
    #[TestWith(['int4', 'int4'])]
    #[TestWith(["int4[]\n", "int4[]\n"])]
    #[TestWith(["_int4\n", "int4\n"])]
    public function testGetSubType(string $type, string $subType): void
    {
        self::assertSame($subType, PgArray::getSubType($type));
    }

    /**
     * @throws FoundationException
     */
    public function testFromPg(): void
    {
        $session = $this->buildSession();
        $converter = new PgArray();

        self::assertNull($converter->fromPg(null, 'int4', $session));
        self::assertSame([], $converter->fromPg('{}', 'int4', $session));
        self::assertSame([null], $converter->fromPg('{NULL}', 'int4', $session));
        self::assertSame([1, 2, 3, null], $converter->fromPg('{1,2,3,NULL}', 'int4', $session));
        self::assertSame(
            [1.634, 2.00001, 3.99999, null],
            $converter->fromPg('{1.634,2.00001,3.99999,NULL}', 'float4', $session)
        );
        self::assertSame(
            ['ab a', 'aba', 'a b a', null],
            $converter->fromPg('{"ab a",aba,"a b a",NULL}', 'varchar', $session)
        );
        self::assertSame(
            [true, true, false, null],
            $converter->fromPg('{t,t,f,NULL}', 'bool', $session)
        );
        self::assertEquals(
            [
                new \DateTime('2014-09-29 18:24:54.591767'),
                new \DateTime('2014-07-29 14:50:01'),
                new \DateTime('2012-12-14 04:17:09.063948'),
            ],
            $converter->fromPg(
                '{"2014-09-29 18:24:54.591767","2014-07-29 14:50:01","2012-12-14 04:17:09.063948"}',
                'timestamp',
                $session
            )
        );
    }

    /**
     * @throws FoundationException
     */
    public function testToPg(): void
    {
        $session = $this->buildSession();
        $converter = new PgArray();

        self::assertSame('NULL::int4[]', $converter->toPg(null, 'int4', $session));
        self::assertSame('ARRAY[NULL::int4]::int4[]', $converter->toPg([null], 'int4', $session));
        self::assertSame(
            "ARRAY[int4 '1',int4 '2',int4 '3',NULL::int4]::int4[]",
            $converter->toPg([1, 2, 3, null], 'int4', $session)
        );
        self::assertSame(
            "ARRAY[float4 '1.634',float4 '2',float4 '3.99999',NULL::float4]::float4[]",
            $converter->toPg([1.634, 2.000, 3.99999, null], 'float4', $session)
        );
        self::assertSame(
            "ARRAY[varchar '',varchar ' ab a',varchar 'aba',varchar 'a ''b'' a',NULL::varchar]::varchar[]",
            $converter->toPg(['', ' ab a', 'aba', 'a \'b\' a', null], 'varchar', $session)
        );
        self::assertSame(
            "ARRAY[bool 'true',bool 'true',bool 'false',NULL::bool]::bool[]",
            $converter->toPg([true, true, false, null], 'bool', $session)
        );
        // DateTime array serialization is exercised here to confirm it does not throw;
        // the exact output format is not part of the public contract.
        $converter->toPg(
            [
                new \DateTime('2014-09-29 18:24:54.591767'),
                new \DateTime('2014-07-29 14:50:01'),
                new \DateTime('2012-12-14 04:17:09.063948'),
            ],
            'timestamp',
            $session
        );
    }

    /**
     * @throws FoundationException
     */
    public function testToPgStandardFormat(): void
    {
        $session = $this->buildSession();
        $converter = new PgArray();

        self::assertNull($converter->toPgStandardFormat(null, 'int4', $session));
        self::assertSame('{NULL}', $converter->toPgStandardFormat([null], 'int4', $session));
        self::assertSame('{1,2,3,NULL}', $converter->toPgStandardFormat([1, 2, 3, null], 'int4', $session));
        self::assertSame(
            '{1.634,2,3.99999,NULL}',
            $converter->toPgStandardFormat([1.634, 2.000, 3.99999, null], 'float4', $session)
        );
        self::assertSame(
            '{""," ab a",aba,"a \"\\\\b\" a",NULL}',
            $converter->toPgStandardFormat(['', ' ab a', 'aba', "a \"\\b\" a", null], 'varchar', $session)
        );
        self::assertSame(
            '{t,t,f,NULL}',
            $converter->toPgStandardFormat([true, true, false, null], 'bool', $session)
        );
        self::assertSame(
            '{"2014-09-29 18:24:54.591767+02:00","2014-07-29 14:50:01.000000+02:00","2012-12-14 04:17:09.063948+01:00"}',
            $converter->toPgStandardFormat(
                [
                    new \DateTime('2014-09-29 18:24:54.591767+02:00'),
                    new \DateTime('2014-07-29 14:50:01+02:00'),
                    new \DateTime('2012-12-14 04:17:09.063948+01:00'),
                ],
                'timestamp',
                $session
            )
        );

        self::assertSame(
            [true, null, false],
            $this->sendToPostgres([true, null, false], 'bool[]', $session)
        );
        self::assertSame(
            [' a varchar ', 'another one with "\\quotes\\"', null],
            $this->sendToPostgres([' a varchar ', 'another one with "\\quotes\\"', null], 'varchar[]', $session)
        );
    }

    /**
     * A string element 'NULL' or with braces is quoted: unquoted, PostgreSQL would read SQL NULL or a nested array.
     *
     * @throws FoundationException
     */
    public function testQuotesNullAndBraces(): void
    {
        $session = $this->buildSession();
        $converter = new PgArray();

        self::assertSame('{"NULL","null","{a}",a}', $converter->toPgStandardFormat(['NULL', 'null', '{a}', 'a'], 'text', $session));
        // Checked on PostgreSQL's side, and read back by fromPg(): a quoted "NULL" is a string, not SQL NULL.
        self::assertSame(
            ['j' => '["NULL","null","{a}",null]'],
            $session->getQueryManager()->query('select array_to_json($*::text[])::text as j', [['NULL', 'null', '{a}', null]])->current()
        );
        self::assertSame(['NULL', 'null', '{a}', null], $this->sendToPostgres(['NULL', 'null', '{a}', null], 'text[]', $session));

        $this->expectException(SqlException::class);
        $this->sendToPostgres(['1', 'null'], 'int4[]', $session);
    }

    /**
     * An element with a backslash is quoted, the backslash escaped: unquoted, PostgreSQL reads it as an escape
     * character (a\b became ab). Sub-arrays stay bare.
     *
     * @throws FoundationException|SqlException
     */
    public function testQuotesBackslashesAndKeepsSubArraysBare(): void
    {
        $session = $this->buildSession();
        $converter = new PgArray();
        $query = $session->getQueryManager();

        self::assertSame('{"a\\\\b",c}', $converter->toPgStandardFormat(['a\\b', 'c'], 'text', $session));
        self::assertSame(['a\\b', 'c"d', 'e f'], $this->sendToPostgres(['a\\b', 'c"d', 'e f'], 'text[]', $session));
        self::assertSame(
            ['j' => '["a\\\\b","c\\"d"]'],
            $query->query('select array_to_json($*::text[])::text as j', [['a\\b', 'c"d']])->current()
        );
        // Sub-arrays used to be quoted as strings ({"{1,2}","{3,4}"}), which PostgreSQL rejects.
        $connection = $session->getConnection();
        $nested = [
            'int4' => [[[1, 2], [3, 4]], '{{1,2},{3,4}}', '[[1,2],[3,4]]'],
            'text' => [[['a\\b', 'c d'], ['e"f', 'NULL']], '{{"a\\\\b","c d"},{"e\\"f","NULL"}}', '[["a\\\\b","c d"],["e\\"f","NULL"]]'],
        ];

        foreach ($nested as $type => [$value, $literal, $json]) {
            $text = $converter->toPgStandardFormat($value, $type . '[][]', $session);
            self::assertSame($literal, $text);
            $result = $connection->executeAnonymousQuery(
                sprintf('select array_to_json(%s::%s[])::text as j', $connection->escapeLiteral($text), $type)
            );
            self::assertInstanceOf(ResultHandler::class, $result);
            self::assertSame(['j' => $json], $result->fetchRow(0));
            // Sent as a $*::type[][] parameter and read back as nested arrays.
            self::assertSame($value, $this->sendToPostgres($value, $type . '[][]', $session));
        }
    }

    /**
     * Every element is read back as it was stored. Elements holding quotes, braces or backslashes used to be misread.
     *
     * @throws FoundationException
     */
    public function testReadsBackEveryElement(): void
    {
        $session = $this->buildSession();
        $values = ['NULL', 'null', null, '', ' ', ' a ', 'a,b', 'a\\b', '\\', 'a"b', '"', '{a}', '}', '{', "a\nb", '(1,"x")'];

        self::assertSame($values, $this->sendToPostgres($values, 'text[]', $session));
        self::assertSame([[1, null], [3, 4]], $this->sendToPostgres([[1, null], [3, 4]], 'int4[][]', $session));
        self::assertSame([[['a', 'b']], [['c', 'NULL']]], $this->sendToPostgres([[['a', 'b']], [['c', 'NULL']]], 'text[][][]', $session));
        self::assertSame([], $this->sendToPostgres([], 'int4[]', $session));
        // PostgreSQL does not check the declared number of dimensions: a flat array is accepted for int4[][].
        self::assertSame([1, null, 3], $this->sendToPostgres([1, null, 3], 'int4[][]', $session));
        self::assertSame('{1,NULL,3}', new PgArray()->toPgStandardFormat([1, null, 3], 'int4[][]', $session));
        $result = $session->getConnection()->executeAnonymousQuery(
            sprintf('select %s::text as t', new PgArray()->toPg([1, null, 3], 'int4[][]', $session))
        );
        self::assertInstanceOf(ResultHandler::class, $result);
        self::assertSame(['t' => '{1,NULL,3}'], $result->fetchRow(0));
        // A mixed-case type keeps its quotes with its array suffixes.
        self::assertSame('NULL::"MyType"[][]', new PgArray()->toPg(null, 'MyType[][]', $session));

        // PostgreSQL writes an array with other lower bounds than 1 with them: '[0:1]={1,2}'.
        self::assertSame([1, 2], new PgArray()->fromPg('[0:1]={1,2}', '_int4', $session));
    }

    /**
     * PostgreSQL does not record how many dimensions an array column has: a multidimensional array read from an int4[]
     * column is written back with the column's type, a nested PHP array being a sub-array.
     *
     * @throws FoundationException
     */
    public function testWritesBackMultidimensionalArrayWithColumnType(): void
    {
        $session = $this->buildSession();
        $session->getConnection()->executeAnonymousQuery(
            "create temp table multidimensional (i int4[], t text[], ts timestamp[]);"
            . " insert into multidimensional values ('{{1,2},{3,NULL}}', '{{{a,\"b,c\"}},{{NULL,d}}}', '{{2024-01-02 03:04:05}}')"
        );
        $row = $session->getQueryManager()->query('select i, t, ts from multidimensional')->current();

        self::assertSame([[1, 2], [3, null]], $row['i']);
        self::assertSame([[['a', 'b,c']], [[null, 'd']]], $row['t']);

        foreach (['i' => 'int4[]', 't' => 'text[]', 'ts' => 'timestamp[]'] as $column => $type) {
            self::assertEquals($row[$column], $this->sendToPostgres($row[$column], $type, $session), $type);
            $written = $session->getQueryManager()->query(
                sprintf('select %s = %s as same from multidimensional', $column, new PgArray()->toPg($row[$column], $type, $session))
            )->current();
            self::assertTrue($written['same'], $type);
        }
    }

    /**
     * Past PostgreSQL's 6 dimensions, a ConverterException is raised before the query, a cyclic array included.
     *
     * @throws FoundationException
     */
    public function testRefusesMoreThanSixDimensions(): void
    {
        $session = $this->buildSession();
        $cyclic = [[1]];
        $cyclic[1] = &$cyclic;

        foreach ([[[[[[[[1]]]]]]], $cyclic] as $value) {
            foreach (['toPg', 'toPgStandardFormat'] as $method) {
                try {
                    new PgArray()->$method($value, 'int4[]', $session);
                    self::fail("$method accepted more than 6 dimensions.");
                } catch (ConverterException $e) {
                    self::assertSame('An array can have 6 dimensions at most, as PostgreSQL allows.', $e->getMessage());
                }
            }
        }

        $six = [[[[[[1]]]]]];
        self::assertSame($six, $this->sendToPostgres($six, 'int4[]', $session));
    }

    /**
     * When a PHP array is a value of the element type (jsonb, hstore, composite), it stays one element: the type gives
     * every dimension.
     *
     * @throws FoundationException
     */
    public function testKeepsArrayValuesAsElements(): void
    {
        $session = $this->buildSession();
        $values = [['a' => 1], [1, 2]];

        self::assertSame($values, $this->sendToPostgres($values, 'jsonb[]', $session));
        self::assertSame([$values], $this->sendToPostgres([$values], 'jsonb[][]', $session));
    }

    /**
     * Elements of a box array are separated by ';', since a box holds commas.
     *
     * @throws FoundationException
     */
    public function testBoxArray(): void
    {
        $session = $this->buildSession();
        $boxes = [new Box('((1,1),(0,0))'), null, new Box('((2.5,2),(1,1))')];

        self::assertSame('{"((1,1),(0,0))";NULL;"((2.5,2),(1,1))"}', new PgArray()->toPgStandardFormat($boxes, 'box', $session));
        self::assertEquals($boxes, $this->sendToPostgres($boxes, 'box[]', $session));
    }

    /**
     * The shape of a multidimensional array is checked as PostgreSQL checks it, with a clearer message.
     *
     * @param list<mixed> $value
     * @param 'toPg'|'toPgStandardFormat' $method
     * @throws FoundationException
     */
    #[DataProvider('malformedMultidimensionalArrays')]
    public function testRefusesMalformedMultidimensionalArray(array $value, string $type, string $method, string $message): void
    {
        $this->expectException(ConverterException::class);
        $this->expectExceptionMessage($message);
        new PgArray()->{$method}($value, $type, $this->buildSession());
    }

    /** @return iterable<string, array{list<mixed>, string, 'toPg'|'toPgStandardFormat', string}> */
    public static function malformedMultidimensionalArrays(): iterable
    {
        $mix = 'must hold sub-arrays only';
        $dimensions = 'must have matching dimensions';
        $null = 'cannot hold a NULL sub-array';

        foreach (['toPg', 'toPgStandardFormat'] as $method) {
            yield "$method: sub-arrays and values" => [[[1.5], 2.0], 'float8[][]', $method, $mix];
            yield "$method: values and sub-arrays" => [[1, [2]], 'int4[][]', $method, $mix];
            yield "$method: sub-arrays of different lengths" => [[[1, 2], [3]], 'int4[][]', $method, $dimensions];
            yield "$method: sub-array and empty sub-array" => [[[1, 2], []], 'int4[][]', $method, $dimensions];
            yield "$method: deeper NULL" => [[[[1]], [null]], 'int4[][][]', $method, $method === 'toPg' ? $dimensions : $null];
        }

        yield 'toPg: NULL sub-array next to a sub-array with elements' => [[[1, 2], null], 'int4[][]', 'toPg', $dimensions];
        yield 'toPgStandardFormat: NULL sub-array' => [[[1, 2], null], 'int4[][]', 'toPgStandardFormat', $null];
        yield 'toPgStandardFormat: NULL sub-array next to an empty one' => [[[], null], 'int4[][]', 'toPgStandardFormat', $null];
        yield 'toPgStandardFormat: empty sub-arrays of different depths' => [[[], [[]]], 'int4[][][]', 'toPgStandardFormat', $dimensions];
    }

    /**
     * What PostgreSQL accepts is written, and read back as PostgreSQL stores it.
     *
     * @param list<mixed> $value
     * @throws FoundationException
     */
    #[TestWith([[[1, null]], 'int4[][]', '{{1,NULL}}'])]
    #[TestWith([[null], 'int4[][]', '{NULL}'])]
    #[TestWith([[[], []], 'int4[][]', '{}'])]
    #[TestWith([[[null, null], [1, 2]], 'int4[][][]', '{{NULL,NULL},{1,2}}'])]
    public function testWritesWhatPostgresAccepts(array $value, string $type, string $stored): void
    {
        $session = $this->buildSession();
        $converter = new PgArray();
        $connection = $session->getConnection();

        foreach ([$converter->toPg($value, $type, $session), $connection->escapeLiteral((string) $converter->toPgStandardFormat($value, $type, $session)) . '::int4[]'] as $sql) {
            $result = $connection->executeAnonymousQuery(sprintf('select (%s)::text as t', $sql));
            self::assertInstanceOf(ResultHandler::class, $result);
            self::assertSame(['t' => $stored], $result->fetchRow(0));
        }

        // ARRAY[] takes NULL and empty sub-arrays of any depth as empty.
        foreach ([[[], null], [[[]], []]] as $empty) {
            $result = $connection->executeAnonymousQuery(
                sprintf('select (%s)::text as t', $converter->toPg($empty, 'int4[][][]', $session))
            );
            self::assertInstanceOf(ResultHandler::class, $result);
            self::assertSame(['t' => '{}'], $result->fetchRow(0));
        }
    }

    /**
     * An array of a domain over box, converted by PgBox, uses ';' as box does.
     *
     * @throws FoundationException
     */
    public function testBoxDomainArray(): void
    {
        $session = $this->buildSession();
        $connection = $session->getConnection();
        $connection->executeAnonymousQuery('create domain pg_temp.mybox as box');
        $converterPooler = $session->getPoolerForType('converter');
        self::assertInstanceOf(ConverterPooler::class, $converterPooler);
        // Results name the type without its schema.
        $converterPooler->getConverterHolder()
            ->addTypeToConverter('Box', 'pg_temp.mybox')
            ->addTypeToConverter('Box', 'mybox');
        $boxes = [new Box('((1,1),(0,0))'), new Box('((2,2),(1,1))')];

        self::assertEquals($boxes, $this->sendToPostgres($boxes, 'pg_temp.mybox[]', $session));
    }

    /**
     * An element its converter writes as null is written NULL: an empty element ({a,,c}) is rejected by PostgreSQL.
     *
     * @throws FoundationException|SqlException
     */
    public function testWritesNullForElementConvertedToNull(): void
    {
        $session = $this->buildSession();
        $converterPooler = $session->getPoolerForType('converter');
        self::assertInstanceOf(ConverterPooler::class, $converterPooler);
        $converterPooler->getConverterHolder()->registerConverter(
            'EmptyAsNull',
            new class () extends PgString {
                #[\Override]
                public function toPgStandardFormat(mixed $data, string $type, Session $session): ?string
                {
                    return $data === '' ? null : parent::toPgStandardFormat($data, $type, $session);
                }
            },
            ['empty_as_null']
        );

        $text = new PgArray()->toPgStandardFormat(['a', '', 'c'], 'empty_as_null', $session);
        self::assertSame('{a,NULL,c}', $text);
        $connection = $session->getConnection();
        $result = $connection->executeAnonymousQuery(
            sprintf('select array_to_json(%s::text[])::text as j', $connection->escapeLiteral($text))
        );
        self::assertInstanceOf(ResultHandler::class, $result);
        self::assertSame(['j' => '["a",null,"c"]'], $result->fetchRow(0));
    }
}
