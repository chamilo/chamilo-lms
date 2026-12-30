<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CourseBundle\Entity\CCalendarEvent;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;

/**
 * Only the teachers and the coaches enter a Closed course, and only the administrators a hidden one, so the
 * personal agenda of the other members does not list its events.
 */
final class CCalendarEventClosedCourseApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testAClosedCourseKeepsItsEventsForItsTeachers(): void
    {
        $course = $this->createCourse('CEC course');
        $course->setVisibility(Course::REGISTERED);
        $teacher = $this->createUser('cec_teacher');
        $learner = $this->createUser('cec_learner');
        $course->addUserAsTeacher($teacher)->addUserAsStudent($learner);
        $this->getEntityManager()->flush();
        $this->createEvent('CecCourse', $course);
        $this->assertSame(['CecCourse'], $this->visibleTitles($learner));

        $this->setVisibility($course, Course::CLOSED);
        $this->assertSame([], $this->visibleTitles($learner));
        $this->assertSame(['CecCourse'], $this->visibleTitles($teacher));
    }

    /**
     * A coach of one session of a Closed course can be a learner of the same course in another session.
     */
    public function testAClosedCourseKeepsTheEventsOfTheCoachedSessionOnly(): void
    {
        $course = $this->createCourse('CEC sessions');
        $course->setVisibility(Course::REGISTERED);
        $user = $this->createUser('cec_coach_learner');

        foreach (['Coached' => Session::COURSE_COACH, 'Learned' => Session::STUDENT] as $name => $status) {
            $session = $this->createSession('CEC '.$name);
            $session->addCourse($course)->addUserInSession($status, $user)->addUserInCourse($status, $user, $course);
            $this->createEvent('Cec'.$name, $course, $session);
        }
        $this->assertSame(['CecCoached', 'CecLearned'], $this->visibleTitles($user));

        $this->setVisibility($course, Course::CLOSED);
        $this->assertSame(['CecCoached'], $this->visibleTitles($user));
    }

    /**
     * An event sent to one user stays with them in a Closed course, but not in a hidden one.
     */
    public function testAHiddenCourseTakesBackTheEventsSentToAUser(): void
    {
        $course = $this->createCourse('CEC hidden');
        $course->setVisibility(Course::REGISTERED);
        $learner = $this->createUser('cec_hidden_learner');
        $course->addUserAsStudent($learner);
        $event = $this->createEvent('CecToUser', $course);
        foreach ($event->getResourceNode()->getResourceLinks() as $link) {
            $link->setUser($learner);
        }
        $this->getEntityManager()->flush();

        $this->setVisibility($course, Course::CLOSED);
        $this->assertSame(['CecToUser'], $this->visibleTitles($learner));

        $this->setVisibility($course, Course::HIDDEN);
        $this->assertSame([], $this->visibleTitles($learner));
    }

    private function createEvent(string $title, Course $course, ?Session $session = null): CCalendarEvent
    {
        $event = (new CCalendarEvent())
            ->setTitle($title)
            ->setContent('')
            ->setStartDate(new DateTime('2040-06-30 11:00:00'))
            ->setEndDate(new DateTime('2040-06-30 15:00:00'))
            ->setParent($course)
            ->setCreator($this->getUser('admin'))
            ->addCourseLink($course, $session)
        ;

        $em = $this->getEntityManager();
        $em->persist($event);
        $em->flush();

        return $event;
    }

    private function setVisibility(Course $course, int $visibility): void
    {
        $em = $this->getEntityManager();
        $em->find(Course::class, $course->getId())->setVisibility($visibility);
        $em->flush();
    }

    /**
     * The titles of the events of this test that the personal agenda of the user lists, sorted.
     *
     * @return list<string>
     */
    private function visibleTitles(User $user): array
    {
        $response = $this->createClientWithCredentials($this->getUserTokenFromUser($user))->request(
            'GET',
            '/api/c_calendar_events',
            ['headers' => ['Accept' => 'application/json']],
        );
        $this->assertResponseIsSuccessful();

        $titles = array_filter(
            array_column($response->toArray(), 'title'),
            static fn (string $title): bool => str_starts_with($title, 'Cec')
        );
        sort($titles);

        return array_values($titles);
    }
}
