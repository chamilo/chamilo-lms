<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Migrations\Schema\V310;

use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Migrations\AbstractMigrationChamilo;
use Chamilo\CoreBundle\Security\Authorization\Voter\ResourceNodeVoter;
use Chamilo\CoreBundle\Tool\ToolChain;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Schema\Schema;
use Symfony\Component\Uid\Uuid;

final class Version20261007130000 extends AbstractMigrationChamilo
{
    private const string TOOL_TITLE = 'teams';

    /**
     * Resource type and format that ResourceListener gives to every CTool resource node
     * (CourseTool::getResourceTypes() maps CTool to "links", and "links" is stored as "txt").
     */
    private const string RESOURCE_TYPE_TITLE = 'links';
    private const string RESOURCE_FORMAT_TITLE = 'txt';
    private const int SEED_BATCH_SIZE = 500;

    public function getDescription(): string
    {
        return 'Register the Microsoft Teams course tool and seed it in existing courses.';
    }

    /**
     * The course tools are inserted with plain SQL, in batches, instead of through the ORM.
     *
     * Persisting one CTool per course through the ORM made this migration unusably slow on a portal with
     * thousands of courses: every new ResourceNode titled "teams" makes Gedmo's slug listener load all the
     * existing slugs that start with "teams" (to find the next free suffix), so the work grows with the square
     * of the number of courses. Here the slug is set directly ("teams-<course id>"), and the rows written are
     * those the ORM wrote for a draft course tool: the resource node, the CTool, the course link and the
     * teacher editor right.
     */
    public function up(Schema $schema): void
    {
        /** @var ToolChain $toolChain */
        $toolChain = $this->container->get(ToolChain::class);
        $toolChain->createTools();

        $toolId = $this->connection->fetchOne('SELECT id FROM tool WHERE title = ?', [self::TOOL_TITLE]);

        if (false === $toolId) {
            $this->write('Microsoft Teams tool definition was not created; course-tool seeding skipped.');

            return;
        }

        $resourceTypeId = $this->connection->fetchOne(
            'SELECT id FROM resource_type WHERE title = ? ORDER BY id LIMIT 1',
            [self::RESOURCE_TYPE_TITLE]
        );

        if (false === $resourceTypeId) {
            $this->write(\sprintf('Resource type "%s" not found; course-tool seeding skipped.', self::RESOURCE_TYPE_TITLE));

            return;
        }

        $resourceFormatId = $this->connection->fetchOne(
            'SELECT id FROM resource_format WHERE title = ? ORDER BY id LIMIT 1',
            [self::RESOURCE_FORMAT_TITLE]
        );

        $toolId = (int) $toolId;
        $resourceTypeId = (int) $resourceTypeId;
        $resourceFormatId = false === $resourceFormatId ? null : (int) $resourceFormatId;

        $created = 0;
        $skipped = 0;
        $lastCourseId = 0;

        do {
            // Courses that already have the tool are left alone, which also makes a rerun safe.
            $courses = $this->connection->fetchAllAssociative(
                'SELECT c.id, cn.id AS node_id, cn.level AS node_level, cn.creator_id
                   FROM course c
                   LEFT JOIN resource_node cn ON cn.id = c.resource_node_id
                  WHERE c.id > ?
                    AND NOT EXISTS (SELECT 1 FROM c_tool ct WHERE ct.c_id = c.id AND ct.title = ?)
                  ORDER BY c.id
                  LIMIT '.self::SEED_BATCH_SIZE,
                [$lastCourseId, self::TOOL_TITLE]
            );

            if ([] === $courses) {
                break;
            }

            $lastCourseId = (int) $courses[\count($courses) - 1]['id'];

            // A course without a resource node or a creator cannot hold a resource: the ORM refused it too.
            $seedable = [];
            foreach ($courses as $course) {
                if (null === $course['node_id'] || null === $course['creator_id']) {
                    ++$skipped;

                    continue;
                }
                $seedable[] = $course;
            }

            if ([] !== $seedable) {
                $this->seedBatch($seedable, $toolId, $resourceTypeId, $resourceFormatId);
                $created += \count($seedable);
            }
        } while (self::SEED_BATCH_SIZE === \count($courses));

        if ($skipped > 0) {
            $this->write(\sprintf('%d course(s) without a resource node or creator were skipped.', $skipped));
        }

        $this->write(\sprintf('Seeded Microsoft Teams in %d existing course(s) as a draft tool.', $created));
    }

    public function down(Schema $schema): void
    {
        // CTool is an AbstractResource with ResourceNode/ResourceLink lifecycle.
        // Automated rollback would risk orphaning or deleting shared resource metadata,
        // so course-tool cleanup is intentionally not performed here.
        $this->write('Microsoft Teams course-tool/resource-node cleanup is intentionally not automated in down().');
    }

