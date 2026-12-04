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
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PommProject\Foundation\Converter\PgTypeName;

#[CoversClass(PgTypeName::class)]
final class PgTypeNameTest extends TestCase
{
    /** Names written unchanged: PostgreSQL reads them as they are, or folds them as before, or they are not recognised. */
    #[TestWith(['int4'])]
    #[TestWith(['_int4'])]
    #[TestWith(['TEXT'])]
    #[TestWith(['timestamp with time zone'])]
    #[TestWith(['varchar(255)'])]
    #[TestWith(['numeric(10,2)'])]
    #[TestWith(['pg_catalog.numeric(10,2)'])]
    #[TestWith(['"Status"'])]
    #[TestWith(['"My""Type"'])]
    #[TestWith(['"public"."Status"'])]
    #[TestWith(['"public"."my.type"'])]
    #[TestWith(['été'])]
    #[TestWith(['État'])]
    #[TestWith(['ÉÉ'])]
    #[TestWith(['MY_TYPE$2'])]
    #[TestWith(['order'])]
    #[TestWith(['int'])]
    #[TestWith(["Status\n"])]
    #[TestWith(['int4[][]'])]
    #[TestWith(['"Status"[]'])]
    #[TestWith(['Status['])]
    #[TestWith(['public.my type'])]
    #[TestWith(['public.my"type'])]
    #[TestWith(['a.b.c'])]
    #[TestWith(['public.'])]
    #[TestWith(['int4::text'])]
    #[TestWith(['text;'])]
    #[TestWith(["it's"])]
    #[TestWith(["a\0b"])]
    #[TestWith(["public.a\tb"])]
    #[TestWith([''])]
    public function testKeepsNames(string $type): void
    {
        self::assertSame($type, PgTypeName::quote($type));
    }

    /**
     * Without schema, a name holding an ASCII upper case letter and any character no SQL keyword holds (other than
     * A-Z, 0-9, '_' and '$') is quoted: PostgreSQL, folding ASCII letters only, would change part of it.
     */
    #[TestWith(['Status', '"Status"'])]
    #[TestWith(['Catégorie', '"Catégorie"'])]
    #[TestWith(['éTAT', '"éTAT"'])]
    #[TestWith(['ÉTAT', '"ÉTAT"'])]
    #[TestWith(['Aǅ', '"Aǅ"'])]
    #[TestWith(['Nº', '"Nº"'])]
    #[TestWith(["E\u{301}TAT", "\"E\u{301}TAT\""])]
    #[TestWith(["MYTYPE\xC9", "\"MYTYPE\xC9\""])]
    #[TestWith(["MyType\xE9", "\"MyType\xE9\""])]
    #[TestWith(['Status[]', '"Status"[]'])]
    public function testQuotesCaseSensitiveNames(string $type, string $expected): void
    {
        self::assertSame($expected, PgTypeName::quote($type));
    }

    /** In a qualified name, every part is quoted: the name is taken as PostgreSQL reports it. */
    #[TestWith(['pg_catalog.int4', '"pg_catalog"."int4"'])]
    #[TestWith(['my_schema.my_type', '"my_schema"."my_type"'])]
    #[TestWith(['user.account', '"user"."account"'])]
    #[TestWith(['public.order[]', '"public"."order"[]'])]
    #[TestWith(['public.Status', '"public"."Status"'])]
    #[TestWith(['MySchema.Status[][]', '"MySchema"."Status"[][]'])]
    #[TestWith(['"MySchema".Status', '"MySchema"."Status"'])]
    #[TestWith(['public.été', '"public"."été"'])]
    #[TestWith(['public.ORDER', '"public"."ORDER"'])]
    #[TestWith(['MYSCHEMA.status', '"MYSCHEMA"."status"'])]
    #[TestWith(['PG_CATALOG.INT4', '"PG_CATALOG"."INT4"'])]
    #[TestWith(['PUBLIC.ÉTAT', '"PUBLIC"."ÉTAT"'])]
    #[TestWith(['PUBLIC.MY-TABLE', '"PUBLIC"."MY-TABLE"'])]
    #[TestWith(['PUBLIC.$TYPE', '"PUBLIC"."$TYPE"'])]
    public function testQuotesLowerCaseQualifiedParts(string $type, string $expected): void
    {
        self::assertSame($expected, PgTypeName::quote($type));
    }

    /** A part PostgreSQL cannot read unquoted is quoted: a character outside an identifier, a leading digit or '$'. */
    #[TestWith(['my-enum', '"my-enum"'])]
    #[TestWith(['MY-ENUM', '"MY-ENUM"'])]
    #[TestWith(['1type', '"1type"'])]
    #[TestWith(['public.my-table[]', '"public"."my-table"[]'])]
    #[TestWith(['$type', '"$type"'])]
    public function testQuotesOtherCharacters(string $type, string $expected): void
    {
        self::assertSame($expected, PgTypeName::quote($type));
    }

    /** Names quoted before the cache of quoted names is emptied are quoted the same after. */
    public function testQuotesTheSameOnceTheCacheIsEmptied(): void
    {
        self::assertSame('"Status"[]', PgTypeName::quote('Status[]'));
        self::assertSame('"public"."Status"', PgTypeName::quote('public.Status'));

        // More names than the cache holds: it is emptied on the way.
        for ($i = 0; $i < 1001; $i++) {
            PgTypeName::quote(sprintf('Type%d', $i));
        }

        $quoted = new \ReflectionProperty(PgTypeName::class, 'quoted')->getValue();
        self::assertIsArray($quoted);
        self::assertLessThanOrEqual(1000, count($quoted), 'the cache is bounded');
        self::assertArrayNotHasKey('Status[]', $quoted, 'the cache was emptied');

        self::assertSame('"Status"[]', PgTypeName::quote('Status[]'));
        self::assertSame('"public"."Status"', PgTypeName::quote('public.Status'));
        self::assertSame('"Type1000"', PgTypeName::quote('Type1000'));
    }
}
