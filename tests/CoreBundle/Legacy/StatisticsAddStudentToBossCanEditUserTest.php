<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserAuthSource;
use Chamilo\CoreBundle\Helpers\AccessUrlScopeHelper;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Follow-up to legacy-ajax-06/07's add_student_to_boss fix: the first version scoped both ends of
 * the relationship with AccessUrlScopeHelper::isUserManaged(), which only checks "does this id sit
 * on a URL I manage" -- too loose for a write that replaces the student's own boss list. The action
 * now uses AccessUrlScopeHelper::canEditUser() instead, the same rule UserVoter::EDIT applies
 * elsewhere. canEditUser()'s own rules are already unit-tested by AccessUrlScopeHelperTest; this
 * test proves the one scenario the two checks actually disagree on, in context: a target who is a
 * ROLE_GLOBAL_ADMIN in the actor's own managed subtree. isUserManaged() alone would allow acting on
 * them; canEditUser() correctly still denies it, because only an unrestricted admin may edit
 * another ROLE_GLOBAL_ADMIN.
 */
final class StatisticsAddStudentToBossCanEditUserTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testIsUserManagedAllowsButCanEditUserDeniesActingOnAnotherGlobalAdminInTheSameSubtree(): void
    {
        self::createClient();

        $childUrl = $this->createChildAccessUrl();
        $actor = $this->createUserOnUrl('stats_boss_actor_zzcanary', $childUrl, 'ROLE_GLOBAL_ADMIN');
        $target = $this->createUserOnUrl('stats_boss_target_admin_zzcanary', $childUrl, 'ROLE_GLOBAL_ADMIN');

        /** @var AccessUrlScopeHelper $scopeHelper */
        $scopeHelper = self::getContainer()->get(AccessUrlScopeHelper::class);

        // Same managed subtree: the looser check used by the first version of this fix would say yes.
        $this->assertTrue(
            $scopeHelper->isUserManaged($actor, (int) $target->getId()),
            'the target must share the actor\'s managed subtree for this scenario to be meaningful'
        );

        // add_student_to_boss now calls canEditUser() instead, which must still deny this: only an
        // unrestricted admin may edit another ROLE_GLOBAL_ADMIN, and $actor is only subtree-scoped.
        $this->assertFalse(
            $scopeHelper->canEditUser($actor, $target),
            'a subtree-scoped admin must not be able to assign/replace the boss list of another ROLE_GLOBAL_ADMIN'
        );
    }

    private function createChildAccessUrl(): AccessUrl
    {
        /** @var AccessUrlRepository $urlRepo */
        $urlRepo = self::getContainer()->get(AccessUrlRepository::class);

        $child = (new AccessUrl())
            ->setUrl('https://stats-boss-subtree-'.uniqid().'.example.org/')
            ->setActive(1)
            ->setCreator($this->getAdmin())
            ->setSuperior($this->getAccessUrl())
        ;
        $urlRepo->create($child);

        return $child;
    }

    private function createUserOnUrl(string $username, AccessUrl $url, string $role): User
    {
        /** @var UserRepository $repo */
        $repo = self::getContainer()->get(UserRepository::class);

        $user = $repo->createUser()
            ->setLastname($username)
            ->setFirstname($username)
            ->setUsername($username)
            ->setStatus(1)
            ->setPlainPassword($username)
            ->setEmail($username.'@example.com')
            ->setCreator($this->getAdmin())
            ->setCurrentUrl($url)
            ->addAuthSourceByAuthentication(UserAuthSource::PLATFORM, $url)
            ->addRole($role)
        ;
        $repo->updateUser($user);

        return $user;
    }
}
