<?php

/*
 * This file is part of the Pomm's Foundation package.
 *
 * (c) 2014 - 2015 Grégoire HUBERT <hubert.greg@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace PommProject\Foundation\Session;

use PgSql\Connection as PgSqlConnection;
use PgSql\Result;
use PommProject\Foundation\Exception\ConnectionException;
use PommProject\Foundation\Exception\FoundationException;
use PommProject\Foundation\Exception\SqlException;

/**
 * Manage connection through a resource handler.
 *
 * @copyright 2014 - 2015 Grégoire HUBERT
 * @author    Grégoire HUBERT
 * @license   X11 {@link http://opensource.org/licenses/mit-license.php}
 */
class Connection
{
    final public const int CONNECTION_STATUS_NONE    = 0;
    final public const int CONNECTION_STATUS_GOOD    = 1;
    final public const int CONNECTION_STATUS_BAD     = 2;
    final public const int CONNECTION_STATUS_CLOSED  = 3;
    final public const string ISOLATION_READ_COMMITTED  = "READ COMMITTED";  // default
    final public const string ISOLATION_REPEATABLE_READ = "REPEATABLE READ"; // from Pg 9.1
    final public const string ISOLATION_SERIALIZABLE    = "SERIALIZABLE";    // changes in 9.1
    final public const string CONSTRAINTS_DEFERRED      = "DEFERRED";
    final public const string CONSTRAINTS_IMMEDIATE     = "IMMEDIATE";       // default
    final public const string ACCESS_MODE_READ_ONLY     = "READ ONLY";
    final public const string ACCESS_MODE_READ_WRITE    = "READ WRITE";      // default

    protected ?PgSqlConnection $handler = null;
    protected ConnectionConfigurator $configurator;
    private bool $isClosed = false;

