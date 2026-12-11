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

use PommProject\Foundation\Converter\Geometry\PgBox;
use PommProject\Foundation\Exception\ConverterException;
use PommProject\Foundation\Exception\FoundationException;
use PommProject\Foundation\Internal\PgLiteral;
use PommProject\Foundation\Session\Session;

/**
 * Converter for arrays.
 *
 * @copyright 2014 - 2015 Grégoire HUBERT
 * @author    Grégoire HUBERT
 * @license   X11 {@link http://opensource.org/licenses/mit-license.php}
 * @see       ArrayTypeConverter
 */
class PgArray extends ArrayTypeConverter
{
    /** PostgreSQL's maximum number of array dimensions (MAXDIM). */
    private const int MAX_DIMENSIONS = 6;

    /** Extract subtype from a formatted string (ie int4[] or _text), whose quoted parts may hold a line break. */
    public static function getSubType(string $type): string
    {
        if (preg_match('/^(.+)\[\]\z/s', $type, $matches) || preg_match('/^_(.+)\z/s', $type, $matches)) {
            return $matches[1];
        }

        return $type;
    }

    /**
     * A multidimensional array is read as nested arrays. Quotes and escapes are read as PostgreSQL writes them, so an
     * element 'NULL' is the string, and only a bare NULL is SQL NULL.
     *
     * @throws FoundationException
     * @see ConverterInterface
     *
     * @return null|array<int, null|mixed>
     */
    public function fromPg(?string $data, string $type, Session $session): ?array
    {
        if ($data === null || $data === 'NULL') {
            return null;
        }

        if ($data === '{}') {
            return [];
        }

        $type = $this->elementType(static::getSubType($type));
        $converter = $this->getSubtypeConverter($type, $session);
        $elements = PgLiteral::parseArray($data, $this->delimiter($type, $converter));

        return $this->convertFromPg($elements, $converter, $type, $session);
    }

    /**
     * @param list<mixed> $elements strings, nulls or lists of them, as PgLiteral::parseArray() returns them
     * @return list<mixed>
     */
    private function convertFromPg(array $elements, ConverterInterface $converter, string $type, Session $session): array
    {
        return array_map(
            fn (mixed $element): mixed => match (true) {
                is_array($element) => $this->convertFromPg(array_values($element), $converter, $type, $session),
                is_string($element) => $converter->fromPg($element, $type, $session),
                default => null,
            },
            $elements
        );
    }

    /**
     * The type of the innermost elements of an element type already given by getSubType(): int4 for int4[] or int4.
     * Only the [] are removed: a leading '_' may belong to the name of a user type.
     */
    private function elementType(string $type): string
    {
        while (str_ends_with($type, '[]')) {
            $type = substr($type, 0, -2);
        }

        return $type;
    }

    /**
     * The element delimiter of an array of this type: ';' for box, a domain over box (converted by PgBox) included,
     * ',' for the other built-in types.
     */
    private function delimiter(string $elementType, ConverterInterface $converter): string
    {
        // Compared with its case: PostgreSQL names box in lower case, "BOX" is another type.
        return $converter instanceof PgBox || in_array(str_replace('"', '', $elementType), ['box', 'pg_catalog.box'], true)
            ? ';'
            : ',';
    }

    /**
     * Written as ARRAY[...]::type[], each element by its own converter. A multidimensional array is written as nested
     * ARRAY[], and a NULL sub-array as an empty one, as PostgreSQL reads them.
     *
     * @throws FoundationException
     * @see ConverterInterface
     */
    public function toPg(mixed $data, string $type, Session $session): string
    {
        $type = static::getSubType($type);

        if ($data === null) {
            return sprintf("NULL::%s[]", PgTypeName::quote($type));
        }

        [$data, $dimensions, $elementType, $converter] = $this->prepare($data, $type, false, $session);

        return $this->writeArrayExpression($data, $dimensions, $elementType, $converter, $session);
    }

    /**
     * Written as an array literal ('{1,2}'), each element by its own converter, quoted when needed.
     *
     * @throws FoundationException
     * @see ConverterInterface
     */
    public function toPgStandardFormat(mixed $data, string $type, Session $session): ?string
    {
        if ($data === null) {
            return null;
        }

        [$data, $dimensions, $elementType, $converter] = $this->prepare($data, static::getSubType($type), true, $session);

        return $this->writeLiteral(
            $data,
            $dimensions,
            $elementType,
            $converter,
            $this->delimiter($elementType, $converter),
            $session
        );
    }

