<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Helpers;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * The administration pages that call legacy writers refuse to work for a user or a URL other than the legacy one.
 */
final class AccessUrlHelperLegacyContextTest extends KernelTestCase
{
    use ChamiloTestTrait;

    public function testTheSessionMustHoldTheSameUserAndUrl(): void
    {
        self::bootKernel();
        $helper = self::getContainer()->get(AccessUrlHelper::class);
        $user = $this->createUser('legacy_context');
        $url = $this->getAccessUrl();

        $this->assertFalse($helper->isLegacyContextOf($user, $url), 'There is no request.');

        $request = Request::create('/');
        self::getContainer()->get('request_stack')->push($request);
        $this->assertFalse($helper->isLegacyContextOf($user, $url), 'There is no session.');

        $session = new Session(new MockArraySessionStorage());
        $request->setSession($session);
        $this->assertFalse($helper->isLegacyContextOf($user, $url), 'The session has no user.');

        $session->set('_user', ['id' => $this->getAdmin()->getId()]);
        $this->assertFalse($helper->isLegacyContextOf($user, $url), 'The session is of another user.');

        $session->set('_user', ['id' => $user->getId()]);
        $this->assertTrue($helper->isLegacyContextOf($user, $url));
        $this->assertFalse($helper->isLegacyContextOf($user, (new AccessUrl())->setUrl('https://other.example.org/')));
    }
}
