<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use UserManager;

/**
 * UserManager::getAdministratorRows(): the administrators listed (and exported) by my_space/admin.php.
 */
final class W22UserManagerAdministratorRowsTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    protected function setUp(): void
    {
        parent::setUp();
        $httpSession = new HttpSession(new MockArraySessionStorage());
        $request = new Request();
        $request->setSession($httpSession);
        self::getContainer()->get('request_stack')->push($request);
        Container::setContainer(self::getContainer());
        Container::setSession($httpSession);
        Container::setRequest($request);
        Database::setManager($this->getEntityManager());
        Database::setConnection($this->getEntityManager()->getConnection());
    }

    private function user(string $username, string $first, string $last, string $role): int
    {
        $id = (int) $this->createUser($username, '', '', $role)->getId();
        $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE user SET firstname = ?, lastname = ? WHERE id = ?',
            [$first, $last, $id]
        );

        return $id;
    }

    /**
     * @return int[] ids of the fixtures of the test, in the order of the listing
     */
    private function mine(bool $firstNameFirst, string $tag): array
    {
        $ids = [];
        foreach (UserManager::getAdministratorRows($firstNameFirst) as $row) {
            if (str_starts_with($row['firstname'], $tag) || str_starts_with($row['lastname'], $tag)) {
                $ids[] = (int) $row['user_id'];
            }
        }

        return $ids;
    }

    public function testAdministratorsAndGlobalAdministratorsAreListedAndOthersAreNot(): void
    {
        $admin = $this->user('w22adm-a', 'w22zz-first', 'w22aa-last', 'ROLE_ADMIN');
        $global = $this->user('w22adm-g', 'w22yy-first', 'w22bb-last', 'ROLE_GLOBAL_ADMIN');
        $this->user('w22adm-t', 'w22xx-first', 'w22cc-last', 'ROLE_TEACHER');
        $this->user('w22adm-s', 'w22ww-first', 'w22dd-last', 'ROLE_SESSION_MANAGER');

        $this->assertEqualsCanonicalizing([$admin, $global], $this->mine(true, 'w22'));
    }

    public function testTheOrderFollowsTheNameConvention(): void
    {
        $a = $this->user('w22ord-a', 'w22b-first', 'w22z-last', 'ROLE_ADMIN');
        $b = $this->user('w22ord-b', 'w22a-first', 'w22y-last', 'ROLE_ADMIN');

        $this->assertSame([$b, $a], $this->mine(true, 'w22'), 'first name first: ordered by first name');
        $this->assertSame([$b, $a], $this->mine(false, 'w22'), 'last name first: ordered by last name');

        $c = $this->user('w22ord-c', 'w22a-other', 'w22zz-last', 'ROLE_ADMIN');
        $this->assertSame([$b, $c, $a], $this->mine(true, 'w22'));
        $this->assertSame([$b, $a, $c], $this->mine(false, 'w22'));
    }

    public function testTheSecondSortKeyBreaksTies(): void
    {
        // Created in the reverse order of the expected result so the row ids cannot explain it.
        $y = $this->user('w22tie-y', 'w22same', 'w22y-last', 'ROLE_ADMIN');
        $x = $this->user('w22tie-x', 'w22same', 'w22x-last', 'ROLE_ADMIN');
        $q = $this->user('w22tie-q', 'w22q-first', 'w22samelast', 'ROLE_ADMIN');
        $p = $this->user('w22tie-p', 'w22p-first', 'w22samelast', 'ROLE_ADMIN');

        $this->assertSame([$p, $q, $x, $y], $this->mine(true, 'w22'));
        $this->assertSame([$p, $q, $x, $y], $this->mine(false, 'w22'));
    }

    public function testTheRowsHaveTheFourColumnsTheCsvExportReads(): void
    {
        $this->user('w22col-a', 'w22col', 'last', 'ROLE_ADMIN');

        $row = UserManager::getAdministratorRows(true)[0];

        $this->assertSame(['user_id', 'lastname', 'firstname', 'email'], array_keys($row));
    }
}
