<?php

declare(strict_types=1);

use Chamilo\CoreBundle\Entity\Language;
use Chamilo\CoreBundle\Framework\Container;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\DBAL\ParameterType;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * chamidoc plugin\CStudio\0_dal\dal.vdatabase.php
 * Virtual class for Software.
 *
 * @author Damien Renou <rxxxx.dxxxxx@gmail.com>
 *
 * @version 09/04/2026
 */
class VirtualDatabase
{
    // chamil = 1.11.x
    // chami2 = 2.0.x
    public string $engine = 'chamil';
    public ?int $lastidinsert = 0;

    public function __construct()
    {
        $this->detect_engine();
    }

    /**
     * Rows of a SELECT, as associative arrays. The values go in $params (named placeholders, ":id"): never build the
     * SQL by concatenating a request value.
     *
     * @param array<string, mixed> $params
     *
     * @return array<int, array<string, mixed>>
     */
    public function fetchAll(string $sql, array $params = []): array
    {
        [$params, $types] = $this->bindings($params);

        try {
            return Database::getConnection()->fetchAllAssociative($sql, $params, $types);
        } catch (DbalException $e) {
            Database::handleError($e);

            return [];
        }
    }

    /**
     * Value of $field in the LAST row of a SELECT, '' when there is no row (what the plugin always expected).
     *
     * @param array<string, mixed> $params
     */
    public function fetchValue(string $sql, string $field, array $params = []): mixed
    {
        $val = '';
        foreach ($this->fetchAll($sql, $params) as $row) {
            $val = $row[$field];
        }

        return $val;
    }

    /**
     * Runs an INSERT/UPDATE/DELETE with bound parameters and returns the number of rows affected (false on error).
     *
     * @param array<string, mixed> $params
     */
    public function execute(string $sql, array $params = []): int|false
    {
        [$params, $types] = $this->bindings($params);

        try {
            return (int) Database::getConnection()->executeStatement($sql, $params, $types);
        } catch (DbalException $e) {
            Database::handleError($e);

            return false;
        }
    }

    /**
     * Inserts one row and returns its auto-increment id (false on error).
     *
     * @param array<string, mixed> $values column => value
     */
    public function insertRow(string $table, array $values): int|false
    {
        if ([] === $values) {
            return false;
        }
        $this->assertIdentifier($table);
        $columns = [];
        $holders = [];
        $params = [];
        $i = 0;
        foreach ($values as $column => $value) {
            $this->assertIdentifier((string) $column);
            $columns[] = $column;
            $holders[] = ':v'.$i;
            $params['v'.$i] = $value;
            ++$i;
        }

        $result = $this->execute(
            'INSERT INTO '.$table.' ('.implode(', ', $columns).') VALUES ('.implode(', ', $holders).')',
            $params
        );

        return false === $result ? false : (int) Database::getConnection()->lastInsertId();
    }

    /**
     * UPDATE $table SET <values> WHERE every <criteria> column equals its value. Returns the rows affected.
     *
     * @param array<string, mixed> $values   column => new value
     * @param array<string, mixed> $criteria column => value (ANDed, never empty: no update without a condition)
     */
    public function updateRows(string $table, array $values, array $criteria): int|false
    {
        if ([] === $values || [] === $criteria) {
            return false;
        }
        $this->assertIdentifier($table);
        $sets = [];
        $wheres = [];
        $params = [];
        $i = 0;
        foreach ($values as $column => $value) {
            $this->assertIdentifier((string) $column);
            $sets[] = $column.' = :s'.$i;
            $params['s'.$i] = $value;
            ++$i;
        }
        foreach ($criteria as $column => $value) {
            $this->assertIdentifier((string) $column);
            $wheres[] = $column.' = :w'.$i;
            $params['w'.$i] = $value;
            ++$i;
        }

        return $this->execute('UPDATE '.$table.' SET '.implode(', ', $sets).' WHERE '.implode(' AND ', $wheres), $params);
    }

