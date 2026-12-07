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

use PommProject\Foundation\Converter\ConverterHolder;
use PommProject\Foundation\Converter\PgArray;
use PommProject\Foundation\Exception\FoundationException;

/**
 * The types given to the $* parameters of a query ($*::int4), read as PostgreSQL reads them.
 *
 * @internal not part of the public API, may change without notice
 */
final class ParameterTypes
{
    /**
     * A $* parameter, then '::' and its type if any:
     *
     * - <schema> and <name>: the type as PostgreSQL reads it, one or two parts separated by a dot, each quoted ('""'
     *   stands for '"') or a PostgreSQL identifier (a letter, '_' or a byte from 0x80, then letters, digits, '_', '$'
     *   and bytes from 0x80), followed by none of the characters the 5.0 reading goes on with, then by any number of
     *   [] (<dimensions>). No part holds a $*, which is another parameter: an unclosed quote stops there.
     * - <former>: the type as 5.0 read it, the longest run of '\w', '.' and '"', then any number of [].
     *
     * Each match holds one $* only, at its start: there is one match for each $*, as orderParameters() numbers them.
     * A $* is always another parameter, even right after a name (INT4$*), where PostgreSQL would read on. The parts are
     * read possessively, without a backtracking frame for each character: a long name does not exhaust the PCRE stack.
     */
    private const string PATTERN = '/\$\*(?:::(?=(?<former>[\w."]+(?:\[\])*)|)'
        . '(?:(?>(?:(?<schema>(?&part))\.)?(?<name>(?&part)))(?![\w."])(?<dimensions>(?:\[\])*))?)?'
        . '(?(DEFINE)(?<part>"(?:[^"$]++|""|\$(?!\*))++"|[A-Za-z_\x80-\xFF](?:[A-Za-z0-9_\x80-\xFF]++|\$(?!\*))*+))/';

    /**
     * The type of each $* parameter, '' for an untyped one. A type PostgreSQL reads is given as it reads it: each
     * unquoted part folded to lower case (ASCII letters only, as PostgreSQL does in UTF-8: see PgTypeName), a quoted part kept as
     * written, quotes included (INT4 gives int4, "Status" gives "Status", public."my type" is read whole). If no
     * converter is registered under it, the type is given as 5.0 read it, quotes removed, without folding (Zstatus
     * for a converter registered as Zstatus), as is any other text after '::' (a.b.c, "unclosed, double precision
     * gives double).
     *
     * @param \Closure(): ?ConverterHolder $converterHolder the converters registered, called once at most, when the
     *                                                      two readings differ; null to take PostgreSQL's reading
     * @return list<string>
     * @throws FoundationException if PCRE fails to read the query.
     */
    public static function read(string $sql, \Closure $converterHolder): array
    {
        if (preg_match_all(self::PATTERN, $sql, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL) === false) {
            // The types of the next parameters would be dropped: they would be sent unconverted.
            throw new FoundationException(sprintf('Cannot read the parameter types of the query: %s.', preg_last_error_msg()));
        }

        $types = [];
        $holder = null;
        $holderRead = false;

        foreach ($matches as $match) {
            $former = str_replace('"', '', $match['former'] ?? '');
            $type = $match['name'] === null
                ? $former
                : ($match['schema'] === null ? '' : self::fold($match['schema']) . '.')
                    . self::fold($match['name']) . $match['dimensions'];

            if ($type !== $former) {
                if (!$holderRead) {
                    $holder = $converterHolder();
                    $holderRead = true;
                }

                $type = $holder === null || $holder->hasType(self::elementType($type)) ? $type : $former;
            }

            $types[] = $type;
        }

        return $types;
    }

    /** A part as PostgreSQL reads it: unquoted, folded to lower case (ASCII letters only); quoted, kept as written. */
    private static function fold(string $part): string
    {
        return str_starts_with($part, '"') ? $part : strtolower($part);
    }

    /**
     * The type the converter is looked up under, as ConverterPooler and PgArray do, each sub-type of an array again
     * through the pooler: int4 for int4[][], _int4 or _int4[].
     */
    private static function elementType(string $type): string
    {
        while (($subType = PgArray::getSubType($type)) !== $type) {
            $type = $subType;
        }

        return $type;
    }
}
