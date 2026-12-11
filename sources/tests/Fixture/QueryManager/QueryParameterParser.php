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

namespace PommProject\Foundation\Tests\Fixture\QueryManager;

use PommProject\Foundation\Exception\FoundationException;
use PommProject\Foundation\QueryManager\QueryParameterParserTrait;
use PommProject\Foundation\Session\Session;

/** The parameter parser of the query managers, on a given session or none, as a client not registered yet. */
final readonly class QueryParameterParser
{
    use QueryParameterParserTrait;

    public function __construct(private ?Session $session)
    {
    }

    /** @throws FoundationException without session, as ClientTrait::getSession() does. */
    protected function getSession(): Session
    {
        return $this->session ?? throw new FoundationException('No session.');
    }
}