    /**
     * The data checked against PostgreSQL's rules, its number of dimensions, its element type and element converter.
     *
     * The number of dimensions comes from the data: PostgreSQL does not check the declared number, so a flat array
     * given for int4[][] is a one-dimensional array, as it has always been written, and a nested array given for int4[]
     * (the type of a column holding {{1,2},{3,4}}) is a two-dimensional one. When a PHP array is a value of the element
     * type (an ArrayValueConverterInterface: jsonb, hstore, composite), the declared number is the most: below it, a
     * PHP array is a sub-array; at the last level, it is an element.
     *
     * @param string $type the element type, as getSubType() gives it: int4 for int4[], int4[] for int4[][]
     * @return array{array<mixed>, int, string, ConverterInterface}
     * @throws FoundationException
     */
    private function prepare(mixed $data, string $type, bool $literal, Session $session): array
    {
        $data = $this->checkArray($data);
        $elementType = $this->elementType($type);
        $converter = $this->getSubtypeConverter($elementType, $session);
        // One more level than PostgreSQL allows is enough to tell a deeper array, and bounds the recursion.
        $declared = $converter instanceof ArrayValueConverterInterface
            ? intdiv(strlen($type) - strlen($elementType), 2) + 1
            : self::MAX_DIMENSIONS + 1;
        $dimensions = $this->dimensions($data, $declared);

        if ($dimensions > self::MAX_DIMENSIONS) {
            throw new ConverterException(sprintf(
                'An array can have %d dimensions at most, as PostgreSQL allows.',
                self::MAX_DIMENSIONS
            ));
        }

        $this->shape($data, $dimensions, $literal);

        return [$data, $dimensions, $elementType, $converter];
    }

    /**
     * The number of dimensions of $data, at most $declared: one more than its deepest sub-array.
     *
     * @param array<mixed> $data
     */
    private function dimensions(array $data, int $declared): int
    {
        $dimensions = 1;

        if ($declared > 1) {
            foreach ($data as $val) {
                if (is_array($val)) {
                    $dimensions = max($dimensions, $this->dimensions($val, $declared - 1) + 1);
                }
            }
        }

        return $dimensions;
    }

    /**
     * The length of each dimension of $data ([0] for an empty array), checked as PostgreSQL checks it: the sub-arrays
     * of a level must have the same shape. An array literal refuses a NULL sub-array and compares empty sub-arrays
     * too ({{},{{}}} is refused); ARRAY[] takes a NULL or empty sub-array of any depth as empty.
     *
     * @param array<mixed> $data
     * @return list<int>
     * @throws ConverterException
     */
    private function shape(array $data, int $dimensions, bool $literal): array
    {
        if ($data === []) {
            return [0];
        }

        if ($dimensions === 1) {
            return [count($data)];
        }

        $subShape = null;

        foreach ($data as $val) {
            if (is_array($val)) {
                $shape = $this->shape($val, $dimensions - 1, $literal);
            } elseif ($val === null && !$literal) {
                $shape = [0];
            } elseif ($val === null) {
                throw new ConverterException(
                    'An array literal cannot hold a NULL sub-array ({{1,2},NULL}): PostgreSQL rejects it.'
                );
            } else {
                throw new ConverterException(sprintf(
                    'A multidimensional array must hold sub-arrays only, not values next to them (%s given).',
                    get_debug_type($val)
                ));
            }

            if (!$literal && in_array(0, $shape, true)) {
                $shape = [0];
            }

            if ($subShape !== null && $shape !== $subShape) {
                throw new ConverterException(
                    'The sub-arrays of a multidimensional array must have matching dimensions, as PostgreSQL requires.'
                );
            }

            $subShape = $shape;
        }

        return [count($data), ...$subShape];
    }

    /**
     * ARRAY[...]::type[], nested for each dimension.
     *
     * @param array<mixed> $data checked by shape()
     * @throws FoundationException
     */
    private function writeArrayExpression(
        array $data,
        int $dimensions,
        string $elementType,
        ConverterInterface $converter,
        Session $session
    ): string {
        $arrayType = PgTypeName::quote($elementType) . str_repeat('[]', $dimensions);

        return sprintf('ARRAY[%s]::%s', implode(',', array_map(
            fn (mixed $val): string => match (true) {
                $dimensions === 1 => $converter->toPg($val, $elementType, $session),
                is_array($val) => $this->writeArrayExpression($val, $dimensions - 1, $elementType, $converter, $session),
                default => sprintf('NULL::%s', substr($arrayType, 0, -2)),
            },
            $data
        )), $arrayType);
    }

    /**
     * '{...}', nested for each dimension.
     *
     * @param array<mixed> $data checked by shape(): no NULL sub-array
     * @throws FoundationException
     */
    private function writeLiteral(
        array $data,
        int $dimensions,
        string $elementType,
        ConverterInterface $converter,
        string $delimiter,
        Session $session
    ): string {
        return sprintf('{%s}', implode($delimiter, array_map(
            fn (mixed $val): string => $dimensions > 1 && is_array($val)
                ? $this->writeLiteral($val, $dimensions - 1, $elementType, $converter, $delimiter, $session)
                : $this->writeLiteralElement($val, $elementType, $converter, $session),
            $data
        )));
    }

    /**
     * One element of an array literal, quoted when it holds a delimiter (',' or ';' for box), a quote or a backslash
     * (an escape character otherwise), whitespace (trimmed otherwise), braces (read as a sub-array otherwise) or is
     * NULL in any case (read as SQL NULL otherwise).
     *
     * @throws FoundationException
     */
    private function writeLiteralElement(mixed $val, string $type, ConverterInterface $converter, Session $session): string
    {
        // A converter may return null for a value it writes as SQL NULL: an empty element ({1,,3}) is refused.
        $text = $val !== null ? $converter->toPgStandardFormat($val, $type, $session) : null;

        return match (true) {
            $text === null => 'NULL',
            $text === '' => '""',
            preg_match('/[,;"\\\\\s{}]/', $text) === 1, strcasecmp($text, 'NULL') === 0 => sprintf('"%s"', addcslashes($text, '"\\')),
            default => $text,
        };
    }
}
