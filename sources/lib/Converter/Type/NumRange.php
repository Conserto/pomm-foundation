<?php

declare(strict_types=1);

/*
 * This file is part of PommProject's Foundation package.
 *
 * (c) 2014 Grégoire HUBERT <hubert.greg@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace PommProject\Foundation\Converter\Type;

/**
 * Type for numerical ranges.
 *
 * @copyright 2014 Grégoire HUBERT
 * @author Grégoire HUBERT
 * @license X11 {@link http://opensource.org/licenses/mit-license.php}
 */
class NumRange extends BaseRange
{
    /** @see BaseRange */
    protected function getRegexp(): string
    {
        return '/(empty)|([\[\(])(-?[0-9\.]+)?, *(-?[0-9\.]+)?([\]\)])/';
    }

    /**
     * An int or a float, as PHP reads the number. The pattern also matches texts such as '1.2.3' that are not numbers.
     *
     * @see BaseRange
     * @throws \InvalidArgumentException
     */
    protected function getSubElement(string $element): float|int|null
    {
        if ($element === '') {
            return null;
        }

        if (!is_numeric($element)) {
            throw new \InvalidArgumentException(sprintf("Could not parse range bound '%s'.", $element));
        }

        return $element + 0;
    }
}
