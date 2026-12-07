<?php

/*
 * This file is part of Pomm's Foundation package.
 *
 * (c) 2014 - 2015 Grégoire HUBERT <hubert.greg@gmail.com>
 * (c) Conserto
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace PommProject\Foundation\Tests\Unit\Converter;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PommProject\Foundation\Converter\ConverterHolder;
use PommProject\Foundation\Converter\PgString;
use PommProject\Foundation\Exception\ConverterException;
use PommProject\Foundation\Exception\FoundationException;
use PommProject\Foundation\Tests\Fixture\DumbConverter;

#[CoversClass(ConverterHolder::class)]
final class ConverterHolderTest extends TestCase
{
    /**
     * @throws FoundationException
     */
    public function testRegisterConverter(): void
    {
        $holder = new ConverterHolder();

        self::assertSame(
            ['schema.type', 'public.dumb'],
            $holder->registerConverter('Dumb', new DumbConverter(), ['schema.type', 'public.dumb'])->getTypes()
        );
        self::assertSame(['Dumb'], $holder->getConverterNames());
        self::assertInstanceOf(DumbConverter::class, $holder->getConverterForType('public.dumb'));
    }

    /**
     * @throws FoundationException
     */
    public function testHasConverterName(): void
    {
        $holder = new ConverterHolder();

        self::assertFalse($holder->hasConverterName('Dumb'));
        self::assertTrue(
            $holder->registerConverter('Dumb', new DumbConverter(), ['schema.type', 'public.dumb'])
                ->hasConverterName('Dumb')
        );
    }

    /**
     * @throws FoundationException
     */
    public function testGetConverter(): void
    {
        $holder = new ConverterHolder();

        self::assertNull($holder->getConverter('Dumb'));
        self::assertInstanceOf(
            DumbConverter::class,
            $holder->registerConverter('Dumb', new DumbConverter(), ['schema.type', 'public.dumb'])
                ->getConverter('Dumb')
        );
    }

    /**
     * @throws FoundationException
     */
    public function testGetConverterNames(): void
    {
        $holder = new ConverterHolder();

        self::assertEmpty($holder->getConverterNames());
        self::assertSame(
            ['Dumb'],
            $holder->registerConverter('Dumb', new DumbConverter(), ['public.dumb'])->getConverterNames()
        );
    }

    /**
     * @throws FoundationException
     */
    public function testAddTypeToConverter(): void
    {
        $holder = new ConverterHolder();
        $holder->registerConverter('Dumb', new DumbConverter(), ['public.dumb']);

        self::assertSame(
            ['public.dumb', 'schema.type'],
            $holder->addTypeToConverter('Dumb', 'schema.type')->getTypes()
        );
        self::assertSame(
            ['public.dumb', 'schema.type', 'pika.chu'],
            $holder->addTypeToConverter('Dumb', 'pika.chu')->getTypes()
        );

        try {
            $holder->addTypeToConverter('No', 'pika.chu');
            self::fail('Expected FoundationException was not thrown.');
        } catch (FoundationException $e) {
            self::assertStringContainsString('No such converter', $e->getMessage());
        }
    }

    /**
     * @throws FoundationException
     */
    public function testGetConverterForType(): void
    {
        $holder = new ConverterHolder();
        $holder->registerConverter('Dumb', new DumbConverter(), ['schema.type', 'public.dumb']);

        self::assertInstanceOf(DumbConverter::class, $holder->getConverterForType('schema.type'));

        try {
            $holder->getConverterForType('no.type');
            self::fail('Expected FoundationException was not thrown.');
        } catch (FoundationException $e) {
            self::assertStringContainsString('No converters associated with type', $e->getMessage());
        }
    }

    /**
     * @throws FoundationException
     */
    public function testHasType(): void
    {
        $holder = new ConverterHolder();

        self::assertFalse($holder->hasType('pika.chu'));
        self::assertTrue(
            $holder->registerConverter('Dumb', new DumbConverter(), ['pika.chu'])->hasType('pika.chu')
        );
    }

    /**
     * A type is found under another spelling of its name: a part quoted or not, the schema pg_catalog given or not.
     *
     * @throws FoundationException
     */
    #[TestWith(['Status', '"Status"'])]
    #[TestWith(['"Status"', 'Status'])]
    #[TestWith(['public.my_type', '"public"."my_type"'])]
    #[TestWith(['public.my_type', 'public."my_type"'])]
    #[TestWith(['int4', 'pg_catalog.int4'])]
    #[TestWith(['pg_catalog.int4', 'int4'])]
    #[TestWith(['int4', '"pg_catalog"."int4"'])]
    #[TestWith(['char', '"char"'])]
    #[TestWith(['my_type[]', '"my_type"[]'])]
    public function testFindsAnotherSpelling(string $registered, string $type): void
    {
        $converter = new DumbConverter();
        $holder = new ConverterHolder()->registerConverter('Dumb', $converter, [$registered]);

        self::assertTrue($holder->hasType($type));
        self::assertSame($converter, $holder->getConverterForType($type));
        self::assertSame([$registered], $holder->getTypes());
        self::assertSame([$registered => 'Dumb'], $holder->getTypesWithConverterName());
    }

    /**
     * Names are compared exactly otherwise: no case folding, and a schema other than pg_catalog is kept.
     *
     * @throws FoundationException
     */
    #[TestWith(['Status', 'status'])]
    #[TestWith(['Status', 'STATUS'])]
    #[TestWith(['status', '"Status"'])]
    #[TestWith(['public.my_type', 'my_type'])]
    #[TestWith(['my_type', 'public.my_type'])]
    #[TestWith(['other.int4', 'int4'])]
    #[TestWith(['int4', 'PG_CATALOG.int4'])]
    #[TestWith(['int4', 'int4[]'])]
    #[TestWith(['_int4', 'int4[]'])]
    #[TestWith(['my.type', '"my.type"'])]
    public function testDoesNotFindAnotherType(string $registered, string $type): void
    {
        $holder = new ConverterHolder()->registerConverter('Dumb', new DumbConverter(), [$registered]);

        self::assertFalse($holder->hasType($type));

        try {
            $holder->getConverterForType($type);
            self::fail('Expected FoundationException was not thrown.');
        } catch (FoundationException $e) {
            self::assertStringContainsString('No converters associated with type', $e->getMessage());
        }
    }

    /**
     * When two spellings of a type are registered, each finds its own converter; another spelling finds the one
     * registered last.
     *
     * @throws FoundationException
     */
    public function testExactSpellingWins(): void
    {
        $dumb = new DumbConverter();
        $string = new PgString();
        $holder = new ConverterHolder()
            ->registerConverter('Dumb', $dumb, ['int4'])
            ->registerConverter('String', $string, ['pg_catalog.int4']);

        self::assertSame($dumb, $holder->getConverterForType('int4'));
        self::assertSame($string, $holder->getConverterForType('pg_catalog.int4'));
        self::assertSame($string, $holder->getConverterForType('"int4"'));

        $holder->addTypeToConverter('Dumb', 'int4');

        self::assertSame($dumb, $holder->getConverterForType('"int4"'));
        self::assertSame($string, $holder->getConverterForType('pg_catalog.int4'));
    }

    /**
     * A name holding a space or a parenthesis, or of more than two parts, is found as given only.
     *
     * @throws FoundationException
     */
    #[TestWith(['character varying', '"character varying"'])]
    #[TestWith(['numeric(10,2)', '"numeric(10,2)"'])]
    #[TestWith(['a.b.c', '"a"."b"."c"'])]
    public function testUnreadableNameFoundAsGivenOnly(string $registered, string $type): void
    {
        $holder = new ConverterHolder()->registerConverter('Dumb', new DumbConverter(), [$registered]);

        self::assertTrue($holder->hasType($registered));
        self::assertFalse($holder->hasType($type));
    }

    /**
     * A type a subclass writes directly into $types is found as given only, and so is one it removes from $types:
     * only addTypeToConverter() records the other spellings.
     *
     * @throws FoundationException
     */
    public function testTypesWrittenDirectlyFoundAsGivenOnly(): void
    {
        $holder = new class () extends ConverterHolder {
            public function setType(string $type, string $name): void
            {
                $this->types[$type] = $name;
            }

            public function removeType(string $type): void
            {
                unset($this->types[$type]);
            }
        };
        $holder->registerConverter('Dumb', new DumbConverter(), ['Status']);
        $holder->setType('MyType', 'Dumb');

        self::assertTrue($holder->hasType('MyType'));
        self::assertFalse($holder->hasType('"MyType"'));

        $holder->removeType('Status');

        self::assertFalse($holder->hasType('Status'));
        self::assertFalse($holder->hasType('"Status"'));
    }

    /**
     * getConverterForType() asks hasType() first, as before: a subclass overriding it decides which types are handled.
     * A type it claims without any converter registered raises a ConverterException.
     *
     * @throws FoundationException
     */
    #[TestWith(['"Status"'])]
    #[TestWith(['Unknown'])]
    public function testGetConverterForTypeAsksHasType(string $type): void
    {
        $holder = new class () extends ConverterHolder {
            public function hasType(string $type): bool
            {
                return $type === 'Unknown' || ($type !== '"Status"' && parent::hasType($type));
            }
        };
        $holder->registerConverter('Dumb', new DumbConverter(), ['Status']);

        self::assertInstanceOf(DumbConverter::class, $holder->getConverterForType('Status'));

        $this->expectException(ConverterException::class);
        $this->expectExceptionMessage('No converters associated with type');
        $holder->getConverterForType($type);
    }

    /**
     * A clone, as each session gets, records the other spellings of its own registrations only.
     *
     * @throws FoundationException
     */
    public function testCloneKeepsItsOwnSpellings(): void
    {
        $dumb = new DumbConverter();
        $string = new PgString();
        $holder = new ConverterHolder()->registerConverter('Dumb', $dumb, ['int4']);
        $clone = clone $holder;
        $clone->registerConverter('String', $string, ['pg_catalog.int4']);

        self::assertSame($string, $clone->getConverterForType('"int4"'));
        self::assertSame($dumb, $holder->getConverterForType('"int4"'));
    }
}
