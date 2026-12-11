<?php

/*
 * This file is part of the PommProject/Foundation package.
 *
 * (c) 2014 - 2015 Grégoire HUBERT <hubert.greg@gmail.com>
 * (c) Conserto
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace PommProject\Foundation\Tests\Unit\PreparedQuery;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PommProject\Foundation\Converter\ConverterPooler;
use PommProject\Foundation\Converter\Type\Circle;
use PommProject\Foundation\Exception\ConnectionException;
use PommProject\Foundation\Exception\ConverterException;
use PommProject\Foundation\Exception\FoundationException;
use PommProject\Foundation\Exception\SqlException;
use PommProject\Foundation\PreparedQuery\PreparedQuery;
use PommProject\Foundation\Session\Session;
use PommProject\Foundation\Tester\FoundationSessionTestCase;
use PommProject\Foundation\Tests\Fixture\DumbConverter;
use PommProject\Foundation\Tests\Fixture\Enum\BackedEnum;
use PommProject\Foundation\Tests\Fixture\Enum\IntBackedEnum;
use PommProject\Foundation\Tests\Fixture\Enum\UnitEnum as TestUnitEnum;

#[CoversClass(PreparedQuery::class)]
final class PreparedQueryTest extends FoundationSessionTestCase
{
    /**
     * @throws FoundationException from the happy-path PreparedQuery::__construct call
     */
    public function testConstruct(): void
    {
        try {
            new PreparedQuery(null);
            self::fail('Expected FoundationException was not thrown.');
        } catch (FoundationException $e) {
            self::assertStringContainsString('empty query', $e->getMessage());
        }

        $query = new PreparedQuery('abcd');
        // The client identifier must match the stable per-SQL signature so the
        // PreparedQueryPooler can key its cache on it.
        self::assertSame(PreparedQuery::getSignatureFor('abcd'), $query->getClientIdentifier());
    }

    /**
     * @throws ConnectionException|FoundationException|SqlException from buildSession() /
     *         registerClient() and PreparedQuery::execute()
     */
    public function testExecute(): void
    {
        $session = $this->buildSession();
        $sql = <<<SQL
            select
              p.id, p.pika, p.a_timestamp, p.a_point
            from (values
                (1, 'one', '1999-08-08'::timestamp, ARRAY[point(1.3, 1.6)]),
                (2, 'two', '2000-09-07'::timestamp, ARRAY[point(1.5, 1.5)]),
                (3, 'three', '2001-10-25 15:43'::timestamp, ARRAY[point(1.6, 1.4)]),
                (4, 'four', '2002-01-01 01:10'::timestamp, ARRAY[point(1.8, 2.3)])
            ) p (id, pika, a_timestamp, a_point)
            where (p.id >= $* or p.pika = ANY($*::text[])) and p.a_timestamp > $*::timestamp and $*::pg_catalog."circle" @> ANY (p.a_point)
            SQL;
        $query = new PreparedQuery($sql);
        $session->registerClient($query);

        $result = $query->execute(
            [2, ['pika, chu', 'three'], new \DateTime('2000-01-01'), new Circle('<(1.5,1.5), 0.3>')]
        );

        self::assertSame(2, $result->countRows());
    }

    /**
     * Untyped $* placeholders must accept PHP enums and forward their scalar
     * value (or name for unit enums) to the driver, since the converter pooler
     * is not invoked when no type hint is present.
     */
    public function testExecuteWithEnumOnUntypedPlaceholder(): void
    {
        $session = $this->buildSession();

        $query = new PreparedQuery('select $* as v');
        $session->registerClient($query);

        self::assertSame(BackedEnum::A->value, $query->execute([BackedEnum::A])->fetchRow(0)['v']);
        self::assertSame(
            (string) IntBackedEnum::TWO->value,
            $query->execute([IntBackedEnum::TWO])->fetchRow(0)['v']
        );
        self::assertSame(
            TestUnitEnum::Active->name,
            $query->execute([TestUnitEnum::Active])->fetchRow(0)['v']
        );
    }

    /**
     * Parameters are sent in order, whatever their keys: pgsql reads the values only.
     *
     * @throws FoundationException
     */
    public function testExecuteWithAnyKeys(): void
    {
        $session = $this->buildSession();
        $query = new PreparedQuery('select $* as a, $*::int4 as b');
        $session->registerClient($query);

        $named = ['first' => 'x', 'second' => 2];
        self::assertSame(['a' => 'x', 'b' => '2'], $query->execute($named)->fetchRow(0)); // @phpstan-ignore argument.type (named keys are not documented, but accepted)
        self::assertSame(['a' => 'y', 'b' => '3'], $query->execute([5 => 'y', 9 => 3])->fetchRow(0));

        // Converters used to be matched by key: with named keys, $*::bool was not converted and false was sent as ''.
        $flag = new PreparedQuery('select $*::bool::text as f');
        $session->registerClient($flag);
        self::assertSame(['f' => 'false'], $flag->execute(['flag' => false])->fetchRow(0)); // @phpstan-ignore argument.type (named keys are not documented, but accepted)
    }

    /**
     * A prepared query notices an untyped true, false or float once per position, however many times it is executed.
     *
     * @throws FoundationException
     */
    #[IgnoreDeprecations]
    public function testExecuteNoticesOncePerPositionAndType(): void
    {
        $session = $this->buildSession();
        $query = new PreparedQuery('select $* as a, $* as b');
        $session->registerClient($query);
        $notices = [];
        set_error_handler(static function (int $errno, string $message) use (&$notices): bool {
            $notices[] = $message;

            return true;
        }, E_USER_DEPRECATED);

        try {
            $query->execute([true, 'x']);
            $query->execute([false, 1.5]);
            $query->execute([true, 2.5]);
            $query->execute([1.5, 'y']);
        } finally {
            restore_error_handler();
        }

        self::assertCount(4, $notices);
        self::assertStringStartsWith("Parameter 1 is not converted by Pomm (only \$*::type parameters are) and was given a value of type bool, sent as '1'", $notices[0]);
        self::assertStringStartsWith("Parameter 1 is not converted by Pomm (only \$*::type parameters are) and was given a value of type bool, sent as ''", $notices[1]);
        self::assertStringStartsWith('Parameter 2 is not converted by Pomm (only $*::type parameters are) and was given a value of type float', $notices[2]);
        self::assertStringStartsWith('Parameter 1 is not converted by Pomm (only $*::type parameters are) and was given a value of type float', $notices[3]);
    }

    /**
     * The type of a $* parameter is read as PostgreSQL reads it: INT4 is int4, whose converter is used.
     *
     * @throws FoundationException
     */
    public function testParameterTypeAsPostgresqlReadsIt(): void
    {
        $session = $this->buildSession();
        $query = new PreparedQuery('select $*::INT4 as v');
        $session->registerClient($query);

        self::assertSame(['v' => '1'], $query->execute([1])->fetchRow(0));
    }

    /**
     * A precision is dropped and [n] read as []: an array value is converted as an array of the type.
     *
     * @throws FoundationException
     */
    public function testParameterTypeWithPrecisionAndSizedDimensions(): void
    {
        $session = $this->buildSession();
        $query = new PreparedQuery('select $*::numeric(10,2)[] as a, $*::int4[3] as b');
        $session->registerClient($query);

        self::assertSame(['a' => '{1.50,2.00}', 'b' => '{1,2}'], $query->execute([[1.5, 2], [1, 2]])->fetchRow(0));
    }

    /**
     * The converter is given the type as PostgreSQL reads it, quotes included, or as 5.0 read it when only that name
     * has a converter.
     *
     * @throws FoundationException
     */
    public function testParameterTypeGivenToTheConverter(): void
    {
        $session = $this->buildSession();
        $session->getConnection()->executeAnonymousQuery(
            "create type pg_temp.\"Status\" as enum ('a'); create type pg_temp.zstatus as enum ('a')"
        );
        $converter = new class () extends DumbConverter {
            /** @var list<string> */
            public array $types = [];

            #[\Override]
            public function toPgStandardFormat(mixed $data, string $type, Session $session): ?string
            {
                $this->types[] = $type;

                return parent::toPgStandardFormat($data, $type, $session);
            }
        };
        $converterPooler = $session->getPoolerForType('converter');
        self::assertInstanceOf(ConverterPooler::class, $converterPooler);
        $converterPooler->getConverterHolder()->registerConverter('Recorder', $converter, ['Status', 'Zstatus']);
        $query = new PreparedQuery('select $*::"Status"::text as s, $*::Zstatus::text as z');
        $session->registerClient($query);

        self::assertSame(['s' => 'a', 'z' => 'a'], $query->execute(['a', 'a'])->fetchRow(0));
        self::assertSame(['"Status"', 'Zstatus'], $converter->types);
    }

    /**
     * A type without converter fails every execute: the remaining parameters are never sent unconverted.
     *
     * @throws FoundationException
     */
    public function testTypeWithoutConverterFailsEveryExecute(): void
    {
        $session = $this->buildSession();
        $query = new PreparedQuery('select $*::int4 as a, $*::pg_lsn as b');
        $session->registerClient($query);

        for ($attempt = 0; $attempt < 2; ++$attempt) {
            try {
                $query->execute([1, '0/0']);
                self::fail('A ConverterException was expected.');
            } catch (ConverterException $exception) {
                self::assertSame("No converter registered for type 'pg_lsn'.", $exception->getMessage());
            }
        }
    }

    /**
     * A query without $* parameter is parsed once, not at every execute.
     *
     * @throws FoundationException
     */
    public function testQueryWithoutTypedParameterIsParsedOnce(): void
    {
        $session = $this->buildSession();
        $query = new class ('select $1::int4 as v') extends PreparedQuery {
            public int $parsed = 0;

            #[\Override]
            public function getParametersType(mixed $string): array
            {
                ++$this->parsed;

                return parent::getParametersType($string);
            }
        };
        $session->registerClient($query);

        self::assertSame(['v' => '1'], $query->execute([1])->fetchRow(0));
        self::assertSame(['v' => '2'], $query->execute([2])->fetchRow(0));
        self::assertSame(1, $query->parsed);
    }

    /**
     * A value an untyped parameter cannot send is refused before reaching pgsql, which raised a PHP Error.
     *
     * @throws FoundationException
     */
    public function testExecuteRefusesObjectOnUntypedParameter(): void
    {
        $session = $this->buildSession();
        $query = new PreparedQuery('select $* as v');
        $session->registerClient($query);

        $this->expectException(ConverterException::class);
        $this->expectExceptionMessage('Parameter 1 is not converted by Pomm (only $*::type parameters are) and was given a value of type DateTime');
        $query->execute([new \DateTime()]);
    }

    protected function initializeSession(Session $session): void
    {
    }
}
