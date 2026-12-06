<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\ChamiloTestTrait;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use UserManager;

/**
 * UserManager::getUsersToAssignToHrManager(): the list of users that can be assigned to a HR manager or a student
 * boss in admin/dashboard_add_users_to_user.php.
 */
final class W3aUsersToAssignToHrManagerTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private Connection $conn;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $httpSession = new HttpSession(new MockArraySessionStorage());
        Container::setSession($httpSession);
        $request = Request::create('/main/admin/dashboard_add_users_to_user.php');
        $request->setSession($httpSession);
        Container::setRequest($request);
        $this->conn = $container->get('doctrine')->getConnection();
        Container::getEntityManager()->clear();
    }

    private function tag(): string
    {
        return 'w3au'.substr(uniqid(), -7);
    }

    private function user(string $username, string $firstname, string $lastname, int $status = 1, int $active = 1): int
    {
        $id = (int) $this->createUser($username)->getId();
        $this->conn->executeStatement(
            'UPDATE user SET firstname = ?, lastname = ?, status = ?, active = ? WHERE id = ?',
            [$firstname, $lastname, $status, $active, $id]
        );

        return $id;
    }

    /**
     * @param array<string, string> $conditions
     */
    private function ids(string $firstLetters, ?int $urlId = null, array $assigned = [], array $conditions = [], int $manager = 0, int $anonymous = 0, int $current = 0, string $field = 'firstname'): array
    {
        $rows = UserManager::getUsersToAssignToHrManager(
            $manager,
            $anonymous,
            $current,
            $assigned,
            $urlId,
            $firstLetters,
            $field,
            $conditions
        );

        return array_map('intval', array_column($rows, 'user_id'));
    }

    private function urlId(int $userId): int
    {
        return (int) $this->conn->fetchOne('SELECT access_url_id FROM access_url_rel_user WHERE user_id = ?', [$userId]);
    }

    public function testManagerAnonymousCurrentUserAndAssignedUsersAreLeftOut(): void
    {
        $t = $this->tag();
        $manager = $this->user($t.'m', $t.'a', 'x');
        $anonymous = $this->user($t.'n', $t.'b', 'x');
        $current = $this->user($t.'c', $t.'c', 'x');
        $assigned = $this->user($t.'s', $t.'d', 'x');
        $free = $this->user($t.'f', $t.'e', 'x');

        $this->assertSame([$free], $this->ids($t, null, [$assigned], [], $manager, $anonymous, $current));
        $this->assertSame([$free], $this->ids($t, $this->urlId($free), [$assigned], [], $manager, $anonymous, $current));
    }

    public function testHrManagersSessionAdminsAndAnonymousStatusesAreLeftOut(): void
    {
        $t = $this->tag();
        $student = $this->user($t.'a', $t.'a', 'x', STUDENT);
        $teacher = $this->user($t.'b', $t.'b', 'x', COURSEMANAGER);
        $boss = $this->user($t.'c', $t.'c', 'x', STUDENT_BOSS);
        $this->user($t.'d', $t.'d', 'x', DRH);
        $this->user($t.'e', $t.'e', 'x', SESSIONADMIN);
        $this->user($t.'f', $t.'f', 'x', ANONYMOUS);

        $expected = [$student, $teacher, $boss];
        $this->assertSame($expected, $this->ids($t));
        $this->assertSame($expected, $this->ids($t, $this->urlId($student)));
    }

    public function testInactiveStatesAreFilteredDifferentlyOnASingleUrlAndOnMultipleUrls(): void
    {
        $t = $this->tag();
        $active = $this->user($t.'a', $t.'a', 'x');
        $inactive = $this->user($t.'b', $t.'b', 'x', 1, 0);
        $automatic = $this->user($t.'c', $t.'c', 'x', 1, -1);
        $deleted = $this->user($t.'d', $t.'d', 'x', 1, -2);
        $url = $this->urlId($active);

        // Legacy behaviour kept as is: a single URL leaves out the automatically inactivated users (-1) but lists the
        // soft-deleted ones (-2); multiple URLs do the opposite.
        $this->assertSame([$active, $inactive, $deleted], $this->ids($t));
        $this->assertSame([$active, $inactive, $automatic], $this->ids($t, $url));
    }

    public function testMultipleUrlsKeepOnlyTheUsersOfTheUrl(): void
    {
        $t = $this->tag();
        $in = $this->user($t.'a', $t.'a', 'x');
        $out = $this->user($t.'b', $t.'b', 'x');
        $url = $this->urlId($in);
        $this->conn->executeStatement('DELETE FROM access_url_rel_user WHERE user_id = ?', [$out]);

        $this->assertSame([$in], $this->ids($t, $url));
        $this->assertSame([$in, $out], $this->ids($t));
        $this->assertSame([], $this->ids($t, $url + 99999));
    }

    public function testTheFirstLettersAreSearchedInTheRequestedNameField(): void
    {
        $t = $this->tag();
        $a = $this->user($t.'a', $t.'-one', $t.'-zz');
        $b = $this->user($t.'b', $t.'-two', 'other');

        $this->assertSame([$a, $b], $this->ids($t, null, [], [], 0, 0, 0, 'firstname'));
        $this->assertSame([$a], $this->ids($t, null, [], [], 0, 0, 0, 'lastname'));
        $this->assertSame([$a], $this->ids($t, $this->urlId($a), [], [], 0, 0, 0, 'lastname'));
        // The first letters are a prefix, not a substring.
        $this->assertSame([], $this->ids('-one', null, [], [], 0, 0, 0, 'firstname'));
    }

    public function testTheAdvancedSearchConditionsAreAllRequiredAndMatchAnywhereInTheField(): void
    {
        $t = $this->tag();
        $a = $this->user($t.'a', $t.'first', 'zlastz');
        $b = $this->user($t.'b', $t.'second', 'zlastz');
        $this->conn->executeStatement("UPDATE user SET official_code = 'CODE-A', email = ? WHERE id = ?", [$t.'a@ex.test', $a]);
        $this->conn->executeStatement("UPDATE user SET official_code = 'CODE-B', email = ? WHERE id = ?", [$t.'b@ex.test', $b]);

        $this->assertSame([$a, $b], $this->ids($t, null, [], ['lastname' => 'last']));
        $this->assertSame([$a], $this->ids($t, null, [], ['lastname' => 'last', 'official_code' => 'DE-A']));
        $this->assertSame([$b], $this->ids($t, null, [], ['email' => 'b@ex']));
        $this->assertSame([$a], $this->ids($t, null, [], ['firstname' => 'irs']));
        $this->assertSame([$a], $this->ids($t, null, [], ['username' => $t.'a']));
        $this->assertSame([], $this->ids($t, null, [], ['lastname' => 'last', 'official_code' => 'nothing']));
        $this->assertSame([$b], $this->ids($t, $this->urlId($b), [], ['official_code' => 'CODE-B']));
    }

    public function testTheListIsOrderedByFirstName(): void
    {
        $t = $this->tag();
        $z = $this->user($t.'a', $t.'-zulu', 'x');
        $a = $this->user($t.'b', $t.'-alpha', 'x');
        $m = $this->user($t.'c', $t.'-mike', 'x');

        $this->assertSame([$a, $m, $z], $this->ids($t));
        $this->assertSame([$a, $m, $z], $this->ids($t, $this->urlId($a)));
        $rows = UserManager::getUsersToAssignToHrManager(0, 0, 0, [], null, $t, 'firstname', []);
        $this->assertSame(['user_id', 'username', 'lastname', 'firstname'], array_keys($rows[0]));
    }

    public function testQuotesInTheSearchTextDoNotBreakTheQuery(): void
    {
        $t = $this->tag();
        $this->user($t.'a', $t.'a', 'x');

        $this->assertSame([], $this->ids("x' OR '1'='1"));
        $this->assertSame([], $this->ids($t, null, [], ['lastname' => "x' OR '1'='1"]));
    }
}
