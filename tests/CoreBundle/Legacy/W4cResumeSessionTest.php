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
 * user/resume_session.php: the list of students (SessionManager::getSessionStudentsWithAccessUrl) and the
 * hardening of its data-changing actions.
 */
final class W4cResumeSessionTest extends AbstractApiTest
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

    private function student(string $username, string $first, string $last, ?int $url, int $active = 1): int
    {
        $id = (int) $this->createUser($username)->getId();
        $this->conn()->update('user', ['firstname' => $first, 'lastname' => $last, 'active' => $active], ['id' => $id]);
        $this->conn()->executeStatement('DELETE FROM access_url_rel_user WHERE user_id = ?', [$id]);
        if (null !== $url) {
            $this->conn()->insert('access_url_rel_user', ['user_id' => $id, 'access_url_id' => $url]);
        }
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

    public function testTheStudentsOfOneSessionAreListedInTheOrderOfTheNames(): void
    {
        $s1 = (int) $this->createSession('w4c-res-1')->getId();
        $s2 = (int) $this->createSession('w4c-res-2')->getId();
        $a = $this->student('w4cr-a', 'Zed', 'Aaa', 1);
        $b = $this->student('w4cr-b', 'Yan', 'Bbb', 1);
        $coach = $this->student('w4cr-c', 'Xia', 'Ccc', 1);
        $deleted = $this->student('w4cr-d', 'Wu', 'Ddd', 1, -2);
        $elsewhere = $this->student('w4cr-e', 'Vo', 'Eee', 1);
        foreach ([$a, $b, $deleted] as $user) {
            $this->enrol($user, $s1);
        }
        $this->enrol($coach, $s1, 3);
        $this->enrol($elsewhere, $s2);

        $byLast = SessionManager::getSessionStudentsWithAccessUrl($s1, null, false);
        self::assertSame([$a, $b], array_column($byLast, 'user_id'));
        self::assertSame([$b, $a], array_column(SessionManager::getSessionStudentsWithAccessUrl($s1, null, true), 'user_id'));
        self::assertSame(
            ['user_id' => $a, 'lastname' => 'Aaa', 'firstname' => 'Zed', 'username' => 'w4cr-a', 'in_url' => true],
            $byLast[0]
        );
        self::assertSame([], SessionManager::getSessionStudentsWithAccessUrl($s1 + 1000000, null, false));
    }

    public function testWithSeveralUrlsAStudentOfNoUrlIsListedFlaggedAndOnesOfOtherUrlsAreNot(): void
    {
        $session = (int) $this->createSession('w4c-res-u')->getId();
        $mine = $this->student('w4cu-a', 'Ann', 'Aaa', 1);
        $none = $this->student('w4cu-b', 'Bob', 'Bbb', null);
        $other = $this->student('w4cu-c', 'Cy', 'Ccc', 1);
        $both = $this->student('w4cu-d', 'Di', 'Ddd', 1);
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
        $this->conn()->insert('access_url_rel_user', ['user_id' => $both, 'access_url_id' => $otherUrlId]);
        foreach ([$mine, $none, $other, $both] as $user) {
            $this->enrol($user, $session);
        }

        $rows = SessionManager::getSessionStudentsWithAccessUrl($session, 1, false);

        self::assertSame([$mine, $none, $both], array_column($rows, 'user_id'));
        self::assertSame([true, false, true], array_column($rows, 'in_url'));
    }

    public function testTheActionsArePostFormsWithTheTokenAndNoRawQueryIsLeft(): void
    {
        $source = (string) file_get_contents(__DIR__.'/../../../public/main/user/resume_session.php');

        self::assertStringContainsString("\$_POST['action']", $source);
        self::assertStringNotContainsString("\$_GET['action']", $source);
        self::assertStringNotContainsString("\$_GET['user']", $source);
        self::assertStringContainsString("Security::check_token('post')", $source);
        self::assertStringNotContainsString("Security::check_token('get')", $source);
        // No more state-changing link: no action in a query string.
        self::assertStringNotContainsString('action=delete', $source);
        self::assertStringNotContainsString('action=add_user_to_url', $source);
        self::assertStringContainsString('name="sec_token"', $source);
        // The class table of 1.11 does not exist any more.
        self::assertStringNotContainsString('session_rel_class', $source);
        self::assertStringNotContainsString('SESSION_CLASS', $source);
        self::assertStringNotContainsString('Database::query', $source);
        self::assertStringNotContainsString('Database::get_main_table', $source);
        // The role of the visitor is still required to give a user access to the URL.
        self::assertMatchesRegularExpression(
            "/case 'add_user_to_url':\\s*\\/\\/[^\n]*\n\\s*if \\(!api_is_platform_admin\\(\\)\\) \\{\\s*api_not_allowed\\(true\\);/",
            $source
        );
    }

    public function testTheTutorSubscriptionFormCarriesAndChecksTheToken(): void
    {
        $source = (string) file_get_contents(__DIR__.'/../../../public/main/user/add_users_to_session.php');

        self::assertStringContainsString("Security::check_token('post')", $source);
        self::assertStringContainsString('name="sec_token"', $source);
        self::assertLessThan(
            (int) strpos($source, 'SessionManager::subscribeUsersToSession('),
            (int) strpos($source, "Security::check_token('post')"),
            'the token is checked before the users are subscribed'
        );
        self::assertStringNotContainsString('Database::query', $source);
        self::assertStringNotContainsString('Database::get_main_table', $source);
    }
}
