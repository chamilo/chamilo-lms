<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\SkillRelUser;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\ChamiloTestTrait;
use Doctrine\DBAL\Connection;
use SkillModel;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * SkillModel::listAcquiredByUser, the query of the student boss report of social/my_skills_report.php.
 */
final class W4cSkillsReportTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private Connection $conn;
    private int $seq = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $this->conn = $container->get('doctrine')->getConnection();
        Container::getEntityManager()->clear();
    }

    private function skill(string $title): int
    {
        $this->conn->insert('skill', [
            'title' => $title,
            'short_code' => 'w4c',
            'description' => '',
            'access_url_id' => 1,
            'icon' => '',
            'status' => 1,
            'acquirable' => 1,
            'updated_at' => '2020-01-01 00:00:00',
        ]);

        return (int) $this->conn->lastInsertId();
    }

    private function acquired(int $userId, int $skillId, int $status, ?int $courseId, string $at): void
    {
        $this->conn->insert('skill_rel_user', [
            'user_id' => $userId,
            'skill_id' => $skillId,
            'course_id' => $courseId,
            'session_id' => null,
            'status' => $status,
            'acquired_skill_at' => $at,
            'validation_status' => 0,
            'argumentation' => '',
            'argumentation_author_id' => 0,
        ]);
    }

    public function testListsTheAcquiredSkillsOfThatUserOnlyWithTheirCourseWhenThereIsOne(): void
    {
        $u = (int) $this->createUser('w4c-sk-u-'.uniqid())->getId();
        $v = (int) $this->createUser('w4c-sk-v-'.uniqid())->getId();
        $course = $this->createCourse('w4c-sk-course');
        $courseId = (int) $course->getId();
        $first = $this->skill('w4c skill one');
        $second = $this->skill('w4c skill two');
        $third = $this->skill('w4c skill three');

        $this->acquired($u, $first, SkillRelUser::STATUS_ACQUIRED, $courseId, '2020-03-04 05:06:07');
        // Acquired outside any course: the course is optional.
        $this->acquired($u, $second, SkillRelUser::STATUS_ACQUIRED, null, '2021-01-02 03:04:05');
        // Not acquired yet (status 0), and acquired by somebody else: both left out.
        $this->acquired($u, $third, 0, $courseId, '2020-01-01 00:00:00');
        $this->acquired($v, $third, SkillRelUser::STATUS_ACQUIRED, $courseId, '2020-01-01 00:00:00');

        $rows = (new SkillModel())->listAcquiredByUser($u);

        self::assertSame(
            [
                [
                    'skill_id' => $first,
                    'skill_title' => 'w4c skill one',
                    'acquired_skill_at' => '2020-03-04 05:06:07',
                    'title' => 'w4c-sk-course',
                    'course_id' => $courseId,
                ],
                [
                    'skill_id' => $second,
                    'skill_title' => 'w4c skill two',
                    'acquired_skill_at' => '2021-01-02 03:04:05',
                    // No course: NULL on every database, as Course::title is read by a Gedmo slug and keeps the plain
                    // string type on Oracle too.
                    'title' => null,
                    'course_id' => null,
                ],
            ],
            $rows
        );
        self::assertSame([], (new SkillModel())->listAcquiredByUser($u + 1000000));
    }

    public function testTheStudentBossReportOnlyReadsTheSkillsOfAFollowedLearner(): void
    {
        $source = (string) file_get_contents(__DIR__.'/../../../public/main/social/my_skills_report.php');

        // The selected learner comes from the query string: a boss must not read the skills of anybody else.
        $guard = strpos($source, 'isset($followedStudents[$selectedStudent])');
        $read = strpos($source, 'listAcquiredByUser($selectedStudent)');
        self::assertNotFalse($guard);
        self::assertNotFalse($read);
        self::assertLessThan($read, $guard);
        self::assertStringNotContainsString('Database::query', $source);
    }
}
