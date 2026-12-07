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

/**
 * A type name read into its parts, so that two spellings of the same type compare equal.
 *
 * @internal not part of the public API, may change without notice
 */
final readonly class TypeName
{
    /**
     * One or two parts separated by a dot, then the array suffixes. A part is quoted ('""' stands for '"'), or holds
     * no space, control character, quote, parenthesis, bracket, dot, comma, colon or semicolon.
     */
    private const string NAME = '/^(?<schema>(?&part)\.)?(?<name>(?&part))(?<dimensions>(?:\[\])*)\z'
        . '(?(DEFINE)(?<part>"(?:[^"\x00]|"")+"|[^\x00-\x20\x7F"\'().,:;\[\]]+))/';

    private function __construct(public ?string $schema, public string $name, public int $dimensions)
    {
    }

    /**
     * Read a type name as converters are registered: as PostgreSQL reports it (Status, public.my_type, int4[]), each
     * part taken exactly, without case folding; a quoted part ("Status", "public"."my_type") is taken unquoted. A
     * leading '_' is part of the name, not an array marker. Return null for a name it cannot read: a space or a
     * parenthesis outside quotes, more than two parts (character varying, numeric(10,2), a.b.c).
     */
    public static function fromRegistered(string $type): ?self
    {
        if (preg_match(self::NAME, $type, $matches) !== 1) {
            return null;
        }

        return new self(
            $matches['schema'] === '' ? null : self::unquote(substr($matches['schema'], 0, -1)),
            self::unquote($matches['name']),
            intdiv(strlen($matches['dimensions']), 2)
        );
    }

    /**
     * A string equal for two names of the same type, for comparisons only: pg_catalog.int4 and int4 give the same
     * key. No part holds a NUL byte, and a schema is never empty: the key is unambiguous.
     */
    public function key(): string
    {
        $schema = $this->schema === 'pg_catalog' ? null : $this->schema;

        return sprintf("%s\0%s\0%d", $schema ?? '', $this->name, $this->dimensions);
    }

    private static function unquote(string $part): string
    {
        return str_starts_with($part, '"') ? str_replace('""', '"', substr($part, 1, -1)) : $part;
    }
}
