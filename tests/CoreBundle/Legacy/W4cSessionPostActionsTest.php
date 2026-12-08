<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Source pins: the session overview and the course/user lists of a session change data (delete a course or a
 * user, reorder courses, give a user access to the URL) only through POST forms carrying sec_token. Legacy pages
 * are not covered by CsrfProtectionListener, and a GET link carrying the token leaks it through Referer and logs.
 */
final class W4cSessionPostActionsTest extends TestCase
{
    private function page(string $name): string
    {
        return (string) file_get_contents(__DIR__.'/../../../public/main/session/'.$name);
    }

    public function testTheOverviewReadsItsActionOnlyFromThePostBodyAndChecksTheTokenFirst(): void
    {
        $source = $this->page('resume_session.php');

        self::assertStringContainsString("\$action = \$_POST['action'] ?? null;", $source);
        self::assertStringNotContainsString("\$_GET['action']", $source);
        self::assertStringNotContainsString("\$_GET['course_id']", $source);
        self::assertStringNotContainsString("\$_GET['user']", $source);
        self::assertStringNotContainsString("\$_GET['idChecked']", $source);
        self::assertStringNotContainsString('$_REQUEST', $source);
        self::assertStringContainsString("!Security::check_token('post')", $source);
        self::assertStringNotContainsString("check_token('get')", $source);
        self::assertLessThan(
            (int) strpos($source, 'switch ($action)'),
            (int) strpos($source, "!Security::check_token('post')"),
            'the token is checked before any action'
        );
    }

    public function testTheOverviewHasNoLinkThatChangesDataAndOneFormBuilderForEveryRowAction(): void
    {
        $source = $this->page('resume_session.php');

        self::assertStringNotContainsString('sec_token=', $source);
        self::assertStringNotContainsString('action=delete', $source);
        self::assertStringNotContainsString('action=move_up', $source);
        self::assertStringNotContainsString('action=move_down', $source);
        self::assertSame(1, substr_count($source, 'name="sec_token"'));
        self::assertStringContainsString('<form method="post"', $source);
        self::assertStringContainsString("\$postButton('move_up', 'course_id'", $source);
        self::assertStringContainsString("\$postButton('move_down', 'course_id'", $source);
        self::assertSame(2, substr_count($source, "'delete',\n            '"), 'delete course and delete user');
        self::assertSame(2, substr_count($source, "            true\n        );"), 'both deletions ask for a confirmation');
    }

    public function testTheOverviewKeepsItsChecksAndRedirectsAfterEveryAction(): void
    {
        $source = $this->page('resume_session.php');

        self::assertMatchesRegularExpression(
            "/case 'add_user_to_url':\\s*\\/\\/[^\n]*\n\\s*if \\(!api_is_platform_admin\\(\\)\\) \\{\\s*api_not_allowed\\(true\\);/",
            $source
        );
        self::assertStringContainsString('SessionManager::protectSession($session);', $source);
        self::assertSame(4, substr_count($source, "header('Location: '.\$selfUrl);"), 'move up, move down, add user to URL, delete');
        self::assertStringContainsString("(int) (\$_POST['course_id'] ?? 0)", $source);
        self::assertStringContainsString("(int) \$_POST['user']", $source);
        // Output is escaped.
        self::assertStringContainsString('api_htmlentities($value, ENT_QUOTES)', $source);
    }

    #[DataProvider('listPages')]
    public function testTheCourseAndUserListsDeleteThroughPostOnly(string $page): void
    {
        $source = $this->page($page);

        self::assertStringContainsString("\$action = \$_POST['action']", $source);
        self::assertStringContainsString("if (!Security::check_token('post')) {", $source);
        self::assertStringNotContainsString("check_token('request')", $source);
        self::assertStringNotContainsString('$_REQUEST', $source);
        self::assertStringNotContainsString("\$_GET['idChecked']", $source);
        self::assertStringNotContainsString('action=delete', $source);
        self::assertStringNotContainsString('sec_token=', $source);
        // The row delete is a button of a separate form (a form cannot be nested in the bulk one), with the token.
        self::assertSame(2, substr_count($source, 'name="sec_token"'));
        self::assertMatchesRegularExpression('/<button type="submit" form="session-course(-user)?-row-delete" name="idChecked\[\]"/', $source);
        self::assertMatchesRegularExpression('/<form id="session-course(-user)?-row-delete" method="post"[^\n]*onsubmit="return confirm/', $source);
        self::assertStringContainsString('<input type="hidden" name="action" value="delete">', $source);
        self::assertLessThan(
            (int) strpos($source, "'delete' === \$action"),
            (int) strpos($source, 'Security::get_existing_token()')
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function listPages(): array
    {
        return [
            'courses of a session' => ['session_course_list.php'],
            'users of a course of a session' => ['session_course_user_list.php'],
        ];
    }
}
