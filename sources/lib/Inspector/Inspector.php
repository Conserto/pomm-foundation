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
 * The queries call the pg_catalog functions, but their operators (=, ~, ||...), IN lists and casts (::regclass) are
 * resolved by name, as in any query (see search_path in PostgreSQL's documentation): an operator or type created in
 * a schema searched before pg_catalog would be used instead. The search_path must only list trusted schemas.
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
     * exist. type is the type name, as getTypeCategory() gives it. default is the default expression, or the
     * generation expression of a generated column, as SQL text.
     *
     * @throws FoundationException
     *
     * @return ConvertedResultIterator<FieldInfo>
     */
    public function getTableFieldInformation(int $oid): ConvertedResultIterator
    {
        $type = $this->typeNameSql('typ.oid');
        $sql = <<<SQL
            select
                att.attname      as "name",
                {$type} as "type",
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
     * Get relation's primary key columns, in the order the key declares them (not their column order); an empty
     * array when the relation has no primary key. Columns the key INCLUDEs are not part of it.
     *
     * @throws FoundationException
     *
     * @return array<int, string>
     */
    public function getPrimaryKey(int $tableOid): array
    {
        $sql = <<<SQL
            select
                pg_catalog.array_agg(att.attname order by pk_key.position) as fields
            from
                pg_catalog.pg_index ind
                    cross join lateral pg_catalog.unnest((ind.indkey::int2[])[0:ind.indnkeyatts - 1])
                        with ordinality as pk_key(attnum, position)
                    join pg_catalog.pg_attribute att on
                        att.attrelid = ind.indrelid and att.attnum = pk_key.attnum
            where
                :condition
            SQL;
        $condition =
            Where::create('ind.indrelid = $*', [$tableOid])
            ->andWhere('ind.indisprimary');

        // Row shape given by the SQL above, which PHPStan cannot read.
        /** @var array{fields: list<string>|null}|null $pk */
        $pk = $this->executeSql($sql, $condition)->current();

        return $pk['fields'] ?? [];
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
     * Get type category, and the type name. A type of pg_catalog is named as PostgreSQL does (int4, _int4 for its
     * array), but "char" ("char", "char"[]); another type by its schema and name (public.my_type), and its array by
     * the element type and [] (public.my_type[]). A part PgTypeName could not read unquoted is quoted
     * (public."my.type"), as a schema starting with '_' ("_private".my_type). Write the name in SQL with
     * PgTypeName::quote(); PgArray::getSubType() gives the element type of an array.
     *
     * @throws FoundationException
     *
     * @return null|array{name: string, category: string}
     */
    public function getTypeCategory(int $oid): ?array
    {
        $type = $this->typeNameSql('t.oid');
        $sql = <<<SQL
            select
                {$type} as "name",
                t.typcategory as "category"
            from
                pg_catalog.pg_type t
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
     * Return the structure of a composite row, its fields in order, a dropped field left out: their names, and type
     * names as getTypeCategory() gives them. A domain is resolved to its base type, through every level.
     *
     * @throws FoundationException
     *
     * @return ConvertedResultIterator<array{name: string, type: string}>
     */
    public function getCompositeInformation(int $oid): ConvertedResultIterator
    {
        $type = $this->typeNameSql('t.oid');
        $sql = self::BASE_TYPE_CTE . "\n" . <<<SQL
            select
                a.attname as "name",
                {$type} as "type"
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
     * The SQL expression giving the name of the type whose oid the SQL expression $oid gives (a column of the query,
     * never a value), in a form PgTypeName::quote() and PgArray::getSubType() read back (but a pseudo-type, any,
     * which no value has):
     *
     * - a type of pg_catalog by its name (int4, _int4 for its array), but "char", which written char is character(1):
     *   "char", and its array "char"[];
     * - another type qualified by its schema (public.my_type), and its array by its element type and []
     *   (public.my_type[]): an array is the type its element type names as its array type, not any type with an
     *   element type (point);
     * - a schema or type name holding a dot, a double quote, an ASCII space or control character, or one of '():;,[]
     *   quoted, its double quotes doubled (public."my.type"); a schema starting with '_', which getSubType() would read
     *   as an array, quoted too ("_private".my_type). No other part is quoted (public.MyType).
     *
     * $oid must not use the aliases of the expression (typename_*).
     */
    private function typeNameSql(string $oid): string
    {
        // The characters PgTypeName does not read in an unquoted part; E'' reads \x01 the same whatever
        // standard_conforming_strings.
        $sql = <<<'SQL'
            (select
                case
                    when typename_schema.nspname = 'pg_catalog' and typename_base.oid <> 'pg_catalog."char"'::regtype
                    then typename_type.typname
                    else
                        case
                            when typename_base.oid = 'pg_catalog."char"'::regtype then '"char"'
                            else
                                case
                                    when typename_schema.nspname ~ E'^_|[]["''.():;,\x01-\x20\x7f]'
                                    then '"' || pg_catalog.replace(typename_schema.nspname, '"', '""') || '"'
                                    else typename_schema.nspname
                                end
                                || '.'
                                || case
                                    when typename_base.typname ~ E'[]["''.():;,\x01-\x20\x7f]'
                                    then '"' || pg_catalog.replace(typename_base.typname, '"', '""') || '"'
                                    else typename_base.typname
                                end
                        end
                        || case when typename_base.oid = typename_type.oid then '' else '[]' end
                end
            from
                pg_catalog.pg_type typename_type
                    left join pg_catalog.pg_type typename_element on
                        typename_element.oid = typename_type.typelem and typename_element.typarray = typename_type.oid
                    join pg_catalog.pg_type typename_base on
                        typename_base.oid = coalesce(typename_element.oid, typename_type.oid)
                    join pg_catalog.pg_namespace typename_schema on typename_schema.oid = typename_base.typnamespace
            where
                typename_type.oid = :oid)
            SQL;

        return strtr($sql, [':oid' => $oid]);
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
