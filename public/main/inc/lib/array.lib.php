<?php

/* For licensing terms, see /license.txt */

/**
 * This is the array library for Chamilo.

 * Removes duplicate values from a dimensional array.
 *
 * @param array|mixed $array dimensional array
 *
 * @return array an array with unique values
 */
function array_unique_dimensional($array)
{
    if (!is_array($array)) {
        return $array;
    }

    foreach ($array as &$myvalue) {
        $myvalue = serialize($myvalue);
    }

    $array = array_unique($array);

    foreach ($array as &$myvalue) {
        $myvalue = UnserializeApi::unserialize('not_allowed_clases', $myvalue);
    }

    return $array;
}

/**
 * Sort multidimensional arrays (HTML tags of the values are ignored). The sort is stable.
 *
 * @param array  $array unsorted multidimensional array
 * @param string $id    key to be sorted
 * @param string $order 'asc' (lowest first, default) or 'desc' (highest first), case-insensitive
 *
 * @return array result array, reindexed
 *
 * @author    found in http://php.net/manual/en/function.sort.php
 */
function msort($array, $id = 'id', $order = 'asc')
{
    if (empty($array)) {
        return $array;
    }
    $direction = 'desc' === strtolower((string) $order) ? -1 : 1;
    $array = array_values($array);
    usort(
        $array,
        static fn ($a, $b): int => $direction * (strip_tags((string) ($a[$id] ?? '')) <=> strip_tags((string) ($b[$id] ?? '')))
    );

    return $array;
}

/**
 * Sorts strings by the rules of the user's language, and keeps their keys.
 *
 * Collator doesn't need the locales of the server's system, unlike strcoll().
 *
 * @param array $array
 *
 * @return array
 */
function utf8_sort($array)
{
    $collator = new Collator(api_get_language_isocode());
    $collator->asort($array, Collator::SORT_STRING);

    return $array;
}

/**
 * @param array  $array
 * @param string $separator
 *
 * @return string
 */
function array_to_string($array, $separator = ',')
{
    if (empty($array)) {
        return '';
    }

    return implode($separator.' ', $array);
}

/**
 * @return array
 */
function array_flatten(array $array)
{
    $flatten = [];
    array_walk_recursive(
        $array,
        function ($value) use (&$flatten) {
            $flatten[] = $value;
        }
    );

    return $flatten;
}

/**
 * Shuffles an array keeping the associations.
 *
 * @param $array
 *
 * @return bool
 */
function shuffle_assoc(&$array)
{
    $keys = array_keys($array);
    shuffle($keys);
    $new = [];
    foreach ($keys as $key) {
        $new[$key] = $array[$key];
    }
    $array = $new;

    return true;
}
