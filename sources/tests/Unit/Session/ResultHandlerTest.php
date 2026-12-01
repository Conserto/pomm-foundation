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

namespace PommProject\Foundation\Tests\Unit\Session;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PommProject\Foundation\Exception\FoundationException;
use PommProject\Foundation\Session\ResultHandler;
use PommProject\Foundation\Session\Session;
use PommProject\Foundation\Tester\VanillaSessionTestCase;

#[CoversClass(ResultHandler::class)]
final class ResultHandlerTest extends VanillaSessionTestCase
{
    protected function initializeSession(Session $session): void
    {
    }

    /**
     * A field is read by its exact name, a double quote included: a"b is not ab.
     *
     * @throws FoundationException
     */
    #[TestWith(['a"b', 'int4', '1'])]
    #[TestWith(['Mixed', 'int8', '2'])]
    #[TestWith(['lower', 'text', '3'])]
    #[TestWith(['"', 'int2', '4'])]
    #[TestWith(['ab', 'float8', '5'])]
    public function testReadsFieldByExactName(string $name, string $type, string $value): void
    {
        $result = $this->queryResult();

        self::assertSame($type, $result->getFieldType($name));
        self::assertSame([$value], $result->fetchColumn($name));
        self::assertTrue($result->fieldExist($name));
    }

    /**
     * fieldExist() looks a name up as reading does: no case folding, and quotes are part of the name.
     *
     * @throws FoundationException
     */
    #[TestWith(['LOWER'])]
    #[TestWith(['mixed'])]
    #[TestWith(['"Mixed"'])]
    #[TestWith(['a""b'])]
    public function testFindsNoOtherName(string $name): void
    {
        $result = $this->queryResult();

        self::assertFalse($result->fieldExist($name));
        $this->expectException(\InvalidArgumentException::class);
        $result->getFieldType($name);
    }

    /**
     * A name given as another scalar is converted to a string; any other value is no field name.
     *
     * @throws FoundationException
     */
    public function testFieldExistConvertsTheName(): void
    {
        $result = $this->buildSession()->getConnection()->executeAnonymousQuery('select 1 as "1"');
        self::assertInstanceOf(ResultHandler::class, $result);

        self::assertTrue($result->fieldExist(1));
        self::assertFalse($result->fieldExist(['1']));
        self::assertFalse($result->fieldExist(null));
    }

    /** @throws FoundationException */
    private function queryResult(): ResultHandler
    {
        $result = $this->buildSession()->getConnection()
            ->executeAnonymousQuery('select 1::int4 as "a""b", 2::int8 as "Mixed", 3::text as lower, 4::int2 as """", 5::float8 as ab');
        self::assertInstanceOf(ResultHandler::class, $result);

        return $result;
    }
}
