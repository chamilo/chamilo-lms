<?php

/* For licensing terms, see /license.txt */

use Doctrine\Common\EventManager;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\Configuration;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Symfony\Bridge\Doctrine\Types\UuidType;

class Database
{
    private static EntityManager $em;
    private static Connection $connection;

    /**
     * Setup doctrine only for the installation.
     *
     * @throws \Doctrine\ORM\ORMException
     * @throws \Doctrine\DBAL\Exception
     */
    public static function connect(array $params = [], string $entityRootPath = ''): void
    {
        $config = self::getDoctrineConfig($entityRootPath);
        $config->setAutoGenerateProxyClasses(true);
        $config->setEntityNamespaces(
            [
                'ChamiloCoreBundle' => 'Chamilo\CoreBundle\Entity',
                'ChamiloCourseBundle' => 'Chamilo\CourseBundle\Entity',
            ]
        );

        $params['charset'] = 'utf8';

        $evm = new EventManager();
        $timestampableListener = new Gedmo\Timestampable\TimestampableListener();
        $evm->addEventSubscriber($timestampableListener);

        if (false === Type::hasType('uuid')) {
            Type::addType('uuid', UuidType::class);
        }

        $connection = DriverManager::getConnection($params, $config, $evm);

        $entityManager = new EntityManager($connection, $config, $evm);

        self::setConnection($connection);
        self::setManager($entityManager);
    }

    public static function setManager(EntityManager $em)
    {
        self::$em = $em;
    }

    public static function setConnection(Connection $connection)
    {
        self::$connection = $connection;
    }

    public static function hasManager(): bool
    {
        return isset(self::$em);
    }

    public static function hasConnection(): bool
    {
        return isset(self::$connection);
    }

    public static function getConnection(): Connection
    {
        if (!isset(self::$connection)) {
            throw new RuntimeException('Database connection is not initialized.');
        }

        return self::$connection;
    }

    public static function getManager(): EntityManager
    {
        if (!isset(self::$em)) {
            throw new RuntimeException('Database manager is not initialized.');
        }

        return self::$em;
    }

    /**
     * Returns the name of the main database.
     *
     * @throws \Doctrine\DBAL\Exception
     */
    public static function get_main_database(): bool|string|null
    {
        return self::getManager()->getConnection()->getDatabase();
    }

    /**
     * Get main table.
     */
    public static function get_main_table(string $table): string
    {
        return $table;
    }

    /**
     * Get course table.
     */
    public static function get_course_table(string $table): string
    {
        return DB_COURSE_PREFIX.$table;
    }

    /**
     * Returns the number of affected rows in the last database operation.
     *
     * @throws \Doctrine\DBAL\Exception
     */
    public static function affected_rows(\Doctrine\DBAL\Result $result): int
    {
        return $result->rowCount();
    }

    /**
     * Escapes a string to insert into the database as text.
     */
    public static function escape_string(mixed $string): string
    {
        $string = self::getManager()->getConnection()->quote($string);
        // The quote method from PDO also adds quotes around the string, which
        // is not how the legacy mysql_real_escape_string() was used in
        // Chamilo, so we need to remove the quotes around. Using trim will
        // remove more than one quote if they are sequenced, generating
        // broken queries and SQL injection risks
        return substr($string, 1, -1);
    }

    /**
     * Gets the (associative) array from a SQL result (as returned by Database::query).
     *
     * @throws \Doctrine\DBAL\Exception
     */
    public static function fetch_array(\Doctrine\DBAL\Result $result): mixed
    {
        $data = $result->fetchAssociative();

        if (empty($data)) {
            return [];
        }

        $return = $data;

        foreach ($data as $value) {
            $return[] = $value;
        }

        return $return;
    }

    /**
     * Gets an associative array from a SQL result (as returned by Database::query).
     *
     * @throws \Doctrine\DBAL\Exception
     */
    public static function fetch_assoc(\Doctrine\DBAL\Result $result): array|bool
    {
        return $result->fetchAssociative();
    }

    /**
     * Gets the next row of the result of the SQL query
     * (as returned by Database::query) in an object form.
     *
     * @throws \Doctrine\DBAL\Exception
     */
    public static function fetch_object(\Doctrine\DBAL\Result $result): ?stdClass
    {
        $data = $result->fetchAssociative();

        if (empty($data)) {
            return null;
        }

        $object = new stdClass();

        foreach ($data as $key => $value) {
            $object->$key = $value;
        }

        return $object;
    }

