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
use PommProject\Foundation\Exception\ConnectionException;
use PommProject\Foundation\Exception\ConverterException;
use PommProject\Foundation\Exception\FoundationException;
use PommProject\Foundation\Exception\SqlException;
use PommProject\Foundation\Session\Session;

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
     *   and bytes from 0x80), followed by none of the characters the 5.0 reading goes on with, then by a type modifier
     *   if any (<precision>: numbers, signed or not, strings or names, between parentheses, separated by commas,
     *   spaces allowed: numeric(10,2), numeric(10,-2), geometry(Point,4326), which do not change the type; a string
     *   holds no $*, as a part does), then by any number of [] or [n], spaces allowed (<dimensions>: int4[3] and
     *   int4 [] are int4 arrays, as PostgreSQL reads them). No part holds a $*, which is another parameter: an unclosed
     *   quote stops there.
     * - <incomplete>: set when the type may go on after the name: words, each with a type modifier if any, then [], as
     *   a type of several words ends (double precision[], timestamp with time zone[], character varying(10)[]), the
     *   name read being then its first word only. Such words may as well be the rest of the query (where array[],
     *   cast($*::text as int4[])), which no rule tells apart without a list of SQL's keywords: read() asks PostgreSQL
     *   (find()), which reads the type or the first word. Such a type starts with one of SQL's keywords, an unquoted word without schema
     *   (<quoted> is set before a quoted name): after another name, <incomplete> is not set. A type of several words
     *   that does not end with [] (double precision, timestamp with time zone, int4 array), or ends with [n], which
     *   could be a subscript (and arr[1]), does not set it.
     * - <former>: the type as 5.0 read it, the longest run of '\w', '.' and '"', then any number of [].
     *
     * Each match holds one $* only, at its start: there is one match for each $*, as orderParameters() numbers them.
     * A $* is always another parameter, even right after a name (INT4$*), where PostgreSQL would read on. The parts are
     * read possessively, without a backtracking frame for each character: a long name does not exhaust the PCRE stack.
     */
    private const string PATTERN = '/\$\*(?:::(?=(?<former>[\w."]+(?:\[\])*)|)'
        . '(?:(?>(?:(?<schema>(?&part))\.)?(?<quoted>(?="))?+(?<name>(?&part)))(?![\w."])(?:\s*+(?&precision))?+'
        . '(?:(?<dimensions>(?:\s*+\[\s*+\d*+\s*+\])++)'
        . '|(?(<schema>)(?!)|(?(<quoted>)(?!)|(?<incomplete>(?=(?:\s++(?&part)(?:\s*+(?&precision))?+)++\s*+\[\s*+\])))))?+)?)?'
        . '(?(DEFINE)(?<part>"(?:[^"$]++|""|\$(?!\*))++"|[A-Za-z_\x80-\xFF](?:[A-Za-z0-9_\x80-\xFF]++|\$(?!\*))*+)'
        . '(?<modifier>\s*+(?:[+-]?+\s*+(?:\d++(?:\.\d*+)?+|\.\d++)(?:[eE][+-]?+\d++)?+|\'(?:[^\'$]++|\'\'|\$(?!\*))*+\'|(?&part))\s*+)'
        . '(?<precision>\((?&modifier)(?:,(?&modifier))*+\)))/';

    /**
     * A word of a type name as SQL writes it, after spaces if any: a part as PATTERN reads it, a dot, a type modifier,
     * or [] with a size if any ([3]) (<token>). PostgreSQL's grammar reads a type of several words (double precision,
     * timestamp(3) with time zone), which no rule tells from the text following the type (text as label) without a
     * list of SQL's keywords: PostgreSQL is asked which words make the type (TypeCatalog::findType()).
     */
    private const string TOKEN = '/\G\s*+(?<token>(?&part)|\.|(?&precision)|\[\s*+\d*+\s*+\])'
        . '(?(DEFINE)(?<part>"(?:[^"$]++|""|\$(?!\*))++"|[A-Za-z_\x80-\xFF](?:[A-Za-z0-9_\x80-\xFF]++|\$(?!\*))*+)'
        . '(?<modifier>\s*+(?:[+-]?+\s*+(?:\d++(?:\.\d*+)?+|\.\d++)(?:[eE][+-]?+\d++)?+|\'(?:[^\'$]++|\'\'|\$(?!\*))*+\'|(?&part))\s*+)'
        . '(?<precision>\((?&modifier)(?:,(?&modifier))*+\)))/';

    /**
     * The words read after '$*::' to ask PostgreSQL the type they make: enough for the longest SQL type names
     * (timestamp(3) without time zone[][] has seven), each word read being one more round trip at most when the type
     * is first asked.
     */
    private const int MAX_TOKENS = 8;

    /**
     * The type of each $* parameter, '' for an untyped one. A type PostgreSQL reads is given as it reads it: each
     * unquoted part folded to lower case (ASCII letters only, as PostgreSQL does in UTF-8: see PgTypeName), a quoted part kept as
     * written, quotes included (INT4 gives int4, "Status" gives "Status", public."my type" is read whole), its
     * precision dropped and each [n] given as [] (numeric(10,2)[] gives numeric[], int4[3][3] int4[][]). If no
     * converter is registered under it, the type is given as 5.0 read it, quotes removed, without folding (Zstatus
     * for a converter registered as Zstatus), as is any other text after '::' (a.b.c, "unclosed, double precision
     * gives double). A type of several words is read so too (timestamp with time zone[] gives timestamp), unless
     * PostgreSQL is asked, as below: then double precision gives float8, timestamp with time zone[] timestamptz[].
     *
     * If the session's converter pooler gives no converter for either reading (ConverterPooler::getClient(), which
     * finds a converter client registered in the session too), PostgreSQL is asked the type written
     * (TypeCatalog::findType()), with up to MAX_TOKENS words, the most first: bigint gives int8, double precision[]
     * float8[], character varying(10) varchar, a type outside pg_catalog its schema and name quoted
     * ("public"."my_type"), else its name alone if only that has a converter, as ConvertedResultIterator reads a result
     * field, an array as many [] as written, one at least. That type is given if the pooler gives a
     * converter for it, else the type as 5.0 read it. The words a query gives for several parameters are asked once.
     * A type PATTERN marks as going on after its first word (<incomplete>: timestamp with time zone[]) is asked too,
     * though its first word has a converter: timestamp with time zone[] gives timestamptz[], cast($*::TEXT as int4[])
     * text.
     *
     * @param \Closure(): ?ConverterHolder $converterHolder the converters registered, called once at most, when the
     *                                                      two readings differ or when $session gives a session; null
     *                                                      to take PostgreSQL's reading (PostgreSQL is not asked)
     * @param ?\Closure(): ?Session        $session         the session to look the converters up and ask PostgreSQL the
     *                                                      type none is found for, called once at most, for the first
     *                                                      typed parameter; null, or a closure returning null (a client
     *                                                      without session), to ask nothing
     * @return list<string>
     * @throws ConnectionException|FoundationException|SqlException if PCRE fails to read the query, or the connection
     *                                                              fails asking PostgreSQL a type.
     */
    public static function read(string $sql, \Closure $converterHolder, ?\Closure $session = null): array
    {
        if (preg_match_all(self::PATTERN, $sql, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) === false) {
            // The types of the next parameters would be dropped: they would be sent unconverted.
            throw new FoundationException(sprintf('Cannot read the parameter types of the query: %s.', preg_last_error_msg()));
        }

        $types = [];
        $holder = null;
        $holderRead = false;
        $current = null;
        $sessionRead = $session === null;
        // The type found for the words after each '$*::', null for none: asked once for the query.
        $found = [];

        foreach ($matches as $match) {
            $former = str_replace('"', '', $match['former'][0] ?? '');
            $type = $match['name'][0] === null
                ? $former
                : ($match['schema'][0] === null ? '' : self::fold($match['schema'][0]) . '.')
                    . self::fold($match['name'][0]) . str_repeat('[]', substr_count($match['dimensions'][0] ?? '', '['));

            if ($type !== '' && !$sessionRead) {
                $current = $session();
                $sessionRead = true;
            }

            if ($type !== '' && ($type !== $former || $current !== null)) {
                if (!$holderRead) {
                    $holder = $converterHolder();
                    $holderRead = true;
                }

                // Without ConverterPooler, the converters are not known: PostgreSQL's reading is taken, as is.
                if ($holder !== null && $current !== null) {
                    // PostgreSQL's reading if the pooler gives a converter for it, a client registered in the session
                    // included (the type the query finds it under), else 5.0's.
                    $converted = self::hasConverter($current, $type);

                    if (!$converted && $type !== $former) {
                        $type = $former;
                        $converted = self::hasConverter($current, $type);
                    }

                    // A type marked as going on after its first word (<incomplete>) is asked even with a converter.
                    if (!$converted || $match['incomplete'][0] !== null) {
                        $type = self::find($sql, $match[0][1] + 4, $converted ? strlen($match[0][0] ?? '') - 4 : 0, $current, $found) ?? $type;
                    }
                } elseif ($holder !== null && $type !== $former && !$holder->hasType(self::elementType($type))) {
                    // Without session, the ConverterHolder alone is known.
                    $type = $former;
                }
            }

            $types[] = $type;
        }

        return $types;
    }

    /**
     * Does the session's converter pooler give a converter for this type, for the element type of an array, as the
     * query looks it up (ConverterPooler::getClient(), then PgArray)?
     *
     * @throws FoundationException
     */
    private static function hasConverter(Session $session, string $type): bool
    {
        try {
            $session->getClientUsingPooler('converter', self::elementType($type));
        } catch (ConverterException) {
            return false;
        }

        return true;
    }

    /**
     * The type PostgreSQL reads the words from this offset as, named as a converter is looked up under, if the
     * session's converter pooler gives one for it and the words it reads are longer than $read bytes; else null.
     *
     * @param int $read the length of the words read already as a type with a converter, which PostgreSQL reading no
     *                  more words does not replace (cast($*::integer as text[]) keeps integer); 0 for none
     * @param array<string, ?array{string, ?string}> $found the candidate PostgreSQL read and the type found for it,
     *                                                     for the words already read, by their longest candidate
     * @throws ConnectionException|FoundationException|SqlException
     */
    private static function find(string $sql, int $offset, int $read, Session $session, array &$found): ?string
    {
        // Each candidate, the words from the first one to one of them, with the number of [] written.
        $candidates = [];
        $start = $offset;
        $dimensions = 0;

        $previous = null;

        // One word more than MAX_TOKENS is read, to know whether the last candidate stops before a dot.
        for ($count = 0; $count <= self::MAX_TOKENS && preg_match(self::TOKEN, $sql, $token, 0, $offset) === 1; $count++) {
            // A type name starts with a part ('$*::.x' is no type; a space or a bracket after '::' is untyped).
            if ($count === 0 && $token['token'] === '.') {
                return null;
            }

            // No type name ends with a dot, and the words before one are a schema, not the type: not worth a round trip.
            if ($token['token'] === '.') {
                if ($previous !== '.') {
                    array_pop($candidates);
                }
            } elseif ($count === self::MAX_TOKENS) {
                break;
            } else {
                $dimensions += str_starts_with($token['token'], '[') ? 1 : 0;
                $candidates[] = [substr($sql, $start, $offset + strlen($token[0]) - $start), $dimensions];
            }

            $offset += strlen($token[0]);
            $previous = $token['token'];
        }

        if ($candidates === []) {
            return null;
        }

        $candidates = array_reverse($candidates);
        $key = $candidates[0][0];

        if (!array_key_exists($key, $found)) {
            $found[$key] = self::name($session, $candidates);
        }

        // Read by PostgreSQL as the words read already: the type they were read as is kept.
        return $found[$key] === null || strlen($found[$key][0]) <= $read ? null : $found[$key][1];
    }

    /**
     * The candidate PostgreSQL reads as a type, and the type named as a converter is looked up under, null if the
     * session's converter pooler gives none for it; null if PostgreSQL reads none.
     *
     * @param non-empty-list<array{string, int}> $candidates each candidate, the longest first, with its number of []
     * @return ?array{string, ?string}
     * @throws ConnectionException|FoundationException|SqlException
     */
    private static function name(Session $session, array $candidates): ?array
    {
        $connection = $session->getConnection();
        $type = TypeCatalog::findType($connection, array_column($candidates, 0));

        if ($type === null) {
            return null;
        }

        [$candidate, $oid] = $type;
        $type = TypeCatalog::getTypes($connection, [$oid])[$oid];
        $element = $type['element'] ?? $type;
        $dimensions = $type['element'] === null ? '' : str_repeat('[]', max(1, array_column($candidates, 1, 0)[$candidate] ?? 0));
        // As ConvertedResultIterator names a result field: qualified by its schema, else by its name alone.
        $names = $element['schema'] === 'pg_catalog'
            ? [$element['name']]
            : [sprintf('"%s"."%s"', str_replace('"', '""', $element['schema']), str_replace('"', '""', $element['name'])), $element['name']];

        foreach ($names as $name) {
            if (self::hasConverter($session, $name . $dimensions)) {
                return [$candidate, $name . $dimensions];
            }
        }

        return [$candidate, null];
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
