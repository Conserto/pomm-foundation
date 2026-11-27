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

namespace PommProject\Foundation\Tests\Unit\Internal;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PommProject\Foundation\Exception\ConverterException;
use PommProject\Foundation\Internal\PgLiteral;

/**
 * Expected values checked against PostgreSQL 18 (array_to_json() / row_to_json() of the same literal).
 */
#[CoversClass(PgLiteral::class)]
final class PgLiteralTest extends TestCase
{
    /**
     * @param list<mixed> $expected
     * @throws ConverterException
     */
    #[DataProvider('arrays')]
    public function testParseArray(string $literal, array $expected, string $delimiter = ','): void
    {
        self::assertSame($expected, PgLiteral::parseArray($literal, $delimiter));
    }

    /** @return iterable<string, array{0: string, 1: list<mixed>, 2?: string}> */
    public static function arrays(): iterable
    {
        yield 'empty' => ['{}', []];
        yield 'empty with spaces' => [' { } ', []];
        yield 'bare' => ['{1,2,3}', ['1', '2', '3']];
        yield 'NULL in any case' => ['{NULL,null,NuLl}', [null, null, null]];
        yield 'quoted NULL is a string' => ['{"NULL"}', ['NULL']];
        yield 'escaped NULL is a string' => ['{\\NULL}', ['NULL']];
        yield 'quoted empty string' => ['{""}', ['']];
        yield 'quotes and backslashes' => ['{"a\\"b","c\\\\d","e,f","g}h","i{j"}', ['a"b', 'c\\d', 'e,f', 'g}h', 'i{j']];
        yield 'spaces around elements' => ['{ a b , "c" ,x\\ }', ['a b', 'c', 'x ']];
        yield 'spaces kept in quotes' => ['{" a "}', [' a ']];
        yield 'spaces after a quoted element' => ['{"a" , "b" }', ['a', 'b']];
        yield 'two dimensions' => ['{{1,2},{3,NULL}}', [['1', '2'], ['3', null]]];
        yield 'three dimensions' => ['{{{1}},{{2}}}', [[['1']], [['2']]]];
        yield 'bounds' => ['[0:1]={1,2}', ['1', '2']];
        yield 'bounds of two dimensions' => ['[1:1][-1:0]={{1,2}}', [['1', '2']]];
        yield 'quoted composite' => ['{"(1,\\"a\\"\\"b\\")",NULL}', ['(1,"a""b")', null]];
        yield 'box' => ['{(1,1),(0,0);(2,2),(1,1)}', ['(1,1),(0,0)', '(2,2),(1,1)'], ';'];
        yield 'quoted box' => ['{"(1,1),(0,0)";"(2,2),(1,1)"}', ['(1,1),(0,0)', '(2,2),(1,1)'], ';'];
        yield 'six dimensions' => ['{{{{{{1}}}}}}', [[[[[['1']]]]]]];
        yield 'empty sub-arrays' => ['{{},{}}', []];
        yield 'empty sub-arrays with spaces' => ['{{ }}', []];
        yield 'empty sub-sub-arrays' => ['{{{}},{{}}}', []];
        yield 'upper bound only' => ['[2]={1,2}', ['1', '2']];
        yield 'bounds of two dimensions, mixed forms' => ['[1:2][3]={{1,2,3},{4,5,6}}', [['1', '2', '3'], ['4', '5', '6']]];
        yield 'spaces around =' => [' [1:2] = {1,2}', ['1', '2']];
        yield 'spaces between bounds' => ['[1:2]  [1:1]={{1},{2}}', [['1'], ['2']]];
        yield 'int4 bounds' => ['[-2147483648:-2147483647]={1,2}', ['1', '2']];
        yield 'highest upper bound' => ['[2147483646:2147483646]={1}', ['1']];
    }

