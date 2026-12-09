<?php

/*
 * This file is part of the Pomm's Foundation package.
 *
 * (c) 2014 - 2015 Grégoire HUBERT <hubert.greg@gmail.com>
 * (c) Conserto
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace PommProject\Foundation\Tests\Unit\Session;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PommProject\Foundation\Exception\ConnectionException;
use PommProject\Foundation\Exception\FoundationException;
use PommProject\Foundation\Exception\SqlException;
use PommProject\Foundation\Session\Connection;
use PommProject\Foundation\Session\ConnectionConfigurator;
use PommProject\Foundation\Session\ResultHandler;

#[CoversClass(Connection::class)]
final class ConnectionTest extends TestCase
{
    /**
     * @throws ConnectionException from getConnection()
     * @throws FoundationException|SqlException propagated from executeAnonymousQuery (the
     *         final statement re-uses expectException so its exception is the caught one).
     */
    public function testExecuteAnonymousQuery(): void
    {
        $connection = $this->getConnection();

        self::assertInstanceOf(
            ResultHandler::class,
            $connection->executeAnonymousQuery('select true')
        );

        try {
            $connection->executeAnonymousQuery('bad query');
            self::fail('Expected SqlException was not thrown.');
        } catch (SqlException $e) {
            self::assertSame(SqlException::SYNTAX_ERROR, $e->getSQLErrorState());
        }

        $results = $connection->executeAnonymousQuery('select true; select false; select null');
        self::assertIsArray($results);
        self::assertCount(3, $results);

        $this->expectException(SqlException::class);
        $connection->executeAnonymousQuery('select true; bad query');
    }

    /**
     * The two ways of sending a query with parameters: directly, or as a prepared statement.
     *
     * @return iterable<string, array{\Closure(Connection, string, array<int, mixed>): ResultHandler}>
     */
    public static function parameterizedQuerySenders(): iterable
    {
        yield 'query with parameters' => [self::sendDirect(...)];
        yield 'prepared statement' => [self::sendPrepared(...)];
    }

    /**
     * @param array<int, mixed> $parameters
     * @throws FoundationException|SqlException
     */
    private static function sendDirect(Connection $connection, string $sql, array $parameters): ResultHandler
    {
        return $connection->sendQueryWithParameters($sql, $parameters);
    }

    /**
     * @param array<int, mixed> $parameters
     * @throws FoundationException|SqlException
     */
    private static function sendPrepared(Connection $connection, string $sql, array $parameters): ResultHandler
    {
        $identifier = 'test_' . md5($sql);
        $connection->sendPrepareQuery($identifier, $sql);

        return $connection->sendExecuteQuery($identifier, $parameters, $sql);
    }

    /**
     * A failing query keeps its parameters available, but out of the exception message, which ends up in logs.
     *
     * @param \Closure(Connection, string, array<int, mixed>): ResultHandler $send
     * @throws ConnectionException from getConnection()
     * @throws FoundationException|SqlException from $send on the happy path.
     */
    #[DataProvider('parameterizedQuerySenders')]
    public function testParameterizedQuery(\Closure $send): void
    {
        // true stays a PHP bool: the exception must keep the parameters as supplied.
        $parameters = ['s3cr3t-token', true];
        $connection = $this->getConnection();

        self::assertInstanceOf(
            ResultHandler::class,
            $send($connection, 'select $1::text where $2::bool', $parameters)
        );

        // The division fails at execution, with a message that does not quote the parameters.
        $badQuery = 'select length($1::text) / 0 where $2::bool';
        try {
            $send($connection, $badQuery, $parameters);
            self::fail('Expected SqlException was not thrown.');
        } catch (SqlException $e) {
            self::assertSame(SqlException::DIVISION_BY_ZERO, $e->getSQLErrorState());
            self::assertSame($parameters, $e->getQueryParameters());
            self::assertStringContainsString($badQuery, $e->getQuery());
            self::assertStringNotContainsString('s3cr3t-token', $e->getMessage());
        }
    }

    /**
     * The results left after an error are read: the transaction status is the transaction's, not
     * PGSQL_TRANSACTION_ACTIVE until the next query.
     *
     * @throws ConnectionException from getConnection()
     * @throws FoundationException|SqlException from begin / rollback.
     */
    #[TestWith(['select 1/0'], 'single query')]
    #[TestWith(['select 1; select 1/0; select 2'], 'error in a multiple query')]
    public function testTransactionStatusAfterAnonymousQueryError(string $sql): void
    {
        $connection = $this->getConnection();

        $this->assertDivisionByZero(static fn (): mixed => $connection->executeAnonymousQuery($sql));
        self::assertSame(\PGSQL_TRANSACTION_IDLE, $connection->getTransactionStatus());

        $connection->executeAnonymousQuery('begin');
        $this->assertDivisionByZero(static fn (): mixed => $connection->executeAnonymousQuery($sql));
        self::assertSame(\PGSQL_TRANSACTION_INERROR, $connection->getTransactionStatus());

        $connection->executeAnonymousQuery('rollback');
        self::assertSame(\PGSQL_TRANSACTION_IDLE, $connection->getTransactionStatus());
    }

    /**
     * @param \Closure(Connection, string, array<int, mixed>): ResultHandler $send
     * @throws ConnectionException from getConnection()
     * @throws FoundationException|SqlException from begin / rollback.
     */
    #[DataProvider('parameterizedQuerySenders')]
    public function testTransactionStatusAfterParameterizedQueryError(\Closure $send): void
    {
        $connection = $this->getConnection();

        $this->assertDivisionByZero(static fn (): mixed => $send($connection, 'select $1::int4 / 0', [1]));
        self::assertSame(\PGSQL_TRANSACTION_IDLE, $connection->getTransactionStatus());

        // Another query: sendPrepared() names the statement after its SQL, which cannot be prepared twice.
        $connection->executeAnonymousQuery('begin');
        $this->assertDivisionByZero(static fn (): mixed => $send($connection, 'select $1::int8 / 0', [1]));
        self::assertSame(\PGSQL_TRANSACTION_INERROR, $connection->getTransactionStatus());

        $connection->executeAnonymousQuery('rollback');
        self::assertSame(\PGSQL_TRANSACTION_IDLE, $connection->getTransactionStatus());
    }

    /**
     * An empty query is no error for PostgreSQL, but a mistake of the caller: it raises an SqlException that says so.
     *
     * @throws ConnectionException from getConnection()
     * @throws FoundationException|SqlException from the query that follows.
     */
    #[TestWith([''], 'empty string')]
    #[TestWith(["-- nothing\n  "], 'comment only')]
    public function testEmptyQuery(string $sql): void
    {
        $connection = $this->getConnection();

        foreach ([
            static fn (): mixed => $connection->executeAnonymousQuery($sql),
            static fn (): mixed => $connection->sendQueryWithParameters($sql),
        ] as $query) {
            $this->assertSqlException($query, '', 'The query is empty');
            self::assertSame(\PGSQL_TRANSACTION_IDLE, $connection->getTransactionStatus());
        }

        self::assertInstanceOf(ResultHandler::class, $connection->executeAnonymousQuery('select 1'));
    }

    /**
     * A COPY to the client is not supported: reading stops at it instead of getting it again forever.
     *
     * @throws ConnectionException from getConnection()
     * @throws FoundationException propagated from Connection's constructor
     */
    public function testCopyToClient(): void
    {
        $connection = $this->getConnection();

        $this->assertSqlException(
            static fn (): mixed => $connection->executeAnonymousQuery('select 1; copy (select 1) to stdout'),
            '',
            'COPY to or from the client is not supported'
        );

        // Ended here: closing a connection left in COPY would wait forever (PHP reads its results first).
        $handler = new \ReflectionMethod($connection, 'getHandler')->invoke($connection);
        self::assertInstanceOf(\PgSql\Connection::class, $handler);
        self::assertTrue(pg_end_copy($handler));
        self::assertFalse(pg_get_result($handler));
        self::assertSame(\PGSQL_TRANSACTION_IDLE, $connection->getTransactionStatus());
    }

    private function assertDivisionByZero(\Closure $query): void
    {
        $this->assertSqlException($query, SqlException::DIVISION_BY_ZERO);
    }

    private function assertSqlException(\Closure $query, string $state, string $message = ''): void
    {
        try {
            $query();
            self::fail('Expected SqlException was not thrown.');
        } catch (SqlException $e) {
            self::assertSame($state, $e->getSQLErrorState());
            self::assertStringContainsString($message, $e->getMessage());
        }
    }

    /**
     * Every SqlException accessor, on a real server error (the file declares strict_types).
     *
     * @throws ConnectionException from getConnection()
     * @throws FoundationException propagated from Connection's constructor
     */
    public function testSqlExceptionAccessors(): void
    {
        try {
            $this->getConnection()->executeAnonymousQuery('select 1 from no_such_table_for_sql_exception');
            self::fail('Expected SqlException was not thrown.');
        } catch (SqlException $e) {
            self::assertSame(SqlException::UNDEFINED_TABLE, $e->getSQLErrorState());
            self::assertSame('ERROR', $e->getSQLErrorSeverity());
            self::assertStringContainsString('no_such_table_for_sql_exception', $e->getSqlErrorMessage(true));
            self::assertStringContainsString('no_such_table_for_sql_exception', $e->getSqlErrorMessage());
            self::assertStringContainsString('no_such_table_for_sql_exception', $e->getSQLDetailedErrorMessage());
            self::assertSame('select 1 from no_such_table_for_sql_exception', $e->getQuery());
            self::assertSame([], $e->getQueryParameters());
            self::assertSame(['x'], $e->setQueryParameters(['x'])->getQueryParameters());
        }
    }

    /**
     * A URL-decoded password may contain spaces: the whole value must be masked in the error message.
     *
     * @throws FoundationException propagated from Connection's constructor
     */
    public function testConnectionErrorMessageMasksPassword(): void
    {
        // Port 1 refuses the connection; the password decodes to 'S3cr et'.
        $connection = new Connection('pgsql://user:S3cr%20et@127.0.0.1:1/dbname');

        // pg_connect() raises a PHP warning on failure, on top of the ConnectionException under test.
        set_error_handler(static fn (): bool => true, \E_WARNING);
        try {
            $connection->executeAnonymousQuery('select true');
            self::fail('A ConnectionException was expected.');
        } catch (ConnectionException $e) {
            self::assertSame(
                "Error connecting to the database with parameters 'user=user dbname=dbname host=127.0.0.1 port=1 password=xxxx'.",
                $e->getMessage()
            );
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Invalid UTF-8 cannot be escaped: a ConnectionException instead of a TypeError on the string return type.
     *
     * @throws FoundationException propagated from Connection's constructor
     */
    public function testEscapeInvalidEncodingRaisesConnectionException(): void
    {
        $connection = $this->getConnection();
        $connection->executeAnonymousQuery("set client_encoding to 'UTF8'");

        foreach (['escapeLiteral' => 'Could not escape literal', 'escapeIdentifier' => 'Could not escape identifier'] as $method => $message) {
            // pg_escape_*() raise a PHP warning on failure, on top of the ConnectionException under test.
            set_error_handler(static fn (): bool => true, \E_WARNING);
            try {
                $connection->{$method}("invalid \xff utf-8");
                self::fail(sprintf('A ConnectionException was expected from %s().', $method));
            } catch (ConnectionException $e) {
                self::assertStringStartsWith($message, $e->getMessage());
                self::assertStringNotContainsString("\xff", $e->getMessage());
            } finally {
                restore_error_handler();
            }
        }
    }

    /**
     * @throws ConnectionException if the pgsql extension is missing
     * @throws FoundationException propagated from Connection's constructor
     */
    private function getConnection(): Connection
    {
        return new Connection($this->getDsn());
    }

    private function getDsn(): string
    {
        $database = $GLOBALS['pomm_db1'] ?? null;
        self::assertIsArray($database);
        self::assertIsString($database['dsn'] ?? null);

        return $database['dsn'];
    }

    /**
     * connection:persist works as documented: false opens a new backend for each connection, true reuses a persistent
     * one (they used to be the other way round). Two new connections are open at the same time, so their backends
     * differ. A persistent connection is closed before the next one is opened: only a persistent backend survives
     * pg_close(), so the same pid proves the persistence. Run in its own process, so the persistent backend does not
     * outlive the test.
     *
     * @throws FoundationException
     */
    #[RunInSeparateProcess]
    public function testPersistReusesTheBackend(): void
    {
        if (!filter_var(ini_get('pgsql.allow_persistent'), \FILTER_VALIDATE_BOOLEAN)) {
            self::markTestSkipped('pgsql.allow_persistent is off: pg_pconnect() opens ordinary connections.');
        }

        $first = new Connection($this->getDsn());
        $second = new Connection($this->getDsn());

        try {
            self::assertNotSame($this->backendPid($first), $this->backendPid($second));
        } finally {
            $first->close();
            $second->close();
        }

        $pids = [];

        foreach ([1, 2] as $ignored) {
            $connection = new Connection($this->getDsn(), persist: true);

            try {
                $pids[] = $this->backendPid($connection);
            } finally {
                $connection->close();
            }
        }

        self::assertSame($pids[0], $pids[1]);
    }

    /**
     * A persistent connection is reset when a session opens it: what an earlier session left without closing it (a
     * request that died: a transaction, a prepared statement, a temporary table, a LISTEN and a notification already
     * received, a setting) does not carry over.
     *
     * @throws FoundationException
     */
    #[RunInSeparateProcess]
    public function testPersistentConnectionIsResetWhenOpened(): void
    {
        if (!filter_var(ini_get('pgsql.allow_persistent'), \FILTER_VALIDATE_BOOLEAN)) {
            self::markTestSkipped('pgsql.allow_persistent is off: pg_pconnect() opens ordinary connections.');
        }

        // The earlier session, left as a request that died leaves it: on the same persistent connection, not closed.
        $earlier = pg_pconnect(new ConnectionConfigurator($this->getDsn())->getConnectionString());
        self::assertInstanceOf(\PgSql\Connection::class, $earlier);
        // The notification is sent to the connection itself: libpq holds it until it is read. The prepared statement
        // and the temporary table are created outside the transaction, so that the rollback alone does not drop them.
        foreach ([
            "listen pomm_leftover; notify pomm_leftover, 'old'",
            "prepare pomm_leftover as select 1; create temporary table pomm_leftover (i int); set pomm.leftover = 'x'",
            'begin',
        ] as $sql) {
            self::assertNotFalse(pg_query($earlier, $sql), $sql);
        }

        $left = pg_query(
            $earlier,
            "select count(*) as prepared, to_regclass('pg_temp.pomm_leftover') is null as dropped,"
            . " current_setting('pomm.leftover', true) as setting"
            . " from pg_prepared_statements where name = 'pomm_leftover'"
        );
        self::assertNotFalse($left);
        self::assertSame(['prepared' => '1', 'dropped' => 'f', 'setting' => 'x'], pg_fetch_assoc($left));
        self::assertSame(\PGSQL_TRANSACTION_INTRANS, pg_transaction_status($earlier));

        $connection = new Connection($this->getDsn(), persist: true);

        try {
            self::assertSame((string) pg_get_pid($earlier), $this->backendPid($connection));
            self::assertSame(\PGSQL_TRANSACTION_IDLE, $connection->getTransactionStatus());
            $result = $connection->executeAnonymousQuery(
                "select count(*) as prepared, to_regclass('pg_temp.pomm_leftover') is null as dropped,"
                . " coalesce(current_setting('pomm.leftover', true), '') as setting"
                . " from pg_prepared_statements where name = 'pomm_leftover'"
            );
            self::assertInstanceOf(ResultHandler::class, $result);
            self::assertSame(['prepared' => '0', 'dropped' => 't', 'setting' => ''], $result->fetchRow(0));
            self::assertNull($connection->getNotification());
            // The LISTEN is gone too: a new notification on the channel does not come back.
            $connection->executeAnonymousQuery("notify pomm_leftover, 'new'");
            self::assertNull($connection->getNotification());
        } finally {
            $connection->close();
        }
    }

    /**
     * A persistent connection is reset when its session closes it: the transaction and the locks it held are released
     * at once, not when the next session opens the connection. A query left without its result is dropped, and one
     * still running is cancelled, without any PHP notice.
     *
     * @throws FoundationException
     */
    #[RunInSeparateProcess]
    #[TestWith(['select 1'])]
    #[TestWith(['select pg_sleep(30)'])]
    public function testPersistentConnectionIsResetWhenClosed(string $leftQuery): void
    {
        if (!filter_var(ini_get('pgsql.allow_persistent'), \FILTER_VALIDATE_BOOLEAN)) {
            self::markTestSkipped('pgsql.allow_persistent is off: pg_pconnect() opens ordinary connections.');
        }

        $connection = new Connection($this->getDsn(), persist: true);
        $pid = $this->backendPid($connection);
        $connection->executeAnonymousQuery('begin; select pg_advisory_lock(424242); select pg_advisory_xact_lock(424243)');
        // The session sends a query and leaves without reading its result, as an exception between the two would.
        $sameLink = pg_pconnect(new ConnectionConfigurator($this->getDsn())->getConnectionString());
        self::assertInstanceOf(\PgSql\Connection::class, $sameLink);
        self::assertSame($pid, (string) pg_get_pid($sameLink));
        self::assertTrue(pg_send_query($sameLink, $leftQuery));

        $notices = [];
        set_error_handler(static function (int $errno, string $message) use (&$notices): bool {
            $notices[] = $message;

            return true;
        });

        try {
            $start = microtime(true);
            $connection->close();
            $elapsed = microtime(true) - $start;
        } finally {
            restore_error_handler();
        }

        self::assertSame([], $notices);
        self::assertLessThan(5, $elapsed, 'A query still running is cancelled, not waited for.');

        $observer = new Connection($this->getDsn());

        try {
            $result = $observer->executeAnonymousQuery(sprintf(
                "select (select state from pg_stat_activity where pid = %d) as state,"
                . " (select count(*) from pg_locks where pid = %1\$d and locktype = 'advisory') as locks",
                (int) $pid
            ));
            self::assertInstanceOf(ResultHandler::class, $result);
            self::assertSame(['state' => 'idle', 'locks' => '0'], $result->fetchRow(0));
        } finally {
            $observer->close();
        }
    }

    /**
     * Closing a persistent connection the server closed (restart, idle timeout) raises and reports nothing: the reset
     * on close is done at best.
     *
     * @throws FoundationException
     */
    #[RunInSeparateProcess]
    public function testClosingPersistentConnectionClosedByTheServerIsSilent(): void
    {
        if (!filter_var(ini_get('pgsql.allow_persistent'), \FILTER_VALIDATE_BOOLEAN)) {
            self::markTestSkipped('pgsql.allow_persistent is off: pg_pconnect() opens ordinary connections.');
        }

        $connection = new Connection($this->getDsn(), persist: true);
        $pid = $this->backendPid($connection);
        $observer = new Connection($this->getDsn());

        try {
            $observer->executeAnonymousQuery(sprintf('select pg_terminate_backend(%d)', (int) $pid));
        } finally {
            $observer->close();
        }

        $notices = [];
        set_error_handler(static function (int $errno, string $message) use (&$notices): bool {
            $notices[] = $message;

            return true;
        });

        try {
            $connection->close();
        } finally {
            restore_error_handler();
        }

        self::assertSame([], $notices);
        self::assertSame(Connection::CONNECTION_STATUS_CLOSED, $connection->getConnectionStatus());
        // Opening it again replaces the closed connection, which PHP would otherwise report at the end of the process.
        $reopened = new Connection($this->getDsn(), persist: true);
        self::assertNotSame($pid, $this->backendPid($reopened));
        $reopened->close();
    }

    /**
     * A connection whose settings could not be applied is not used: the next query tries to open it again instead of
     * running on a connection without Pomm's settings.
     *
     * @throws FoundationException
     */
    public function testConnectionNotUsedWhenSettingsFail(): void
    {
        $connection = new Connection($this->getDsn(), configuration: ['datestyle' => 'not a style']);

        // pg_query() raises a PHP warning on failure, on top of the exception under test.
        set_error_handler(static fn (): bool => true, \E_WARNING);

        try {
            foreach ([1, 2] as $attempt) {
                try {
                    $connection->executeAnonymousQuery('select 1');
                    self::fail(sprintf('Attempt %d ran on a connection without its settings.', $attempt));
                } catch (FoundationException $exception) {
                    self::assertStringContainsString('Error while applying settings', $exception->getMessage());
                    // PostgreSQL's own message tells why.
                    self::assertStringContainsString('DateStyle', $exception->getMessage());
                }

                self::assertSame(Connection::CONNECTION_STATUS_NONE, $connection->getConnectionStatus());
            }
        } finally {
            restore_error_handler();
        }
    }

    /**
     * @throws FoundationException
     */
    private function backendPid(Connection $connection): string
    {
        $result = $connection->executeAnonymousQuery('select pg_backend_pid() as pid');
        self::assertInstanceOf(ResultHandler::class, $result);
        $row = $result->fetchRow(0);
        // A raw result: the pid comes as text.
        self::assertIsString($row['pid'] ?? null);

        return $row['pid'];
    }

    /**
     * Before any query, no connection is open: no transaction and no notification (they used to end in a TypeError).
     *
     * @throws FoundationException propagated from Connection's constructor
     */
    public function testStatusWithoutOpenConnection(): void
    {
        $connection = new Connection($this->getDsn());

        self::assertSame(Connection::CONNECTION_STATUS_NONE, $connection->getConnectionStatus());
        self::assertSame(\PGSQL_TRANSACTION_UNKNOWN, $connection->getTransactionStatus());
        self::assertNull($connection->getNotification());
    }

    /**
     * @throws FoundationException
     */
    public function testTypeCatalogKey(): void
    {
        $connection = $this->getConnection();
        $key = $connection->getTypeCatalogKey();

        // Opaque: no host, port or database name.
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}\z/', $key);
        // The same for every connection to the database.
        self::assertSame($key, $this->getConnection()->getTypeCatalogKey());
        // Made of the server's host and port and the database name.
        $handler = new \ReflectionProperty(Connection::class, 'handler')->getValue($connection);
        self::assertInstanceOf(\PgSql\Connection::class, $handler);
        self::assertSame(
            hash('sha256', pg_host($handler) . "\0" . pg_port($handler) . "\0" . pg_dbname($handler)),
            $key
        );
    }

    /**
     * @throws FoundationException
     */
    public function testFreedResultHandler(): void
    {
        $result = $this->getConnection()->executeAnonymousQuery('select 1');
        self::assertInstanceOf(ResultHandler::class, $result);
        self::assertSame(1, $result->countRows());

        $result->free();
        $this->expectException(FoundationException::class);
        $this->expectExceptionMessage('The query result has already been freed.');
        $result->countRows();
    }
}
