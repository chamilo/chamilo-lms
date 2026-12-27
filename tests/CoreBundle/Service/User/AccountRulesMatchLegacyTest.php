<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Service\User;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\AccessUrlScopeHelper;
use Chamilo\CoreBundle\Helpers\FormatHelper;
use Chamilo\CoreBundle\Security\PasswordPolicyValidator;
use Chamilo\CoreBundle\Service\User\UserRoleOptions;
use Chamilo\CourseBundle\Component\CourseCopy\CourseArchiver;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * The rules about accounts used in src give what the api_*() functions they replaced give in the legacy pages.
 */
final class AccountRulesMatchLegacyTest extends WebTestCase
{
    use ChamiloTestTrait;

    protected function setUp(): void
    {
        self::createClient();
        Container::setContainer(self::getContainer());
        Container::setSession(new Session(new MockArraySessionStorage()));
    }

    public function testRoles(): void
    {
        foreach (['student', ' Teacher ', 'ROLE_HR', 'GLOBAL_ADMIN', 'role_admin', 'custom'] as $code) {
            $this->assertSame(api_normalize_role_code($code), UserRoleOptions::normalizeRole($code));
        }
        foreach ([[], ['student', 'teacher'], ['ROLE_HR', 'ROLE_STUDENT'], ['INVITEE'], ['ROLE_STUDENT_BOSS'], ['SESSION_MANAGER'], ['custom'], ['ADMIN', 'HR']] as $roles) {
            $this->assertSame(api_status_from_roles($roles), UserRoleOptions::getStatusFromRoles($roles));
        }

        $options = self::getContainer()->get(UserRoleOptions::class);
        $this->assertSame(api_get_roles(), $options->getRoleNames());
        $this->assertSame(api_get_status_langvars(), $options->getStatusNames());
    }

    public function testWhoManagesAnAccount(): void
    {
        $scope = self::getContainer()->get(AccessUrlScopeHelper::class);
        $users = [$this->getAdmin()];
        foreach (['STUDENT', 'TEACHER', 'HR', 'SESSION_MANAGER', 'ADMIN', 'GLOBAL_ADMIN'] as $role) {
            $users[] = $this->createUser('rules_'.strtolower($role), '', '', 'ROLE_'.$role);
        }

        foreach ($users as $actor) {
            foreach ($users as $target) {
                foreach ([false, true] as $allowSessionAdmin) {
                    $this->assertSame(
                        api_global_admin_can_edit_admin($target->getId(), $actor->getId(), $allowSessionAdmin),
                        $scope->canManageAccount($actor, $target, $allowSessionAdmin),
                        $actor->getUsername().' > '.$target->getUsername()
                    );
                }
            }
        }
    }

    public function testTheGeneratedPasswordsSatisfyThePolicy(): void
    {
        $policy = self::getContainer()->get(PasswordPolicyValidator::class);
        $passwords = [];
        for ($i = 0; $i < 50; $i++) {
            $passwords[] = $password = $policy->generate();
            $this->assertTrue($policy->isValid($password), $password);
            $this->assertTrue(api_check_password($password), $password);
            $this->assertGreaterThanOrEqual(16, \strlen($password));
        }
        $this->assertCount(50, array_unique($passwords));
        $this->assertFalse($policy->isValid('abc'));
    }

    public function testTextsAndPermissions(): void
    {
        foreach (['Año 1.pdf', 'a  b/c', 'Curso_2026...', 'ÑANDÚ', 'x'] as $text) {
            $this->assertSame(api_replace_dangerous_char($text), FormatHelper::toSafeName($text));
        }
        foreach (['', '<p>One</p><p>Two &amp; three</p>', '<style>p{}</style><b>Long text</b> that goes on'] as $html) {
            $this->assertSame(api_get_short_text_from_html($html, 12), FormatHelper::excerpt($html, 12));
        }
        $this->assertSame('ñ...', FormatHelper::excerpt('ñññ', 3), 'A character must not be cut in two.');
        $this->assertSame(api_get_permissions_for_new_directories(), CourseArchiver::getDirectoryPermissions());
    }
}
