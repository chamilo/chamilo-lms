<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Command;

use Chamilo\CoreBundle\Entity\AgendaReminder;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\MessageRelUser;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CourseBundle\Entity\CCalendarEvent;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use DateInterval;
use DateTime;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * A reminder carries the title and the dates of the event, so it only goes to the users who see the event in
 * their agenda: nobody in a hidden course, and the teachers and coaches in a Closed one.
 */
final class SendEventRemindersCommandTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testAnOpenCourseRemindsAllItsMembers(): void
    {
        $this->assertSame(
            ['course' => ['learner', 'teacher'], 'session' => ['coach', 'sessionLearner']],
            $this->remindedUsers(Course::REGISTERED)
        );
    }

    public function testAClosedCourseRemindsItsTeachersAndCoachesOnly(): void
    {
        $this->assertSame(['course' => ['teacher'], 'session' => ['coach']], $this->remindedUsers(Course::CLOSED));
    }

    public function testAHiddenCourseRemindsNobody(): void
    {
        $this->assertSame(['course' => [], 'session' => []], $this->remindedUsers(Course::HIDDEN));
    }

    /**
     * @return array{course: list<string>, session: list<string>} the users of the scenario who got each reminder
     */
    private function remindedUsers(int $visibility): array
    {
        $suffix = uniqid();
        $users = [];
        foreach (['teacher', 'learner', 'coach', 'sessionLearner'] as $name) {
            $users[$name] = $this->createUser('ser_'.$name.'_'.$suffix);
        }

        $em = $this->getEntityManager();
        $course = $this->createCourse('SER '.$suffix);
        $course->setVisibility($visibility)->addUserAsTeacher($users['teacher'])->addUserAsStudent($users['learner']);

        $session = $this->createSession('SER '.$suffix);
        $session->addCourse($course);
        $session->addUserInCourse(Session::COURSE_COACH, $users['coach'], $course);
        $session->addUserInCourse(Session::STUDENT, $users['sessionLearner'], $course);

        foreach (['course' => null, 'session' => $session] as $type => $eventSession) {
            $event = (new CCalendarEvent())
                ->setTitle('SER '.$type.' '.$suffix)
                ->setContent('')
                ->setStartDate(new DateTime('-1 hour'))
                ->setEndDate(new DateTime('+1 hour'))
                ->setParent($course)
                ->setCreator($this->getUser('admin'))
                ->addCourseLink($course, $eventSession)
            ;
            $em->persist($event);
            $em->persist((new AgendaReminder())->setEvent($event)->setDateInterval(new DateInterval('PT0M')));
        }
        $em->flush();
        $em->clear();

        (new CommandTester((new Application(self::$kernel))->find('app:send-event-reminders')))->execute([]);

        $reminded = [];
        foreach (['course', 'session'] as $type) {
            $receivers = array_map(
                static fn (MessageRelUser $relation): int => (int) $relation->getReceiver()->getId(),
                $this->getEntityManager()->createQueryBuilder()
                    ->select('relation')
                    ->from(MessageRelUser::class, 'relation')
                    ->innerJoin('relation.message', 'message')
                    ->where('message.title LIKE :title')
                    ->andWhere('relation.receiverType = :receiver')
                    ->setParameter('title', '%SER '.$type.' '.$suffix)
                    ->setParameter('receiver', MessageRelUser::TYPE_TO)
                    ->getQuery()
                    ->getResult()
            );

            $names = array_keys(array_filter($users, static fn ($user): bool => \in_array((int) $user->getId(), $receivers, true)));
            sort($names);
            $reminded[$type] = $names;
        }

        return $reminded;
    }
}
