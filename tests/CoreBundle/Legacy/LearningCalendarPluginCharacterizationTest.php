<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Security;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The calendar description is sanitized when saved and again before the |raw template output.
 */
final class LearningCalendarPluginCharacterizationTest extends KernelTestCase
{
    protected function setUp(): void
    {
        self::bootKernel();
        Container::setContainer(self::getContainer());
    }

    // ---------------------------------------------------------------- plugins-j-z-06: stored XSS

    public function testRemoveXSSStripsAScriptTagFromACalendarDescription(): void
    {
        $sanitized = Security::remove_XSS('<p>Hello</p><script>alert(1)</script><b>world</b>');

        $this->assertStringNotContainsString('<script', $sanitized);
        $this->assertStringNotContainsString('alert(1)', $sanitized);
        // Harmless formatting tags teachers actually use in a calendar description are kept.
        $this->assertStringContainsString('<p>Hello</p>', $sanitized);
        $this->assertStringContainsString('<b>world</b>', $sanitized);
    }

    public function testStartPhpSanitizesTheDescriptionOnBothAddAndEdit(): void
    {
        $source = (string) file_get_contents(__DIR__.'/../../../public/plugin/LearningCalendar/start.php');

        $this->assertSame(
            2,
            substr_count($source, "'description' => Security::remove_XSS((string) \$values['description']),"),
            'Both the add and the edit action must sanitize the submitted description before it is saved - '
            .'saving it raw is what made the stored XSS possible.'
        );
    }

    public function testCalendarPhpSanitizesTheDescriptionAgainBeforeHandingItToTheRawTemplateFilter(): void
    {
        $calendarPhp = (string) file_get_contents(__DIR__.'/../../../public/plugin/LearningCalendar/calendar.php');
        $template = (string) file_get_contents(__DIR__.'/../../../public/plugin/LearningCalendar/view/calendar.tpl');

        $this->assertMatchesRegularExpression(
            "/assign\\('description', Security::remove_XSS\\(/",
            $calendarPhp,
            'calendar.php must sanitize the description again (defense in depth) before handing it to the '
            .'template, since the template renders it with |raw.'
        );
        // The template is allowed to keep |raw only because the value reaching it is now always sanitized
        // first on both the save path (start.php) and this re-read path (calendar.php).
        $this->assertStringContainsString('{{ description|raw }}', $template);
    }

    public function testAssigningUsersAndChangingLearningPathItemsAreScoped(): void
    {
        $dir = __DIR__.'/../../../public/plugin/LearningCalendar/';

        $this->assertStringContainsString('$plugin->canAssignUser((int) $user[\'id\'])', (string) file_get_contents($dir.'calendar_users.php'));
        $this->assertStringContainsString('$plugin->canEditLpItem($itemId)', (string) file_get_contents($dir.'start.php'));
    }
}
