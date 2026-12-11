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

namespace PommProject\Foundation\Internal;

use PommProject\Foundation\Exception\ConnectionException;
use PommProject\Foundation\Exception\FoundationException;
use PommProject\Foundation\Exception\SqlException;
use PommProject\Foundation\Session\Connection;

/**
 * The types of a database by oid, to read the type of a query result field: its schema, its name, and for an array
 * type, its element type. pg_field_type() gives the name only, so that types of the same name in two schemas could not
 * be told apart.
 *
 * As pg_field_type() does, the whole catalog is read with one query when first needed, and read again when an oid is
 * not in it (a type created since), the names read then replacing the former ones: a type renamed or moved to another
 * schema keeps its former name until then. It is kept for the request (the process, for a worker or a command) and
 * shared by the connections to the same database, known by its server's host name and port and its name
 * (Connection::getTypeCatalogKey()): another connection to it costs no query, and databases of another name, host
 * name or port do not share it.
 *
 * The catalog is read in the transaction of the connection that needs it, its changes not committed included: as with
 * pg_field_type(), a type renamed in a transaction then rolled back keeps, until the catalog is read again, the name
 * read in that transaction.
 *
 * It also finds the type PostgreSQL reads a type name as (findType()), for the names written in a query that no converter
 * is registered for: SQL's aliases and types of several words (bigint, double precision), which pg_type does not name.
 *
 * @internal not part of the public API, may change without notice
 */
final class TypeCatalog
{
    /** The names findType() keeps the type of, for all databases: the oldest is dropped first. */
    private const int MAX_FOUND = 1000;

    /** Set in a transaction around each attempt, so that an attempt raising an error leaves the transaction usable. */
    private const string SAVEPOINT = 'pomm_find_type';

    /**
     * An array type is one whose element type's array type is itself: typelem alone also marks the fixed-length types
     * read by subscript (point, name), which are not arrays.
     */
    private const string SQL = <<<SQL
        select t.oid, n.nspname as schema, t.typname as name, e.oid as element
        from pg_catalog.pg_type t
          join pg_catalog.pg_namespace n on n.oid = t.typnamespace
          left join pg_catalog.pg_type e on e.oid = t.typelem and e.typarray = t.oid
        SQL;

    /**
     * Each type as one string, "schema\0name\0element oid" (no element oid for a type that is not an array): the
     * catalog of a database with many relations holds two types for each, and is kept for the request. An identifier
     * cannot hold a NUL character.
     *
     * @var array<string, array<int, string>> catalog key => oid => type
     */
    private static array $types = [];

    /**
     * The candidate PostgreSQL read and its type, by the candidates findType() was given: the first one (the
     * longest) is enough to know the others. Only a type found is kept: none found, the query fails, and the next one
     * asks again (the type may have been created since).
     *
     * @var array<string, array{string, int}> catalog key, NUL, first candidate => [candidate, oid]
     */
    private static array $found = [];

    /**
     * The types of these oids, each with its element type for an array type.
     *
     * @param list<int> $oids
     * @return array<int, array{schema: string, name: string, element: ?array{schema: string, name: string}}> by oid
     * @throws ConnectionException|FoundationException|SqlException if the query fails, or an oid is not in the
     *     catalog the connection sees.
     */
    public static function getTypes(Connection $connection, array $oids): array
    {
        if ($oids === []) {
            return [];
        }

        $catalog = self::catalog($connection, $oids);
        $types = [];

        foreach ($oids as $oid) {
            if (!isset($catalog[$oid])) {
                throw new FoundationException(sprintf(
                    'The type of oid %d is not in the catalog the connection sees: dropped, or created after the '
                    . 'snapshot of its transaction.',
                    $oid
                ));
            }

            [$schema, $name, $element] = explode("\0", $catalog[$oid], 3);
            $element = $element === '' ? null : $catalog[(int) $element] ?? null;
            $types[$oid] = ['schema' => $schema, 'name' => $name, 'element' => $element === null ? null : self::name($element)];
        }

        return $types;
    }