    /**
     * Gets the array from a SQL result (as returned by Database::query)
     * help to achieve database independence.
     *
     * @throws \Doctrine\DBAL\Exception
     */
    public static function fetch_row(\Doctrine\DBAL\Result $result): array
    {
        $row = $result->fetchNumeric();

        return empty($row) ? [] : $row;
    }

    /**
     * Gets the ID of the last item inserted into the database.
     *
     * @throws \Doctrine\DBAL\Exception
     */
    public static function insert_id(): int
    {
        return (int) self::getManager()->getConnection()->lastInsertId();
    }

    /**
     * @throws \Doctrine\DBAL\Exception
     */
    public static function num_rows(\Doctrine\DBAL\Result $result): int
    {
        return $result->rowCount();
    }

    /**
     * Acts as the relative *_result() function of most DB drivers and fetches a
     * specific line and a field.
     *
     * @throws \Doctrine\DBAL\Exception
     */
    public static function result(\Doctrine\DBAL\Result $resource, int $row, string $field): mixed
    {
        if ($resource->rowCount() > 0) {
            $result = $resource->fetchAllAssociative();

            $resultRow = $result[$row];

            foreach ($result[$row] as $value) {
                $resultRow[] = $value;
            }

            return $resultRow[$field];
        }

        return null;
    }

    /**
     * Wrapper to executes a query on the defined database handler.
     * @throws Exception
     */
    public static function query(string $query): ?\Doctrine\DBAL\Result
    {
        $connection = self::getManager()->getConnection();
        $result = null;
        try {
            $result = $connection->executeQuery($query);
        } catch (Exception $e) {
            self::handleError($e);
        }

        return $result;
    }

    /**
     * @throws Exception
     */
    public static function handleError(Exception $e)
    {
        $debug = 'test' === api_get_setting('server_type');
        if ($debug) {
            throw $e;
        } else {
            error_log($e->getMessage());
            api_not_allowed(false, get_lang('There happened an unknown error. Please contact the platform administrator.'));
        }
    }

    /**
     * Stores a query result into an array.
     *
     * @throws \Doctrine\DBAL\Exception
     */
    public static function store_result(\Doctrine\DBAL\Result $result, $option = 'BOTH'): array
    {
        if ('NUM' === $option) {
            return $result->fetchAllNumeric();
        }

        return $result->fetchAllAssociative();
    }

    /**
     * Adds the page limit of the connection's platform to a SELECT statement (LIMIT .. OFFSET .. on MySQL, PostgreSQL
     * and SQLite) in place of the MySQL-only "LIMIT offset, count" written by hand.
     *
     * Use it for a statement that is built as a string; with a query builder call setFirstResult()/setMaxResults().
     * A $count of 0 returns no row, like LIMIT n,0 did.
     */
    public static function addLimit(string $sql, int $count, int $offset = 0): string
    {
        return self::getConnection()->getDatabasePlatform()->modifyLimitQuery($sql, max(0, $count), max(0, $offset));
    }

    /**
     * Database insert.
     *
     * @throws \Doctrine\DBAL\Exception
     * @throws Exception
     */
    public static function insert(string $table_name, array $attributes, bool $show_query = false): bool|int
    {
        if (empty($attributes) || empty($table_name)) {
            return false;
        }

        $params = array_keys($attributes);

        if (!empty($params)) {
            // Positional placeholders: a column named like a reserved word (comment, level, ...) is not a valid bind
            // variable name on Oracle (ORA-01745).
            $sql = 'INSERT INTO '.$table_name.' ('.implode(',', $params).')
                VALUES ('.implode(', ', array_fill(0, \count($params), '?')).')';

            if ($show_query) {
                var_dump($sql);
                error_log($sql);
            }

            try {
                self::getConnection()
                    ->prepare($sql)
                    ->executeQuery(array_values($attributes))
                ;
            } catch (Exception $e) {
                self::handleError($e);

                return false;
            }

            return (int) self::getManager()->getConnection()->lastInsertId();
        }

        return false;
    }