    /**
     * @throws ConverterException
     */
    #[TestWith([''])]
    #[TestWith(['1,2'])]
    #[TestWith(['{1,2'])]
    #[TestWith(['{1,2}}'])]
    #[TestWith(['{1,2} x'])]
    #[TestWith(['{1,,2}'])]
    #[TestWith(['{,}'])]
    #[TestWith(['{1,{2}}'])]
    #[TestWith(['{{1},2}'])]
    #[TestWith(['{"a}'])]
    #[TestWith(['{a\\'])]
    #[TestWith(['{a{b}'])]
    #[TestWith(['{"a"b"}'])]
    #[TestWith(['{"a"b}'])]
    #[TestWith(['{a"b"}'])]
    #[TestWith(['{"a" "b"}'])]
    #[TestWith(['[1:2]{1,2}'])]
    #[TestWith(['[a:b]={1}'])]
    #[TestWith(['{{{{{{{1}}}}}}}'])]
    #[TestWith(['{{1,2},{3}}'])]
    #[TestWith(['{{1},{}}'])]
    #[TestWith(['{{},{1}}'])]
    #[TestWith(['{{{1,2}},{{3}}}'])]
    #[TestWith(['{{},{{}}}'])]
    #[TestWith(['{{{}},{}}'])]
    #[TestWith(['{{{},{}},{{}}}'])]
    #[TestWith(['[1:5]={1,2}'])]
    #[TestWith(['[1:2]={{1},{2}}'])]
    #[TestWith(['[ 1:2]={1,2}'])]
    #[TestWith(['[1: 2]={1,2}'])]
    #[TestWith(['[2:1]={}'])]
    #[TestWith(['[1:0]={}'])]
    #[TestWith(['[1:1]={}'])]
    #[TestWith(['[2147483647:2147483648]={1,2}'])]
    #[TestWith(['[2147483647:2147483647]={1}'])]
    public function testParseArrayRefusesMalformedLiteral(string $literal): void
    {
        $this->expectException(ConverterException::class);
        $this->expectExceptionMessageMatches('/^Malformed array literal/');
        PgLiteral::parseArray($literal);
    }

    /**
     * The error gives the offset only: the text may hold sensitive data.
     *
     * @throws ConverterException
     */
    public function testErrorDoesNotEchoTheText(): void
    {
        $this->expectExceptionMessage('Malformed array literal at offset 7.');
        PgLiteral::parseArray('{secret');
    }

    /**
     * @param list<?string> $expected
     * @throws ConverterException
     */
    #[DataProvider('records')]
    public function testParseRecord(string $literal, array $expected): void
    {
        self::assertSame($expected, PgLiteral::parseRecord($literal));
    }

    /** @return iterable<string, array{string, list<?string>}> */
    public static function records(): iterable
    {
        yield 'one field' => ['(1)', ['1']];
        yield 'empty fields are NULL' => ['(,)', [null, null]];
        yield 'NULL and empty string' => ['(,"")', [null, '']];
        yield 'bare NULL is a string' => ['(NULL)', ['NULL']];
        yield 'as PostgreSQL writes them' => [
            '(,"","a""b","c\\\\d"," e ","f,g","(h)")',
            [null, '', 'a"b', 'c\\d', ' e ', 'f,g', '(h)'],
        ];
        yield 'spaces kept' => ['( a , b )', [' a ', ' b ']];
        yield 'quotes inside a field' => ['(d"e,f"g)', ['de,fg']];
        yield 'escapes outside quotes' => ['(a\\,b,\\))', ['a,b', ')']];
        yield 'nested composite' => ['(1,"(2,""x""""y"")")', ['1', '(2,"x""y")']];
        yield 'array field' => ['(1,"{a,""b c""}")', ['1', '{a,"b c"}']];
        yield 'commas and quotes do not add fields' => ['("a\\\\"",b,""",c)', ['a\\",b,"', 'c']];
    }

    /**
     * @throws ConverterException
     */
    #[TestWith([''])]
    #[TestWith(['1,2'])]
    #[TestWith(['(1,2'])]
    #[TestWith(['(1,"2)'])]
    #[TestWith(['(1)x'])]
    #[TestWith(['(1))'])]
    #[TestWith(['(a\\'])]
    public function testParseRecordRefusesMalformedLiteral(string $literal): void
    {
        $this->expectException(ConverterException::class);
        $this->expectExceptionMessageMatches('/^Malformed composite literal/');
        PgLiteral::parseRecord($literal);
    }

    /**
     * Long inputs are read in runs, not character by character.
     *
     * @throws ConverterException
     */
    public function testLongInput(): void
    {
        $text = str_repeat('a', 1_000_000);

        self::assertSame([$text, $text], PgLiteral::parseArray(sprintf('{%s,"%s"}', $text, $text)));
        self::assertSame([$text, $text], PgLiteral::parseRecord(sprintf('(%s,"%s")', $text, $text)));
    }
}
