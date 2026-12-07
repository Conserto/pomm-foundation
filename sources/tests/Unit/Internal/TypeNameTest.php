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
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PommProject\Foundation\Internal\TypeName;

#[CoversClass(TypeName::class)]
final class TypeNameTest extends TestCase
{
    /** Each part is taken exactly, a quoted one unquoted; a leading '_' is part of the name. */
    #[TestWith(['int4', null, 'int4', 0])]
    #[TestWith(['Status', null, 'Status', 0])]
    #[TestWith(['TEXT', null, 'TEXT', 0])]
    #[TestWith(['"Status"', null, 'Status', 0])]
    #[TestWith(['"char"', null, 'char', 0])]
    #[TestWith(['"My""Type"', null, 'My"Type', 0])]
    #[TestWith(['""""', null, '"', 0])]
    #[TestWith(['"my.type"', null, 'my.type', 0])]
    #[TestWith(['"my type"', null, 'my type', 0])]
    #[TestWith(['my-enum', null, 'my-enum', 0])]
    #[TestWith(['_int4', null, '_int4', 0])]
    #[TestWith(['État', null, 'État', 0])]
    #[TestWith(['public.my_type', 'public', 'my_type', 0])]
    #[TestWith(['"public"."my_type"', 'public', 'my_type', 0])]
    #[TestWith(['public."ORDER"', 'public', 'ORDER', 0])]
    #[TestWith(['"public".Status', 'public', 'Status', 0])]
    #[TestWith(['pg_catalog.int4', 'pg_catalog', 'int4', 0])]
    #[TestWith(['int4[]', null, 'int4', 1])]
    #[TestWith(['"Status"[][]', null, 'Status', 2])]
    #[TestWith(['public.my_type[]', 'public', 'my_type', 1])]
    public function testReadsNames(string $type, ?string $schema, string $name, int $dimensions): void
    {
        $read = TypeName::fromRegistered($type);

        self::assertNotNull($read);
        self::assertSame([$schema, $name, $dimensions], [$read->schema, $read->name, $read->dimensions]);
    }

    #[TestWith(['character varying'])]
    #[TestWith(['numeric(10,2)'])]
    #[TestWith(['pg_catalog.numeric(10,2)'])]
    #[TestWith(['a.b.c'])]
    #[TestWith(['"a"."b"."c"'])]
    #[TestWith(['public.'])]
    #[TestWith(['.int4'])]
    #[TestWith(['public.my"type'])]
    #[TestWith(['"Status'])]
    #[TestWith(['"Status"x'])]
    #[TestWith(['""'])]
    #[TestWith(['"a""'])]
    #[TestWith(["\"a\0b\""])]
    #[TestWith(["a\0b"])]
    #[TestWith(["Status\n"])]
    #[TestWith(['Status['])]
    #[TestWith(['[]'])]
    #[TestWith(['int4::text'])]
    #[TestWith(['text;'])]
    #[TestWith(["it's"])]
    #[TestWith([''])]
    public function testRejectsNames(string $type): void
    {
        self::assertNull(TypeName::fromRegistered($type));
    }

    /** Spellings of the same type give the same key: quoted or not, with or without the schema pg_catalog. */
    #[TestWith(['Status', '"Status"'])]
    #[TestWith(['char', '"char"'])]
    #[TestWith(['public.my_type', '"public"."my_type"'])]
    #[TestWith(['public.my_type', 'public."my_type"'])]
    #[TestWith(['int4', 'pg_catalog.int4'])]
    #[TestWith(['int4', '"pg_catalog"."int4"'])]
    #[TestWith(['int4[]', 'pg_catalog."int4"[]'])]
    public function testSameKey(string $type, string $other): void
    {
        self::assertSame(self::key($type), self::key($other));
    }

    /** Different types give different keys: no case folding, and a dot inside quotes is part of the name. */
    #[TestWith(['Status', 'status'])]
    #[TestWith(['"Status"', 'STATUS'])]
    #[TestWith(['my.type', '"my.type"'])]
    #[TestWith(['"a.b".c', 'a."b.c"'])]
    #[TestWith(['public.my_type', 'my_type'])]
    #[TestWith(['other.int4', 'int4'])]
    #[TestWith(['PG_CATALOG.int4', 'int4'])]
    #[TestWith(['"PG_CATALOG".int4', 'int4'])]
    #[TestWith(['int4', 'int4[]'])]
    #[TestWith(['int4[]', 'int4[][]'])]
    #[TestWith(['_int4', 'int4[]'])]
    public function testDifferentKeys(string $type, string $other): void
    {
        self::assertNotSame(self::key($type), self::key($other));
    }

    private static function key(string $type): string
    {
        $read = TypeName::fromRegistered($type);
        self::assertNotNull($read);

        return $read->key();
    }
}
