<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\Enrollment;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionRelCourse;
use Chamilo\CoreBundle\Entity\SessionRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Repository\SessionRelCourseRelUserRepository;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\CoreBundle\Service\Enrollment\SessionSubscriptionWriter;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Mime\Email;

final class SessionSubscriptionWriterTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private SessionSubscriptionWriter $writer;
    private int $sessionId;
    private int $firstCourseId;
    private int $secondCourseId;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $em = $this->getEntityManager();
        Container::setContainer($container);
        Database::setManager($em);
        Database::setConnection($em->getConnection());
        $httpSession = new HttpSession(new MockArraySessionStorage());
        $httpSession->set('_user', ['id' => $this->getUser('admin')->getId()]);
        $httpSession->set('access_url_id', $this->getAccessUrl()->getId());
        $request = Request::create('/');
        $request->setSession($httpSession);
        $container->get('request_stack')->push($request);
        Container::setSession($httpSession);
        Container::$twig = $container->get('twig');
        $container->get(SettingsManager::class)->setUrl($this->getAccessUrl());
        $container->get(SettingsManager::class)->updateSetting('mail.mailer_from_email', 'platform@example.com');
        $_SERVER['REQUEST_URI'] = '/';
        $_SERVER['HTTP_USER_AGENT'] ??= 'test';

        $this->writer = $container->get(SessionSubscriptionWriter::class);
        $session = $this->createSession('Subscription writer');
        $courses = [$this->createCourse('Subscription one'), $this->createCourse('Subscription two')];
        foreach ($courses as $course) {
            $session->addCourse($course);
        }
        $em->flush();
        $this->sessionId = (int) $session->getId();
        [$this->firstCourseId, $this->secondCourseId] = array_map(static fn (Course $course): int => (int) $course->getId(), $courses);
        $em->clear();
    }

    public function testStudentsAreSubscribedToTheSessionAndToItsCourses(): void
    {
        [$first, $second, $third] = $this->createStudents(3);

        self::assertTrue($this->writer->subscribeStudents($this->sessionId, [$first, $second, $second]));
        self::assertTrue($this->writer->subscribeStudents($this->sessionId, [$third], inAllCourses: false));

        self::assertSame([$first, $second, $third], $this->getSessionStudentIds());
        self::assertSame([$first, $second], $this->getCourseUserIds($this->firstCourseId));
        self::assertSame([$first, $second], $this->getCourseUserIds($this->secondCourseId));
        self::assertSame(4, $this->getSessionEntity()->getNbrUsers(), 'With the general tutor.');
        self::assertSame(2, $this->getCourseTotal($this->firstCourseId));

        $this->writer->subscribeStudents($this->sessionId, [$second], replace: true);

        self::assertSame([$second], $this->getSessionStudentIds());
        self::assertSame([$second], $this->getCourseUserIds($this->firstCourseId));
        self::assertSame(2, $this->getSessionEntity()->getNbrUsers());
        self::assertFalse($this->writer->subscribeStudents(999999999, [$second]));
    }

    public function testAStudentOfOneCourseIsAddedToTheSession(): void
    {
        [$first, $second] = $this->createStudents(2);

        self::assertNull($this->writer->subscribeStudentsToCourse([$first], $this->firstCourseId, $this->sessionId));
        self::assertSame([$first], $this->getSessionStudentIds());
        self::assertSame([$first], $this->getCourseUserIds($this->firstCourseId));
        self::assertSame([], $this->getCourseUserIds($this->secondCourseId));

        $this->writer->subscribeStudentsToCourse([$second], $this->firstCourseId, $this->sessionId, replace: true);
        self::assertSame([$second], $this->getCourseUserIds($this->firstCourseId));
        self::assertSame([$first, $second], $this->getSessionStudentIds(), 'Those replaced in the course stay in the session.');
    }

    public function testUnsubscribing(): void
    {
        [$first, $second] = $this->createStudents(2);
        $this->writer->subscribeStudents($this->sessionId, [$first, $second]);

        $this->writer->removeUsersFromCourse([$first], $this->firstCourseId, $this->sessionId, Session::STUDENT);
        self::assertSame([$second], $this->getCourseUserIds($this->firstCourseId));
        self::assertSame(1, $this->getCourseTotal($this->firstCourseId));
        self::assertSame([$first, $second], $this->getSessionStudentIds());

        $this->writer->unsubscribeUser($this->sessionId, $first);
        $this->writer->unsubscribeUser($this->sessionId, $first);
        self::assertSame([$second], $this->getSessionStudentIds());
        self::assertSame([$second], $this->getCourseUserIds($this->secondCourseId));
        self::assertSame(2, $this->getSessionEntity()->getNbrUsers(), 'Counted only once, with the general tutor.');
    }

    public function testCourseCoaches(): void
    {
        $teacher = (int) $this->createUser('subscription_teacher', '', '', 'ROLE_TEACHER')->getId();
        [$student] = $this->createStudents(1);
        $otherCourseId = (int) $this->createCourse('Subscription three')->getId();

        self::assertFalse($this->writer->assignCourseCoach($student, $this->firstCourseId, $this->sessionId));
        self::assertTrue($this->writer->assignCourseCoach($teacher, $this->firstCourseId, $this->sessionId));
        self::assertTrue($this->writer->assignCourseCoach($teacher, $otherCourseId, $this->sessionId));
        self::assertSame([$teacher], $this->getCourseUserIds($otherCourseId, Session::COURSE_COACH), 'The course is added to the session.');

        self::assertTrue($this->writer->removeCourseCoach($teacher, $this->firstCourseId, $this->sessionId));
        self::assertSame(1, $this->countRelations($teacher, Session::COURSE_COACH));
        self::assertTrue($this->writer->removeCourseCoach($teacher, $otherCourseId, $this->sessionId));
        self::assertSame(0, $this->countRelations($teacher, Session::COURSE_COACH), 'It was his last course.');
        self::assertFalse($this->writer->removeCourseCoach($teacher, $otherCourseId, $this->sessionId));
    }

    public function testCoursesAndHumanResourcesManagers(): void
    {
        [$student, $manager] = $this->createStudents(2);
        $this->writer->subscribeStudents($this->sessionId, [$student]);

        self::assertTrue($this->writer->removeCourse($this->sessionId, $this->firstCourseId));
        self::assertFalse($this->writer->removeCourse($this->sessionId, $this->firstCourseId));
        self::assertSame([], $this->getCourseUserIds($this->firstCourseId));
        $this->writer->removeCourses($this->sessionId, [$this->secondCourseId]);
        self::assertSame(0, $this->getSessionEntity()->getCourses()->count());

        $this->writer->assignHrm($manager, [$this->sessionId, $this->sessionId]);
        self::assertSame(1, $this->countRelations($manager, Session::HRM));
        $this->writer->unassignHrm($manager, []);
        self::assertSame(1, $this->countRelations($manager, Session::HRM));
        $this->writer->unassignHrm($manager);
        self::assertSame(0, $this->countRelations($manager, Session::HRM));
    }

    public function testTheConfirmationIsSentOnceAndOnlyWhenTheSessionAsksForIt(): void
    {
        [$first, $second] = $this->createStudents(2);
        $this->writer->subscribeStudents($this->sessionId, [$first]);
        self::assertSame([], $this->getMailRecipients());

        $this->getSessionEntity()->setSendSubscriptionNotification(true);
        $this->getEntityManager()->flush();
        $this->writer->subscribeStudents($this->sessionId, [$second, $second]);

        $student = $this->getEntityManager()->find(User::class, $second);
        self::assertSame([$student?->getEmail()], $this->getMailRecipients());
    }

    /**
     * @return list<int>
     */
    private function createStudents(int $number): array
    {
        $ids = [];
        for ($index = 1; $index <= $number; ++$index) {
            $ids[] = (int) $this->createUser('subscription_student_'.$index)->getId();
        }

        return $ids;
    }

    private function getSessionEntity(): Session
    {
        $this->getEntityManager()->clear();

        return $this->getEntityManager()->find(Session::class, $this->sessionId);
    }

    /**
     * @return list<int>
     */
    private function getSessionStudentIds(): array
    {
        $ids = array_map('intval', self::getContainer()->get(SessionRepository::class)->getStudentIds($this->sessionId));
        sort($ids);

        return $ids;
    }

    /**
     * @return list<int>
     */
    private function getCourseUserIds(int $courseId, int $status = Session::STUDENT): array
    {
        return self::getContainer()->get(SessionRelCourseRelUserRepository::class)->getUserIds($this->sessionId, $courseId, $status);
    }

    private function getCourseTotal(int $courseId): int
    {
        $this->getEntityManager()->clear();

        return (int) $this->getEntityManager()->getRepository(SessionRelCourse::class)
            ->findOneBy(['session' => $this->sessionId, 'course' => $courseId])?->getNbrUsers()
        ;
    }

    private function countRelations(int $userId, int $relationType): int
    {
        return $this->getEntityManager()->getRepository(SessionRelUser::class)
            ->count(['session' => $this->sessionId, 'user' => $userId, 'relationType' => $relationType])
        ;
    }

    /**
     * @return list<string>
     */
    private function getMailRecipients(): array
    {
        $recipients = [];
        foreach (self::getMailerMessages() as $message) {
            if ($message instanceof Email) {
                $recipients[] = $message->getTo()[0]->getAddress();
            }
        }

        return $recipients;
    }
}
