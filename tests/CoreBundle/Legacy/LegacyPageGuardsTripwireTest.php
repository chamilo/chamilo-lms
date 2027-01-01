<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use PHPUnit\Framework\TestCase;

/**
 * Access guards of legacy pages that are plain scripts and cannot run in this harness.
 */
final class LegacyPageGuardsTripwireTest extends TestCase
{
    public function testTheMoodleMigrationPageIsForPlatformAdminsOnly(): void
    {
        $source = (string) file_get_contents(__DIR__.'/../../../public/plugin/MigrationMoodle/admin.php');
        // With an argument, api_protect_admin_script() also admits session admins or HR managers.
        $this->assertMatchesRegularExpression('/^api_protect_admin_script\(\);/m', $source);
    }

    public function testForumGradingRequiresTheThreadToBelongToTheForumOfTheCourse(): void
    {
        $qualify = $this->page('forum/forumqualify.php');
        $this->assertStringContainsString('!forumBelongsToCurrentContext($forumEntity)', $qualify);
        $this->assertStringContainsString('$threadEntity->getForum()?->getIid() !== $forumEntity->getIid()', $qualify);

        $this->assertStringContainsString(
            '$listThread->getForum()?->getIid() !== $forumEntity->getIid()',
            $this->page('forum/viewforum.php')
        );
    }

    public function testForumGradingRequiresAccessToTheGroupOfTheForum(): void
    {
        $qualify = $this->page('forum/forumqualify.php');
        $this->assertStringContainsString('!userCanAccessForumGroup($forumEntity)', $qualify);
    }

    public function testGroupForumPagesCheckTheGroupOfTheForumAndNotOnlyTheRequestGroup(): void
    {
        $this->assertStringContainsString('!userCanAccessForumGroup($forumEntity)', $this->page('forum/viewforum.php'));
        $this->assertStringContainsString(
            '!userCanAccessForumGroup($threadEntity->getForum())',
            $this->page('forum/viewthread.php')
        );
    }

    public function testANewGradebookLinkOnlyTakesAnItemOfferedInTheCourse(): void
    {
        $this->assertStringContainsString(
            '!in_array($selectLinkId, array_map(',
            $this->page('gradebook/gradebook_add_link.php')
        );
    }

    public function testForumPagesApplyTheSameLearnerRules(): void
    {
        foreach (['viewforum', 'viewthread', 'reply', 'forumqualify'] as $name) {
            $this->assertStringContainsString('forumIsOpenToLearners(', $this->page('forum/'.$name.'.php'), $name);
        }
    }

    public function testTheAdminQuestionPreviewIsFiltered(): void
    {
        $this->assertStringContainsString(
            'Security::remove_XSS($question->questionData, COURSEMANAGER)',
            $this->page('admin/questions.php')
        );
    }

    public function testLearnerAnnouncementContentIsFilteredBeforeItIsStored(): void
    {
        $this->assertStringContainsString(
            '$data[\'content\'] = Security::remove_XSS($data[\'content\'], STUDENT);',
            $this->page('announcements/announcements.php')
        );
    }

    public function testOnlyPlatformAdministratorsSubscribeThemselvesFromTheCourseUsersPage(): void
    {
        $page = $this->page('user/subscribe_user.php');
        $this->assertStringContainsString('(int) $_REQUEST[\'user_id\'] === api_get_user_id()', $page);
        $this->assertStringContainsString('array_diff($selectedUserIds, [api_get_user_id()])', $page);
    }

    public function testWritingNotesRequiresARealSubscription(): void
    {
        $this->assertStringContainsString('!NotebookManager::canCurrentUserWrite()', $this->page('notebook/index.php'));
    }

    public function testAccountCreationStaysBlockedWhenRegistrationIsDisabled(): void
    {
        $page = $this->page('auth/registration.php');
        $this->assertStringNotContainsString('CourseInvitationRegistrationGate', $page);
        $this->assertStringContainsString(
            'if (\'false\' === api_get_setting(\'allow_registration\') && false === $userAlreadyRegisteredShowTerms) {',
            $page
        );
    }

    private function page(string $path): string
    {
        return (string) file_get_contents(__DIR__.'/../../../public/main/'.$path);
    }
}
