<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Migrations;

use Chamilo\CourseBundle\Entity\CAssignment;
use Chamilo\CourseBundle\Entity\CAssignmentComment;
use Chamilo\CourseBundle\Entity\CAssignmentCorrection;
use Chamilo\CourseBundle\Entity\CAssignmentFollow;
use Chamilo\CourseBundle\Entity\CAssignmentRelDocument;
use Chamilo\CourseBundle\Entity\CAssignmentRelUser;
use Chamilo\CourseBundle\Entity\CAssignmentSettings;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * The assignment tables were called c_student_publication* until 3.1.
 *
 * The entities always describe the current names, but an upgrade from an older version runs migrations that load
 * assignments through the ORM long before Version20261222180000 renames the tables.
 */
final class AssignmentTableNames
{
    /**
     * @var array<class-string, string>
     */
    private const array LEGACY_TABLES = [
        CAssignment::class => 'c_student_publication',
        CAssignmentSettings::class => 'c_student_publication_assignment',
        CAssignmentComment::class => 'c_student_publication_comment',
        CAssignmentCorrection::class => 'c_student_publication_correction',
        CAssignmentFollow::class => 'c_student_publication_follow',
        CAssignmentRelDocument::class => 'c_student_publication_rel_document',
        CAssignmentRelUser::class => 'c_student_publication_rel_user',
    ];

    private const array CURRENT_TABLES = [
        CAssignment::class => 'c_assignment',
        CAssignmentSettings::class => 'c_assignment_settings',
        CAssignmentComment::class => 'c_assignment_comment',
        CAssignmentCorrection::class => 'c_assignment_correction',
        CAssignmentFollow::class => 'c_assignment_follow',
        CAssignmentRelDocument::class => 'c_assignment_rel_document',
        CAssignmentRelUser::class => 'c_assignment_rel_user',
    ];

    /**
     * Whether the tables or the stored names of the tool are still those used before 3.1.
     */
    public static function hasLegacyNames(Connection $connection): bool
    {
        $schemaManager = $connection->createSchemaManager();

        return $schemaManager->tablesExist([self::LEGACY_TABLES[CAssignment::class]])
            || ($schemaManager->tablesExist(['tool'])
                && false !== $connection->fetchOne("SELECT id FROM tool WHERE title = 'student_publication'"));
    }

    /**
     * Run a migration step with the entities mapped to the tables that exist at that point of the upgrade.
     *
     * @template T
     *
     * @param callable(): T $step
     *
     * @return T
     */
    public static function runWithExistingTables(EntityManagerInterface $em, callable $step): mixed
    {
        if (!$em->getConnection()->createSchemaManager()->tablesExist([self::LEGACY_TABLES[CAssignment::class]])) {
            return $step();
        }

        // A query parsed with the old names must never reach the persistent cache of the application
        $configuration = $em->getConfiguration();
        $queryCache = $configuration->getQueryCache();
        $configuration->setQueryCache(new ArrayAdapter());
        self::map($em, self::LEGACY_TABLES);

        try {
            return $step();
        } finally {
            self::map($em, self::CURRENT_TABLES);
            if (null !== $queryCache) {
                $configuration->setQueryCache($queryCache);
            }
        }
    }

    /**
     * @param array<class-string, string> $tables
     */
    private static function map(EntityManagerInterface $em, array $tables): void
    {
        foreach ($tables as $class => $table) {
            $em->getClassMetadata($class)->setPrimaryTable(['name' => $table]);
        }
    }
}
