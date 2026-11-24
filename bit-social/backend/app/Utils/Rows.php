<?php

namespace BitApps\Social\Utils;

use Traversable;

/**
 * Turns a query result into a plain list of rows.
 *
 * wp-database 2.x returns a Collection object from get(), where 1.5 returned an
 * array, a bare model for one row, or false for none. A Collection is an object,
 * so empty() reports it as filled, is_array() rejects it, and (array) gives the
 * object's own properties instead of the rows. Every caller that needs a real
 * array must go through this helper.
 *
 * The free and pro builds prefix their copy of the library under different
 * namespaces, so this tests for Traversable rather than for the Collection
 * class: a free model used from pro code hands back the free Collection.
 */
final class Rows
{
    /**
     * @param mixed $result a Collection, array, model, or false
     *
     * @return array list of rows, empty when the query matched nothing
     */
    public static function toList($result): array
    {
        if (\is_array($result)) {
            return array_values($result);
        }

        if ($result instanceof Traversable) {
            return iterator_to_array($result, false);
        }

        if (empty($result)) {
            return [];
        }

        return [$result];
    }
}
