<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CourseBundle\Entity\CCalendarEvent;
use Chamilo\CourseBundle\Repository\CCalendarEventRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;

/**
 * A global agenda event is a platform-wide published item: it is stored as PUBLISHED, listed on
 * every learner's default agenda, and hidden again when it is still a draft. Other users' personal
 * events stay private.
 */
final class CCalendarEventGlobalApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testCreatingAGlobalEventPublishesItsLink(): void
    {
        $admin = $this->createUser('gcal_admin_publish', '', '', 'ROLE_ADMIN');
        $eventId = $this->createGlobalEvent($admin, 'GcalPublishedCreate');

        $this->assertSame(
            [ResourceLink::VISIBILITY_PUBLISHED],
            $this->globalLinkVisibilities($eventId)
        );
    }

    public function testLearnerSeesPublishedGlobalEventsOnTheDefaultAgenda(): void
    {
        $admin = $this->createUser('gcal_admin_list', '', '', 'ROLE_ADMIN');
        $learner = $this->createUser('gcal_learner_list');
        $other = $this->createUser('gcal_other_list');

        $this->createGlobalEvent($admin, 'GcalVisibleToLearner');
        $this->createPersonalEvent($other, 'GcalPrivateOther');

        $this->assertContains(
            'GcalVisibleToLearner',
            $this->visibleTitles($learner, '', 'Gcal')
        );
        $this->assertNotContains(
            'GcalPrivateOther',
            $this->visibleTitles($learner, '', 'Gcal')
        );
    }

    public function testLearnerDoesNotSeeDraftGlobalEvents(): void
    {
        $admin = $this->createUser('gcal_admin_draft', '', '', 'ROLE_ADMIN');
        $learner = $this->createUser('gcal_learner_draft');

        $eventId = $this->createGlobalEvent($admin, 'GcalDraftHidden');
        $this->setGlobalLinkVisibility($eventId, ResourceLink::VISIBILITY_DRAFT);

        $this->assertNotContains(
            'GcalDraftHidden',
            $this->visibleTitles($learner, '', 'Gcal')
        );
        $this->assertNotContains(
            'GcalDraftHidden',
            $this->visibleTitles($learner, '?type=global', 'Gcal')
        );
        $this->assertContains(
            'GcalDraftHidden',
            $this->visibleTitles($admin, '?type=global', 'Gcal')
        );

        $this->createClientWithCredentials($this->getUserTokenFromUser($learner))
            ->request('GET', '/api/c_calendar_events/'.$eventId)
        ;
        $this->assertResponseStatusCodeSame(403);
    }

    public function testLearnerCanReadAPublishedGlobalEvent(): void
    {
        $admin = $this->createUser('gcal_admin_view', '', '', 'ROLE_ADMIN');
        $learner = $this->createUser('gcal_learner_view');

        $eventId = $this->createGlobalEvent($admin, 'GcalLearnerCanView');

        $this->createClientWithCredentials($this->getUserTokenFromUser($learner))
            ->request('GET', '/api/c_calendar_events/'.$eventId)
        ;
        $this->assertResponseIsSuccessful();
        $this->assertJsonContains(['title' => 'GcalLearnerCanView']);
    }

    public function testLearnerCannotCreateAGlobalEvent(): void
    {
        $learner = $this->createUser('gcal_learner_create');

        $this->createClientWithCredentials($this->getUserTokenFromUser($learner))->request(
            'POST',
            '/api/c_calendar_events?type=global',
            [
                'json' => [
                    'allDay' => true,
                    'title' => 'GcalLearnerForbidden',
                    'content' => '<p>no</p>',
                    'startDate' => '2040-07-01 11:00:00',
                    'endDate' => '2040-07-01 12:00:00',
                    'parentResourceNode' => $learner->getResourceNode()->getId(),
                    'isGlobal' => true,
                ],
            ]
        );

        $this->assertResponseStatusCodeSame(403);
    }

    private function createGlobalEvent(User $admin, string $title): int
    {
        $response = $this->createClientWithCredentials($this->getUserTokenFromUser($admin))->request(
            'POST',
            '/api/c_calendar_events?type=global',
            [
                'json' => [
                    'allDay' => true,
                    'collective' => false,
                    'title' => $title,
                    'content' => '<p>global</p>',
                    'startDate' => (new DateTime('2040-07-01 11:00:00'))->format('Y-m-d H:i:s'),
                    'endDate' => (new DateTime('2040-07-01 12:00:00'))->format('Y-m-d H:i:s'),
                    'parentResourceNode' => $admin->getResourceNode()->getId(),
                    'isGlobal' => true,
                ],
            ]
        );

        $this->assertResponseStatusCodeSame(201);

        return (int) $response->toArray()['iid'];
    }

    private function createPersonalEvent(User $user, string $title): void
    {
        $this->createClientWithCredentials($this->getUserTokenFromUser($user))->request(
            'POST',
            '/api/c_calendar_events',
            [
                'json' => [
                    'allDay' => true,
                    'collective' => false,
                    'title' => $title,
                    'content' => '<p>personal</p>',
                    'startDate' => '2040-07-01 11:00:00',
                    'endDate' => '2040-07-01 12:00:00',
                    'parentResourceNode' => $user->getResourceNode()->getId(),
                ],
            ]
        );
        $this->assertResponseStatusCodeSame(201);
    }

    /**
     * @return list<int>
     */
    private function globalLinkVisibilities(int $eventId): array
    {
        $event = $this->reloadEvent($eventId);
        $visibilities = [];

        foreach ($event->getResourceNode()->getResourceLinks() as $link) {
            if (null === $link->getCourse()
                && null === $link->getSession()
                && null === $link->getGroup()
                && null === $link->getUser()
            ) {
                $visibilities[] = $link->getVisibility();
            }
        }

        return $visibilities;
    }

    private function setGlobalLinkVisibility(int $eventId, int $visibility): void
    {
        $event = $this->reloadEvent($eventId);
        $em = $this->getEntityManager();

        foreach ($event->getResourceNode()->getResourceLinks() as $link) {
            if (null === $link->getCourse()
                && null === $link->getSession()
                && null === $link->getGroup()
                && null === $link->getUser()
            ) {
                $link->setVisibility($visibility);
            }
        }

        $em->flush();
    }

    private function reloadEvent(int $eventId): CCalendarEvent
    {
        $em = $this->getEntityManager();
        $em->clear();

        $event = self::getContainer()->get(CCalendarEventRepository::class)->find($eventId);
        $this->assertInstanceOf(CCalendarEvent::class, $event);

        return $event;
    }

    /**
     * @return list<string>
     */
    private function visibleTitles(User $user, string $query, string $prefix): array
    {
        $response = $this->createClientWithCredentials($this->getUserTokenFromUser($user))
            ->request('GET', '/api/c_calendar_events'.$query)
        ;
        $this->assertResponseIsSuccessful();

        $titles = [];
        foreach ($response->toArray()['hydra:member'] as $event) {
            $title = (string) ($event['title'] ?? '');
            if (str_starts_with($title, $prefix)) {
                $titles[] = $title;
            }
        }
        sort($titles);

        return $titles;
    }
}
