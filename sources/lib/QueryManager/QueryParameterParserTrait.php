<?php

/*
 * This file is part of the Pomm's Foundation package.
 *
 * (c) 2014 - 2015 Grégoire HUBERT <hubert.greg@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace PommProject\Foundation\QueryManager;

use PommProject\Foundation\Converter\ConverterHolder;
use PommProject\Foundation\Converter\ConverterPooler;
use PommProject\Foundation\Exception\FoundationException;
use PommProject\Foundation\Internal\ParameterTypes;
use PommProject\Foundation\Session\Session;

/**
 * Trait that makes query managers to parse, expand anc convert query parameters.
 *
 * @copyright   2014 - 2015 Grégoire HUBERT
 * @author      Grégoire HUBERT
 * @license     X11 {@link http://opensource.org/licenses/mit-license.php}
 */
trait QueryParameterParserTrait
{
    abstract protected function getSession(): Session;

    /** Transform an ordered parameters list with $1, $2 to $* parameters. preg_* only return null on a regex failure. */
    public function unorderParameters(string $string): string
    {
        return (string) preg_replace('/\$[0-9]+/', '$*', $string);
    }

    /** Transform an unordered parameters list $* to ordered $1, $2 parameters. */
    public function orderParameters(string $string): string
    {
        return (string) preg_replace_callback(
            '/\$\*/',
            function (): string {
                /** @var int $nb */
                static $nb = 0;

                return sprintf("$%d", ++$nb);
            },
            $string
        );
    }

    /**
     * Return an array of the type specified with the parameters if any. It is possible to give the type when passing
     * parameters like « SELECT … WHERE field = $*::timestamptz ». In this case, PostgreSQL will assume the given
     * parameter is a timestamp. Pomm uses these type hints to convert PHP representation to PostgreSQL data value.
     *
     * The type is read as PostgreSQL reads it: one or two parts, each quoted or folded to lower case (ASCII letters
     * only, as PostgreSQL does in a UTF-8 database), then a precision if any, dropped, then any number of [] or [n], read
     * as [] (INT4 gives int4, Status gives status, "Status" stays "Status", public."my.type" is read whole,
     * numeric(10,2)[] gives numeric[], int4[3] int4[]). If the session's converter pooler has no converter for
     * it, the type is read as before 5.1.0, quotes removed, without folding (Zstatus finds a converter registered as
     * Zstatus only). Other text after '::' is read as before: up to the first character other than a letter, a digit,
     * '_', '.' or '"', then any number of [] (double precision gives double). A type of several words is read as its
     * first word (timestamp with time zone[] gives timestamp). An untyped parameter gives ''.
     *
     * @param   mixed $string SQL query.
     * @return  array<int, string>
     * @throws  FoundationException when a type reads differently from before 5.1.0 and the client has no session, or
     *          when PCRE fails to read the query.
     */
    public function getParametersType(mixed $string): array
    {
        // @phpstan-ignore cast.string (any value is cast to a query string, as it always was)
        return ParameterTypes::read((string) $string, function (): ?ConverterHolder {
            $session = $this->getSession();
            $pooler = $session->hasPoolerForType('converter') ? $session->getPoolerForType('converter') : null;

            return $pooler instanceof ConverterPooler ? $pooler->getConverterHolder() : null;
        });
    }
}
