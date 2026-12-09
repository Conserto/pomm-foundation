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
 * @internal not part of the public API, may change without notice
 */
final class TypeCatalog
{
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

        $key = $connection->getTypeCatalogKey();

        if (!isset(self::$types[$key]) || array_diff_key(array_flip($oids), self::$types[$key]) !== []) {
            // The types already read are kept: a connection whose snapshot is older (REPEATABLE READ) may not see
            // types another connection read since.
            self::$types[$key] = self::load($connection) + (self::$types[$key] ?? []);
        }

        $catalog = self::$types[$key];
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
