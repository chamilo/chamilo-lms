<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\Enrollment;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Service\Enrollment\CourseSubscriptionWriter;
use Chamilo\CoreBundle\Service\Enrollment\SessionSubscriptionWriter;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CCourseSetting;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Mime\Email;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

final class CourseSubscriptionWriterTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private CourseSubscriptionWriter $writer;
    private HttpSession $httpSession;
    private int $courseId;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $em = $this->getEntityManager();
        Container::setContainer($container);
        Database::setManager($em);
        Database::setConnection($em->getConnection());
        $this->httpSession = new HttpSession(new MockArraySessionStorage());
        $this->httpSession->set('access_url_id', $this->getAccessUrl()->getId());
        $request = Request::create('/');
        $request->setSession($this->httpSession);
        $container->get('request_stack')->push($request);
        Container::setSession($this->httpSession);
        Container::$twig = $container->get('twig');
        $settings = $container->get(SettingsManager::class);
        $settings->setUrl($this->getAccessUrl());
        $settings->updateSetting('mail.mailer_from_email', 'platform@example.com');
        $settings->updateSetting('catalog.course_subscription_in_user_s_session', 'false');
        $_SERVER['REQUEST_URI'] = '/';
        $_SERVER['HTTP_USER_AGENT'] ??= 'test';

        $this->logIn($this->getUser('admin'));
        $this->writer = $container->get(CourseSubscriptionWriter::class);
        $course = $this->createCourse('Course subscriptions');
        $course->setVisibility(Course::OPEN_PLATFORM)->setSubscribe(true);
        $em->flush();
        $this->courseId = (int) $course->getId();
    }

    public function testAUserIsSubscribedOnceAndUnsubscribed(): void
    {
        $student = $this->createUserId('course_student');
        $teacher = $this->createUserId('course_teacher');

        $result = $this->writer->subscribe($student, $this->courseId);
        self::assertTrue($result->done);
        self::assertStringContainsString('Course subscriptions', $result->message);
        self::assertTrue($this->writer->subscribe($teacher, $this->courseId, CourseRelUser::TEACHER)->done);
        self::assertSame(
            [$student => CourseRelUser::STUDENT, $teacher => CourseRelUser::TEACHER],
            $this->getStatuses([$student, $teacher])
        );

        $again = $this->writer->subscribe($student, $this->courseId);
        self::assertFalse($again->done);
        self::assertSame('Already registered in course', $again->message);
        self::assertFalse($this->writer->subscribe(999999999, $this->courseId)->done);
        self::assertFalse($this->writer->subscribe($student, 999999999)->done);

        self::assertTrue($this->writer->setTutor($student, $this->courseId, true));
        self::assertFalse($this->writer->setTutor($student, $this->courseId, true), 'He already was.');

        $this->writer->unsubscribe([$student], $this->getCourseEntity());
        self::assertSame([$teacher => CourseRelUser::TEACHER], $this->getStatuses([$student, $teacher]));
    }

    public function testTheCourseSaysWhoCanBeSubscribed(): void
    {
        $student = $this->createUserId('course_student');
        $this->getCourseEntity()->setSubscribe(false);
        $this->getEntityManager()->flush();

        $this->logIn($this->getEntityManager()->find(User::class, $student));
        self::assertSame('Subscription not allowed', $this->writer->subscribe($student, $this->courseId)->message);
        self::assertSame([], $this->getStatuses([$student]));
        self::assertTrue($this->writer->subscribe($student, $this->courseId, checkSubscribe: false)->done);

        $other = $this->createUserId('course_other');
        $this->logIn($this->getUser('admin'));
        self::assertTrue($this->writer->subscribe($other, $this->courseId)->done);
    }

    public function testTheCurrentUserSubscribesHimselfWhereItIsAllowed(): void
    {
        $student = $this->createUserId('course_student');
        self::getContainer()->get('security.token_storage')->setToken(null);
        self::assertFalse($this->writer->subscribeCurrentUser($this->courseId)->done, 'Nobody is logged in.');

        $this->logIn($this->getEntityManager()->find(User::class, $student));
        foreach ([Course::CLOSED, Course::HIDDEN] as $visibility) {
            $this->getCourseEntity()->setVisibility($visibility);
            $result = $this->writer->subscribeCurrentUser($this->courseId);
            self::assertSame('Subscribing not allowed', $result->message);
        }
        $result->addFlash($this->httpSession->getFlashBag());
        self::assertSame(['warning' => ['Subscribing not allowed']], $this->httpSession->getFlashBag()->all());

        $this->getCourseEntity()->setVisibility(Course::REGISTERED);
        self::assertTrue($this->writer->subscribeCurrentUser($this->courseId)->done);
        self::assertSame([$student => CourseRelUser::STUDENT], $this->getStatuses([$student]));
    }

    public function testTheCurrentUserGetsTheCourseInHisOwnSession(): void
    {
        $settings = self::getContainer()->get(SettingsManager::class);
        $settings->updateSetting('catalog.course_subscription_in_user_s_session', 'true');
        $settings->updateSetting('session.user_s_session_duration', '30');
        $settings->updateSetting('session.session_automatic_creation_user_id', (string) $this->getUser('admin')->getId());
        $user = $this->createUser('course_student');
        $this->logIn($user);

        self::assertTrue($this->writer->subscribeCurrentUser($this->courseId)->done);

        self::assertSame([], $this->getStatuses([(int) $user->getId()]), 'He is in the session, not in the course.');
        $this->getEntityManager()->refresh($user);
        $sessions = $user->getCurrentlyAccessibleSessions();
        self::assertCount(1, $sessions);
        self::assertTrue($sessions[0]->hasCourse($this->getCourseEntity()));
    }

    public function testASessionIsLeftWithItsLastCourse(): void
    {
        $student = $this->createUserId('course_student');
        $session = $this->createSession('Course subscriptions');
        $other = $this->createCourse('Other course of the session');
        $session->addCourse($this->getCourseEntity());
        $session->addCourse($other);
        $this->getEntityManager()->flush();
        $sessionId = (int) $session->getId();
        $otherId = (int) $other->getId();
        $this->getEntityManager()->clear();
        self::getContainer()->get(SessionSubscriptionWriter::class)->subscribeStudents($sessionId, [$student]);

        $this->writer->unsubscribe([$student], $this->getCourseEntity(), $sessionId);
        self::assertSame(1, $this->countInSession($student, $sessionId));

        $this->writer->unsubscribe(
            [$student],
            $this->getEntityManager()->find(Course::class, $otherId),
            $sessionId
        );
        self::assertSame(0, $this->countInSession($student, $sessionId));

        $this->getEntityManager()->clear();
        self::assertTrue($this->writer->subscribe($student, $this->courseId, sessionId: $sessionId)->done);
        self::assertSame(1, $this->countInSession($student, $sessionId));
        self::assertSame([], $this->getStatuses([$student]));
    }

    public function testAssignedTeachersKeepTheOthers(): void
    {
        $student = $this->createUserId('course_student');
        $promoted = $this->createUserId('course_promoted');
        $teacher = $this->createUserId('course_teacher');
        $this->writer->subscribe($student, $this->courseId);
        $this->writer->subscribe($promoted, $this->courseId);

        $this->writer->assignTeachers([$promoted, $teacher], $this->courseId);

        self::assertSame(
            [$student => CourseRelUser::STUDENT, $promoted => CourseRelUser::TEACHER, $teacher => CourseRelUser::TEACHER],
            $this->getStatuses([$student, $promoted, $teacher])
        );
    }

    public function testTheCourseSettingsSayWhoGetsAnEmail(): void
    {
        $teacher = $this->createUserId('course_teacher');
        $this->writer->subscribe($teacher, $this->courseId, CourseRelUser::TEACHER);
        foreach (['email_alert_student_on_manual_subscription', 'email_alert_to_teacher_on_new_user_in_course'] as $variable) {
            $this->getEntityManager()->persist(
                (new CCourseSetting())->setCId($this->courseId)->setVariable($variable)->setValue('1')->setTitle('')
            );
        }
        $this->getEntityManager()->flush();
        self::assertSame([], $this->getMailRecipients());

        $this->writer->subscribe($this->createUserId('quiet_student'), $this->courseId, notify: false);
        self::assertSame([], $this->getMailRecipients());

        $student = $this->createUser('course_student');
        $this->writer->subscribe((int) $student->getId(), $this->courseId);

        $recipients = $this->getMailRecipients();
        self::assertContains($student->getEmail(), $recipients);
        self::assertContains($this->getEntityManager()->find(User::class, $teacher)->getEmail(), $recipients);
    }

    private function logIn(User $user): void
    {
        self::getContainer()->get('security.token_storage')->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
        $this->httpSession->set('_user', ['id' => $user->getId()]);
    }

    private function createUserId(string $username): int
    {
        return (int) $this->createUser($username, '', $username.'@example.com')->getId();
    }

    private function getCourseEntity(): Course
    {
        return $this->getEntityManager()->find(Course::class, $this->courseId);
    }

    /**
     * @param list<int> $userIds
     *
     * @return array<int, int> the status in the course of those that are in it
     */
    private function getStatuses(array $userIds): array
    {
        $statuses = $this->getEntityManager()->getConnection()
            ->executeQuery('SELECT user_id, status FROM course_rel_user WHERE c_id = ? ORDER BY user_id', [$this->courseId])
            ->fetchAllKeyValue()
        ;

        return array_map('intval', array_intersect_key($statuses, array_flip($userIds)));
    }

    private function countInSession(int $userId, int $sessionId): int
    {
        return (int) $this->getEntityManager()->getConnection()
            ->fetchOne('SELECT COUNT(*) FROM session_rel_user WHERE user_id = ? AND session_id = ?', [$userId, $sessionId])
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
                foreach ($message->getTo() as $address) {
                    $recipients[] = $address->getAddress();
                }
            }
        }

        return array_values(array_unique($recipients));
    }
}
