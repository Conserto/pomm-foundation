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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PommProject\Foundation\Converter\CompositeLiteral;
use PommProject\Foundation\Exception\ConverterException;
use PommProject\Foundation\Exception\FoundationException;
use PommProject\Foundation\Session\Session;

#[CoversClass(CompositeLiteral::class)]
final class CompositeLiteralTest extends BaseConverterTestCase
{
    /** @return iterable<string, array{?string}> */
    public static function fields(): iterable
    {
        yield 'plain' => ['plain'];
        yield 'quote' => ['with "quote'];
        yield 'lone quote' => ['a"b'];
        yield 'only a quote' => ['"'];
        yield 'two quotes' => ['""'];
        yield 'comma' => ['with,comma'];
        yield 'backslash' => ['back\\slash'];
        yield 'parentheses' => ['(paren)'];
        yield 'braces' => ['{brace}'];
        yield 'controls' => ["tab\t\n\""];
        yield 'space' => [' '];
        yield 'NULL text' => ['NULL'];
        yield 'empty string' => [''];
        yield 'null' => [null];
    }

    /**
     * A literal written by write() is read by PostgreSQL field by field, and the text PostgreSQL writes for the same
     * fields is read back by parse().
     *
     * @throws FoundationException
     */
    #[DataProvider('fields')]
    public function testRoundTripsThroughPostgres(?string $field): void
    {
        $session = $this->buildSession();
        $session->getConnection()->executeAnonymousQuery('create type pg_temp.literal_type as (a text, b text, n int4)');
        $fields = [$field, 'x', '1'];

        $read = $this->query(
            $session,
            'select (r).a, (r).b, (r).n::text from (select $*::text::pg_temp.literal_type as r) as t',
            [CompositeLiteral::write($fields)]
        );
        self::assertSame($fields, array_values($read));

        $written = $this->query($session, 'select row($*::text, \'x\', 1)::pg_temp.literal_type::text as r', [$field]);
        self::assertIsString($written['r']);
        self::assertSame($fields, CompositeLiteral::parse($written['r']));
    }

    /** The fields keep their order; keys are ignored. */
    public function testWritesFieldsInOrder(): void
    {
        self::assertSame('(1,,"a b","")', CompositeLiteral::write(['x' => '1', 'y' => null, 'z' => 'a b', 't' => '']));
        self::assertSame('()', CompositeLiteral::write([]));
        self::assertSame('()', CompositeLiteral::write([null]));
        self::assertSame([null], CompositeLiteral::parse('()'));
    }

    /** A field that is neither a string nor null raises a TypeError: false is not turned into ''. */
    public function testRefusesFieldsOfAnotherType(): void
    {
        $this->expectException(\TypeError::class);
        // @phpstan-ignore argument.type (the type is checked at run time)
        CompositeLiteral::write(['a', false]);
    }

    /** A malformed literal raises a ConverterException giving the offset, not the text. */
    #[TestWith(['', 0])]
    #[TestWith(['(1,"x', 5])]
    #[TestWith(['(1,2) x', 6])]
    public function testRefusesMalformedLiteral(string $text, int $offset): void
    {
        $this->expectException(ConverterException::class);
        $this->expectExceptionMessage(sprintf('Malformed composite literal at offset %d.', $offset));
        CompositeLiteral::parse($text);
    }

    /**
     * @param list<mixed> $parameters
     * @return array<string, mixed>
     * @throws FoundationException
     */
    private function query(Session $session, string $sql, array $parameters): array
    {
        return $session->getQueryManager()->query($sql, $parameters)->current();
    }
}
