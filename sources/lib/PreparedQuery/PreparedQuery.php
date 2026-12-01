<?php

/*
 * This file is part of the PommProject/Foundation package.
 *
 * (c) 2014 - 2015 Grégoire HUBERT <hubert.greg@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace PommProject\Foundation\PreparedQuery;

use PommProject\Foundation\Client\Client;
use PommProject\Foundation\Converter\ConverterClient;
use PommProject\Foundation\Exception\ConnectionException;
use PommProject\Foundation\Exception\FoundationException;
use PommProject\Foundation\Exception\SqlException;
use PommProject\Foundation\Listener\SendNotificationTrait;
use PommProject\Foundation\QueryManager\QueryParameterParserTrait;
use PommProject\Foundation\Session\ResultHandler;

/**
 * @copyright 2014 - 2015 Grégoire HUBERT
 * @author    Grégoire HUBERT <hubert.greg@gmail.com>
 * @license   X11 {@link http://opensource.org/licenses/mit-license.php}
 */
class PreparedQuery extends Client
{
    use QueryParameterParserTrait;
    use SendNotificationTrait;

    protected string $sql;
    private PreparationEnum $preparationStatus = PreparationEnum::NOT_PREPARED;
    private string $identifier;
    /** @var array<int, ?callable>|null  */
    private ?array $converters = null;

    /** Returns a hash for a given sql query. */
    public static function getSignatureFor(string $sql): string
    {
        return md5($sql);
    }

    /**
     * Build the prepared query.
     *
     * @throws FoundationException
     */
    public function __construct(?string $sql)
    {
        if (empty($sql)) {
            throw new FoundationException("Can not prepare an empty query.");
        }

        $this->sql        = $sql;
        $this->identifier = static::getSignatureFor($sql);
    }

    /** @see ClientPoolerInterface */
    public function getClientType(): string
    {
        return 'prepared_query';
    }

    /** Return the query identifier. */
    public function getClientIdentifier(): string
    {
        return $this->identifier;
    }

    /**
     * Deallocate the statement in the database.
     *
     * @throws FoundationException
     * @see ClientInterface
     */
    public function shutdown(): void
    {
        if ($this->preparationStatus === PreparationEnum::PREPARED) {
            $this
                ->getSession()
                ->getConnection()
                ->executeAnonymousQuery(sprintf(
                    "deallocate %s",
                    $this->getSession()->getConnection()->escapeIdentifier($this->getClientIdentifier())
                ));

            $this->preparationStatus = PreparationEnum::NOT_PREPARED;
        }
    }

    /**
     * Launch the query with the given parameters.
     *
     * @param array<int, mixed> $values Query parameters
     * @throws ConnectionException|FoundationException|SqlException
     */
    public function execute(array $values = []): ResultHandler
    {
        if ($this->preparationStatus === PreparationEnum::NOT_PREPARED) {
            $this->prepare();
        }

        $values = $this->prepareValues($this->sql, $values);
        $this->sendNotification(
            'query:pre',
            [
                'sql'           => $this->sql,
                'parameters'    => $values,
                'session_stamp' => $this->getSession()->getStamp(),
            ]
        );

        $start    = microtime(true);
        $result = $this
            ->getSession()
            ->getConnection()
            ->sendExecuteQuery(
                $this->getClientIdentifier(),
                $values,
                $this->sql
            );
        $end      = microtime(true);
        $this->sendNotification(
            'query:post',
            [
                'result_count' => $result->countRows(),
                'time_ms'      => sprintf("%03.1f", ($end - $start) * 1000),
            ]
        );

        return $result;
    }

    /**
     * Send the query to be prepared by the server.
     * @throws FoundationException
     * @throws SqlException if the result is an error.
     */
    protected function prepare(): PreparedQuery
    {
        $this->preparationStatus = PreparationEnum::IN_PREPARATION;

        $this
            ->getSession()
            ->getConnection()
            ->sendPrepareQuery(
                $this->getClientIdentifier(),
                $this->orderParameters($this->sql)
            );

        $this->preparationStatus = PreparationEnum::PREPARED;

        return $this;
    }

    /** Get the original SQL query */
    public function getSql(): string
    {
        return $this->sql;
    }

    /**
     * Prepare parameters to be sent.
     *
     * The per-index converter closures are built once on the first call via
     * {@see prepareConverters()} and reused for every subsequent execute.
     * SimpleQueryManager::prepareArguments() does the same transformation
     * without caching because it targets one-shot queries.
     *
     * @param array<int, mixed> $values
     * @return array<int, mixed> $prepared_values (values without a type hint are passed as is)
     * @throws FoundationException
     */
    protected function prepareValues(mixed $sql, array $values): array
    {
        if ($this->converters === null) {
            $this->prepareConverters($sql);
        }

        foreach ($values as $index => $value) {
            if (isset($this->converters[$index])) {
                $values[$index] = ($this->converters[$index])($value);
            } elseif ($value instanceof \UnitEnum) {
                $values[$index] = $value instanceof \BackedEnum ? $value->value : $value->name;
            }
        }

        return $values;
    }

    /**
     * Store converters needed for the query parameters.
     *
     * @throws FoundationException
     */
    protected function prepareConverters(mixed $sql): PreparedQuery
    {
        foreach ($this->getParametersType($sql) as $index => $type) {
            if ($type === '') {
                $this->converters[$index] = null;
            } else {
                /** @var ConverterClient $converterClient */
                $converterClient = $this
                    ->getSession()
                    ->getClientUsingPooler('converter', $type);

                $converter = $converterClient->getConverter();

                $this->converters[$index] =
                    fn (mixed $value) => $converter->toPgStandardFormat($value, $type, $this->getSession());
            }
        }

        return $this;
    }
}