    /**
     * Database-neutral replacement for "INSERT IGNORE": inserts the row only when no row with the same values in
     * $uniqueColumns exists yet. The existence check is a bound SELECT; the table's unique index (when it has one)
     * stays the safety net, so a concurrent insert that wins the race is reported as "already present" as well.
     *
     * When the connection is inside a transaction the insert runs in a savepoint, because on PostgreSQL a failed
     * statement would otherwise abort the caller's whole transaction.
     *
     * A NULL in one of the $uniqueColumns values never counts as a duplicate (in SQL NULL = NULL is not true and
     * unique indexes accept several NULLs), so the row is always inserted, like INSERT IGNORE did.
     *
     * Any other database error goes through self::handleError(), as Database::query() does.
     *
     * @param string               $table         Table name (plain identifier)
     * @param array<string, mixed> $values        Column => value (int, string, bool, float, null, DateTimeInterface)
     * @param string[]             $uniqueColumns Columns (keys of $values) identifying an existing row
     *
     * @return bool true when a row was inserted, false when it was already present (or on a handled error)
     */
    public static function insertIfAbsent(string $table, array $values, array $uniqueColumns): bool
    {
        if (empty($values) || empty($uniqueColumns)) {
            throw new InvalidArgumentException('insertIfAbsent() needs values and unique columns.');
        }
        foreach (array_merge([$table], array_keys($values)) as $identifier) {
            if (!is_string($identifier) || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $identifier)) {
                throw new InvalidArgumentException('Invalid SQL identifier given to insertIfAbsent().');
            }
        }
        foreach ($uniqueColumns as $column) {
            if (!array_key_exists($column, $values)) {
                throw new InvalidArgumentException('Unique column "'.$column.'" is not part of the values.');
            }
        }

        $connection = self::getManager()->getConnection();
        $infer = static function ($value): int|string {
            return match (true) {
                null === $value => \Doctrine\DBAL\ParameterType::NULL,
                is_int($value) => \Doctrine\DBAL\ParameterType::INTEGER,
                is_bool($value) => \Doctrine\DBAL\ParameterType::BOOLEAN,
                default => \Doctrine\DBAL\ParameterType::STRING,
            };
        };
        $normalize = static function ($value) {
            return $value instanceof \DateTimeInterface ? $value->format('Y-m-d H:i:s') : $value;
        };

        $hasNullKey = false;
        foreach ($uniqueColumns as $column) {
            if (null === $values[$column]) {
                $hasNullKey = true;
            }
        }

