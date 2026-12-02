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

namespace PommProject\Foundation\Internal;

use PommProject\Foundation\Exception\ConverterException;

/**
 * Array and composite literals read as PostgreSQL reads them (array_in, record_in), quotes and escapes included.
 *
 * Errors give the offset only, not the text: it may hold sensitive data.
 *
 * @internal not part of the public API, may change without notice
 */
final class PgLiteral
{
    /** PostgreSQL's maximum number of array dimensions (MAXDIM). */
    private const int MAX_DIMENSIONS = 6;

    /** Whitespace as array_in skips it. */
    private const string SPACES = " \t\n\r\v\f";

    /**
     * The elements of an array literal: a string per element, null for an unquoted NULL, a list per sub-array.
     * Dimension bounds ('[0:1]={1,2}', '[2]={1,2}') are checked against the elements, then dropped: the list always
     * starts at 0. Sub-arrays must have matching dimensions, and sub-arrays all empty make an empty array, as in
     * PostgreSQL.
     *
     * @param string $delimiter ';' for box, ',' for every other built-in type
     * @return list<mixed> strings, nulls or, for a multidimensional array, lists of them
     * @throws ConverterException when the text is not an array literal
     */
    public static function parseArray(string $text, string $delimiter = ','): array
    {
        $pos = strspn($text, self::SPACES);
        $lengths = null;

        if (($text[$pos] ?? '') === '[') {
            $lengths = self::readBounds($text, $pos);
        }

        $start = $pos;
        $elements = self::parseArrayLevel($text, $pos, $delimiter, 1, $shape);
        $pos += strspn($text, self::SPACES, $pos);

        if ($pos !== strlen($text) || ($lengths !== null && ($elements === [] || $shape !== $lengths))) {
            throw self::malformed('array', $lengths !== null && $pos === strlen($text) ? $start : $pos);
        }

        return $elements;
    }

    /**
     * The fields of a composite literal: a string per field, null for a field left empty (SQL NULL).
     *
     * @return list<?string>
     * @throws ConverterException when the text is not a composite literal
     */
    public static function parseRecord(string $text): array
    {
        $length = strlen($text);
        $pos = strspn($text, self::SPACES);

        if (($text[$pos] ?? '') !== '(') {
            throw self::malformed('composite', $pos);
        }

        ++$pos;
        $fields = [];

        while (true) {
            $field = '';
            $isNull = true;
            $inQuotes = false;

            while (true) {
                if ($pos >= $length) {
                    throw self::malformed('composite', $pos);
                }

                $char = $text[$pos];

                if ($inQuotes) {
                    $run = strcspn($text, '"\\', $pos);
                    $field .= substr($text, $pos, $run);
                    $pos += $run;

                    if ($pos >= $length) {
                        throw self::malformed('composite', $pos);
                    }

                    if ($text[$pos] === '\\') {
                        $field .= self::escaped($text, $pos, 'composite');
                    } elseif (($text[$pos + 1] ?? '') === '"') {
                        // A doubled quote inside quotes is a quote.
                        $field .= '"';
                        $pos += 2;
                    } else {
                        $inQuotes = false;
                        ++$pos;
                    }

                    continue;
                }

                if ($char === ',' || $char === ')') {
                    break;
                }

                $isNull = false;

                if ($char === '"') {
                    $inQuotes = true;
                    ++$pos;
                } elseif ($char === '\\') {
                    $field .= self::escaped($text, $pos, 'composite');
                } else {
                    $run = strcspn($text, ',)"\\', $pos);
                    $field .= substr($text, $pos, $run);
                    $pos += $run;
                }
            }

            $fields[] = $isNull ? null : $field;

            if ($text[$pos++] === ')') {
                break;
            }
        }

        $pos += strspn($text, self::SPACES, $pos);

        if ($pos !== $length) {
            throw self::malformed('composite', $pos);
        }

        return $fields;
    }

    /**
     * The length of each dimension given by bounds such as '[0:1][3]=', the position moved past the '='.
     *
     * @return list<int>
     * @throws ConverterException
     */
    private static function readBounds(string $text, int &$pos): array
    {
        if (preg_match('/\G((?:\s*+\[[+-]?\d++(?::[+-]?\d++)?])++)\s*+=\s*+/', $text, $matches, 0, $pos) !== 1) {
            throw self::malformed('array', $pos);
        }

        preg_match_all('/\[([+-]?\d++)(?::([+-]?\d++))?]/', $matches[1], $bounds, PREG_SET_ORDER);
        $lengths = [];

        foreach ($bounds as $bound) {
            [$lower, $upper] = isset($bound[2]) ? [(int) $bound[1], (int) $bound[2]] : [1, (int) $bound[1]];

            // PostgreSQL's bounds are int4, and the upper bound must leave room for one more element.
            if ($upper < $lower || $lower < -2_147_483_648 || $upper >= 2_147_483_647) {
                throw self::malformed('array', $pos);
            }

            $lengths[] = $upper - $lower + 1;
        }

        $pos += strlen($matches[0]);

        return $lengths;
    }

