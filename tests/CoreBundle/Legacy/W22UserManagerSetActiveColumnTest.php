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
 * UserManager::setActiveColumn(): the plain update of the active column done by the active_user action of
 * inc/ajax/user_manager.ajax.php (the log event and the e-mail stay in the page).
 */
final class W22UserManagerSetActiveColumnTest extends AbstractApiTest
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

    private function active(int $userId): int
    {
        return (int) $this->getEntityManager()->getConnection()->fetchOne('SELECT active FROM user WHERE id = ?', [$userId]);
    }

    public function testOnlyTheGivenUserChangesAndTheValueIsStoredAsGiven(): void
    {
        $a = (int) $this->createUser('w22act-a')->getId();
        $b = (int) $this->createUser('w22act-b')->getId();
        $this->assertSame(1, $this->active($a));

        UserManager::setActiveColumn($a, 0);
        $this->assertSame(0, $this->active($a));
        $this->assertSame(1, $this->active($b));

        UserManager::setActiveColumn($a, 1);
        $this->assertSame(1, $this->active($a));

        UserManager::setActiveColumn($a, -1);
        $this->assertSame(-1, $this->active($a));
    }

    public function testAnUnknownUserChangesNothing(): void
    {
        $a = (int) $this->createUser('w22act-c')->getId();

        UserManager::setActiveColumn($a + 99999, 0);

        $this->assertSame(1, $this->active($a));
    }
}