    /**
     * The first of these candidates PostgreSQL reads as a type, with its oid, as pg_catalog.to_regtype() reads it
     * (bigint gives the oid of int8, double precision[] the one of _float8), in the database's search_path; null if
     * none is a type. A candidate PostgreSQL refuses as a name (text past the type: double precision as x) is
     * skipped; another error (a statement cancelled) is raised.
     *
     * Each candidate is a round trip, made safe for the transaction the connection is in: none in progress, the
     * query is sent alone; in progress, it is set in a savepoint, released or rolled back to, then released, so that
     * an error leaves the transaction usable and no savepoint is left; aborted (or no transaction status known), no
     * candidate is sent, the query fails anyway. The type found is kept per database for the request (the process,
     * for a worker or a command), as the catalog is: a candidate list asked again costs no query, even after the
     * search_path changed; a type dropped since keeps the name the catalog read. A type the catalog cannot name is
     * not found: created after the snapshot of a REPEATABLE READ transaction, when no connection read the catalog
     * since.
     *
     * @param non-empty-list<string> $candidates the longest first: the shorter ones are read only if it is no type
     * @return ?array{string, int} the candidate PostgreSQL reads as a type, and the oid of that type, which getTypes()
     *     reads
     * @throws ConnectionException|FoundationException|SqlException if the connection fails, or a savepoint cannot be
     *     set or ended.
     */
    public static function findType(Connection $connection, array $candidates): ?array
    {
        $key = $connection->getTypeCatalogKey() . "\0" . $candidates[0];

        if (isset(self::$found[$key])) {
            return self::$found[$key];
        }

        $savepoint = match ($connection->getTransactionStatus()) {
            \PGSQL_TRANSACTION_IDLE => false,
            \PGSQL_TRANSACTION_INTRANS => true,
            default => null,
        };

        if ($savepoint === null) {
            return null;
        }

        foreach ($candidates as $candidate) {
            $oid = self::readType($connection, $candidate, $savepoint);

            if ($oid === null) {
                continue;
            }

            if (!isset(self::catalog($connection, [$oid])[$oid])) {
                // Created after the snapshot of the transaction (REPEATABLE READ), the catalog read in it cannot
                // name it: the words are a type, a shorter candidate would be another one.
                return null;
            }

            if (count(self::$found) >= self::MAX_FOUND) {
                unset(self::$found[array_key_first(self::$found)]);
            }

            return self::$found[$key] = [$candidate, $oid];
        }

        return null;
    }

    /**
     * The oid of the type PostgreSQL reads this name as, null if it is no type or raises an error.
     *
     * @throws ConnectionException|FoundationException|SqlException if the connection fails (the savepoint rolled back
     *     to and released first), or a savepoint cannot be set or ended.
     */
    private static function readType(Connection $connection, string $name, bool $savepoint): ?int
    {
        if ($savepoint) {
            $connection->executeAnonymousQuery('savepoint ' . self::SAVEPOINT);
        }

        try {
            $oid = $connection
                ->sendQueryWithParameters('select pg_catalog.to_regtype($1)::oid as oid', [$name])
                ->fetchRow(0)['oid'];
        } catch (\Throwable $exception) {
            // A name PostgreSQL refuses raises a syntax error (class 42), a data exception (22, an invalid byte
            // sequence) or a feature not supported (0A, a cross-database reference); any other error (a statement
            // cancelled, the connection lost) is not the name's, and is raised.
            $refused = $exception instanceof SqlException
                && in_array(substr($exception->getSQLErrorState(), 0, 2), ['42', '22', '0A'], true);

            // Whatever the error, so that no savepoint is left.
            if ($savepoint) {
                try {
                    $connection->executeAnonymousQuery(sprintf('rollback to savepoint %1$s; release savepoint %1$s', self::SAVEPOINT));
                } catch (FoundationException $rollback) {
                    // An error not the name's says why first; after a name refused, the savepoint left is the error.
                    throw $refused ? $rollback : $exception;
                }
            }

            if ($refused) {
                return null;
            }

            throw $exception;
        }

        if ($savepoint) {
            $connection->executeAnonymousQuery('release savepoint ' . self::SAVEPOINT);
        }

        return $oid === null ? null : (int) $oid;
    }

    /**
     * The catalog of the connection's database, read again if one of these oids is not in it.
     *
     * @param list<int> $oids
     * @return array<int, string>
     * @throws ConnectionException|FoundationException|SqlException
     */
    private static function catalog(Connection $connection, array $oids): array
    {
        $key = $connection->getTypeCatalogKey();

        if (!isset(self::$types[$key]) || array_diff_key(array_flip($oids), self::$types[$key]) !== []) {
            // The types already read are kept: a connection whose snapshot is older (REPEATABLE READ) may not see
            // types another connection read since.
            self::$types[$key] = self::load($connection) + (self::$types[$key] ?? []);
        }

        return self::$types[$key];
    }

    /**
     * The schema and the name of a type as the catalog keeps it.
     *
     * @return array{schema: string, name: string}
     */
    private static function name(string $type): array
    {
        [$schema, $name] = explode("\0", $type, 3);

        return ['schema' => $schema, 'name' => $name];
    }

    /**
     * @return array<int, string>
     * @throws ConnectionException|FoundationException|SqlException
     */
    private static function load(Connection $connection): array
    {
        $result = $connection->sendQueryWithParameters(self::SQL);
        $types = [];

        // Row by row: the whole columns at once would take as much memory as the catalog.
        for ($row = 0, $count = $result->countRows(); $row < $count; $row++) {
            $type = $result->fetchRow($row);
            // Joined, not formatted: sprintf() would keep a larger buffer for each.
            $types[(int) $type['oid']] = $type['schema'] . "\0" . $type['name'] . "\0" . $type['element'];
        }

        return $types;
    }
}
