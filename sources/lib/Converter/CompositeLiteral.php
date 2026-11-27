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

namespace PommProject\Foundation\Converter;

use PommProject\Foundation\Exception\ConverterException;
use PommProject\Foundation\Internal\PgLiteral;

/**
 * Composite literals, (field,field,...), read as PostgreSQL reads them (record_in) and written so that it reads them
 * back: quotes and backslashes escaped, an empty field for SQL NULL and "" for an empty string. PgComposite uses it; a
 * converter outside Foundation that reads or writes composite values uses it too, and converts the fields itself.
 */
final class CompositeLiteral
{
    /**
     * The fields of a composite literal, in order: a string per field, null for a field left empty (SQL NULL). A
     * composite without fields is written '()', which reads as one empty field: [null].
     *
     * @return list<?string>
     * @throws ConverterException when the text is not a composite literal; the message gives the offset, not the text
     */
    public static function parse(string $text): array
    {
        return PgLiteral::parseRecord($text);
    }

    /**
     * The composite literal of the given fields, in order, already in PostgreSQL's text format: null is SQL NULL, ''
     * an empty string. A field holding a separator, a space, a parenthesis, a quote or a backslash is quoted, its quotes
     * and backslashes escaped with a backslash. As in PostgreSQL, one NULL field ([null]) and no field ([]) are both
     * written '()'.
     *
     * @param array<array-key, ?string> $fields
     * @throws \TypeError for a field that is neither a string nor null
     */
    public static function write(array $fields): string
    {
        $written = [];

        // A loop, not array_map(): a callback called by PHP itself converts a field of another type (false to '').
        foreach ($fields as $field) {
            $written[] = self::field($field);
        }

        return sprintf('(%s)', implode(',', $written));
    }

    private static function field(?string $field): string
    {
        return match (true) {
            $field === null => '',
            $field === '' => '""',
            preg_match('/[,\s()"\\\\]/', $field) === 1 => sprintf('"%s"', addcslashes($field, '"\\')),
            default => $field,
        };
    }
}
