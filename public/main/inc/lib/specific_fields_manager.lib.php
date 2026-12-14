<?php

use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\SearchEngineField;
use Chamilo\CoreBundle\Entity\SearchEngineFieldValue;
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

/**
 * Search the specific field values containing a term, as the full-text search suggestions need them.
 * When a course id is given, only the values of the resources linked to that course are returned.
 *
 * @return array<int, array{resourceNodeId: int, fieldId: int, value: string}> ordered by resource node then field
 */
function search_specific_field_values(string $term, int $courseId = 0): array
{
    $qb = Container::getEntityManager()->createQueryBuilder()
        ->select('IDENTITY(v.resourceNode) AS resourceNodeId', 'IDENTITY(v.field) AS fieldId', 'v.value AS value')
        ->from(SearchEngineFieldValue::class, 'v')
        ->where('v.value LIKE :term')
        ->setParameter('term', '%'.addcslashes($term, '\\%_').'%')
        ->orderBy('v.resourceNode', 'ASC')
        ->addOrderBy('v.field', 'ASC')
    ;
    if ($courseId > 0) {
        $qb->andWhere(
            'EXISTS (SELECT 1 FROM '.ResourceLink::class.' rl WHERE rl.resourceNode = v.resourceNode AND rl.course = :courseId)'
        )->setParameter('courseId', $courseId);
    }

    return array_map(
        static fn (array $row): array => [
            'resourceNodeId' => (int) $row['resourceNodeId'],
            'fieldId' => (int) $row['fieldId'],
            'value' => (string) $row['value'],
        ],
        $qb->getQuery()->getArrayResult()
    );
}

/**
 * All the specific field values of one resource node, ordered by field.
 *
 * @return array<int, string> field id => value
 */
function get_specific_field_values_of_resource_node(int $resourceNodeId): array
{
    $rows = Container::getEntityManager()->createQueryBuilder()
        ->select('IDENTITY(v.field) AS fieldId', 'v.value AS value')
        ->from(SearchEngineFieldValue::class, 'v')
        ->where('v.resourceNode = :node')
        ->setParameter('node', $resourceNodeId)
        ->orderBy('v.field', 'ASC')
        ->getQuery()
        ->getArrayResult()
    ;
    $values = [];
    foreach ($rows as $row) {
        $values[(int) $row['fieldId']] = (string) $row['value'];
    }

    return $values;
}

/**
 * Suggestions for the full-text search autocompletion: every specific field value containing the term, then, for the
 * first 20 matching values, the combination of all the values of the same resource ("v1 - v2 - v3") when it contains the
 * term too.
 *
 * @return string[]
 */
function get_specific_field_suggestions(string $term, int $courseId = 0): array
{
    $suggestions = [];
    $nodeIds = [];
    foreach (search_specific_field_values($term, $courseId) as $i => $row) {
        $suggestions[] = $row['value'];
        if ($i < 20) {
            $nodeIds[$row['resourceNodeId']] = true;
        }
    }

    $combinations = [];
    foreach (array_keys($nodeIds) as $nodeId) {
        $combination = implode(' - ', get_specific_field_values_of_resource_node($nodeId));
        if (false === api_stristr($combination, $term)) {
            continue;
        }
        if (!in_array($combination, $combinations, true)) {
            $combinations[] = $combination;
        }
    }

    return array_merge($suggestions, $combinations);
}
