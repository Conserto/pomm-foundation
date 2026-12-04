<?php

/*
 * This file is part of the Pomm package.
 *
 * (c) 2014 - 2015 Grégoire HUBERT <hubert.greg@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace PommProject\Foundation\Inspector;

use PommProject\Foundation\Client\Client;
use PommProject\Foundation\ConvertedResultIterator;
use PommProject\Foundation\Exception\FoundationException;
use PommProject\Foundation\PreparedQuery\PreparedQueryManager;
use PommProject\Foundation\Where;

/**
 * Database structure inspector.
 *
 * @copyright 2014 - 2015 Grégoire HUBERT
 * @author    Grégoire HUBERT
 * @license   X11 {@link http://opensource.org/licenses/mit-license.php}
 * @see       Client
 *
 * @phpstan-type FieldInfo array{
 *     name: string,
 *     type: string,
 *     default: ?string,
 *     is_notnull: bool,
 *     comment: ?string,
 *     position: int,
 *     is_primary: bool,
 * }
 */
class Inspector extends Client
{
    /**
     * Common table expression base_type (oid, typtype, typrelid): the pg_type row (alias t) the :condition selects, a
     * domain resolved to its base type through every level (a domain over a domain). It holds no row for no type.
     */
    private const string BASE_TYPE_CTE = <<<SQL
        with recursive
            type_chain as (
                select t.oid, t.typtype, t.typbasetype, t.typrelid
                from pg_catalog.pg_type t
                where :condition
                union all
                select base.oid, base.typtype, base.typbasetype, base.typrelid
                from type_chain dom
                    join pg_catalog.pg_type base on base.oid = dom.typbasetype
                where dom.typtype = 'd'
            ),
            base_type as (
                select oid, typtype, typrelid from type_chain where typtype <> 'd'
            )
        SQL;

    /** @see ClientInterface */
    public function getClientType(): string
    {
        return 'inspector';
    }

    /** @see ClientInterface */
    public function getClientIdentifier(): string
    {
        return static::class;
    }

    /**
     * Return a list of available schemas in the current database.
     *
     * @throws FoundationException
     *
     * @return ConvertedResultIterator<array{name: string, oid: int, comment: ?string, relations: int}>
     */
    public function getSchemas(): ConvertedResultIterator
    {
        $sql = <<<SQL
            select
                n.nspname     as "name",
                n.oid         as "oid",
                d.description as "comment",
                pg_catalog.count(c) as "relations"
            from pg_catalog.pg_namespace n
                left join pg_catalog.pg_description d on
                    n.oid = d.objoid and d.classoid = 'pg_catalog.pg_namespace'::regclass and d.objsubid = 0
                left join pg_catalog.pg_class c on
                    c.relnamespace = n.oid and c.relkind in ('r', 'v')
            where :condition
            group by 1, 2, 3
            order by 1;
            SQL;
        $condition = new Where('n.nspname !~ $* and n.nspname <> $*', ['^pg_', 'information_schema']);

        // Row shape given by the SQL above, which PHPStan cannot read.
        /** @var ConvertedResultIterator<array{name: string, oid: int, comment: ?string, relations: int}> $iterator */
        $iterator = $this->executeSql($sql, $condition);

        return $iterator;
    }

    /**
     * Return the table oid from PostgreSQL catalog. If no table is found, null is returned.
     *
     * @throws FoundationException
     */
    public function getTableOid(string $schema, string $table): ?int
    {
        $sql = <<<SQL
            select
              c.oid as oid
            from
                pg_catalog.pg_class c
                    left join pg_catalog.pg_namespace n on n.oid = c.relnamespace
            where
            :condition
            SQL;

        $where = Where::create('n.nspname =  $*', [$schema])
            ->andWhere('c.relname = $*', [$table]);

        // Row shape given by the SQL above, which PHPStan cannot read.
        /** @var ConvertedResultIterator<array{oid: int}> $iterator */
        $iterator = $this->executeSql($sql, $where);

        return $iterator->isEmpty() ? null : ($iterator->current()['oid'] ?? null);
    }

