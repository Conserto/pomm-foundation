<?php

/*
 * This file is part of the Pomm's Foundation package.
 *
 * (c) 2014 - 2015 Grégoire HUBERT <hubert.greg@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace PommProject\Foundation;

use PommProject\Foundation\Converter\ConverterClient;
use PommProject\Foundation\Converter\ConverterPooler;
use PommProject\Foundation\Exception\FoundationException;
use PommProject\Foundation\Internal\TypeCatalog;
use PommProject\Foundation\Session\ResultHandler;
use PommProject\Foundation\Session\Session as BaseSession;

/**
 * Iterator on converted results.
 *
 * @copyright 2014 - 2015 Grégoire HUBERT
 * @author    Grégoire HUBERT
 * @license   X11 {@link http://opensource.org/licenses/mit-license.php}
 * @see       ResultIterator
 *
 * @template T = array<string, mixed>
 * @extends ResultIterator<T>
 */
class ConvertedResultIterator extends ResultIterator
{
    /** @var array<string, string> */
    protected array $types = [];

    /** @var array<string, ConverterClient> */
    protected array $converters = [];

    /** @throws FoundationException */
    public function __construct(ResultHandler $result, protected BaseSession $session)
    {
        parent::__construct($result);
        $this->initTypes();
    }

    /**
     * Return a particular result. An array with converted values is returned.
     * pg_fetch_array is muted because it produces untrappable warnings on errors.
     *
     * @return array<string, mixed>
     */
    public function get(int $index): array
    {
        // Same as parent::get(), with the row type ResultHandler::fetchRow() documents.
        return $this->parseRow($this->result->fetchRow($index));
    }

    /**
     * Get the result types from the result handler. A field is read as its type qualified by its schema, both parts
     * quoted ("b"."status"), when a converter is registered under any spelling of that name (b.status, "b".status),
     * else as its type name without schema (status), as it always was; an array, as "b"."status"[] when its element
     * type is so registered, else as its name (_status). The types of pg_catalog are read without schema (int4,
     * _int4). A name given to several fields is read as the first one's type.
     *
     * @throws FoundationException
     *
     * @return ResultIterator<T>
     */
    protected function initTypes(): ResultIterator
    {
        /** @var array<string, ?int> $oids field name => type oid */
        $oids = [];

        foreach ($this->result->getFieldNames() as $number => $name) {
            if (!array_key_exists($name, $oids)) {
                $oids[$name] = $this->result->getTypeOid($number);
            }
        }

        $types = TypeCatalog::getTypes($this->session->getConnection(), array_values(array_filter($oids, is_int(...))));

        foreach ($oids as $name => $oid) {
            $type = $oid === null ? 'text' : $this->typeName($types[$oid]);
            $this->types[$name] = $type;

            /** @var ConverterClient $converter */
            $converter = $this->session->getClientUsingPooler('converter', $type);
            $this->converters[$name] = $converter;
        }

        return $this;
    }

    /**
     * The name of a type qualified by its schema, both parts quoted ("b"."status"), or for an array the name of its
     * element type so qualified followed by [] ("b"."status"[]), when a converter is registered for that qualified
     * name, however spelled; else the type name as pg_field_type() gives it (status, _status), the type 'unknown' as
     * text. Quoted, the name reads back as its two parts whatever they hold (a dot, a leading '_').
     *
     * @param array{schema: string, name: string, element: ?array{schema: string, name: string}} $type
     * @throws FoundationException
     */
    private function typeName(array $type): string
    {
        $qualified = $type['element'] ?? $type;

        if ($qualified['schema'] !== 'pg_catalog') {
            $name = sprintf(
                '"%s"."%s"',
                str_replace('"', '""', $qualified['schema']),
                str_replace('"', '""', $qualified['name'])
            );

            if ($this->hasConverter($name)) {
                return $type['element'] === null ? $name : $name . '[]';
            }
        }

        return $type['name'] === 'unknown' ? 'text' : $type['name'];
    }

    /**
     * Is a converter registered for this type name?
     *
     * @throws FoundationException
     */
    private function hasConverter(string $type): bool
    {
        $pooler = $this->session->getPoolerForType('converter');

        return $pooler instanceof ConverterPooler && $pooler->getConverterHolder()->hasType($type);
    }

    /**
     * Convert values from Pg.
     *
     * @param array<array-key, ?string> $values (PHP turns numeric column names into int keys)
     * @return array<string, mixed>
     */
    protected function parseRow(array $values): array
    {
        $outputValues = [];

        foreach ($values as $name => $value) {
            $outputValues[$name] = $this->convertField($name, $value) ;
        }

        // @phpstan-ignore return.type (numeric column names become int keys: rows are documented as string-keyed)
        return $outputValues;
    }

    /** Return converted value for a result field. */
    protected function convertField(string $name, ?string $value): mixed
    {
        return $this->converters[$name]->fromPg($value, $this->types[$name]);
    }

    /**
     * see @ResultIterator
     *
     * @return array<int, mixed>
     */
    public function slice(string $field): array
    {
        $values = [];
        // Same as parent::slice(), with the column type ResultHandler::fetchColumn() documents.
        foreach ($this->isEmpty() ? [] : $this->result->fetchColumn($field) as $value) {
            $values[] = $this->convertField($field, $value);
        }

        return $values;
    }
}
