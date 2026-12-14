<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use Doctrine\DBAL\Connection;
use SessionManager;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * The queries of user/add_users_to_session.php, extracted into SessionManager::getUsersToSubscribeToSession and
 * searchUsersToSubscribeToSession.
 */
final class W4cAddUsersToSessionQueriesTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    protected function setUp(): void
    {
        parent::setUp();
        $httpSession = new HttpSession(new MockArraySessionStorage());
        $request = new Request([], [], [], [], [], [], '{}');
        $request->setSession($httpSession);
        self::getContainer()->get('request_stack')->push($request);
        Container::setContainer(self::getContainer());
        Container::setSession($httpSession);
        Container::setRequest($request);
        Database::setManager($this->getEntityManager());
        Database::setConnection($this->getEntityManager()->getConnection());
    }

    private function conn(): Connection
    {
        return $this->getEntityManager()->getConnection();
    }

    private function person(string $username, string $first, string $last, int $status = 5, int $active = 1): int
    {
        $id = (int) $this->createUser($username)->getId();
        $this->conn()->update('user', ['firstname' => $first, 'lastname' => $last, 'status' => $status, 'active' => $active], ['id' => $id]);
        $this->conn()->executeStatement('DELETE FROM access_url_rel_user WHERE user_id = ?', [$id]);
        $this->conn()->insert('access_url_rel_user', ['user_id' => $id, 'access_url_id' => 1]);
        $this->getEntityManager()->clear();

        return $id;
    }

    private function enrol(int $user, int $session, int $relationType = 0): void
    {
        $this->conn()->insert('session_rel_user', [
            'user_id' => $user, 'session_id' => $session, 'relation_type' => $relationType,
            'duration' => 0, 'registered_at' => '2020-01-01 00:00:00',
        ]);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     *
     * @return int[]
     */
    private function ids(array $rows): array
    {
        return array_column($rows, 'user_id');
    }

    public function testCandidatesKeepOnlyUsersATutorMaySubscribeAndFlagTheSubscribedOnes(): void
    {
        $session = (int) $this->createSession('w4c-cand-s')->getId();
        $other = (int) $this->createSession('w4c-cand-o')->getId();
        $inSession = $this->person('w4c-cand-in', 'Ann', 'Bee');
        $free = $this->person('w4c-cand-free', 'Cid', 'Abe');
        $coach = $this->person('w4c-cand-coach', 'Dee', 'Cox');   // subscribed, but not as a student
        $elsewhere = $this->person('w4c-cand-else', 'Eli', 'Dow'); // student of another session
        $hr = $this->person('w4c-cand-hr', 'Fay', 'Eve', DRH);
        $six = $this->person('w4c-cand-six', 'Gus', 'Fry', 6);
        $deleted = $this->person('w4c-cand-del', 'Hal', 'Gil', 5, -2);
        $this->enrol($inSession, $session);
        $this->enrol($coach, $session, 3);
        $this->enrol($elsewhere, $other);

        $all = SessionManager::getUsersToSubscribeToSession($session, false, null, null, false);
        $byId = array_column($all, null, 'user_id');

        foreach ([$hr, $six, $deleted] as $excluded) {
            self::assertArrayNotHasKey($excluded, $byId);
        }
        self::assertTrue($byId[$inSession]['in_session']);
        self::assertFalse($byId[$free]['in_session']);
        self::assertFalse($byId[$coach]['in_session'], 'only the student relation counts');
        self::assertFalse($byId[$elsewhere]['in_session']);
        self::assertSame(
            ['user_id' => $inSession, 'lastname' => 'Bee', 'firstname' => 'Ann', 'username' => 'w4c-cand-in', 'in_session' => true],
            $byId[$inSession]
        );
        // Each user once even with several subscriptions.
        self::assertSame(\count($all), \count($byId));

        self::assertSame([$inSession], $this->ids(SessionManager::getUsersToSubscribeToSession($session, true, null, null, false)));
    }

    public function testCandidatesCanBeRestrictedToUsersAndToAnAccessUrlAndAreSorted(): void
    {
        $session = (int) $this->createSession('w4c-res-s')->getId();
        $a = $this->person('w4c-res-c', 'Zoe', 'Aaa');
        $b = $this->person('w4c-res-b', 'Yan', 'Bbb');
        $c = $this->person('w4c-res-a', 'Xia', 'Ccc');
        $otherUrl = (new AccessUrl())
            ->setUrl('https://w4c-'.uniqid().'.example.org/')
            ->setActive(1)
            ->setCreator($this->getAdmin())
            ->setSuperior($this->getAccessUrl())
        ;
        self::getContainer()->get(AccessUrlRepository::class)->create($otherUrl);
        $otherUrlId = (int) $otherUrl->getId();
        $this->conn()->executeStatement('DELETE FROM access_url_rel_user WHERE user_id = ?', [$c]);
        $this->conn()->insert('access_url_rel_user', ['user_id' => $c, 'access_url_id' => $otherUrlId]);

        $mine = static fn (array $rows): array => array_values(array_intersect(array_column($rows, 'user_id'), [$a, $b, $c]));

        // Last name order, then first name order.
        self::assertSame([$a, $b, $c], $mine(SessionManager::getUsersToSubscribeToSession($session, false, [$a, $b, $c], null, false)));
        self::assertSame([$c, $b, $a], $mine(SessionManager::getUsersToSubscribeToSession($session, false, [$a, $b, $c], null, true)));
        // Restricted to some users; an empty restriction means nobody.
        self::assertSame([$a, $c], $mine(SessionManager::getUsersToSubscribeToSession($session, false, [$a, $c], null, false)));
        self::assertSame([], SessionManager::getUsersToSubscribeToSession($session, false, [], null, false));
        // Restricted to an access URL.
        self::assertSame([$c], $mine(SessionManager::getUsersToSubscribeToSession($session, false, null, $otherUrlId, false)));
        self::assertSame([$a, $b], $mine(SessionManager::getUsersToSubscribeToSession($session, false, null, 1, false)));
    }

    public function testTheSingleSearchMatchesTheBeginningOfAnyNameAndStopsAtTheLimit(): void
    {
        $session = (int) $this->createSession('w4c-one-s')->getId();
        $byUsername = $this->person('w4cone-zork', 'Aaa', 'Bbb');
        $byFirst = $this->person('w4c-one-b', 'W4cone-first', 'Ccc');
        $byLast = $this->person('w4c-one-c', 'Ddd', 'W4cone-last');
        $inside = $this->person('w4c-one-d', 'Eee', 'Xx-w4cone');   // the needle is in the middle: no match
        $hr = $this->person('w4cone-hr', 'Fff', 'Ggg', DRH);
        $this->enrol($byUsername, $session);                          // already a student: still listed in single mode

        $found = SessionManager::searchUsersToSubscribeToSession('w4cone', 'single', $session, null, false);
        $ids = $this->ids($found);
        sort($ids);
        $expected = [$byUsername, $byFirst, $byLast];
        sort($expected);
        self::assertSame($expected, $ids);
        self::assertNotContains($inside, $ids);
        self::assertNotContains($hr, $ids);
        self::assertSame(
            ['user_id' => $byFirst, 'username' => 'w4c-one-b', 'lastname' => 'Ccc', 'firstname' => 'W4cone-first'],
            array_column($found, null, 'user_id')[$byFirst]
        );
        self::assertCount(2, SessionManager::searchUsersToSubscribeToSession('w4cone', 'single', $session, null, false, 2));
        self::assertSame([], SessionManager::searchUsersToSubscribeToSession('w4cone', 'unknown', $session, null, false));
    }

    public function testTheMultipleSearchFollowsTheNameOrderAndLeavesOutTheStudentsOfTheSession(): void
    {
        $session = (int) $this->createSession('w4c-mul-s')->getId();
        $a = $this->person('w4c-mul-a', 'Mulfirst', 'Zzz');
        $b = $this->person('w4c-mul-b', 'Aaa', 'Mullast');
        $c = $this->person('w4c-mul-c', 'Mulother', 'Mulsecond');
        $in = $this->person('w4c-mul-d', 'Mulin', 'Mulin');
        $this->enrol($in, $session);

        $byLast = $this->ids(SessionManager::searchUsersToSubscribeToSession('Mul', 'multiple', $session, null, false));
        $byFirst = $this->ids(SessionManager::searchUsersToSubscribeToSession('Mul', 'multiple', $session, null, true));

        // By last name: Mullast (b), Mulsecond (c) (Zzz and Mulin(in session) are out); by first name: Mulfirst (a), Mulother (c).
        self::assertSame([$b, $c], $byLast);
        self::assertSame([$a, $c], $byFirst);
    }

    public function testTheAnySessionSearchOnlyFindsUsersWithNoSessionAtAll(): void
    {
        $session = (int) $this->createSession('w4c-any-s')->getId();
        $other = (int) $this->createSession('w4c-any-o')->getId();
        $free = $this->person('w4c-any-a', 'Anyfree', 'One');
        $student = $this->person('w4c-any-b', 'Anystud', 'Two');
        $coach = $this->person('w4c-any-c', 'Anycoach', 'Three');
        $this->enrol($student, $other);
        $this->enrol($coach, $other, 3);

        self::assertSame([$free], $this->ids(SessionManager::searchUsersToSubscribeToSession('Any', 'any_session', $session, null, true)));
        // The any_session list is not narrowed by the needle (the page sends "true" as a checkbox value).
        self::assertSame([$free], $this->ids(SessionManager::searchUsersToSubscribeToSession('true', 'any_session', $session, null, true)));
    }

    public function testTheSearchesCanBeRestrictedToAnAccessUrl(): void
    {
        $session = (int) $this->createSession('w4c-url-s')->getId();
        $mine = $this->person('w4c-url-a', 'Urlone', 'One');
        $other = $this->person('w4c-url-b', 'Urltwo', 'Two');
        $otherUrl = (new AccessUrl())
            ->setUrl('https://w4c-'.uniqid().'.example.org/')
            ->setActive(1)
            ->setCreator($this->getAdmin())
            ->setSuperior($this->getAccessUrl())
        ;
        self::getContainer()->get(AccessUrlRepository::class)->create($otherUrl);
        $otherUrlId = (int) $otherUrl->getId();
        $this->conn()->executeStatement('DELETE FROM access_url_rel_user WHERE user_id = ?', [$other]);
        $this->conn()->insert('access_url_rel_user', ['user_id' => $other, 'access_url_id' => $otherUrlId]);

        self::assertSame([$mine], $this->ids(SessionManager::searchUsersToSubscribeToSession('Url', 'single', $session, 1, true)));
        self::assertSame([$other], $this->ids(SessionManager::searchUsersToSubscribeToSession('Url', 'multiple', $session, $otherUrlId, true)));
        self::assertSame([$mine, $other], $this->ids(SessionManager::searchUsersToSubscribeToSession('Url', 'any_session', $session, null, true)));
    }
}