    /**
     * Get table's field information, in column order: an empty iterator when the relation has no field or does not
     * exist. default is the default expression, or the generation expression of a generated column, as SQL text.
     *
     * @throws FoundationException
     *
     * @return ConvertedResultIterator<FieldInfo>
     */
    public function getTableFieldInformation(int $oid): ConvertedResultIterator
    {
        $sql = <<<SQL
            select
                att.attname      as "name",
                case
                    when name.nspname = 'pg_catalog' then typ.typname
                    else pg_catalog.format('%s.%s', name.nspname, typ.typname)
                end as "type",
                pg_catalog.pg_get_expr(def.adbin, def.adrelid) as "default",
                att.attnotnull   as "is_notnull",
                dsc.description  as "comment",
                att.attnum       as "position",
                coalesce(att.attnum = any((ind.indkey::int2[])[0:ind.indnkeyatts - 1]), false) as "is_primary"
            from
              pg_catalog.pg_attribute att
                join pg_catalog.pg_type  typ  on att.atttypid = typ.oid
                join pg_catalog.pg_class cla  on att.attrelid = cla.oid
                left join pg_catalog.pg_description dsc on
                    cla.oid = dsc.objoid and dsc.classoid = 'pg_catalog.pg_class'::regclass and att.attnum = dsc.objsubid
                left join pg_catalog.pg_attrdef def     on att.attrelid = def.adrelid and att.attnum = def.adnum
                left join pg_catalog.pg_index ind       on cla.oid = ind.indrelid and ind.indisprimary
                left join pg_catalog.pg_namespace name  on typ.typnamespace = name.oid
            where
            :condition
            order by
                att.attnum
            SQL;
        $where = Where::create('att.attrelid = $*', [$oid])
            ->andWhere('att.attnum > 0')
            ->andWhere('not att.attisdropped');

        // Row shape given by the SQL above, which PHPStan cannot read.
        /** @var ConvertedResultIterator<FieldInfo> $iterator */
        $iterator = $this->executeSql($sql, $where);

        return $iterator;
    }

    /**
     * Return the given schema oid, null if the schema is not found.
     *
     * @param Where|null $where optional where clause.
     * @throws FoundationException
     */
    public function getSchemaOid(string $schema, ?Where $where = null): ?int
    {
        $condition =
            Where::create("s.nspname = $*", [$schema])
            ->andWhere($where)
        ;
        $sql = <<<SQL
            select
                s.oid as oid
            from
                pg_catalog.pg_namespace s
            where
                :condition
            SQL;

        // Row shape given by the SQL above, which PHPStan cannot read.
        /** @var ConvertedResultIterator<array{oid: int}> $iterator */
        $iterator = $this->executeSql($sql, $condition);

        return $iterator->isEmpty() ? null : ($iterator->current()['oid'] ?? null);
    }

    /**
     * Get relation's primary key if any.
     *
     * @throws FoundationException
     *
     * @return array<int, string>
     */
    public function getPrimaryKey(int $tableOid): array
    {
        $sql = <<<SQL
            with
                pk_field as (
                    select
                        att.attname as field
                    from
                        pg_catalog.pg_attribute att
                            join pg_catalog.pg_index ind on
                                att.attrelid = ind.indrelid and att.attnum = any((ind.indkey::int2[])[0:ind.indnkeyatts - 1])
                    where
                        :condition
                    order by att.attnum asc
            )
            select pg_catalog.array_agg(field) as fields from pk_field
            SQL;
        $condition =
            Where::create('ind.indrelid = $*', [$tableOid])
            ->andWhere('ind.indisprimary');

        // Row shape given by the SQL above, which PHPStan cannot read.
        /** @var array{fields: list<string|null>|null}|null $pk */
        $pk = $this->executeSql($sql, $condition)->current();
        $fields = $pk['fields'] ?? null;

        if ($fields === null || ($fields[0] ?? null) === null) {
            return [];
        }

        /** @var list<string> $fields a primary key has no null attribute name */
        return array_reverse($fields);
    }

