<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use UserManager;

/**
 * legacy-ajax-07 #6: user_manager.ajax.php?a=get_user_like let an HRM search over every platform
 * user, not just the users they actually follow (UserRelUser RRHH relation) -- a platform admin
 * still searches everyone, but an HRM is now scoped to UserManager::get_users_followed_by_drh().
 */
final class UserManagerGetUserLikeHrmScopeTest extends WebTestCase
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

    public function testSourceScopesNonAdminsToFollowedUsersOnly(): void
    {
        $source = (string) file_get_contents(__DIR__.'/../../../public/main/inc/ajax/user_manager.ajax.php');

        $case = strpos($source, "case 'get_user_like':");
        $this->assertNotFalse($case);

        $adminCheck = strpos($source, 'if (!api_is_platform_admin()) {', $case);
        $followedCall = strpos($source, 'UserManager::get_users_followed_by_drh(api_get_user_id(), 0, true)', $case);
        $emptyGuard = strpos($source, 'if (empty($onlyThisUserList)) {', $case);
        $search = strpos($source, "UserManager::getUserListLike(\$conditions, [], false, 'OR', \$onlyThisUserList)", $case);

        $this->assertNotFalse($adminCheck);
        $this->assertNotFalse($followedCall, 'get_user_like must fetch the HRM\'s own followed-user ids');
        $this->assertNotFalse($emptyGuard, 'an HRM following nobody must get an empty result, not an unrestricted search');
        $this->assertNotFalse($search);
        $this->assertLessThan($followedCall, $adminCheck);
        $this->assertLessThan($search, $followedCall);
    }

    public function testHrmSearchOnlyMatchesAFollowedUser(): void
    {
        $hrm = $this->createUser('hrm_scope_hrm', '', '', 'ROLE_HR_MANAGER');
        $followed = $this->createUser('hrm_scope_followed_zzcanary');
        $stranger = $this->createUser('hrm_scope_stranger_zzcanary');

        $this->relateAsHrm($hrm, $followed);

        $onlyFollowed = array_map('intval', array_keys(UserManager::get_users_followed_by_drh((int) $hrm->getId(), 0, true)));

        $this->assertContains((int) $followed->getId(), $onlyFollowed);
        $this->assertNotContains((int) $stranger->getId(), $onlyFollowed);

        $results = UserManager::getUserListLike(['username' => 'hrm_scope'], [], true, 'OR', $onlyFollowed);
        $resultIds = array_column($results, 'id');

        $this->assertContains((int) $followed->getId(), $resultIds);
        $this->assertNotContains((int) $stranger->getId(), $resultIds, 'a user the HRM does not follow must not appear in their search results');
    }

    private function relateAsHrm(User $hrm, User $followed): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(
            'INSERT INTO user_rel_user (user_id, friend_user_id, relation_type, created_at, updated_at) VALUES (?, ?, ?, NOW(), NOW())',
            [(int) $followed->getId(), (int) $hrm->getId(), 7]
        );
    }
}
