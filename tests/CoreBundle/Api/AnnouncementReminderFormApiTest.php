<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\TrackECourseAccess;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;

final class AnnouncementReminderFormApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testTheReminderIsOnlyForTheInactiveLearnersWithAnActiveAccount(): void
    {
        $course = $this->createCourse('Announcement reminder');
        $teacher = $this->createUser('reminder_teacher');
        $learner = $this->createUser('reminder_learner');
        $locked = $this->createUser('reminder_locked');
        $locked->setActive(User::INACTIVE);
        $course->addUserAsTeacher($teacher);
        $course->addSubscriptionForUser($learner, 0, null, CourseRelUser::STUDENT);
        $course->addSubscriptionForUser($locked, 0, null, CourseRelUser::STUDENT);
        self::getContainer()->get(CourseRepository::class)->update($course);
        $em = $this->getEntityManager();
        $em->persist(
            (new TrackECourseAccess())
                ->setUser($teacher)
                ->setCId($course->getId())
                ->setSessionId(0)
                ->setLoginCourseDate(new DateTime())
                ->setLogoutCourseDate(new DateTime())
                ->setCounter(1)
                ->setUserIp('127.0.0.1')
        );
        $em->flush();
        $client = $this->createClientWithCredentials($this->getUserTokenFromUser($teacher));
        $url = '/api/announcement/form?cid='.$course->getId();

        $form = $client->request('GET', $url.'&remindallinactives=true&since=never')->toArray();
        self::assertSame(['USER:'.$learner->getId()], $form['recipients']);

        // Nobody has entered the course and stopped doing it: the reminder is for nobody, and not for everyone.
        $form = $client->request('GET', $url.'&remindallinactives=true&since=30')->toArray();
        self::assertSame([], $form['recipients']);
        self::assertStringContainsString('30', $form['content']);

        $form = $client->request('GET', $url)->toArray();
        self::assertSame(['everyone'], $form['recipients']);
    }
}