    /**
     * Return information on relations in a given schema. An additional Where condition can be passed to filter against
     * other criteria.
     *
     * @throws FoundationException
     *
     * @return ConvertedResultIterator<array{name: string ,type: string, oid: int, comment: ?string}>
     */
    public function getSchemaRelations(?int $schemaOid, ?Where $where = null): ConvertedResultIterator
    {
        $condition = Where::create('relnamespace = $*', [$schemaOid])
            ->andWhere(Where::createWhereIn('relkind', ['r', 'v', 'm', 'f']))
            ->andWhere($where)
        ;

        $sql = <<<SQL
            select
                cl.relname      as "name",
                case
                    when cl.relkind = 'r' then 'table'
                    when cl.relkind = 'v' then 'view'
                    when cl.relkind = 'm' then 'materialized view'
                    when cl.relkind = 'f' then 'foreign table'
                    else 'other'
                end             as "type",
                cl.oid          as "oid",
                des.description as "comment"
            from
                pg_catalog.pg_class cl
                    left join pg_catalog.pg_description des on
                        cl.oid = des.objoid and des.classoid = 'pg_catalog.pg_class'::regclass and des.objsubid = 0
            where :condition
            order by name asc
            SQL;

        // Row shape given by the SQL above, which PHPStan cannot read.
        /** @var ConvertedResultIterator<array{name: string, type: string, oid: int, comment: ?string}> $iterator */
        $iterator = $this->executeSql($sql, $condition);

        return $iterator;
    }

    /**
     * Return the comment on a table if set, null otherwise: the comments on its columns are not the table's.
     *
     * @throws FoundationException
     */
    public function getTableComment(int $tableOid): ?string
    {
        $sql      = <<<SQL
            select description from pg_catalog.pg_description where :condition
            SQL;

        $where    = Where::create('objoid = $*', [$tableOid])
            ->andWhere("classoid = 'pg_catalog.pg_class'::regclass")
            ->andWhere('objsubid = 0');
        // Row shape given by the SQL above, which PHPStan cannot read.
        /** @var ConvertedResultIterator<array{description: ?string}> $iterator */
        $iterator = $this->executeSql($sql, $where);

        return $iterator->isEmpty() ? null : ($iterator->current()['description'] ?? null);
    }

    /**
     * Return the Oid of the given type name. It Additionally returns the type category. Without schema, among types
     * of that name, the one the search_path finds, else the one with the lowest oid; the temporary types of other
     * sessions are left out.
     *
     * @throws FoundationException
     *
     * @return null|array{oid: int, category: string}
     */
    public function getTypeInformation(string $typeName, ?string $typeSchema = null): ?array
    {
        $condition = Where::create("t.typname = $*", [$typeName]);
        $sql = <<<SQL
            select
                t.oid as "oid",
                t.typcategory as "category"
            from
                pg_catalog.pg_type t :join
            where
                :condition
            order by pg_catalog.pg_type_is_visible(t.oid) desc nulls last, t.oid
            SQL;

        if ($typeSchema !== null) {
            $sql = strtr($sql, [':join' => 'join pg_catalog.pg_namespace n on n.oid = t.typnamespace']);
            $condition->andWhere('n.nspname = $*', [$typeSchema]);
        } else {
            $sql = strtr($sql, [':join' => '']);
            $condition->andWhere('not pg_catalog.pg_is_other_temp_schema(t.typnamespace)');
        }

        // Row shape given by the SQL above, which PHPStan cannot read.
        /** @var ConvertedResultIterator<array{oid: int, category: string}> $iterator */
        $iterator = $this->executeSql($sql, $condition);

        return $iterator->isEmpty() ? null : $iterator->current();
    }

