<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Repository;

use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use Doctrine\ORM\QueryBuilder;

/**
 * The current and the upcoming sessions of a user. The lists are read in a query of their own that the filter only
 * selects the identifiers for: a DISTINCT over the sessions is refused by Oracle, which holds their text as CLOBs.
 */
final class SessionUserListsTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    /**
     * A learner who is also a coach of a session has two rows in it, with different dates: each session is listed once.
     * It shows when the lists are paged, as a page counts the rows of the query: with two rows a session, the second
     * page would be the first session again.
     */
    public function testASessionWhereTheUserHasTwoRowsIsListedOnce(): void
    {
        $user = $this->createUser('twice_user');
        $upcoming = [];
        $current = [];
        foreach ([3, 6] as $days) {
            $upcoming[] = $this->sessionBetween('Twice upcoming '.$days, '+'.$days.' days', '+20 days')
                ->setCoachAccessStartDate(new DateTime('+'.($days + 1).' days'))
            ;
            $current[] = $this->sessionBetween('Twice current '.$days, '-'.(10 - $days).' days', '+20 days')
                ->setCoachAccessStartDate(new DateTime('-'.(9 - $days).' days'))
            ;
        }
        foreach ([...$upcoming, ...$current] as $session) {
            $session->addUserInSession(Session::STUDENT, $user);
            $session->addUserInSession(Session::COURSE_COACH, $user);
        }
        $this->getEntityManager()->flush();

        $url = $this->getAccessUrl();
        $expectedUpcoming = array_map(static fn (Session $session): int => (int) $session->getId(), $upcoming);
        $expectedCurrent = array_map(static fn (Session $session): int => (int) $session->getId(), $current);

        self::assertSame($expectedUpcoming, $this->ids($this->repository()->getUpcomingSessionsOfUserInUrl($user, $url)));
        self::assertSame($expectedCurrent, $this->ids($this->repository()->getCurrentSessionsOfUserInUrl($user, $url)));
        foreach ([0, 1] as $page) {
            self::assertSame([$expectedUpcoming[$page]], $this->ids($this->repository()->getUpcomingSessionsOfUserInUrl($user, $url)->setFirstResult($page)->setMaxResults(1)));
            self::assertSame([$expectedCurrent[$page]], $this->ids($this->repository()->getCurrentSessionsOfUserInUrl($user, $url)->setFirstResult($page)->setMaxResults(1)));
        }
    }

    public function testUpcomingSessionsAreOrderedByTheStartDateOfTheUserAndPaged(): void
    {
        $user = $this->createUser('upcoming_user');
        foreach (['Later' => '+9 days', 'Soonest' => '+2 days', 'Middle' => '+5 days'] as $title => $start) {
            $this->sessionBetween($title, $start, '+20 days')->addUserInSession(Session::STUDENT, $user);
        }
        $this->getEntityManager()->flush();

        $url = $this->getAccessUrl();
        $titles = fn (QueryBuilder $queryBuilder): array => array_map(
            static fn (Session $session): string => $session->getTitle(),
            $queryBuilder->getQuery()->getResult()
        );

        self::assertSame(['Soonest', 'Middle', 'Later'], $titles($this->repository()->getUpcomingSessionsOfUserInUrl($user, $url)));
        self::assertSame(['Middle'], $titles($this->repository()->getUpcomingSessionsOfUserInUrl($user, $url)->setFirstResult(1)->setMaxResults(1)));
    }

    public function testCurrentSessionsAreOrderedByTheirDisplayDateAndPaged(): void
    {
        $user = $this->createUser('current_user');
        foreach (['C' => '-1 days', 'A' => '-3 days', 'B' => '-2 days'] as $title => $start) {
            $this->sessionBetween($title, $start, '+5 days')->addUserInSession(Session::STUDENT, $user);
        }
        $this->getEntityManager()->flush();

        $url = $this->getAccessUrl();
        $titles = fn (QueryBuilder $queryBuilder): array => array_map(
            static fn (Session $session): string => $session->getTitle(),
            $queryBuilder->getQuery()->getResult()
        );

        self::assertSame(['A', 'B', 'C'], $titles($this->repository()->getCurrentSessionsOfUserInUrl($user, $url)));
        self::assertSame(['B'], $titles($this->repository()->getCurrentSessionsOfUserInUrl($user, $url)->setFirstResult(1)->setMaxResults(1)));
    }

    public function testASessionOfAnotherUserIsNotListed(): void
    {
        $user = $this->createUser('listed_user');
        $other = $this->createUser('other_listed_user');
        $this->sessionBetween('Mine', '-1 days', '+5 days')->addUserInSession(Session::STUDENT, $user);
        $this->sessionBetween('Not mine', '-1 days', '+5 days')->addUserInSession(Session::STUDENT, $other);
        $this->getEntityManager()->flush();

        $sessions = $this->repository()->getCurrentSessionsOfUserInUrl($user, $this->getAccessUrl())->getQuery()->getResult();

        self::assertSame(['Mine'], array_map(static fn (Session $session): string => $session->getTitle(), $sessions));
    }

    private function repository(): SessionRepository
    {
        return self::getContainer()->get(SessionRepository::class);
    }

    private function sessionBetween(string $title, string $start, string $end): Session
    {
        return $this->createSession($title)
            ->setVisibility(Session::VISIBLE)
            ->setAccessStartDate(new DateTime($start))
            ->setAccessEndDate(new DateTime($end))
            ->setDisplayStartDate(new DateTime($start))
            ->setDisplayEndDate(new DateTime($end))
            ->setCoachAccessStartDate(new DateTime($start))
            ->setCoachAccessEndDate(new DateTime($end))
        ;
    }

    /**
     * @return list<int>
     */
    private function ids(QueryBuilder $queryBuilder): array
    {
        return array_map(static fn (Session $session): int => (int) $session->getId(), $queryBuilder->getQuery()->getResult());
    }
}