    /**
     * DELETE FROM $table WHERE every <criteria> column equals its value.
     *
     * @param array<string, mixed> $criteria column => value (never empty)
     */
    public function deleteRows(string $table, array $criteria): int|false
    {
        if ([] === $criteria) {
            return false;
        }
        $this->assertIdentifier($table);
        $wheres = [];
        $params = [];
        $i = 0;
        foreach ($criteria as $column => $value) {
            $this->assertIdentifier((string) $column);
            $wheres[] = $column.' = :w'.$i;
            $params['w'.$i] = $value;
            ++$i;
        }

        return $this->execute('DELETE FROM '.$table.' WHERE '.implode(' AND ', $wheres), $params);
    }

    /**
     * Binding types of the parameters: an integer is bound as an integer, so that a comparison with a text column stays
     * numeric (lesson_location < :loc), everything else as a string.
     *
     * @param array<string, mixed> $params
     *
     * @return array{0: array<string, mixed>, 1: array<string, int>}
     */
    private function bindings(array $params): array
    {
        $types = [];
        foreach ($params as $name => $value) {
            $types[$name] = match (true) {
                \is_int($value) => ParameterType::INTEGER,
                null === $value => ParameterType::NULL,
                \is_bool($value) => ParameterType::BOOLEAN,
                default => ParameterType::STRING,
            };
        }

        return [$params, $types];
    }

