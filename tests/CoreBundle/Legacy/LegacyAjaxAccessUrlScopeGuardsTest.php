<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use PHPUnit\Framework\TestCase;

/**
 * legacy-ajax-07 (#2, #3, #9): several session-admin actions in session.ajax.php and
 * statistics.ajax.php trusted a request's session_id/user_id/URL list with no check that the
 * requesting admin actually manages that session, that user, or that access URL -- an admin of one
 * portal (or a session admin not granted "manage all sessions") could read, and in one case act on,
 * another portal's or another admin's data. Each now routes through the one authorization engine
 * already used for exactly this (AccessUrlScopeHelper, SessionManager::canManageSessionId(), both
 * already covered on their own by AccessUrlScopeHelperTest and SessionAccessHelper's own tests) --
 * these are wiring-level pins confirming each ajax action actually calls it, in the right place,
 * matching this directory's existing style for legacy ajax.php guards.
 */
final class LegacyAjaxAccessUrlScopeGuardsTest extends TestCase
{
    public function testSessionInfoRequiresCanManageSessionId(): void
    {
        $source = $this->source('session.ajax.php');

        $case = strpos($source, "case 'session_info':");
        $this->assertNotFalse($case);

        $sessionIdRead = strpos($source, "\$sessionId = \$_GET['session_id'] ?? '';", $case);
        $guard = strpos($source, 'SessionManager::canManageSessionId((int) $sessionId)', $case);
        $read = strpos($source, 'api_get_session_info($sessionId)', $case);

        $this->assertNotFalse($sessionIdRead);
        $this->assertNotFalse($guard, 'session_info must check canManageSessionId() for the requested session');
        $this->assertNotFalse($read);
        $this->assertLessThan($guard, $sessionIdRead);
        $this->assertLessThan($read, $guard, 'the scope check must run before the session info is read');
    }

    public function testGetUserSessionsRequiresTheTargetUserToBeManaged(): void
    {
        $source = $this->source('session.ajax.php');

        $case = strpos($source, "case 'get_user_sessions':");
        $this->assertNotFalse($case);

        $guard = strpos($source, 'isUserManaged($currentUserEntity, $user_id)', $case);
        $sessionFilter = strpos($source, 'SessionManager::canManageSessionId((int) $session_item[\'session_id\'])', $case);
        $read = strpos($source, 'SessionManager::get_sessions_by_user($user_id, true)', $case);

        $this->assertNotFalse($guard, 'get_user_sessions must check AccessUrlScopeHelper::isUserManaged() for the target user');
        $this->assertNotFalse($sessionFilter, 'get_user_sessions must also keep filtering sessions a session admin may not manage');
        $this->assertNotFalse($read);
        $this->assertLessThan($read, $guard, 'the user-scope check must run before the sessions are even fetched');
    }

    public function testGetUserSessionScopesTheUrlListToWhatTheAdminManages(): void
    {
        $source = $this->source('statistics.ajax.php');

        $case = strpos($source, "case 'get_user_session':");
        $this->assertNotFalse($case);

        $urlList = strpos($source, 'Container::getAccessUrlRepository()->findAll($order)', $case);
        $guard = strpos($source, 'isUrlManaged($currentUserEntity, (int) $url->getId())', $case);
        $loop = strpos($source, 'foreach ($urlList as $url) {', $case);

        $this->assertNotFalse($urlList);
        $this->assertNotFalse($guard, 'get_user_session must filter $urlList through AccessUrlScopeHelper::isUrlManaged()');
        $this->assertNotFalse($loop);
        $this->assertLessThan($guard, $urlList);
        $this->assertLessThan($loop, $guard, 'the URL list must be scoped before it is iterated');
    }

    public function testAddStudentToBossScopesBothEndsOfTheRelationship(): void
    {
        $source = $this->source('statistics.ajax.php');

        $case = strpos($source, "case 'add_student_to_boss':");
        $this->assertNotFalse($case);

        $bossManaged = strpos($source, 'canEditUser($currentUserEntity, $bossEntity)', $case);
        $studentManaged = strpos($source, 'canEditUser($currentUserEntity, $studentEntity)', $case);
        $write = strpos($source, 'UserManager::subscribeUserToBossList($studentId, [$bossId], true)', $case);
        $read = strpos($source, 'Statistics::getBossTable($bossId) : \'\'', $case);

        $this->assertNotFalse($bossManaged, 'add_student_to_boss must check the actor may edit the boss (canEditUser), not just "managed by id"');
        $this->assertNotFalse($studentManaged, 'add_student_to_boss must check the actor may edit the student (canEditUser), not just "managed by id"');
        $this->assertNotFalse($write);
        $this->assertNotFalse($read, 'the boss table must only be echoed when the boss is in scope');
        $this->assertLessThan($write, $bossManaged);
        $this->assertLessThan($write, $studentManaged);
    }

    private function source(string $file): string
    {
        return (string) file_get_contents(__DIR__.'/../../../public/main/inc/ajax/'.$file);
    }
}
