<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use Display;
use Notification;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * The legacy profile page is gone: the links that legacy code builds must open the account edition page.
 */
final class ProfileEditionLinkTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    protected function setUp(): void
    {
        parent::setUp();
        $httpSession = new HttpSession(new MockArraySessionStorage());
        $request = Request::create('/');
        $request->setSession($httpSession);
        self::getContainer()->get('request_stack')->push($request);
        Container::setContainer(self::getContainer());
        Container::setSession($httpSession);
        Container::setRequest($request);
        Database::setManager($this->getEntityManager());
        Database::setConnection($this->getEntityManager()->getConnection());
    }

    public function testNotificationMailLinksToTheAccountEditionPage(): void
    {
        $content = (new Notification())->formatContent(0, 'Hello', [], 'en_US', 'https://portal.example.org/');

        $this->assertStringContainsString('href="https://portal.example.org/account/edit"', $content);
    }

    public function testUserAndAdministratorGetDifferentEditionPages(): void
    {
        $this->assertStringEndsWith('/account/edit', Display::getProfileEditionLink(5));
        $this->assertStringEndsWith('/admin/user-edit/5', Display::getProfileEditionLink(5, true));
    }
}
