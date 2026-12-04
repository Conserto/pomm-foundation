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

/**
 * Type names written into SQL by the converters, and by any converter outside Foundation that writes one
 * (NULL::type, ROW(...)::type).
 *
 * PostgreSQL reports a name without its quotes (Status, my-table, ORDER, user for "Status", "my-table", "ORDER",
 * "user") and folds an unquoted name to lower case. A part already quoted is kept; otherwise:
 *
 * - In a name qualified by its schema, as the Inspector reports the types outside pg_catalog, every part is quoted:
 *   the name is taken as PostgreSQL reports it (public.my_type gives "public"."my_type", public.ORDER gives
 *   "public"."ORDER", user.account gives "user"."account"). A qualified name relying on folding (PUBLIC.MY_TYPE for
 *   public.my_type) must be given in lower case.
 * - A name without schema can be an SQL alias or a keyword (int, varchar), written in upper case relying on folding
 *   (TEXT, INT4): such a name holds ASCII letters, digits, '_' and '$' only. It is quoted when it holds an ASCII upper
 *   case letter and any character other than A-Z, 0-9, '_' and '$', which no keyword written in upper case holds and
 *   which PostgreSQL, folding ASCII letters only, would keep as is (Status gives "Status", ÉTAT gives "ÉTAT"); or when
 *   PostgreSQL cannot read it unquoted: a character other than a letter, a digit, '_' or '$', or a leading digit or '$'
 *   (my-enum gives "my-enum"). A name PostgreSQL reads unquoted and holding no ASCII upper case letter has nothing to
 *   fold and is kept (État). For a type created as "STATUS" or "order", give the name quoted.
 *
 * This assumes a UTF-8 database: in a single-byte encoding (LATIN1), PostgreSQL also folds non-ASCII letters, so give
 * a name holding a non-ASCII upper case letter quoted.
 *
 * A name holding, outside quotes, a space or a control character, a parenthesis, a bracket other than its [] array
 * suffixes, a comma, a colon, a semicolon, a quote or more than one dot (character varying, numeric(10,2),
 * int4::text) is returned unchanged.
 *
 * This is not an escaping function: a name it does not recognise is returned unchanged. Give it type names from the
 * code, never from user input (use Connection::escapeIdentifier() for those).
 */
final class PgTypeName
{
    /** A name of one or two parts: a part is already quoted, or holds none of the characters above. */
    private const string NAME = '/^((?:"(?:[^"]|"")+"|[^\x00-\x20\x7F"\'().,:;\[\]]+))(?:\.((?:"(?:[^"]|"")+"|[^\x00-\x20\x7F"\'().,:;\[\]]+)))?\z/';

    /** A part PostgreSQL reads unquoted, before folding. */
    private const string IDENTIFIER = '/^[A-Za-z_\x80-\xFF][A-Za-z0-9_$\x80-\xFF]*\z/';

    /** The names already quoted, at most CACHE_SIZE: quote() runs for each value written. */
    private const int CACHE_SIZE = 1000;

    /** @var array<string, string> */
    private static array $quoted = [];

    /** The type name as it must be written in SQL, array suffixes included (MyType[][] gives "MyType"[][]). */
    public static function quote(string $type): string
    {
        if (isset(self::$quoted[$type])) {
            return self::$quoted[$type];
        }

        if (count(self::$quoted) >= self::CACHE_SIZE) {
            self::$quoted = [];
        }

        return self::$quoted[$type] = self::quoteName($type);
    }

    private static function quoteName(string $type): string
    {
        if (str_ends_with($type, '[]')) {
            return self::quoteName(substr($type, 0, -2)) . '[]';
        }

        if (preg_match(self::NAME, $type, $matches) !== 1) {
            return $type;
        }

        return isset($matches[2])
            ? self::quotePart($matches[1], true) . '.' . self::quotePart($matches[2], true)
            : self::quotePart($matches[1], false);
    }

    private static function quotePart(string $part, bool $qualified): string
    {
        if (str_starts_with($part, '"')) {
            return $part;
        }

        // An SQL keyword or alias relying on folding (TEXT, INT4) holds ASCII upper case letters, digits, '_' and '$'
        // only. With any other character in a name holding an ASCII upper case letter, the name is no keyword, and
        // PostgreSQL, which folds ASCII letters only, would change part of it: it is meant as written (Status, ÉTAT).
        $quoted = $qualified
            || preg_match(self::IDENTIFIER, $part) !== 1
            || (preg_match('/[A-Z]/', $part) === 1 && preg_match('/[^A-Z0-9_$]/', $part) === 1);

        return $quoted ? sprintf('"%s"', $part) : $part;
    }
}
