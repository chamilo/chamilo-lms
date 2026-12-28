<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * xss-04: a user's first/last name is stored verbatim (PATCH /api/users/{id} applies no
 * sanitization, and neither does the legacy profile form -- see ChatContactsHtmlEscapingTest for
 * the established "escape on output, not on write" convention already pinned for the social/chat
 * contact list) and several legacy "My Space" / tracking pages printed it as live HTML with no
 * escaping at all: a student who sets their own name to markup could run script in a
 * teacher/HRM/admin's browser the moment that page was viewed.
 *
 * public/main/my_space/student.php already escaped correctly (htmlspecialchars()) and is left
 * untouched. The three sibling gaps fixed here:
 * - public/main/my_space/myStudents.php's "Message tracking" section printed
 *   $userFollowed['complete_name'] (api_get_person_name() of the raw firstname/lastname) as a
 *   link label with no escaping -- Display::url() escapes its href, never its label.
 * - public/main/my_space/teachers.php's grid printed $student_data['firstname']/['lastname']
 *   the same unescaped way student.php itself used to, in both the Display::url()-wrapped branch
 *   and the plain (not even link-wrapped) other name-order branch.
 * - public/main/exercise/exercise_history.php printed api_get_person_name() of the answer's
 *   author with no escaping; ExerciseLib::getAttemptRevisionHistory() selects
 *   "COALESCE(u.firstname, '')"/"COALESCE(u.lastname, '')" as plain DQL columns with no
 *   escaping of their own, so the raw, attacker-controlled name reaches the print site verbatim.
 *
 * These three scripts render a full HTML report and are impractical to execute directly in a
 * unit test (same reasoning as MyStudentsTrackingAccessTest's own source-pinning tests), so the
 * fix is pinned by source.
 */
final class StudentNameXssEscapingTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testMyStudentsMessageTrackingEscapesTheFollowedUsersCompleteName(): void
    {
        $source = (string) file_get_contents(__DIR__.'/../../../public/main/my_space/myStudents.php');
        self::assertNotSame('', $source, 'myStudents.php is missing');

        self::assertStringContainsString(
            "htmlspecialchars((string) \$userFollowed['complete_name'], ENT_QUOTES, 'UTF-8')",
            $source,
            'the message-tracking link label must escape the followed user\'s complete_name before '
            .'it reaches Display::url(), which does not escape its label argument'
        );
        self::assertStringNotContainsString(
            "Display::url(\n            \$userFollowed['complete_name'],",
            $source,
            'the old raw, unescaped label must be gone'
        );
    }

    public function testTeachersPageEscapesTheStudentNameInBothNameOrderBranches(): void
    {
        $source = (string) file_get_contents(__DIR__.'/../../../public/main/my_space/teachers.php');
        self::assertNotSame('', $source, 'teachers.php is missing');

        self::assertStringContainsString(
            "Display::url(htmlspecialchars((string) \$student_data['firstname'], ENT_QUOTES, 'UTF-8'), \$urlDetails)",
            $source
        );
        self::assertStringContainsString(
            "Display::url(htmlspecialchars((string) \$student_data['lastname'], ENT_QUOTES, 'UTF-8'), \$urlDetails)",
            $source
        );
        self::assertStringContainsString(
            "htmlspecialchars((string) \$student_data['lastname'], ENT_QUOTES, 'UTF-8');",
            $source,
            'the non-western name order branch printed the raw name directly (not even through '
            .'Display::url()) and must also escape it'
        );
        self::assertStringContainsString(
            "htmlspecialchars((string) \$student_data['firstname'], ENT_QUOTES, 'UTF-8');",
            $source
        );
    }

    public function testExerciseHistoryEscapesTheAnswerAuthorName(): void
    {
        $source = (string) file_get_contents(__DIR__.'/../../../public/main/exercise/exercise_history.php');
        self::assertNotSame('', $source, 'exercise_history.php is missing');

        self::assertStringContainsString(
            'api_htmlentities(api_get_person_name($row[\'firstname\'], $row[\'lastname\']), ENT_QUOTES)',
            $source,
            'the author name column must be escaped: api_get_person_name() returns a raw '
            .'concatenation of the stored firstname/lastname with no escaping of its own'
        );
    }

    /**
     * Confirms, directly against the DQL, that the data layer getAttemptRevisionHistory() feeds
     * exercise_history.php from returns the name as a plain, unescaped column -- so the escaping
     * really must happen at the print site pinned above, not somewhere upstream already.
     */
    public function testExerciseLibSourceSelectsTheNameAsAPlainUnescapedColumn(): void
    {
        $source = (string) file_get_contents(__DIR__.'/../../../public/main/inc/lib/exercise.lib.php');
        self::assertNotSame('', $source, 'exercise.lib.php is missing');

        self::assertStringContainsString(
            'COALESCE(u.firstname,',
            $source,
            'getAttemptRevisionHistory() must select the name as a plain column -- no escaping '
            .'function wraps it here, confirming the print site is where it must be escaped'
        );
    }
}
