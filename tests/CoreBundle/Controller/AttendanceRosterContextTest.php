<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CourseBundle\Entity\CAttendance;
use Chamilo\CourseBundle\Entity\CAttendanceCalendar;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * The attendance roster endpoints authorize the caller on the attendance but read the learners
 * of the course and session named in the request. A teacher's right on an attendance of their
 * own course must not open the roster (names, e-mails, absences) of any other course.
 */
class AttendanceRosterContextTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testOwnCourseRosterIsListed(): void
    {
        [$client, $teacher, $own, , $attendance, $ownStudent] = $this->setUpCourses();

        $client->loginUser($teacher);
        $client->request('GET', '/attendance/'.$attendance->getIid().'/users/context?courseId='.$own->getId());

        $this->assertResponseIsSuccessful();
        $this->assertSame([$ownStudent->getUsername()], $this->listedUsernames($client));
    }

    public function testRosterOfAnotherCourseIsNotListedThroughOwnAttendance(): void
    {
        [$client, $teacher, , $foreign, $attendance] = $this->setUpCourses();
        $calendar = $this->createCalendar($attendance);
        $id = $attendance->getIid();

        $client->loginUser($teacher);
        foreach ([
            '/attendance/'.$id.'/users/context?courseId='.$foreign->getId(),
            '/attendance/'.$id.'/export/xls?cid='.$foreign->getId(),
            '/attendance/'.$id.'/export/pdf?cid='.$foreign->getId(),
            '/attendance/'.$id.'/date/'.$calendar->getIid().'/sheet?cid='.$foreign->getId(),
        ] as $url) {
            $client->request('GET', $url);
            $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN, $url);
        }
    }

    public function testBaseCourseAttendanceListsTheLearnersOfASessionOfItsCourse(): void
    {
        [$client, $teacher, $own, , $attendance] = $this->setUpCourses();

        $sessionStudent = $this->createUser('roster_session_student');
        $session = $this->createSession('Roster context session');
        $session->addCourse($own);
        $session->addUserInCourse(Session::STUDENT, $sessionStudent, $own);
        $this->getEntityManager()->flush();

        $client->loginUser($teacher);
        $client->request(
            'GET',
            '/attendance/'.$attendance->getIid().'/users/context?courseId='.$own->getId().'&sessionId='.$session->getId()
        );

        $this->assertResponseIsSuccessful();
        $this->assertSame(['roster_session_student'], $this->listedUsernames($client));
    }

    public function testSessionAttendanceDoesNotListAnotherSessionOfTheSameCourse(): void
    {
        [$client, $teacher, $own] = $this->setUpCourses();

        $session = $this->createSession('Roster context own session');
        $otherSession = $this->createSession('Roster context other session');
        $otherStudent = $this->createUser('roster_other_session_student');
        $session->addCourse($own);
        $otherSession->addCourse($own);
        $otherSession->addUserInCourse(Session::STUDENT, $otherStudent, $own);
        $this->getEntityManager()->flush();

        $attendance = $this->createAttendance($own, $teacher, $session);

        $client->loginUser($teacher);
        $client->request(
            'GET',
            '/attendance/'.$attendance->getIid().'/users/context?courseId='.$own->getId().'&sessionId='.$otherSession->getId()
        );

        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    /**
     * @return array{0: KernelBrowser, 1: User, 2: Course, 3: Course, 4: CAttendance, 5: User}
     */
    private function setUpCourses(): array
    {
        $client = static::createClient();

        /** @var CourseRepository $courseRepo */
        $courseRepo = self::getContainer()->get(CourseRepository::class);

        $teacher = $this->createUser('roster_teacher');
        $ownStudent = $this->createUser('roster_own_student');
        $foreignStudent = $this->createUser('roster_foreign_student');

        $own = $this->createCourse('Roster context course A');
        $own->setVisibility(Course::REGISTERED);
        $own->addUserAsTeacher($teacher);
        $own->addUserAsStudent($ownStudent);
        $courseRepo->update($own);

        // Open to every registered user, so that only the attendance check can stop the request.
        $foreign = $this->createCourse('Roster context course B');
        $foreign->setVisibility(Course::OPEN_PLATFORM);
        $foreign->addUserAsStudent($foreignStudent);
        $courseRepo->update($foreign);

        $attendance = $this->createAttendance($own, $teacher);

        return [$client, $teacher, $own, $foreign, $attendance, $ownStudent];
    }

    private function createAttendance(Course $course, User $teacher, ?Session $session = null): CAttendance
    {
        $em = $this->getEntityManager();

        $attendance = (new CAttendance())
            ->setTitle('Roster context attendance')
            ->setLocked(0)
            ->setParent($course)
            ->setCreator($teacher)
            ->addCourseLink($course, $session)
        ;
        $em->persist($attendance);
        $em->flush();

        return $attendance;
    }

    private function createCalendar(CAttendance $attendance): CAttendanceCalendar
    {
        $em = $this->getEntityManager();

        $calendar = (new CAttendanceCalendar())
            ->setAttendance($attendance)
            ->setDateTime(new DateTime())
            ->setDoneAttendance(false)
            ->setBlocked(false)
        ;
        $em->persist($calendar);
        $em->flush();

        return $calendar;
    }

    /**
     * @return string[]
     */
    private function listedUsernames(KernelBrowser $client): array
    {
        $rows = json_decode((string) $client->getResponse()->getContent(), true);

        return array_column($rows, 'username');
    }
}
