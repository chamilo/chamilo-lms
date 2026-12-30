<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use PHPUnit\Framework\TestCase;

/**
 * legacy-ajax-06: six legacy AJAX actions used to mutate data on a plain GET request, with no CSRF
 * token of their own and (for five of them) no HTTP-method restriction either -- a top-level
 * navigation to a crafted link was enough to trigger the write. Each now either requires POST (so
 * CsrfProtectionListener's own Sec-Fetch-Site/Origin/Referer check actually applies, the same fix
 * already used for message.ajax.php's send_message/send_invitation) or, for skill.ajax.php, reuses
 * that file's own existing Security::check_token('get') pattern (its 'add' action already uses it).
 *
 * These are source-pin characterization tests, matching the style already used in this directory
 * for other legacy ajax.php guards (ModelAjaxPaginationTripwireTest, SkillsImportCsrfPinTest):
 * bootstrapping a full request/session per legacy ajax.php file is unnecessary ceremony for proving
 * a guard is present, in the right place, and does not remove the legitimate write it gates.
 */
final class LegacyAjaxGetCsrfGuardsTest extends TestCase
{
    public function testAddStudentToBossRequiresPost(): void
    {
        $source = $this->source('statistics.ajax.php');

        $guard = strpos($source, "case 'add_student_to_boss':");
        $this->assertNotFalse($guard);

        $methodCheck = strpos($source, "if ('POST' !== (\$_SERVER['REQUEST_METHOD'] ?? '')) {", $guard);
        $write = strpos($source, 'UserManager::subscribeUserToBossList(', $guard);

        $this->assertNotFalse($methodCheck, 'add_student_to_boss must require POST');
        $this->assertNotFalse($write, 'add_student_to_boss must still subscribe the student to the boss on POST');
        $this->assertGreaterThan($guard, $methodCheck);
        $this->assertLessThan($write, $methodCheck, 'the POST guard must run before the subscription write');
    }

    public function testDeleteSkillRequiresTheSessionToken(): void
    {
        $source = $this->source('skill.ajax.php');

        $guard = strpos($source, "case 'delete_skill':");
        $this->assertNotFalse($guard);

        $tokenCheck = strpos($source, "if (false === Security::check_token('get')) {", $guard);
        $write = strpos($source, '$skill->delete(', $guard);

        $this->assertNotFalse($tokenCheck, "delete_skill must check the session token, like this file's own 'add' action does");
        $this->assertNotFalse($write, 'delete_skill must still delete the skill once the token is valid');
        $this->assertGreaterThan($guard, $tokenCheck);
        $this->assertLessThan($write, $tokenCheck, 'the token guard must run before the delete');
    }

    public function testDeleteUserInUsergroupRequiresPost(): void
    {
        $source = $this->source('usergroup.ajax.php');

        $guard = strpos($source, "case 'delete_user_in_usergroup':");
        $this->assertNotFalse($guard);

        $methodCheck = strpos($source, "if ('POST' !== (\$_SERVER['REQUEST_METHOD'] ?? '')) {", $guard);
        $write = strpos($source, '$userGroup->delete_user_rel_group(', $guard);

        $this->assertNotFalse($methodCheck, 'delete_user_in_usergroup must require POST');
        $this->assertNotFalse($write, 'delete_user_in_usergroup must still remove the user from the class on POST');
        $this->assertGreaterThan($guard, $methodCheck);
        $this->assertLessThan($write, $methodCheck, 'the POST guard must run before the delete');
    }

    public function testUpdateChangeableSettingRequiresPost(): void
    {
        $source = $this->source('admin.ajax.php');

        $guard = strpos($source, "case 'update_changeable_setting':");
        $this->assertNotFalse($guard);

        $methodCheck = strpos($source, "if ('POST' !== (\$_SERVER['REQUEST_METHOD'] ?? '')) {", $guard);
        $write = strpos($source, 'api_set_setting_simple(', $guard);

        $this->assertNotFalse($methodCheck, 'update_changeable_setting must require POST');
        $this->assertNotFalse($write, 'update_changeable_setting must still update the setting on POST');
        $this->assertGreaterThan($guard, $methodCheck);
        $this->assertLessThan($write, $methodCheck, 'the POST guard must run before the setting is written');
    }

    public function testGenerateApiKeyRequiresPost(): void
    {
        $source = $this->source('user_manager.ajax.php');

        $guard = strpos($source, "case 'generate_api_key':");
        $this->assertNotFalse($guard);

        $methodCheck = strpos($source, "if ('POST' !== (\$_SERVER['REQUEST_METHOD'] ?? '')) {", $guard);
        $write = strpos($source, 'UserManager::update_api_key(', $guard);

        $this->assertNotFalse($methodCheck, 'generate_api_key must require POST, matching how profile.php already calls it');
        $this->assertNotFalse($write, 'generate_api_key must still rotate the current user\'s own API key on POST');
        $this->assertGreaterThan($guard, $methodCheck);
        $this->assertLessThan($write, $methodCheck, 'the POST guard must run before the key is regenerated');
    }

    /**
     * Not a new fix: send_invitation's own POST guard already landed as part of the upstream
     * GHSA-wwf5-6rr6-f2mm commit (1d7a9929fe6). Pinned here only so a future change to this file
     * cannot silently drop it alongside the five guards added above.
     */
    public function testSendInvitationAlreadyRequiresPost(): void
    {
        $source = $this->source('message.ajax.php');

        $guard = strpos($source, "case 'send_invitation':");
        $this->assertNotFalse($guard);

        $methodCheck = strpos($source, "if ('POST' !== (\$_SERVER['REQUEST_METHOD'] ?? '')) {", $guard);
        $this->assertNotFalse($methodCheck);
        $this->assertGreaterThan($guard, $methodCheck);
    }

    private function source(string $file): string
    {
        return (string) file_get_contents(__DIR__.'/../../../public/main/inc/ajax/'.$file);
    }
}
