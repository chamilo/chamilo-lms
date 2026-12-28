<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use DateTime;
use OnlyofficeTools;

/**
 * plugins-j-z-02: editor.php's $canEdit for a student's own exercise answer file was simply
 * empty($_GET['readOnly']) - entirely caller-chosen, with no check of the attempt's own status
 * or time window. A student could reopen the ONLYOFFICE editor without readOnly=1 at any time
 * after submission and grading, and overwrite the already-graded answer file.
 *
 * The fix adds OnlyofficeTools::exerciseAttemptIsStillEditable(int $exeId, int $questionId = 0),
 * which mirrors the same gates ExerciseRuntimeAnswerProcessor enforces for every other question
 * type, so the OnlyOffice-specific save path cannot bypass them: the attempt must still be
 * 'incomplete', neither the attempt's own expiredTimeControl nor the quiz's own start/end window
 * may have passed, the session (if any) must not be READ_ONLY, and the per-question "prevent
 * backwards navigation"/"blocked category" locks must not already be set. editor.php derives
 * $canEdit for the attempt's own owner from this helper (never from the readOnly GET parameter),
 * and callback.php's save handler re-checks the same condition before writing - resolved straight
 * from the database via the resourceNodeId (OnlyofficeTools::findAttemptOwningResourceNode()),
 * never trusted from an optional hash claim that a caller could simply omit to skip the check.
 * Every hash OnlyofficeJwtManager::getHash() issues also carries an 'exp' claim, so a captured
 * hash cannot be replayed indefinitely either.
 */
final class OnlyofficeExerciseAttemptEditableTest extends PluginCharacterizationTestCase
{
    private const EDITOR_FILE = __DIR__.'/../../../public/plugin/Onlyoffice/editor.php';
    private const CALLBACK_FILE = __DIR__.'/../../../public/plugin/Onlyoffice/callback.php';
    private const TOOLS_FILE = __DIR__.'/../../../public/plugin/Onlyoffice/lib/onlyofficeTools.php';
    private const JWT_MANAGER_FILE = __DIR__.'/../../../public/plugin/Onlyoffice/lib/onlyofficeJwtManager.php';

    private int $seq = 0;

    public function testIncompleteAttemptWithNoTimeLimitIsEditable(): void
    {
        $exeId = $this->createRawAttempt('incomplete', null);

        $this->assertTrue(OnlyofficeTools::exerciseAttemptIsStillEditable($exeId));
    }

    public function testCompletedAttemptIsNeverEditableRegardlessOfTimeLimit(): void
    {
        $exeId = $this->createRawAttempt('completed', null);

        $this->assertFalse(OnlyofficeTools::exerciseAttemptIsStillEditable($exeId));
    }

    public function testIncompleteAttemptPastItsOwnExpiryIsNotEditable(): void
    {
        $exeId = $this->createRawAttempt('incomplete', (new DateTime())->modify('-1 minute'));

        $this->assertFalse(OnlyofficeTools::exerciseAttemptIsStillEditable($exeId));
    }

    public function testIncompleteAttemptStillWithinItsOwnTimeWindowIsEditable(): void
    {
        $exeId = $this->createRawAttempt('incomplete', (new DateTime())->modify('+1 hour'));

        $this->assertTrue(OnlyofficeTools::exerciseAttemptIsStillEditable($exeId));
    }

    public function testUnknownAttemptIdIsNotEditable(): void
    {
        $this->assertFalse(OnlyofficeTools::exerciseAttemptIsStillEditable(999999999));
    }

    public function testZeroOrNegativeIdsAreRejectedWithoutQuerying(): void
    {
        $this->assertFalse(OnlyofficeTools::exerciseAttemptIsStillEditable(0));
        $this->assertFalse(OnlyofficeTools::exerciseAttemptIsStillEditable(-1));
    }

    public function testAttemptWithNoQuizIsNotEditable(): void
    {
        $exeId = $this->createRawAttempt('incomplete', null, null);

        $this->assertFalse(OnlyofficeTools::exerciseAttemptIsStillEditable($exeId));
    }

    public function testQuizPastItsEndTimeIsNotEditableEvenWithNoAttemptExpiry(): void
    {
        $quizId = $this->createRawQuiz(null, (new DateTime())->modify('-1 minute'));
        $exeId = $this->createRawAttempt('incomplete', null, $quizId);

        $this->assertFalse(OnlyofficeTools::exerciseAttemptIsStillEditable($exeId));
    }

    public function testQuizNotYetStartedIsNotEditable(): void
    {
        $quizId = $this->createRawQuiz((new DateTime())->modify('+1 hour'), null);
        $exeId = $this->createRawAttempt('incomplete', null, $quizId);

        $this->assertFalse(OnlyofficeTools::exerciseAttemptIsStillEditable($exeId));
    }

    public function testQuizWithinItsOwnWindowIsStillEditable(): void
    {
        $quizId = $this->createRawQuiz((new DateTime())->modify('-1 hour'), (new DateTime())->modify('+1 hour'));
        $exeId = $this->createRawAttempt('incomplete', null, $quizId);

        $this->assertTrue(OnlyofficeTools::exerciseAttemptIsStillEditable($exeId));
    }

    public function testFindAttemptOwningResourceNodeReturnsNullWhenNoAttemptFileReferencesIt(): void
    {
        $this->assertNull(OnlyofficeTools::findAttemptOwningResourceNode(999999999));
        $this->assertNull(OnlyofficeTools::findAttemptOwningResourceNode(0));
    }

