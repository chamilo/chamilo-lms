<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\AccessUrlRelSession;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use SessionManager;

/**
 * Reports use this list to decide which sessions a user may open, so it must hold the ids of the
 * sessions, and nothing when the user follows none.
 */
final class SessionsFollowedByUserTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testAUserWithoutSessionsFollowsNone(): void
    {
        $this->startLegacyServices();
        $this->createSession('Followed other '.uniqid());
        $user = $this->createUser('followed_none_'.uniqid());

        $this->assertSame([], SessionManager::getSessionsFollowedByUser($user->getId(), SESSIONADMIN));
    }

    public function testTheListIsIndexedByTheSessionId(): void
    {
        $this->startLegacyServices();
        $em = $this->getEntityManager();
        $admin = $this->createUser('followed_admin_'.uniqid(), '', '', 'ROLE_SESSION_MANAGER');

        // Burn one id of the URL relation, so that it cannot match the id of the session.
        $gap = $this->createSession('Followed gap '.uniqid());
        $gapRelation = $em->getRepository(AccessUrlRelSession::class)->findOneBy(['session' => $gap]);
        $em->persist((new AccessUrlRelSession())->setSession($gap)->setUrl($gapRelation->getUrl()));
        $em->flush();

        $session = $this->createSession('Followed own '.uniqid());
        $session->addSessionAdmin($admin);
        $em->flush();

        $relation = $em->getRepository(AccessUrlRelSession::class)->findOneBy(['session' => $session]);
        $this->assertNotSame($session->getId(), $relation?->getId());

        $sessions = SessionManager::getSessionsFollowedByUser($admin->getId(), SESSIONADMIN);

        $this->assertSame([$session->getId()], array_keys($sessions));
        $this->assertSame($session->getId(), (int) $sessions[$session->getId()]['id']);
    }

    private function startLegacyServices(): void
    {
        $container = self::getContainer();
        Container::$container = $container;
        Container::setLegacyServices($container);
    }
}