    /**
     * @param list<array{id: int|string, node_id: int|string, node_level: int|string|null, creator_id: int|string}> $courses
     */
    private function seedBatch(array $courses, int $toolId, int $resourceTypeId, ?int $resourceFormatId): void
    {
        $now = date('Y-m-d H:i:s');

        // 1. Resource nodes. The path needs the node id, so it is filled in once the rows exist.
        $placeholders = [];
        $params = [];
        $courseIdByUuid = [];
        foreach ($courses as $course) {
            $uuid = str_replace('-', '', Uuid::v4()->toRfc4122());
            $courseIdByUuid[$uuid] = (int) $course['id'];

            $placeholders[] = '(?, ?, NULL, ?, ?, ?, ?, ?, ?, ?, ?, 0, UNHEX(?))';
            array_push(
                $params,
                $resourceTypeId,
                $resourceFormatId,
                (int) $course['creator_id'],
                (int) $course['node_id'],
                self::TOOL_TITLE,
                self::TOOL_TITLE.'-'.$course['id'],
                (int) $course['node_level'] + 1,
                null,
                $now,
                $now,
                $uuid
            );
        }

        $this->connection->executeStatement(
            'INSERT INTO resource_node
                (resource_type_id, resource_format_id, language_id, creator_id, parent_id, title, slug, level, path, created_at, updated_at, public, uuid)
             VALUES '.implode(', ', $placeholders),
            $params
        );

        $nodeIdByCourseId = [];
        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, LOWER(HEX(uuid)) AS uuid FROM resource_node WHERE uuid IN (UNHEX(?'.str_repeat('), UNHEX(?', \count($courseIdByUuid) - 1).'))',
            array_keys($courseIdByUuid)
        );
        foreach ($rows as $row) {
            $nodeIdByCourseId[$courseIdByUuid[$row['uuid']]] = (int) $row['id'];
        }
        $nodeIds = array_values($nodeIdByCourseId);

        $this->connection->executeStatement(
            "UPDATE resource_node rn
               INNER JOIN resource_node parent ON parent.id = rn.parent_id
                SET rn.path = CONCAT(parent.path, rn.title, '-', rn.id, '/')
              WHERE rn.id IN (?)",
            [$nodeIds],
            [ArrayParameterType::INTEGER]
        );

        // 2. Course tools and their link to the course, as a draft. The ORM (Gedmo Sortable) puts a new row after
        // the last one of its group: the tools of the course, and the links of this resource type in the course.
        $courseIds = array_keys($nodeIdByCourseId);
        $nextToolPosition = $this->connection->fetchAllKeyValue(
            'SELECT c_id, MAX(position) + 1 FROM c_tool WHERE session_id IS NULL AND c_id IN (?) GROUP BY c_id',
            [$courseIds],
            [ArrayParameterType::INTEGER]
        );
        $nextLinkOrder = $this->connection->fetchAllKeyValue(
            'SELECT c_id, MAX(display_order) + 1
               FROM resource_link
              WHERE c_id IN (?)
                AND session_id IS NULL AND usergroup_id IS NULL AND group_id IS NULL AND user_id IS NULL
                AND resource_type_group = ?
              GROUP BY c_id',
            [$courseIds, $resourceTypeId],
            [ArrayParameterType::INTEGER, ParameterType::INTEGER]
        );

        $toolPlaceholders = [];
        $toolParams = [];
        $linkPlaceholders = [];
        $linkParams = [];
        foreach ($nodeIdByCourseId as $courseId => $nodeId) {
            $toolPlaceholders[] = '(?, ?, NULL, ?, ?, ?)';
            array_push($toolParams, $nodeId, $courseId, $toolId, self::TOOL_TITLE, (int) ($nextToolPosition[$courseId] ?? 0));

            $linkPlaceholders[] = '(?, ?, ?, ?, ?, ?, ?)';
            array_push(
                $linkParams,
                $nodeId,
                $courseId,
                ResourceLink::VISIBILITY_DRAFT,
                (int) ($nextLinkOrder[$courseId] ?? 0),
                $resourceTypeId,
                $now,
                $now
            );
        }

        $this->connection->executeStatement(
            'INSERT INTO c_tool (resource_node_id, c_id, session_id, tool_id, title, position)
             VALUES '.implode(', ', $toolPlaceholders),
            $toolParams
        );
        $this->connection->executeStatement(
            'INSERT INTO resource_link (resource_node_id, c_id, visibility, display_order, resource_type_group, created_at, updated_at)
             VALUES '.implode(', ', $linkPlaceholders),
            $linkParams
        );

        // 3. Only teachers can see a draft.
        $this->connection->executeStatement(
            'INSERT INTO resource_right (resource_link_id, role, mask)
             SELECT id, ?, ? FROM resource_link WHERE resource_node_id IN (?)',
            [ResourceNodeVoter::ROLE_CURRENT_COURSE_TEACHER, ResourceNodeVoter::getEditorMask(), $nodeIds],
            [ParameterType::STRING, ParameterType::INTEGER, ArrayParameterType::INTEGER]
        );
    }
}
