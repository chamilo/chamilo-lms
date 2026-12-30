<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Plugin;

use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Repository\CQuizRepository;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The Dashboard plugin page is open to session admins and to the admins of one access URL: on a multi-URL platform
 * it must not count or list what belongs to another access URL.
 */
final class DashboardAccessUrlScopeTest extends KernelTestCase
{
    use ChamiloTestTrait;

    public function testCountsAndListsStayInsideTheAccessUrl(): void
    {
        self::bootKernel();

        require_once __DIR__.'/../../../public/plugin/Dashboard/dashboard_queries.php';

        $course = $this->createCourse('Dashboard scope');
        $quiz = (new CQuiz())
            ->setTitle('Dashboard quiz')
            ->setCreator($this->getAdmin())
            ->setParent($course)
            ->addCourseLink($course)
        ;
        self::getContainer()->get(CQuizRepository::class)->create($quiz);

        $here = $this->createUser('dashboard_here')->getId();
        $elsewhere = $this->createUser('dashboard_elsewhere')->getId();
        $conn = $this->getEntityManager()->getConnection();
        $urlId = (int) $this->getAccessUrl()->getId();
        $otherUrlId = $urlId + 100000;
        $conn->executeStatement('DELETE FROM access_url_rel_user WHERE user_id = ?', [$elsewhere]);

        $ids = static fn (array $rows): array => array_map('intval', array_column($rows, 'id'));
        $listed = $ids(dashboard_fetch_rows($conn, 'user', ['id'], 'id', 5, $urlId));
        $this->assertContains($here, $listed);
        $this->assertNotContains($elsewhere, $listed);
        $this->assertContains((int) $course->getId(), $ids(dashboard_fetch_rows($conn, 'course', ['id'], 'id', 5, $urlId)));

        foreach (['user', 'course', 'c_quiz'] as $table) {
            $this->assertGreaterThan(0, dashboard_count_table($conn, $table, '', $urlId), $table);
            $this->assertSame(0, dashboard_count_table($conn, $table, '', $otherUrlId), $table);
        }
        $this->assertSame([], dashboard_fetch_rows($conn, 'course', ['id'], 'id', 5, $otherUrlId));

        // A table that belongs to no access URL gives nothing when the page is limited to one.
        $this->assertSame(0, dashboard_count_table($conn, 'asset', '', $urlId));
        $this->assertNull(dashboard_access_url_condition('asset', $urlId));

        // Every other condition must be valid SQL.
        foreach (['user', 'course', 'session', 'c_lp', 'c_quiz', 'resource_file'] as $table) {
            $conn->fetchOne('SELECT COUNT(*) FROM '.$conn->quoteIdentifier($table).' WHERE '.dashboard_access_url_condition($table, $urlId));
        }
    }
}