    public function testEditorDerivesCanEditForTheOwnersAttemptFromItsOwnStateNotFromReadOnlyParam(): void
    {
        $source = (string) file_get_contents(self::EDITOR_FILE);

        $this->assertStringContainsString(
            "\$canEdit = \$isOwnStudentAttemptFile\n        ? OnlyofficeTools::exerciseAttemptIsStillEditable((int) \$exeId, (int) \$questionId)",
            $source,
            'editor.php must derive canEdit for the attempt owner from the attempt\'s own state, never from the caller-supplied readOnly parameter.'
        );
    }

    public function testCallbackResolvesTheOwningAttemptFromTheDatabaseNotFromAnOptionalHashClaim(): void
    {
        $source = (string) file_get_contents(self::CALLBACK_FILE);

        $this->assertStringContainsString(
            'OnlyofficeTools::findAttemptOwningResourceNode($resourceNodeId)',
            $source,
            'callback.php must resolve the owning attempt from the database via resourceNodeId - a hash claim could simply be omitted to skip the check.'
        );
        $this->assertStringNotContainsString(
            "getHashValue(\$hashData, 'exeId'",
            $source,
            'callback.php must not trust an exeId claim from the hash for this decision.'
        );
    }

    public function testSessionReadOnlyLockIsEnforcedByTheSharedHelper(): void
    {
        $source = (string) file_get_contents(self::TOOLS_FILE);

        $this->assertStringContainsString('Session::READ_ONLY === $visibility', $source);
        $this->assertStringContainsString('SessionVisibilityHelper::class', $source);
    }

    public function testPreventBackwardsAndBlockedCategoryLocksAreEnforcedByTheSharedHelper(): void
    {
        $source = (string) file_get_contents(self::TOOLS_FILE);

        $this->assertStringContainsString('function questionStillAcceptsAnswer(', $source);
        $this->assertStringContainsString('getPreventBackwards()', $source);
        $this->assertStringContainsString('getBlockedCategories()', $source);
    }

    public function testEveryIssuedHashCarriesAnExpiryClaim(): void
    {
        $source = (string) file_get_contents(self::JWT_MANAGER_FILE);

        $this->assertStringContainsString(
            "\$object['exp'] = time() + self::HASH_TTL_SECONDS;",
            $source,
            'Every hash getHash() signs must carry an exp claim, so a captured hash cannot be replayed indefinitely.'
        );
    }

    // ---------------------------------------------------------------- fixtures

    /**
     * $quizId: -1 (default) creates a fresh, always-open quiz; null means "no quiz at all"
     * (exe_exo_id stays NULL); any other value attaches that existing quiz id.
     */
    private function createRawAttempt(string $status, ?DateTime $expiredTimeControl, ?int $quizId = -1): int
    {
        $userId = $this->rawUser('ooex_user_'.(++$this->seq));
        $courseId = $this->createRawCourse();
        if (-1 === $quizId) {
            $quizId = $this->createRawQuiz(null, null);
        }

        $this->conn->executeStatement(
            'INSERT INTO track_e_exercises
                (exe_user_id, c_id, session_id, exe_date, exe_exo_id, score, max_score, user_ip, status,
                 data_tracking, start_date, steps_counter, orig_lp_id, orig_lp_item_id, exe_duration,
                 expired_time_control, orig_lp_item_view_id, questions_to_check, blocked_categories)
             VALUES (?, ?, NULL, NOW(), ?, 0, 100, \'127.0.0.1\', ?, \'\', NOW(), 0, 0, 0, 0, ?, 0, \'\', \'\')',
            [$userId, $courseId, $quizId, $status, $expiredTimeControl?->format('Y-m-d H:i:s')]
        );

        return (int) $this->conn->lastInsertId();
    }

    /**
     * Copies the required NOT NULL columns of an existing c_quiz row (this plugin's own schema
     * has no bare "insert a minimal quiz" fixture elsewhere), overriding only start/end time.
     */
    private function createRawQuiz(?DateTime $startTime, ?DateTime $endTime): int
    {
        $title = 'ooex_quiz_'.getmypid().'_'.(++$this->seq);
        $this->conn->executeStatement(
            'INSERT INTO c_quiz
                (resource_node_id, title, type, random, random_answers, results_disabled, max_attempt,
                 start_time, end_time, feedback_type, expired_time, propagate_neg, review_answers,
                 random_by_category, display_category_name, hide_question_title, page_result_configuration,
                 prevent_backwards)
             SELECT NULL, ?, type, random, random_answers, results_disabled, max_attempt,
                 ?, ?, feedback_type, expired_time, propagate_neg, review_answers,
                 random_by_category, display_category_name, hide_question_title, page_result_configuration,
                 prevent_backwards
             FROM c_quiz ORDER BY iid LIMIT 1',
            [$title, $startTime?->format('Y-m-d H:i:s'), $endTime?->format('Y-m-d H:i:s')]
        );

        return (int) $this->conn->lastInsertId();
    }

    private function createRawCourse(): int
    {
        $code = 'ooex_'.getmypid().'_'.(++$this->seq);
        $this->conn->executeStatement(
            'INSERT INTO course (language_id, code, visibility, video_url, sticky, creation_date, subscribe, unsubscribe)
             SELECT language_id, ?, 1, \'\', 0, NOW(), 1, 0 FROM course ORDER BY id LIMIT 1',
            [$code]
        );

        return (int) $this->conn->lastInsertId();
    }
}
