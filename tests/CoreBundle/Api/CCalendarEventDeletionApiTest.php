<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\PersonalFile;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CourseBundle\Entity\CCalendarEvent;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;

/**
 * The creator of an event and the teachers of its course delete the event for everybody. A user it was
 * sent to can only take it out of their own agenda, as an invitation that they decline: the event must
 * stay for its creator and for the other recipients.
 */
final class CCalendarEventDeletionApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testAnInvitedUserRemovesTheEventFromTheirOwnAgendaOnly(): void
    {
        $creator = $this->createUser('ced_creator');
        $invited = $this->createUser('ced_invited');
        $other = $this->createUser('ced_other');
        $eventId = $this->saveEvent($this->newEvent('CedInvitation', $creator)->addUserLink($invited)->addUserLink($other));

        // The agenda gives the invited user the id of the link to delete.
        $links = $this->eventInAgenda($invited, 'CedInvitation')['resourceLinkListFromEntity'] ?? [];
        $linkIds = array_column($links, 'id');
        $ownLinkId = $this->linkId($eventId, $invited);
        $this->assertContains($ownLinkId, $linkIds);

        $this->delete($invited, '/api/resource_links/'.$this->linkId($eventId, $other));
        $this->assertResponseStatusCodeSame(403);
        $this->delete($invited, '/api/c_calendar_events/'.$eventId);
        $this->assertResponseStatusCodeSame(403);

        $this->delete($invited, '/api/resource_links/'.$ownLinkId);
        $this->assertResponseStatusCodeSame(204);

        $this->assertNull($this->eventInAgenda($invited, 'CedInvitation'));
        $this->assertNotNull($this->eventInAgenda($other, 'CedInvitation'));
        $this->assertNotNull($this->eventInAgenda($creator, 'CedInvitation'));
    }

    public function testAUserCannotRemoveTheirLinkToAnotherTypeOfResource(): void
    {
        $owner = $this->createUser('ced_owner');
        $receiver = $this->createUser('ced_receiver');

        $file = (new PersonalFile())
            ->setTitle('CedFile')
            ->setParent($owner)
            ->setCreator($owner)
            ->addUserLink($receiver)
        ;
        $em = $this->getEntityManager();
        $em->persist($file);
        $em->flush();
        $linkId = (int) $file->getResourceNode()->getResourceLinks()->first()->getId();

        $this->delete($receiver, '/api/resource_links/'.$linkId);
        $this->assertResponseStatusCodeSame(403);
    }

    public function testATeacherDeletesTheEventOfAnotherTeacherOfTheCourse(): void
    {
        [$course, $creator, $teacher, $student] = $this->createCourseWithMembers('own');
        $eventId = $this->saveEvent($this->newEvent('CedCourse', $creator)->addCourseLink($course));
        $url = '/api/c_calendar_events/'.$eventId.'?cid='.$course->getId();

        $this->delete($student, $url);
        $this->assertResponseStatusCodeSame(403);

        // The right to delete does not give the right to edit.
        $this->createClientWithCredentials($this->getUserTokenFromUser($teacher))->request('PUT', $url, ['json' => ['title' => 'Changed']]);
        $this->assertResponseStatusCodeSame(403);

        $this->delete($teacher, $url);
        $this->assertResponseStatusCodeSame(204);
        $this->assertNull($this->findEvent($eventId));
    }

    public function testATeacherCannotDeleteAnEventThatIsAlsoInAnotherCourse(): void
    {
        [$course, $creator, $teacher] = $this->createCourseWithMembers('shared');
        [$otherCourse, , $otherTeacher] = $this->createCourseWithMembers('foreign');

        $eventId = $this->saveEvent($this->newEvent('CedOne', $creator)->addCourseLink($course));
        $sharedEventId = $this->saveEvent(
            $this->newEvent('CedShared', $creator)->addCourseLink($course)->addCourseLink($otherCourse)
        );

        $this->delete($otherTeacher, '/api/c_calendar_events/'.$eventId.'?cid='.$otherCourse->getId());
        $this->assertResponseStatusCodeSame(403);

        $this->delete($teacher, '/api/c_calendar_events/'.$sharedEventId.'?cid='.$course->getId());
        $this->assertResponseStatusCodeSame(403);
        $this->assertNotNull($this->findEvent($sharedEventId));
    }

    public function testASessionCoachDeletesTheEventsOfTheirSessionOnly(): void
    {
        [$course, $creator] = $this->createCourseWithMembers('session');
        $coach = $this->createUser('ced_coach');
        // A new session is read-only for its coaches until it has access dates.
        $session = $this->createSession('CED session')
            ->setAccessStartDate(new DateTime('-1 day'))
            ->setAccessEndDate(new DateTime('+1 day'))
            ->setCoachAccessStartDate(new DateTime('-1 day'))
            ->setCoachAccessEndDate(new DateTime('+1 day'))
        ;
        $session->addCourse($course)->addGeneralCoach($coach);
        $this->getEntityManager()->persist($session);
        $this->getEntityManager()->flush();
        $query = '?cid='.$course->getId().'&sid='.$session->getId();

        $baseEventId = $this->saveEvent($this->newEvent('CedBase', $creator)->addCourseLink($course));
        $sessionEventId = $this->saveEvent($this->newEvent('CedSession', $creator)->addCourseLink($course, $session));

        $this->delete($coach, '/api/c_calendar_events/'.$baseEventId.$query);
        $this->assertResponseStatusCodeSame(403);

        $this->delete($coach, '/api/c_calendar_events/'.$sessionEventId.$query);
        $this->assertResponseStatusCodeSame(204);
    }

    /**
     * @return array{Course, User, User, User} the course, its two teachers and a student
     */
    private function createCourseWithMembers(string $suffix): array
    {
        $course = $this->createCourse('CED '.$suffix);
        $creator = $this->createUser('ced_creator_'.$suffix);
        $teacher = $this->createUser('ced_teacher_'.$suffix);
        $student = $this->createUser('ced_student_'.$suffix);

        $course->addUserAsTeacher($creator);
        $course->addUserAsTeacher($teacher);
        $course->addUserAsStudent($student);
        self::getContainer()->get(CourseRepository::class)->update($course);

        return [$course, $creator, $teacher, $student];
    }

    private function newEvent(string $title, User $creator): CCalendarEvent
    {
        return (new CCalendarEvent())
            ->setTitle($title)
            ->setContent('')
            ->setStartDate(new DateTime('2040-06-30 11:00:00'))
            ->setEndDate(new DateTime('2040-06-30 15:00:00'))
            ->setParent($creator)
            ->setCreator($creator)
        ;
    }

    private function saveEvent(CCalendarEvent $event): int
    {
        $em = $this->getEntityManager();
        $em->persist($event);
        $em->flush();

        return (int) $event->getIid();
    }

    private function findEvent(int $eventId): ?CCalendarEvent
    {
        $em = $this->getEntityManager();
        $em->clear();

        return $em->find(CCalendarEvent::class, $eventId);
    }

    private function linkId(int $eventId, User $user): int
    {
        $node = $this->findEvent($eventId)?->getResourceNode();

        return (int) $this->getEntityManager()->getRepository(ResourceLink::class)
            ->findOneBy(['resourceNode' => $node?->getId(), 'user' => $user->getId()])
            ?->getId()
        ;
    }

    private function delete(User $user, string $url): void
    {
        $this->createClientWithCredentials($this->getUserTokenFromUser($user))->request('DELETE', $url);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function eventInAgenda(User $user, string $title): ?array
    {
        $response = $this->createClientWithCredentials($this->getUserTokenFromUser($user))->request(
            'GET',
            '/api/c_calendar_events',
            ['headers' => ['Accept' => 'application/json']],
        );

        foreach ($response->toArray() as $event) {
            if ($title === $event['title']) {
                return $event;
            }
        }

        return null;
    }
}