        $savepoint = null;
        try {
            if (!$hasNullKey) {
                $select = $connection->createQueryBuilder()
                    ->select('1')
                    ->from($connection->quoteIdentifier($table))
                    ->setMaxResults(1);
                foreach ($uniqueColumns as $i => $column) {
                    $select->andWhere($connection->quoteIdentifier($column).' = :u'.$i)
                        ->setParameter('u'.$i, $normalize($values[$column]), $infer($values[$column]));
                }
                if (false !== $select->executeQuery()->fetchOne()) {
                    return false;
                }
            }

            $insert = $connection->createQueryBuilder()->insert($connection->quoteIdentifier($table));
            $i = 0;
            foreach ($values as $column => $value) {
                $insert->setValue($connection->quoteIdentifier($column), ':v'.$i)
                    ->setParameter('v'.$i, $normalize($value), $infer($value));
                $i++;
            }

            if ($connection->isTransactionActive()) {
                $savepoint = 'chamilo_insert_if_absent';
                $connection->createSavepoint($savepoint);
            }
            $insert->executeStatement();
            if (null !== $savepoint) {
                $connection->releaseSavepoint($savepoint);
            }

            return true;
        } catch (\Doctrine\DBAL\Exception\UniqueConstraintViolationException) {
            // A concurrent insert won the race: the row is present.
            if (null !== $savepoint) {
                $connection->rollbackSavepoint($savepoint);
            }

            return false;
        } catch (Exception $e) {
            if (null !== $savepoint) {
                try {
                    $connection->rollbackSavepoint($savepoint);
                } catch (Exception) {
                }
            }
            self::handleError($e);

            return false;
        }
    }

    /**
     * Wrapper executing an SQL update query based on the given attributes array
     * @param string $tableName       use Database::get_main_table
     * @param array  $attributes      Values to updates
     *                                Example: $params['name'] = 'Julio'; $params['lastname'] = 'Montoya';
     * @param array  $whereConditions where conditions i.e. array('id = ?' =>'4')
     * @param bool   $showQuery
     *
     * @throws Exception
     *
     * @return bool|int
     */
    public static function update(
        string $tableName,
        array $attributes,
        array $whereConditions = [],
        bool $showQuery = false
    ): bool|int {
        if (!empty($tableName) && !empty($attributes)) {
            $updateSql = '';
            $count = 1;

            foreach ($attributes as $key => $value) {
                if ($showQuery) {
                    echo $key.': '.$value.PHP_EOL;
                }
                // Positional: a column named like a reserved word (comment) is not a valid bind variable name on Oracle.
                $updateSql .= "$key = ? ";
                if ($count < count($attributes)) {
                    $updateSql .= ', ';
                }
                $count++;
            }

            if (!empty($updateSql)) {
                // Parsing and cleaning the where conditions
                $whereReturn = self::parse_where_conditions($whereConditions);
                $sql = "UPDATE $tableName SET $updateSql $whereReturn ";

                try {
                    $statement = self::getManager()->getConnection()->prepare($sql);
                    $result = $statement->executeQuery(array_values($attributes));
                } catch (Exception $e) {
                    self::handleError($e);

                    return false;
                }

                if ($showQuery) {
                    var_dump($sql);
                    var_dump($attributes);
                    var_dump($whereConditions);
                }

                return $result->rowCount();
            }
        }

        return false;
    }

    /**
     * Experimental useful database finder.
     *
     * @throws Exception
     *
     * @todo    lot of stuff to do here
     * @todo    known issues, it doesn't work when using LIKE conditions
     *
     * @example ['where'=> ['course_code LIKE "?%"']]
     * @example ['where'=> ['type = ? AND category = ?' => ['setting', 'Plugins']]]
     * @example ['where'=> ['name = "Julio" AND lastname = "montoya"']]
     */
    public static function select(
        string|array $columns,
        string $table_name,
        array $conditions = [],
        string $type_result = 'all',
        string $option = 'ASSOC',
        bool $debug = false
    ): int|array {
        if ('count' === $type_result) {
            $conditions['LIMIT'] = null;
            $conditions['limit'] = null;
        }
        $conditions = self::parse_conditions($conditions);

        //@todo we could do a describe here to check the columns ...
        if (is_array($columns)) {
            $clean_columns = implode(',', $columns);
        } else {
            if ('*' === $columns) {
                $clean_columns = '*';
            } else {
                $clean_columns = (string) $columns;
            }
        }

        if ('count' === $type_result) {
            $clean_columns = ' count(*) count ';
        }
        $sql = "SELECT $clean_columns FROM $table_name $conditions";
        if ($debug) {
            var_dump($sql);
        }
        $result = self::query($sql);
        if ('count' === $type_result) {
            $row = self::fetch_array($result);
            if ($row) {
                return (int) $row['count'];
            }

            return 0;
        }
        $array = [];

        if ('all' === $type_result) {
            while ($row = self::fetch_array($result)) {
                if (isset($row['id'])) {
                    $array[$row['id']] = $row;
                } else {
                    $array[] = $row;
                }
            }
        } else {
            $array = self::fetch_array($result);
        }

        return $array;
    }

    /**
     * Parses WHERE/ORDER conditions i.e. array('where'=>array('id = ?' =>'4'), 'order'=>'id DESC').
     *
     * @todo known issues, it doesn't work when using
     * LIKE conditions example: array('where'=>array('course_code LIKE "?%"'))
     */
    public static function parse_conditions(array $conditions): string
    {
        if (empty($conditions)) {
            return '';
        }
        $return_value = $where_return = '';
        foreach ($conditions as $type_condition => $condition_data) {
            if (false == $condition_data) {
                continue;
            }
            $type_condition = strtolower($type_condition);
            switch ($type_condition) {
                case 'where':
                    foreach ($condition_data as $condition => $value_array) {
                        if (is_array($value_array)) {
                            $clean_values = [];
                            foreach ($value_array as $item) {
                                $item = self::escape_string($item);
                                $clean_values[] = $item;
                            }
                        } else {
                            // 0 and '0' are values, not an empty one: "session_id = ''" only matches the 0 on MySQL, which turns
                            // the '' into a 0; on Oracle the '' is NULL, and nothing matches.
                            $value_array = ($value_array || 0 === $value_array || '0' === $value_array) ? self::escape_string($value_array) : null;
                            $clean_values = [$value_array];
                        }

                        if (!empty($condition) && '' != $clean_values) {
                            $condition = str_replace('%', "'@percentage@'", $condition); //replace "%"
                            $condition = str_replace("'?'", "%s", $condition);
                            $condition = str_replace("?", "%s", $condition);

                            $condition = str_replace("@%s@", "@-@", $condition);
                            $condition = str_replace("%s", "'%s'", $condition);
                            $condition = str_replace("@-@", "@%s@", $condition);

                            // Treat conditions as string
                            $condition = vsprintf($condition, $clean_values);
                            $condition = str_replace('@percentage@', '%', $condition); //replace "%"
                            $where_return .= $condition;
                        }
                    }

                    if (!empty($where_return)) {
                        $return_value = " WHERE $where_return";
                    }
                    break;
                case 'order':
                    $order_array = $condition_data;

                    if (!empty($order_array)) {
                        // 'order' => 'id desc, name desc'
                        $order_array = self::escape_string($order_array);
                        $new_order_array = explode(',', $order_array);
                        $temp_value = [];

                        foreach ($new_order_array as $element) {
                            $element = explode(' ', $element);
                            $element = array_filter($element);
                            $element = array_values($element);
                            $quotedColumn = self::getConnection()->quoteIdentifier($element[0]);

                            if (!empty($element[1])) {
                                $element[1] = strtolower($element[1]);
                                $order = 'DESC';
                                if (in_array($element[1], ['desc', 'asc'])) {
                                    $order = $element[1];
                                }
                                $temp_value[] = ' '.$quotedColumn.' '.$order.' ';
                            } else {
                                //by default DESC
                                $temp_value[] = ' '.$quotedColumn.' DESC ';
                            }
                        }
                        if (!empty($temp_value)) {
                            $return_value .= ' ORDER BY '.implode(', ', $temp_value);
                        }
                    }
                    break;
                case 'limit':
                    $limit_array = explode(',', $condition_data);
                    if (!empty($limit_array)) {
                        // "offset, count" (or only "count"), written with the limit syntax of the platform.
                        if (count($limit_array) > 1) {
                            $return_value .= self::addLimit('', (int) $limit_array[1], (int) $limit_array[0]);
                        } else {
                            $return_value .= self::addLimit('', (int) $limit_array[0]);
                        }
                    }
                    break;
            }
        }

        return $return_value;
    }

    public static function parse_where_conditions(array $conditions): string
    {
        return self::parse_conditions(['where' => $conditions]);
    }

    /**
     * @throws Exception
     */
    public static function delete(string $tableName, array $where_conditions, bool $show_query = false): int
    {
        $where_return = self::parse_where_conditions($where_conditions);
        $sql = "DELETE FROM $tableName $where_return ";
        if ($show_query) {
            echo $sql;
            echo '<br />';
        }
        $result = self::query($sql);

        return self::affected_rows($result);
    }

    /**
     * Get Doctrine configuration.
     */
    public static function getDoctrineConfig(string $path): Configuration
    {
        $cache = null;
        $path = !empty($path) ? $path : api_get_path(SYMFONY_SYS_PATH);

        $paths = [
            $path.'src/Chamilo/CoreBundle/Entity',
            $path.'src/Chamilo/CourseBundle/Entity',
        ];

        $proxyDir = $path.'var/cache/';

        return ORMSetup::createAttributeMetadataConfiguration(
            $paths,
            true,
            $proxyDir,
            $cache
        );
    }

    /**
     * @throws \Doctrine\DBAL\Exception
     */
    public static function tableExists(string $table): bool
    {
        return self::getManager()->getConnection()->createSchemaManager()->tablesExist($table);
    }

    /**
     * @throws \Doctrine\DBAL\Exception
     */
    public static function listTableColumns(string $table): array
    {
        return self::getManager()->getConnection()->createSchemaManager()->listTableColumns($table);
    }

    public static function escapeField($field): string
    {
        return self::escape_string(preg_replace("/[^a-zA-Z0-9_.]/", '', $field));
    }
}