    /**
     * Get type category: the type name, as getTableFieldInformation() reports it (int4, inspector_test.someone, its
     * parts unquoted), and its typcategory (N).
     *
     * @throws FoundationException
     *
     * @return null|array{name: string, category: string}
     */
    public function getTypeCategory(int $oid): ?array
    {
        $sql = <<<SQL
            select
                case
                    when n.nspname = 'pg_catalog' then t.typname
                    else pg_catalog.format('%s.%s', n.nspname, t.typname)
                end as "name",
                t.typcategory as "category"
            from
                pg_catalog.pg_type t
                    join pg_catalog.pg_namespace n on n.oid = t.typnamespace
            where
                :condition
            SQL;
        // Row shape given by the SQL above, which PHPStan cannot read.
        /** @var ConvertedResultIterator<array{name: string, category: string}> $iterator */
        $iterator = $this->executeSql($sql, Where::create('t.oid = $*', [$oid]));

        return $iterator->isEmpty() ? null : $iterator->current();
    }

    /**
     * Return all possible values from an enumerated type in its natural order, a domain resolved to its base type
     * through every level: an empty array for an enum without label, null if the oid is no type, or a type that is
     * neither an enum nor a domain over one.
     *
     * @throws FoundationException
     *
     * @return null|array<int, string>
     */
    public function getTypeEnumValues(int $oid): ?array
    {
        $sql = self::BASE_TYPE_CTE . "\n" . <<<SQL
            select
                coalesce(
                    pg_catalog.array_agg(e.enumlabel order by e.enumsortorder) filter (where e.oid is not null),
                    '{}'
                ) as labels
            from
                base_type b
                    left join pg_catalog.pg_enum e on e.enumtypid = b.oid
            where
                b.typtype = 'e'
            group by b.oid
            SQL;

        // Row shape given by the SQL above, which PHPStan cannot read.
        /** @var array{labels: list<string>}|null $result */
        $result = $this
            ->executeSql($sql, Where::create('t.oid = $*', [$oid]))
            ->current();

        return $result['labels'] ?? null;
    }

    /**
     * Return the structure of a composite row, its fields in order, a dropped field left out. A domain is resolved to
     * its base type, through every level.
     *
     * @throws FoundationException
     *
     * @return ConvertedResultIterator<array{name: string, type: string}>
     */
    public function getCompositeInformation(int $oid): ConvertedResultIterator
    {
        $sql = self::BASE_TYPE_CTE . "\n" . <<<SQL
            select
                a.attname as "name",
                t.typname as "type"
            from
                base_type b
                    join pg_catalog.pg_class c      on b.typrelid = c.oid
                    join pg_catalog.pg_attribute a  on a.attrelid = c.oid and a.attnum > 0
                                                       and not a.attisdropped
                    join pg_catalog.pg_type t       on t.oid = a.atttypid
            order by a.attnum
            SQL;

        // Row shape given by the SQL above, which PHPStan cannot read.
        /** @var ConvertedResultIterator<array{name: string, type: string}> $iterator */
        $iterator = $this->executeSql($sql, Where::create('t.oid = $*', [$oid]));

        return $iterator;
    }

    /**
     * Return server version.
     *
     * @throws FoundationException
     */
    public function getVersion(): string
    {
        // Row shape given by the SQL above, which PHPStan cannot read.
        /** @var array{server_version: string}|null $row */
        $row = $this->executeSql("show server_version")->current();

        if ($row === null) {
            // Used to be a TypeError.
            throw new FoundationException('The server did not return its version.');
        }

        return $row['server_version'];
    }

    /**
     * Launch query execution.
     *
     * @throws FoundationException
     *
     * @return ConvertedResultIterator<array<string, mixed>>
     */
    protected function executeSql(string $sql, ?Where $condition = null): ConvertedResultIterator
    {
        $condition = new Where()->andWhere($condition);
        $sql = strtr($sql, [':condition' => $condition]);

        /** @var PreparedQueryManager $queryManager */
        $queryManager = $this
            ->getSession()
            ->getClientUsingPooler('query_manager', PreparedQueryManager::class);

        return $queryManager->query($sql, $condition->getValues());
    }
}
