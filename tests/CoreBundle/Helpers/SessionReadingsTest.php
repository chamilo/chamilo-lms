<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Helpers;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionCategory;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\CourseUsersUrlHelper;
use Chamilo\CoreBundle\Helpers\SessionDurationHelper;
use Chamilo\CoreBundle\Helpers\SessionLabelHelper;
use Chamilo\CoreBundle\Repository\SessionCategoryRepository;
use Chamilo\CoreBundle\Repository\SessionRelCourseRelUserRepository;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use DateTime;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class SessionReadingsTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private Course $course;
    private Session $session;
    private User $student;
    private int $urlId;

    protected function setUp(): void
    {
        self::bootKernel();
        Container::setContainer(self::getContainer());
        Database::setManager($this->getEntityManager());
        $request = Request::create('/');
        $request->setSession(new HttpSession(new MockArraySessionStorage()));
        self::getContainer()->get('request_stack')->push($request);

        $this->urlId = (int) self::getContainer()->get(AccessUrlHelper::class)->getCurrentId();
        $this->course = $this->createCourse('Readings');
        $this->student = $this->createUser('readings_student');
        $this->session = $this->createSession('Readings');
        $this->session->addCourse($this->course);
        $this->session->addUserInSession(Session::STUDENT, $this->student);
        $this->session->addUserInCourse(Session::STUDENT, $this->student, $this->course);
        $this->save($this->session);
    }

    public function testTheDatesOfASessionAreInWords(): void
    {
        $this->session
            ->setAccessStartDate(new DateTime('2026-03-01 10:00:00'))
            ->setAccessEndDate(new DateTime('2026-04-02 10:00:00'))
            ->setDisplayStartDate(null)
            ->setDisplayEndDate(new DateTime('2026-04-02 10:00:00'))
            ->setCoachAccessStartDate(null)
            ->setCoachAccessEndDate(null)
        ;

        $dates = self::getContainer()->get(SessionLabelHelper::class)->getDates($this->session);

        self::assertMatchesRegularExpression('/^From .*March.* to .*April/', $dates['access']);
        self::assertStringStartsWith('Until ', $dates['display']);
        self::assertSame('No time limits', $dates['coach']);
    }

    public function testTheDaysLeftCountFromTheFirstAccessOfTheUser(): void
    {
        $helper = self::getContainer()->get(SessionDurationHelper::class);
        $sessionId = (int) $this->session->getId();
        $studentId = (int) $this->student->getId();

        self::assertSame(10, $helper->getDaysLeft($sessionId, 10, $studentId), 'The user has not entered yet.');

        $connection = $this->getEntityManager()->getConnection();
        foreach ([4, 1] as $daysAgo) {
            $connection->insert('track_e_course_access', [
                'c_id' => $this->course->getId(),
                'user_id' => $studentId,
                'session_id' => $sessionId,
                'login_course_date' => gmdate('Y-m-d H:i:s', time() - $daysAgo * 86400),
                'counter' => 1,
                'user_ip' => '',
            ]);
        }
        self::assertSame(6, $helper->getDaysLeft($sessionId, 10, $studentId));
        self::assertSame(-1, $helper->getDaysLeft($sessionId, 3, $studentId));

        $connection->update('session_rel_user', ['duration' => 5], ['user_id' => $studentId]);
        self::assertSame(11, $helper->getDaysLeft($sessionId, 10, $studentId), 'Five days more for this user.');
    }

    public function testTheCategoriesAreOfTheirUrlAndSortedByPage(): void
    {
        $url = self::getContainer()->get(AccessUrlHelper::class)->getCurrent();
        foreach (['Readings B' => 2, 'Readings A' => 0, 'Readings C' => 1] as $title => $sessions) {
            $category = (new SessionCategory())->setTitle($title)->setUrl($url)->setDateStart(new DateTime('2026-01-01'));
            $this->save($category);
            for ($i = 0; $i < $sessions; ++$i) {
                $this->save($this->createSession("$title $i")->setCategory($category));
            }
        }
        $repository = self::getContainer()->get(SessionCategoryRepository::class);

        $page = $repository->getPageByUrl($this->urlId, 'readings', 'nbr_session', true, 2, 0);

        self::assertSame(3, $page['total']);
        self::assertSame(['Readings B' => 2, 'Readings C' => 1], array_column($page['rows'], 'nbr_session', 'title'));
        self::assertSame('2026-01-01', $page['rows'][0]['date_start']);
        self::assertSame(0, $repository->getPageByUrl($this->urlId, 'readings%', 'title', false, 9, 0)['total']);
        self::assertSame([], $repository->getRowsByUrl($this->urlId + 1000));
    }

    public function testTheUsersAndCoursesOfASession(): void
    {
        $sessions = self::getContainer()->get(SessionRepository::class);
        $sessionId = (int) $this->session->getId();
        $courseId = (int) $this->course->getId();

        self::assertTrue($sessions->hasCourse($sessionId, $courseId));
        self::assertFalse($sessions->hasCourse($sessionId, $courseId + 1000));
        self::assertSame([(int) $this->student->getId()], $sessions->getStudentIdsInUrl($sessionId, $this->urlId, true));
        self::assertSame([], $sessions->getStudentIdsInUrl($sessionId, $this->urlId + 1000, true));

        $subscriptions = self::getContainer()->get(SessionRelCourseRelUserRepository::class);
        self::assertSame(1, $subscriptions->countUsersInUrl($sessionId, $courseId, $this->urlId));
        self::assertSame(0, $subscriptions->countUsersInUrl($sessionId, $courseId, $this->urlId + 1000));
    }

    public function testTheAddressOfTheUsersOfACourse(): void
    {
        $courseId = $this->course->getId();
        $nodeId = $this->course->getResourceNode()->getId();

        self::assertStringEndsWith(
            "/resources/course-users/$nodeId/classes?cid=$courseId&sid=7&type=1",
            self::getContainer()->get(CourseUsersUrlHelper::class)->getUrl($this->course, 7, 'classes', ['type' => 1])
        );
    }

    private function save(object $entity): void
    {
        $this->getEntityManager()->persist($entity);
        $this->getEntityManager()->flush();
    }
}
