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
 * The three queries of session/session_course_user_list.php, extracted into
 * SessionManager::getSessionAndCourseTitles, getUserStatusesInCourseSession and getCourseSessionUsersPage.
 */
final class W4cSessionCourseUserListTest extends AbstractApiTest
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

    private function addCourse(int $session, int $course): void
    {
        $this->conn()->insert('session_rel_course', ['session_id' => $session, 'c_id' => $course, 'position' => 0, 'nbr_users' => 0]);
    }

    private function subscribe(int $user, int $session, int $course, int $status): void
    {
        $this->conn()->insert('session_rel_course_rel_user', [
            'user_id' => $user, 'session_id' => $session, 'c_id' => $course, 'status' => $status,
            'visibility' => 1, 'legal_agreement' => 0, 'progress' => 0,
        ]);
    }

    private function onUrl(int $user, int $url): void
    {
        $this->conn()->executeStatement('DELETE FROM access_url_rel_user WHERE user_id = ?', [$user]);
        $this->conn()->insert('access_url_rel_user', ['user_id' => $user, 'access_url_id' => $url]);
    }

    private function named(string $username, string $first, string $last): int
    {
        $id = (int) $this->createUser($username)->getId();
        $this->conn()->update('user', ['firstname' => $first, 'lastname' => $last], ['id' => $id]);
        $this->getEntityManager()->clear();

        return $id;
    }

    public function testTitlesExistOnlyForACourseOfTheSession(): void
    {
        $c1 = (int) $this->createCourse('w4c-title-c1')->getId();
        $c2 = (int) $this->createCourse('w4c-title-c2')->getId();
        $s1 = (int) $this->createSession('w4c-title-s1')->getId();
        $s2 = (int) $this->createSession('w4c-title-s2')->getId();
        $this->addCourse($s1, $c1);

        self::assertSame(['w4c-title-s1', 'w4c-title-c1'], SessionManager::getSessionAndCourseTitles($s1, $c1));
        // The course is in another session, or in none: the page redirects to the course list.
        self::assertNull(SessionManager::getSessionAndCourseTitles($s2, $c1));
        self::assertNull(SessionManager::getSessionAndCourseTitles($s1, $c2));
        self::assertNull(SessionManager::getSessionAndCourseTitles($s1 + 1000000, $c1));
    }

    public function testStatusesAreOfTheUserInThatCourseAndSessionOnly(): void
    {
        $c1 = (int) $this->createCourse('w4c-st-c1')->getId();
        $c2 = (int) $this->createCourse('w4c-st-c2')->getId();
        $s1 = (int) $this->createSession('w4c-st-s1')->getId();
        $s2 = (int) $this->createSession('w4c-st-s2')->getId();
        $u = (int) $this->createUser('w4c-st-u')->getId();
        $v = (int) $this->createUser('w4c-st-v')->getId();

        $this->subscribe($u, $s1, $c1, 0);
        $this->subscribe($u, $s1, $c1, 2);
        $this->subscribe($u, $s1, $c2, 2);
        $this->subscribe($u, $s2, $c1, 0);
        $this->subscribe($v, $s1, $c1, 0);

        $statuses = SessionManager::getUserStatusesInCourseSession($s1, $c1, $u);
        sort($statuses);
        self::assertSame([0, 2], $statuses);
        self::assertSame([2], SessionManager::getUserStatusesInCourseSession($s1, $c2, $u));
        self::assertSame([0], SessionManager::getUserStatusesInCourseSession($s2, $c1, $u));
        self::assertSame([], SessionManager::getUserStatusesInCourseSession($s2, $c2, $u));
        self::assertSame([], SessionManager::getUserStatusesInCourseSession($s1, $c1, $u + 1000000));
    }

    public function testUsersPageKeepsLearnersAndCoachesOfTheUrlOnceEachWithTheHighestStatus(): void
    {
        $c1 = (int) $this->createCourse('w4c-pg-c1')->getId();
        $c2 = (int) $this->createCourse('w4c-pg-c2')->getId();
        $s1 = (int) $this->createSession('w4c-pg-s1')->getId();
        $s2 = (int) $this->createSession('w4c-pg-s2')->getId();
        $anna = $this->named('w4c-pg-anna', 'Anna', 'Zed');
        $bob = $this->named('w4c-pg-bob', 'Bob', 'Yan');
        $cara = $this->named('w4c-pg-cara', 'Cara', 'Xu');
        $dan = $this->named('w4c-pg-dan', 'Dan', 'Wu');
        $eve = $this->named('w4c-pg-eve', 'Eve', 'Vo');
        $other = $this->named('w4c-pg-other', 'Olga', 'Ut');
        $none = $this->named('w4c-pg-none', 'Nina', 'Ta');

        $this->subscribe($anna, $s1, $c1, 0);
        $this->subscribe($anna, $s1, $c1, 2);          // both: shows once, as coach
        $this->subscribe($bob, $s1, $c1, 0);
        $this->subscribe($cara, $s1, $c1, 2);
        $this->subscribe($dan, $s1, $c2, 0);           // other course
        $this->subscribe($eve, $s2, $c1, 0);           // other session
        $this->subscribe($other, $s1, $c1, 0);         // on another access url
        $this->subscribe($none, $s1, $c1, 1);          // status neither learner nor coach
        foreach ([$anna, $bob, $cara, $dan, $eve, $none] as $user) {
            $this->onUrl($user, 1);
        }
        $otherUrl = (new AccessUrl())
            ->setUrl('https://w4c-'.uniqid().'.example.org/')
            ->setActive(1)
            ->setCreator($this->getAdmin())
            ->setSuperior($this->getAccessUrl())
        ;
        self::getContainer()->get(AccessUrlRepository::class)->create($otherUrl);
        $otherUrl = (int) $otherUrl->getId();
        $this->onUrl($other, $otherUrl);

        $rows = SessionManager::getCourseSessionUsersPage($s1, $c1, 1, 'lastname', false, 20, 0);
        self::assertSame(['Anna', 'Bob', 'Cara'], array_column(array_reverse($rows), 'firstname'));
        self::assertSame([2, 0, 2], array_column(array_reverse($rows), 'course_status'));
        self::assertSame(['w4c-pg-anna', 'w4c-pg-bob', 'w4c-pg-cara'], array_column(array_reverse($rows), 'username'));
        self::assertSame([$cara, $bob, $anna], array_column($rows, 'user_id'));
        self::assertSame([$other], array_column(SessionManager::getCourseSessionUsersPage($s1, $c1, $otherUrl, 'lastname', false, 20, 0), 'user_id'));
    }

    public function testUsersPageSortsAndPaginates(): void
    {
        $c1 = (int) $this->createCourse('w4c-so-c1')->getId();
        $s1 = (int) $this->createSession('w4c-so-s1')->getId();
        $ana = $this->named('w4c-so-3', 'Ana', 'Zed');
        $bea = $this->named('w4c-so-1', 'Bea', 'Yan');
        $cy = $this->named('w4c-so-2', 'Cy', 'Xu');
        $this->subscribe($ana, $s1, $c1, 2);
        $this->subscribe($bea, $s1, $c1, 0);
        $this->subscribe($cy, $s1, $c1, 0);
        $this->subscribe($cy, $s1, $c1, 2);
        foreach ([$ana, $bea, $cy] as $user) {
            $this->onUrl($user, 1);
        }
        $page = static fn (string $sort, bool $desc, int $limit = 20, int $from = 0): array => array_column(
            SessionManager::getCourseSessionUsersPage($s1, $c1, 1, $sort, $desc, $limit, $from),
            'user_id'
        );

        self::assertSame([$cy, $bea, $ana], $page('lastname', false));
        self::assertSame([$ana, $bea, $cy], $page('lastname', true));
        self::assertSame([$ana, $bea, $cy], $page('firstname', false));
        self::assertSame([$cy, $bea, $ana], $page('firstname', true));
        // username w4c-so-1 (Bea), -2 (Cy), -3 (Ana)
        self::assertSame([$bea, $cy, $ana], $page('username', false));
        self::assertSame([$ana, $cy, $bea], $page('username', true));
        // status: the highest one of each user (Cy is learner and coach): learners first, then coaches by last name
        self::assertSame([$bea, $cy, $ana], $page('status', false));
        self::assertSame([$ana, $cy, $bea], $page('status', true));
        // An unknown sort falls back to the last name.
        self::assertSame([$cy, $bea, $ana], $page('whatever', false));
        // Pages: the page asks for limit + 1 rows to know whether a next page exists.
        self::assertSame([$cy, $bea], $page('lastname', false, 2, 0));
        self::assertSame([$ana], $page('lastname', false, 2, 2));
        self::assertSame([], $page('lastname', false, 2, 3));
    }
}
