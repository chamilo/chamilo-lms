<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Repository;

use Chamilo\CoreBundle\Repository\ResourceLinkRepository;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Repository\CQuizRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * The tool usage report groups the links of a tool by course and session. Its select list holds the course and session
 * titles next to the aggregates, so each of them has to be in the GROUP BY: a database other than MySQL refuses the
 * query otherwise.
 */
class ResourceLinkRepositoryToolUsageTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testToolUsageIsGroupedByEveryColumnOfTheSelectList(): void
    {
        $repo = self::getContainer()->get(ResourceLinkRepository::class);
        $toolIds = array_map('intval', $this->getEntityManager()->getConnection()->fetchFirstColumn('SELECT id FROM tool'));
        self::assertNotEmpty($toolIds, 'The installation has tools.');

        $course = $this->createCourse('tool_usage_report');
        $teacher = $this->createUser('tool_usage_teacher');
        $quiz = (new CQuiz())->setTitle('tool usage exercise')->setParent($course)->setCreator($teacher)->addCourseLink($course);
        self::getContainer()->get(CQuizRepository::class)->create($quiz);

        $rows = $repo->getToolUsageReportByTools($toolIds);

        $mine = array_values(array_filter($rows, static fn (array $row): bool => 'tool_usage_report' === ($row['course_name'] ?? null)));
        self::assertNotEmpty($mine, 'The course that has a resource link is reported.');
        foreach ($mine as $row) {
            self::assertGreaterThanOrEqual(1, (int) $row['resource_count']);
            self::assertSame((int) $course->getId(), (int) $row['course_id']);
        }
    }
}