    private function assertIdentifier(string $identifier): void
    {
        if (1 !== preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $identifier)) {
            throw new InvalidArgumentException('Invalid SQL identifier: '.$identifier);
        }
    }

    /** @deprecated raw SQL: use fetchAll()/execute() with bound parameters (removed once the call sites moved). */
    public function query($sql)
    {
        $this->detect_engine();

        if ('chamil' == $this->engine) {
            return Database::query($sql);
        }
    }

    public function update($table, $params, $where): void
    {
        $this->detect_engine();

        if ('chamil' == $this->engine) {
            Database::update($table, $params, $where);
        }
    }

    public function insert($table, $params)
    {
        $this->detect_engine();

        if ('chamil' == $this->engine) {
            return Database::insert($table, $params);
        }
    }

    public function insert_id()
    {
        $this->detect_engine();

        if ('chamil' == $this->engine) {
            return Database::insert_id();
        }
    }

    public function query_to_array($sql): array
    {
        $this->detect_engine();
        $result = [];

        if ('chamil' == $this->engine) {
            $resultDB = Database::query($sql);
            while ($PartLudi = Database::fetch_array($resultDB)) {
                $result[] = $PartLudi;
            }
        }

        return $result;
    }

    public function get_value_by_query($sql, $field)
    {
        $val = '';
        $this->detect_engine();

        if ('chamil' == $this->engine) {
            $result = Database::query($sql);
            while ($PartLudi = Database::fetch_array($result)) {
                $val = $PartLudi[$field];
            }
        }

        return $val;
    }

    public function get_course_table($term)
    {
        if ('chamil' == $this->engine) {
            return Database::get_course_table($term);
        }
    }

    public function get_main_table($term)
    {
        if ('chamil' == $this->engine) {
            return Database::get_main_table($term);
        }
    }

    // Detect data engine
    public function detect_engine(): void
    {
        $this->engine = 'chamil';
    }

    public function remove_XSS($term)
    {
        $this->detect_engine();

        $term = str_replace(['<', '>', "'", '"', ')', '('], ['&lt;', '&gt;', '&apos;', '&#x22;', '&#x29;', '&#x28;'], $term);
        $term = str_replace(['?', '%', '!'], ['', '', ''], $term);

        return str_ireplace('%3Cscript', '', $term);
    }

    public function w_api_is_anonymous()
    {
        $this->detect_engine();

        if ('chamil' == $this->engine) {
            return api_is_anonymous();
        }
    }

    public function w_api_get_user_info()
    {
        $this->detect_engine();

        if ('chamil' == $this->engine) {
            return api_get_user_info();
        }
    }

    public function w_api_get_user_id()
    {
        $this->detect_engine();

        if ('chamil' == $this->engine) {
            return api_get_user_id();
        }
    }

    public function w_get_path($term)
    {
        $this->detect_engine();

        if ('chamil' == $this->engine) {
            if (WEB_PATH === $term) {
                return Container::getRouter()->generate('index', [], UrlGeneratorInterface::ABSOLUTE_URL);
            }
            return api_get_path($term);
        }
    }

    public function w_course_path($cid)
    {
        $this->detect_engine();

        if ('chamil' == $this->engine) {
            return sprintf(
                '/course/%s/home?sid=0',
                (int) $cid
            );
        }
    }

    public function w_is_platform_admin()
    {
        $this->detect_engine();

        if ('chamil' == $this->engine) {
            return api_is_platform_admin();
        }
    }

    public function w_is_session_admin()
    {
        $this->detect_engine();

        if ('chamil' == $this->engine) {
            return api_is_session_admin();
        }
    }

    public function w_get_multiple_access_url()
    {
        $this->detect_engine();

        if ('chamil' == $this->engine) {
            return api_get_multiple_access_url();
        }
    }

    public function w_get_current_access_url_id()
    {
        $this->detect_engine();

        if ('chamil' == $this->engine) {
            return api_get_current_access_url_id();
        }
    }

    public function w_api_get_course_path()
    {
        $this->detect_engine();

        if ('chamil' == $this->engine) {
            $course = api_get_course_entity();

            return $course?->getDirectory() ?: '';
        }
    }

    public function w_api_get_language_isocode($language = null)
    {
        if ('en' == $language) {
            return 'en';
        }
        if ('FR-fr' == $language) {
            return 'fr';
        }
        if ('es' == $language) {
            return 'es';
        }

        return 'en';
    }

    /**
     * Returns the isocode for the current course's language (e.g. 'fr_FR', 'en_US').
     * Falls back to the platform default language, then 'en_US'.
     */
    public function w_api_get_course_locale(): string
    {
        $this->detect_engine();

        if ('chamil' === $this->engine) {
            $course = api_get_course_entity();
            if ($course) {
                $courseLang = trim((string) $course->getCourseLanguage());
                if ('' !== $courseLang) {
                    $safeLower = strtolower(str_replace('-', '_', $courseLang));

                    // english_name lookup (e.g. 'french' → 'fr_FR') or already stored isocode. The comparisons are
                    // case-insensitive, like the database collation; the first language row wins.
                    $languages = Container::getEntityManager()->createQueryBuilder()
                        ->select('l.isocode AS isocode', 'l.englishName AS english_name')
                        ->from(Language::class, 'l')
                        ->orderBy('l.id', 'ASC')
                        ->getQuery()
                        ->getArrayResult();
                    foreach ($languages as $language) {
                        $englishName = (string) $language['english_name'];
                        $isocode = (string) $language['isocode'];
                        if (0 === strcasecmp($englishName, $courseLang)
                            || strtolower($englishName) === $safeLower
                            || 0 === strcasecmp($isocode, $courseLang)
                            // REPLACE() is not a DQL function: the hyphen is turned into an underscore here
                            || strtolower(str_replace('-', '_', $isocode)) === $safeLower
                        ) {
                            return $isocode;
                        }
                    }

                    $languageAliases = [
                        'english' => 'en_US',
                        'en' => 'en_US',
                        'en_us' => 'en_US',
                        'french' => 'fr_FR',
                        'fr' => 'fr_FR',
                        'fr_fr' => 'fr_FR',
                        'spanish' => 'es',
                        'es' => 'es',
                        'es_es' => 'es',
                    ];
                    if (isset($languageAliases[$safeLower])) {
                        return $languageAliases[$safeLower];
                    }
                }
            }
            // Fall back to platform language
            $platformIso = api_get_platform_default_isocode();
            if (null !== $platformIso && '' !== $platformIso) {
                return $platformIso;
            }
        }

        return 'en_US';
    }
    public function w_api_is_allowed_to_edit() {
        $this->detect_engine();

        if ('chamil' == $this->engine) {
            return api_is_allowed_to_edit();
        }
    }

}
