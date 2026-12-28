<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Helpers;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\TrackingStatsHelper;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Repository\CLpRepository;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use DateTime;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Tracking;

final class TrackingStatsHelperTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private Connection $connection;
    private TrackingStatsHelper $helper;
    private Course $course;
    private int $userId;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $session = new HttpSession(new MockArraySessionStorage());
        $request = Request::create('/');
        $request->setSession($session);
        $container->get('request_stack')->push($request);
        Container::setRequest($request);
        Container::setSession($session);
        $this->connection = $this->getEntityManager()->getConnection();
        Database::setManager($this->getEntityManager());
        Database::setConnection($this->connection);

        $this->helper = $container->get(TrackingStatsHelper::class);
        $this->course = $this->createCourse('Tracking stats');
        $this->userId = (int) $this->createUser('tracking_stats')->getId();
    }

    public function testTheProgressCountsTheLearningPathsThatTheLearnerCanSee(): void
    {
        self::assertNull($this->helper->getUserVisibleLpProgress($this->userId, $this->course, null));

        $first = $this->createLp('First');
        $this->createLp('Second');
        $expired = $this->createLp('Expired', new DateTime('-2 days'));
        self::assertSame(0.0, $this->helper->getUserVisibleLpProgress($this->userId, $this->course, null));

        $this->createView($first, 20);
        $this->createView($first, 50, 2);
        $this->createView($expired, 100);

        self::assertSame(25.0, $this->helper->getUserVisibleLpProgress($this->userId, $this->course, null));
        self::assertSame(100.0, $this->helper->getUserVisibleLpProgress($this->userId, $this->course, null, [$expired]));
        self::assertSame(25.0, Tracking::get_avg_student_progress($this->userId, $this->course));
        self::assertSame([50, 2], Tracking::get_avg_student_progress($this->userId, $this->course, [], null, true));
    }

    public function testTheScoreIsTheOneOfTheBestOrTheLatestAttempts(): void
    {
        self::assertNull($this->helper->getUserLpScore($this->userId, $this->course, null));

        $lp = $this->createLp('Scores');
        self::assertNull($this->helper->getUserLpScore($this->userId, $this->course, null));
        self::assertSame('-', Tracking::get_avg_student_score($this->userId, $this->course));

        $itemId = $this->createSco($lp);
        $viewId = $this->createView($lp, 100);
        foreach ([8, 5] as $attempt => $score) {
            $this->connection->insert('c_lp_item_view', [
                'lp_item_id' => $itemId,
                'lp_view_id' => $viewId,
                'view_count' => $attempt + 1,
                'start_time' => 0,
                'total_time' => 0,
                'score' => $score,
                'status' => 'completed',
                'core_exit' => '',
            ]);
        }

        self::assertSame(80.0, $this->helper->getUserLpScore($this->userId, $this->course, null));
        self::assertSame(50.0, $this->helper->getUserLpScore($this->userId, $this->course, null, [], true));
        self::assertSame(80.0, Tracking::get_avg_student_score($this->userId, $this->course));
    }

    private function createLp(string $title, ?DateTime $expiredOn = null): int
    {
        $lp = (new CLp())
            ->setTitle($title)
            ->setParent($this->course)
            ->setCreator($this->getUser('admin'))
            ->setLpType(CLp::LP_TYPE)
            ->setExpiredOn($expiredOn)
            ->addCourseLink($this->course)
        ;
        self::getContainer()->get(CLpRepository::class)->createLp($lp);

        return (int) $lp->getIid();
    }

    private function createSco(int $lpId): int
    {
        $this->connection->insert('c_lp_item', [
            'lp_id' => $lpId,
            'title' => 'SCO',
            'item_type' => 'sco',
            'ref' => '',
            'path' => '',
            'min_score' => 0,
            'max_score' => 10,
            'display_order' => 1,
            'launch_data' => '',
            'lvl' => 0,
            'export_allowed' => 0,
        ]);

        return (int) $this->connection->lastInsertId();
    }

    private function createView(int $lpId, int $progress, int $attempt = 1): int
    {
        $this->connection->insert('c_lp_view', [
            'lp_id' => $lpId,
            'user_id' => $this->userId,
            'c_id' => $this->course->getId(),
            'view_count' => $attempt,
            'last_item' => 0,
            'progress' => $progress,
        ]);

        return (int) $this->connection->lastInsertId();
    }
}