    /**
     * @throws ConnectionException if pgsql extension is missing
     * @throws FoundationException
     *
     * @param array<string, mixed> $configuration
     */
    public function __construct(#[\SensitiveParameter] string $dsn, bool $persist = false, array $configuration = [])
    {
        if (!function_exists('pg_connection_status')) {
            throw new ConnectionException(
                "`pgsql` PHP extension's functions are unavailable in your environment, please make sure " .
                "PostgreSQL support is enabled in PHP."
            );
        }

        $this->configurator = new ConnectionConfigurator($dsn, $persist);
        $this->configurator->addConfiguration($configuration);
    }

    /**
     * Close the connection if any. A persistent connection, which pg_close() leaves open, is reset first, at best.
     */
    public function close(): Connection
    {
        if ($this->handler instanceof PgSqlConnection) {
            if ($this->configurator->getPersist()) {
                $this->releasePersistentConnection($this->handler);
            }

            pg_close($this->handler);
            $this->handler = null;
            $this->isClosed = true;
        }

        return $this;
    }

    /**
     * Add configuration settings. If settings exist, they are overridden.
     *
     * @throws ConnectionException if connection is already up.
     * @param array<string, mixed> $configuration
     */
    public function addConfiguration(array $configuration): Connection
    {
        $this
            ->checkConnectionUp("Cannot update configuration once the connection is open.")
            ->configurator->addConfiguration($configuration);

        return $this;
    }

    /**
     * Add or override a configuration definition.
     *
     * @throws ConnectionException
     */
    public function addConfigurationSetting(string $name, string $value): Connection
    {
        $this->checkConnectionUp("Cannot set configuration once a connection is made with the server.")
            ->configurator->set($name, $value);

        return $this;
    }

    /**
     * Return the connection handler. If no connection are open, it opens one.
     *
     * @throws ConnectionException|FoundationException if connection is open in a bad state.
     */
    protected function getHandler(): PgSqlConnection
    {
        switch ($this->getConnectionStatus()) {
            case self::CONNECTION_STATUS_NONE:
                $this->launch();
                // no break
            case self::CONNECTION_STATUS_GOOD:
                if ($this->handler instanceof PgSqlConnection) {
                    return $this->handler;
                }

                throw new ConnectionException(
                    "Connection has unexpected status."
                );
            case self::CONNECTION_STATUS_BAD:
                throw new ConnectionException(
                    "Connection problem. Read your server's log about this, I have no more informations."
                );
            case self::CONNECTION_STATUS_CLOSED:
                throw new ConnectionException(
                    "Connection has been closed, no further queries can be sent."
                );
            default:
                throw new ConnectionException(
                    "Connection has unexpected status."
                );
        }
    }

    /** Tell if a handler is set or not. */
    protected function hasHandler(): bool
    {
        return $this->handler instanceof PgSqlConnection;
    }

    /** Return a connection status. */
    public function getConnectionStatus(): int
    {
        if (!$this->hasHandler()) {
            return $this->isClosed ? self::CONNECTION_STATUS_CLOSED : self::CONNECTION_STATUS_NONE;
        }

        if (!$this->handler instanceof PgSqlConnection) {
            // hasHandler() is overridable: without an actual handler, behave as if there were none.
            return $this->isClosed ? self::CONNECTION_STATUS_CLOSED : self::CONNECTION_STATUS_NONE;
        }

        if (@pg_connection_status($this->handler) === \PGSQL_CONNECTION_OK) {
            return self::CONNECTION_STATUS_GOOD;
        }

        return self::CONNECTION_STATUS_BAD;
    }

    /**
     * Return the current transaction status.
     * Return a PHP constant.
     * @see http://fr2.php.net/manual/en/function.pg-transaction-status.php
     */
    public function getTransactionStatus(): int
    {
        if (!$this->handler instanceof PgSqlConnection) {
            // No connection opened yet (or closed): no transaction can be in progress. Used to be a TypeError.
            return \PGSQL_TRANSACTION_UNKNOWN;
        }

        return pg_transaction_status($this->handler);
    }

    /**
     * A persistent connection outlives the session that closes it: undo what the session leaves, so that its
     * transaction and its locks (FOR UPDATE, advisory locks) do not wait for the next session to open the connection,
     * which can take long in a worker. At best: a query still running is cancelled and the results not read are
     * dropped, but a COPY in progress is left as it is (PHP cannot end it), and nothing is raised or reported. The
     * reset when the connection is opened again covers what is left, as for a session that died without closing.
     */
    private function releasePersistentConnection(PgSqlConnection $handler): void
    {
        // Silent too: a connection the server closed (restart, idle timeout) still looks open until its first query
        // fails, with a PHP warning that error loggers would record at every close.
        set_error_handler(static fn (): bool => true);

        try {
            if (pg_connection_busy($handler)) {
                pg_cancel_query($handler);
            }

            // pg_query() would drop them too, with a notice a strict error handler turns into an exception.
            $results = $this->readResults($handler);

            if ($results !== [] && !$this->endsStatement($results[array_key_last($results)])) {
                return;
            }

            $this->resetPersistentConnection($handler);
        } catch (\Throwable) {
            // Left to the reset when the connection is opened again.
        } finally {
            restore_error_handler();
        }
    }

    /**
     * A persistent connection comes back as the earlier session of the process left it: a session that closed it
     * reset it already, but one that died did not. Roll back a transaction left open (PHP does it only at the end of a
     * web request), reset the session with DISCARD ALL (prepared statements, advisory locks, LISTEN, temporary tables,
     * settings), and drop the notifications libpq already received for it.
     *
     * @throws ConnectionException
     */
    private function resetPersistentConnection(PgSqlConnection $handler): void
    {
        $queries = pg_transaction_status($handler) === \PGSQL_TRANSACTION_IDLE ? [] : ['rollback'];

        foreach ([...$queries, 'discard all'] as $sql) {
            if (pg_query($handler, $sql) === false) {
                throw new ConnectionException(
                    sprintf("Could not reset the persistent connection ('%s'): %s", $sql, pg_last_error($handler))
                );
            }
        }

        while (pg_get_notify($handler) !== false) {
            // Dropped: received for the earlier session.
        }
    }

    /**
     * Read every result left: libpq frees the connection, and reports the transaction status, only once they are all
     * read. Stops at a result that does not end a statement, the last one then: a COPY to or from the client, which
     * pg_get_result() would return again forever. Foundation does not support it: the connection is left in COPY.
     *
     * @return list<Result>
     */
    private function readResults(PgSqlConnection $handler): array
    {
        $results = [];

        while (($result = pg_get_result($handler)) !== false) {
            $results[] = $result;

            if (!$this->endsStatement($result)) {
                break;
            }
        }

        return $results;
    }

    /** A COPY does not (COPY_IN, COPY_OUT, and COPY_BOTH that PHP has no constant for), nor any status to come. */
    private function endsStatement(Result $result): bool
    {
        return in_array(pg_result_status($result), [
            \PGSQL_COMMAND_OK,
            \PGSQL_TUPLES_OK,
            \PGSQL_EMPTY_QUERY,
            \PGSQL_BAD_RESPONSE,
            \PGSQL_NONFATAL_ERROR,
            \PGSQL_FATAL_ERROR,
        ], true);
    }

    /**
     * Open a connection on the database.
     *
     * @throws ConnectionException|FoundationException if connection fails.
     */
    private function launch(): Connection
    {
        $string = $this->configurator->getConnectionString();
        $persist = $this->configurator->getPersist();

        // A persistent connection is kept by the PHP process and reused; otherwise a new one is opened.
        $handler = $persist ? pg_pconnect($string) : pg_connect($string, \PGSQL_CONNECT_FORCE_NEW);

        if ($handler === false) {
            throw new ConnectionException(
                sprintf(
                    "Error connecting to the database with parameters '%s'.",
                    // The password is always the last parameter of the connection string and may contain
                    // spaces once URL-decoded: mask everything after it.
                    preg_replace('/password=.*$/s', 'password=xxxx', $string)
                )
            );
        }
        $this->handler = $handler;

        try {
            if ($this->getConnectionStatus() !== self::CONNECTION_STATUS_GOOD) {
                throw new ConnectionException(
                    "Connection open but in a bad state. Read your database server log to learn more about this."
                );
            }

            if ($persist) {
                $this->resetPersistentConnection($handler);
            }

            $this->sendConfiguration();
        } catch (\Throwable $exception) {
            // A connection not reset or not configured must not be used: the next query opens it again.
            pg_close($handler);
            $this->handler = null;

            throw $exception;
        }

        return $this;
    }

    /**
     * Send the configuration settings to the server.
     *
     * @throws ConnectionException|FoundationException
     */
    protected function sendConfiguration(): Connection
    {
        $sql = [];

        if (!$this->handler instanceof PgSqlConnection) {
            throw new ConnectionException("Handler must be set before sendConfiguration call.");
        }

        foreach ($this->configurator->getConfiguration() as $setting => $value) {
            $sql[] = sprintf(
                "set %s = %s",
                pg_escape_identifier($this->handler, $setting),
                // @phpstan-ignore cast.string (connection settings are cast to string, as they always were)
                pg_escape_literal($this->handler, (string) $value)
            );
        }

        if ($sql !== []) {
            $handler = $this->getHandler();
            $result = pg_query($handler, implode('; ', $sql));
            $this->testQuery(
                $result,
                sprintf(
                    "Error while applying settings '%s'%s",
                    implode('; ', $sql),
                    $result === false ? ': ' . pg_last_error($handler) : '.'
                )
            );
        }

        return $this;
    }

    /**
     * Check if the handler is set and throw an Exception if yes.
     *
     * @throws ConnectionException
     */
    private function checkConnectionUp(string $errorMessage = ''): Connection
    {
        if ($this->hasHandler()) {
            if ($errorMessage === '') {
                $errorMessage = "Connection is already made with the server";
            }

            throw new ConnectionException($errorMessage);
        }

        return $this;
    }

    /**
     * Performs a raw SQL query
     *
     * @throws ConnectionException|SqlException|FoundationException
     *
     * @return ResultHandler|array<int, ResultHandler>
     */
    public function executeAnonymousQuery(string $sql): ResultHandler|array
    {
        $ret = pg_send_query($this->getHandler(), $sql);

        return $this
            ->testQuery($ret, sprintf("Anonymous query failed '%s'.", $sql))
            ->getQueryResult($sql);
    }

    /**
     * Get an asynchronous query result.
     * The only reason for the SQL query to be passed as parameter is to throw a meaningful exception when an error is
     * raised.
     * Since it is possible to send several queries at a time, This method can return an array of ResultHandler.
     *
     * @throws ConnectionException if no response are available.
     * @throws FoundationException if the result is an error.
     * @throws SqlException if the result is an error.
     *
     * @return ResultHandler|array<int, ResultHandler>
     */
    protected function getQueryResult(?string $sql = null): ResultHandler|array
    {
        $results = [];

        // All read before any error is raised: else the connection stays busy, its transaction status
        // PGSQL_TRANSACTION_ACTIVE, until the next query.
        foreach ($this->readResults($this->getHandler()) as $result) {
            $status = pg_result_status($result);

            // An empty query or a COPY too: SqlException tells them apart.
            if ($status !== \PGSQL_COMMAND_OK && $status !== \PGSQL_TUPLES_OK) {
                throw new SqlException($result, $sql ?? '');
            }

            $results[] = new ResultHandler($result);
        }

        if ($results === []) {
            throw new ConnectionException(
                sprintf("There are no waiting results in connection.\nQuery = '%s'.", $sql)
            );
        }

        return count($results) === 1 ? $results[0] : $results;
    }

    /**
     * Escape database object's names. This is different from value escaping as objects names are surrounded by double
     * quotes. API function does provide a nice escaping with -- hopefully -- UTF8 support.
     *
     * @see http://www.postgresql.org/docs/current/static/sql-syntax-lexical.html
     * @throws ConnectionException|FoundationException
     */
    public function escapeIdentifier(?string $string): string
    {
        $handler = $this->getHandler();
        $escaped = \pg_escape_identifier($handler, $string ?? '');

        if ($escaped === false) {
            throw new ConnectionException(sprintf('Could not escape identifier: %s', pg_last_error($handler)));
        }

        return $escaped;
    }

    /**
     * Escape a text value.
     *
     * @throws ConnectionException|FoundationException
     */
    public function escapeLiteral(?string $string): string
    {
        $handler = $this->getHandler();
        $escaped = \pg_escape_literal($handler, $string ?? '');

        if ($escaped === false) {
            // The value itself is not echoed: it may be sensitive.
            throw new ConnectionException(sprintf('Could not escape literal: %s', pg_last_error($handler)));
        }

        return $escaped;
    }

    /**
     * Wrap pg_escape_bytea
     *
     * @throws ConnectionException|FoundationException
     */
    public function escapeBytea(?string $word): string
    {
        return pg_escape_bytea($this->getHandler(), $word ?? '');
    }

    /** Unescape PostgreSQL bytea. */
    public function unescapeBytea(string $bytea): string
    {
        return pg_unescape_bytea($bytea);
    }

    /**
     * Execute an asynchronous query with parameters and send the results.
     *
     * @param  array<int, mixed> $parameters converted by pg_send_query_params() (null is SQL NULL)
     * @return ResultHandler query result wrapper
     * @throws SqlException|ConnectionException|FoundationException
     */
    public function sendQueryWithParameters(string $query, array $parameters = []): ResultHandler
    {
        $res = pg_send_query_params($this->getHandler(), $query, $parameters);

        try {
            $result = $this->testQuery($res, $query)
                ->getQueryResult($query);
        } catch (SqlException $e) {
            throw $e->setQueryParameters($parameters);
        }

        if (is_array($result)) {
            // A parameterized query is a single statement: several results mean pending ones from a previous query.
            throw new ConnectionException(
                sprintf("One result was expected, %d received.\nQuery = '%s'.", count($result), $query)
            );
        }

        return $result;
    }

    /**
     * Send a prepare query statement to the server.
     *
     * @throws ConnectionException|SqlException|FoundationException
     */
    public function sendPrepareQuery(string $identifier, string $sql): Connection
    {
        $this
            ->testQuery(
                pg_send_prepare($this->getHandler(), $identifier, $sql),
                sprintf("Could not send prepare statement «%s».", $sql)
            )
            ->getQueryResult(sprintf("PREPARE ===\n%s\n ===", $sql));

        return $this;
    }

    /**
     * Factor method to test query return and summon getQueryResult().
     *
     * @throws ConnectionException
     */
    protected function testQuery(mixed $queryReturn, string $sql): Connection
    {
        if ($queryReturn === false) {
            throw new ConnectionException(sprintf("Query Error : '%s'.", $sql));
        }

        return $this;
    }

    /**
     * Execute a prepared statement. The optional SQL parameter is for debugging purposes only.
     *
     * @param array<int, mixed> $parameters
     * @throws ConnectionException|FoundationException|SqlException
     */
    public function sendExecuteQuery(string $identifier, array $parameters = [], string $sql = ''): ResultHandler
    {
        $ret = pg_send_execute($this->getHandler(), $identifier, $parameters);

        try {
            /** @var ResultHandler $result */
            $result = $this
                ->testQuery($ret, sprintf("Prepared query '%s'.", $identifier))
                ->getQueryResult(sprintf("EXECUTE ===\n%s\n ===", $sql));
        } catch (SqlException $e) {
            // The values may be secrets: they are kept out of the message, which ends up in logs.
            throw $e->setQueryParameters($parameters);
        }

        return $result;
    }

    /**
     * Return the actual client encoding.
     *
     * @throws ConnectionException|FoundationException
     */
    public function getClientEncoding(): string
    {
        $encoding = pg_client_encoding($this->getHandler());
        $this->testQuery($encoding, 'get client encoding');

        return $encoding;
    }

    /**
     * A key for the database this connection is open on (its server host, port and database name), so that the
     * connections to the same database share one catalog of its types. It is a hash, opaque: the key is kept for the
     * whole request and may show up in a dump or a stack trace, where the server's address and the database name
     * have no place.
     *
     * @internal for the type catalog of the query results, not part of the API: may change without notice
     * @throws ConnectionException|FoundationException
     */
    public function getTypeCatalogKey(): string
    {
        $handler = $this->getHandler();

        return hash('sha256', pg_host($handler) . "\0" . pg_port($handler) . "\0" . pg_dbname($handler));
    }

    /**
     * Set client encoding.
     *
     * @throws ConnectionException|FoundationException
     */
    public function setClientEncoding(string $encoding): Connection
    {
        $result = pg_set_client_encoding($this->getHandler(), $encoding);

        return $this->testQuery($result !== -1, sprintf("Set client encoding to '%s'.", $encoding));
    }

    /**
     * Get pending notifications. If no notifications are waiting, NULL is returned.
     * Otherwise, an associative array containing the optional data and de backend's PID is returned.
     *
     * @phpstan-impure each call consumes the pending notification
     * @return array{message: string, pid: int, payload: string}|null
     */
    public function getNotification(): ?array
    {
        if (!$this->handler instanceof PgSqlConnection) {
            // No connection opened yet (or closed): nothing can have been notified. Used to be a TypeError.
            return null;
        }

        $data = pg_get_notify($this->handler, \PGSQL_ASSOC);

        if ($data === false) {
            return null;
        }

        return [
            'message' => (string) $data['message'],
            'pid' => (int) $data['pid'],
            'payload' => (string) ($data['payload'] ?? ''),
        ];
    }
}
