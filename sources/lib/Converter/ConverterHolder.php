<?php

/*
 * This file is part of Pomm's Foundation package.
 *
 * (c) 2014 - 2015 Grégoire HUBERT <hubert.greg@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace PommProject\Foundation\Converter;

use PommProject\Foundation\Exception\ConverterException;
use PommProject\Foundation\Internal\TypeName;

/**
 * Responsible for holding all converters associated with their corresponding types.
 *
 * A type is looked up as given first, then under another spelling of the registered name, taken as PostgreSQL reports
 * it: a part quoted or not ("Status" finds Status, "public"."my_type" finds public.my_type) and the schema pg_catalog
 * given or not (pg_catalog.int4 finds int4, and the reverse). Names are compared exactly otherwise, without case
 * folding. This compares names, not types: an SQL alias registered (integer) is found as "integer" too, which
 * PostgreSQL then refuses. When several spellings of a name are registered, the spelling given finds its own
 * converter; another spelling finds the one registered last. A name holding, outside quotes, a space, a parenthesis
 * or another character outside a name, or of more than two parts (character varying, numeric(10,2), a.b.c), is found
 * as given only. Only addTypeToConverter() records the other spellings: a spelling a subclass writes directly into $types, and
 * never passed to addTypeToConverter(), is found as given only; one it removes directly may leave the other spellings
 * of the name not found.
 *
 * @copyright 2014 - 2015 Grégoire HUBERT
 * @author    Grégoire HUBERT
 * @license   X11 {@link http://opensource.org/licenses/mit-license.php}
 */
class ConverterHolder
{
    /** @var array<string, ConverterInterface> */
    protected array $converters = [];

    /** @var array<string, string> */
    protected array $types = [];

    /** @var array<string, string> The type last registered by addTypeToConverter() for each TypeName key. */
    private array $typesByKey = [];

    /**
     * Declare a converter and assign types to it.
     *
     * @throws ConverterException
     * @param array<int, string> $types
     */
    public function registerConverter(
        string $name,
        ConverterInterface $converter,
        array $types,
        bool $strict = true
    ): ConverterHolder {
        $this->addConverter($name, $converter, $strict);

        foreach ($types as $type) {
            $this->addTypeToConverter($name, $type);
        }

        return $this;
    }

    /**
     * Add a converter with a new name. If strict is set to true and the converter for this type has already been
     * registered, then it throws and exception.
     *
     * @throws ConverterException if $name already exists and strict.
     */
    protected function addConverter(string $name, ConverterInterface $converter, bool $strict = true): ConverterHolder
    {
        if ($strict && $this->hasConverterName($name)) {
            throw new ConverterException(
                sprintf(
                    "A converter named '%s' already exists. (Known converters are {%s}).",
                    $name,
                    implode(', ', $this->getConverterNames())
                )
            );
        }

        $this->converters[$name] = $converter;

        return $this;
    }

    /** Tell if the converter exists or not. */
    public function hasConverterName(string $name): bool
    {
        return isset($this->converters[$name]);
    }

    /** Return the converter associated with this name. If no converters found, NULL is returned. */
    public function getConverter(string $name): ?ConverterInterface
    {
        return $this->hasConverterName($name) ? $this->converters[$name] : null;
    }

    /**
     * Returns an array with the names of the registered converters.
     *
     * @return array<int, string>
     */
    public function getConverterNames(): array
    {
        return array_keys($this->converters);
    }

    /**
     * Make the given converter to support a new PostgreSQL type. If the given type is already defined, it is overrided
     * with the new converter.
     *
     * @throws ConverterException if $name does not exist.
     */
    public function addTypeToConverter(string $name, string $type): ConverterHolder
    {
        if (!$this->hasConverterName($name)) {
            throw new ConverterException(
                sprintf(
                    "No such converter name '%s'. Registered converters are {%s}.",
                    $name,
                    implode(', ', $this->getConverterNames())
                )
            );
        }

        $this->types[$type] = $name;

        $key = TypeName::fromRegistered($type)?->key();

        if ($key !== null) {
            $this->typesByKey[$key] = $type;
        }

        return $this;
    }

    /**
     * Returns the converter instance for the given type.
     *
     * @throws ConverterException if there are no converters associated.
     */
    public function getConverterForType(string $type): ConverterInterface
    {
        // hasType() first, as before: a subclass overriding it still decides which types are handled.
        $registered = $this->hasType($type) ? $this->findType($type) : null;

        if ($registered === null) {
            throw new ConverterException(
                sprintf(
                    "No converters associated with type '%s'. Handled types are {%s}.",
                    $type,
                    implode(', ', $this->getTypes())
                )
            );
        }

        return $this->converters[$this->types[$registered]];
    }

    /**
     * Does the type exist ? It may be registered under another spelling (see above): the name given is then not a key
     * of $types nor of getTypesWithConverterName(), get its converter with getConverterForType().
     */
    public function hasType(string $type): bool
    {
        return $this->findType($type) !== null;
    }

    /** The registered spelling of the type: the name given if registered, else the last spelling of the same type. */
    private function findType(string $type): ?string
    {
        if (isset($this->types[$type])) {
            return $type;
        }

        $key = TypeName::fromRegistered($type)?->key();
        $registered = $key === null ? null : ($this->typesByKey[$key] ?? null);

        return $registered !== null && isset($this->types[$registered]) ? $registered : null;
    }

    /**
     * Return the list of handled types.
     *
     * @return array<int, string>
     */
    public function getTypes(): array
    {
        return array_keys($this->types);
    }

    /**
     * Return the list of types with the related converter name.
     *
     * @return array<string, string>
     */
    public function getTypesWithConverterName(): array
    {
        return $this->types;
    }
}
