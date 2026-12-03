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

namespace PommProject\Foundation\Converter;

/**
 * A converter whose values can be PHP arrays: json, hstore, ltree, composite types (every ArrayTypeConverter).
 *
 * PostgreSQL does not record how many dimensions an array column has: a column of type int4[] may hold
 * {{1,2},{3,4}}. When writing an array, PgArray reads a PHP array nested in the data as a sub-array, whatever the
 * number of [] the type gives, unless the element converter implements this interface: a PHP array is then one element
 * (a jsonb or hstore value), and the type must give every dimension (jsonb[][]).
 *
 * A custom converter that takes PHP arrays as values implements it.
 */
interface ArrayValueConverterInterface extends ConverterInterface
{
}