    /**
     * One level of braces, from the opening brace to the closing one, included. $shape receives the length of each of
     * its dimensions, empty levels included ({{},{}} is [2, 0]): sub-arrays must have the same shape, as PostgreSQL
     * requires ({{1,2},{3}} and {{},{{}}} are refused). Sub-arrays all empty make an empty array ({{},{}} is {}).
     *
     * @param list<int>|null $shape
     * @param-out list<int> $shape
     * @return list<mixed>
     * @throws ConverterException
     */
    private static function parseArrayLevel(string $text, int &$pos, string $delimiter, int $depth, ?array &$shape): array
    {
        if (($text[$pos] ?? '') !== '{') {
            throw self::malformed('array', $pos);
        }

        if ($depth > self::MAX_DIMENSIONS) {
            throw new ConverterException(
                sprintf('Malformed array literal: more than %d dimensions.', self::MAX_DIMENSIONS)
            );
        }

        ++$pos;
        $pos += strspn($text, self::SPACES, $pos);
        $shape = [0];

        if (($text[$pos] ?? '') === '}') {
            ++$pos;

            return [];
        }

        $elements = [];
        $subShape = null;
        $subArrays = 0;

        while (true) {
            $pos += strspn($text, self::SPACES, $pos);
            $start = $pos;

            if (($text[$pos] ?? '') === '{') {
                $elements[] = self::parseArrayLevel($text, $pos, $delimiter, $depth + 1, $shapeOfThis);
                ++$subArrays;

                if ($subShape !== null && $shapeOfThis !== $subShape) {
                    throw new ConverterException(
                        sprintf('Malformed array literal at offset %d: sub-arrays must have matching dimensions.', $start)
                    );
                }

                $subShape = $shapeOfThis;
            } else {
                $elements[] = self::readArrayElement($text, $pos, $delimiter);
            }

            // A level holds either elements or sub-arrays, as PostgreSQL requires.
            if ($subArrays !== 0 && $subArrays !== count($elements)) {
                throw self::malformed('array', $start);
            }

            $pos += strspn($text, self::SPACES, $pos);
            $char = $text[$pos] ?? '';
            ++$pos;

            if ($char === '}') {
                $shape = [count($elements), ...($subShape ?? [])];

                // Sub-arrays all empty make an empty array.
                return $subShape !== null && in_array(0, $subShape, true) ? [] : $elements;
            }

            if ($char !== $delimiter) {
                throw self::malformed('array', $pos - 1);
            }
        }
    }

    /**
     * An element outside braces: quoted as a whole, or bare up to the delimiter or the closing brace, its trailing
     * whitespace dropped unless escaped. A bare NULL, in any case, is SQL NULL. As in PostgreSQL, an element cannot mix
     * quoted and bare parts ({"a"b} or {a"b"}).
     *
     * @throws ConverterException
     */
    private static function readArrayElement(string $text, int &$pos, string $delimiter): ?string
    {
        $length = strlen($text);
        $value = '';

        if (($text[$pos] ?? '') === '"') {
            ++$pos;

            while (true) {
                $run = strcspn($text, '"\\', $pos);
                $value .= substr($text, $pos, $run);
                $pos += $run;

                if ($pos >= $length) {
                    throw self::malformed('array', $pos);
                }

                if ($text[$pos] === '"') {
                    ++$pos;

                    return $value;
                }

                $value .= self::escaped($text, $pos, 'array');
            }
        }

        // Length of $value up to its last character that is not bare whitespace.
        $kept = 0;
        $escaped = false;

        while ($pos < $length) {
            $char = $text[$pos];

            if ($char === $delimiter || $char === '}') {
                break;
            }

            if ($char === '\\') {
                $escaped = true;
                $value .= self::escaped($text, $pos, 'array');
                $kept = strlen($value);
            } elseif ($char === '"' || $char === '{') {
                throw self::malformed('array', $pos);
            } else {
                $run = strcspn($text, $delimiter . '}"\\{', $pos);
                $chunk = substr($text, $pos, $run);
                $pos += $run;
                $value .= $chunk;
                $trimmed = rtrim($chunk, self::SPACES);

                if ($trimmed !== '') {
                    $kept = strlen($value) - strlen($chunk) + strlen($trimmed);
                }
            }
        }

        if ($pos >= $length) {
            throw self::malformed('array', $pos);
        }

        $value = substr($value, 0, $kept);

        if (!$escaped) {
            if ($value === '') {
                throw self::malformed('array', $pos);
            }

            if (strcasecmp($value, 'NULL') === 0) {
                return null;
            }
        }

        return $value;
    }

    /**
     * The character a backslash escapes, the position moved past both.
     *
     * @throws ConverterException
     */
    private static function escaped(string $text, int &$pos, string $kind): string
    {
        if ($pos + 1 >= strlen($text)) {
            throw self::malformed($kind, $pos);
        }

        $pos += 2;

        return $text[$pos - 1];
    }

    private static function malformed(string $kind, int $pos): ConverterException
    {
        return new ConverterException(sprintf('Malformed %s literal at offset %d.', $kind, $pos));
    }
}
