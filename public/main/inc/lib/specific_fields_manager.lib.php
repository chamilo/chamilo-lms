<?php

use Chamilo\CoreBundle\Entity\SearchEngineField;
use Chamilo\CoreBundle\Framework\Container;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;

/**
 * Manage specific tools.
 *
 * @todo convert into a class
 */

// Database table definitions
$table_sf = Database::get_main_table(TABLE_MAIN_SPECIFIC_FIELD);

/**
 * Add a specific field.
 *
 * @param string $name specific field name
 *
 * @return int|false
 */
function add_specific_field($name)
{
    $name = trim($name);
    if ('' === $name) {
        return false;
    }

    $code = get_specific_field_code_from_name($name);
    if (false === $code) {
        return false;
    }

    // The unique constraint also protects against concurrent code allocation.
    $connection = Database::getConnection();
    try {
        $connection->insert('search_engine_field', ['code' => $code, 'title' => $name]);
    } catch (UniqueConstraintViolationException) {
        return false;
    }

    return (int) $connection->lastInsertId();
}

/**
 * Delete a specific field.
 *
 * @param int $id specific field id
 */
function delete_specific_field($id)
{
    $id = (int) $id;
    if (!is_numeric($id)) {
        return false;
    }
    Container::getEntityManager()->createQueryBuilder()
        ->delete(SearchEngineField::class, 'sf')
        ->where('sf.id = :id')
        ->setParameter('id', $id)
        ->getQuery()
        ->execute();
    //TODO also delete the corresponding values
}

/**
 * Edit a specific field.
 *
 * @param int    $id   specific field id
 * @param string $name new field name
 *
 * @return bool
 */
function edit_specific_field($id, $name)
{
    $id = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $name = trim($name);
    if (false === $id || '' === $name) {
        return false;
    }

    $connection = Database::getConnection();
    if (false === $connection->fetchOne('SELECT id FROM search_engine_field WHERE id = ?', [$id])) {
        return false;
    }

    // Renaming a field must not change its existing search prefix or values.
    $connection->update('search_engine_field', ['title' => $name], ['id' => $id]);

    return true;
}

/**
 * @param array $conditions a list of condition (exemple : status=>STUDENT)
 * @param array $order_by   a list of fields on which to sort
 *
 * @return array An array with all specific fields, at platform level
 */
function get_specific_field_list($conditions = [], $order_by = [])
{
    $qb = Database::getConnection()->createQueryBuilder()
        ->select('id', 'code', 'title')
        ->from('search_engine_field');
    $columns = ['id' => 'id', 'code' => 'code', 'title' => 'title', 'name' => 'title'];

    foreach ($conditions as $field => $value) {
        if (!isset($columns[$field]) || !is_scalar($value)) {
            return [];
        }

        // Older callers pass quoted code literals. Treat them as values, not SQL.
        if (is_string($value) && str_starts_with($value, "'") && str_ends_with($value, "'")) {
            $value = substr($value, 1, -1);
        }
        $qb->andWhere($columns[$field].' = '.$qb->createNamedParameter($value));
    }

    foreach ($order_by as $order) {
        if (!is_string($order) || !preg_match('/^(id|code|title|name)(?:\s+(ASC|DESC))?$/i', trim($order), $matches)) {
            continue;
        }
        $qb->addOrderBy($columns[strtolower($matches[1])], strtoupper($matches[2] ?? 'ASC'));
    }

    $rows = [];
    foreach ($qb->executeQuery()->fetchAllAssociative() as $row) {
        // Preserve the existing three numeric table columns for legacy callers.
        $row[] = $row['id'];
        $row[] = $row['code'];
        $row[] = $row['title'];
        $rows[] = $row;
    }

    return $rows;
}

/**
 * Generates a code (one-letter string) for a given field name
 * Defaults to the first letter of the name, otherwise iterate through available
 * letters.
 *
 * @param   string  Name
 *
 * @return string|false One-letter code, upper-case, or false when no code is available
 */
function get_specific_field_code_from_name($name)
{
    // Preserve the legacy reserved letters and compare case-insensitively.
    $allowed = str_split('ABDEFGHIJKLMNPQRSTUVWXY');
    $used = array_map('strtoupper', Database::getConnection()->fetchFirstColumn('SELECT code FROM search_engine_field'));
    $preferred = strtoupper(substr(trim($name), 0, 1));
    if (in_array($preferred, $allowed, true) && !in_array($preferred, $used, true)) {
        return $preferred;
    }

    foreach ($allowed as $code) {
        if (!in_array($code, $used, true)) {
            return $code;
        }
    }

    return false;
}
