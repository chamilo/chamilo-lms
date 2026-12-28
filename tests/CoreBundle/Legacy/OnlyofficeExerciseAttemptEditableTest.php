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
 * The fix adds OnlyofficeTools::exerciseAttemptIsStillEditable(int $exeId): bool, which reads the
 * TrackEExercise row directly: editable only while its status is still 'incomplete' and, for a
 * timed exercise, its own expiredTimeControl has not passed. editor.php now derives $canEdit for
 * the attempt's own owner from this helper (never from the readOnly GET parameter), and
 * callback.php's save handler re-checks the same condition before writing, since the signed
 * hash's own canEdit claim only reflects the attempt's state when editor.php issued it. Every
 * hash OnlyofficeJwtManager::getHash() issues now also carries an 'exp' claim, so a captured hash
 * cannot be replayed indefinitely either.
 */
final class OnlyofficeExerciseAttemptEditableTest extends PluginCharacterizationTestCase
{
    private const EDITOR_FILE = __DIR__.'/../../../public/plugin/Onlyoffice/editor.php';
    private const CALLBACK_FILE = __DIR__.'/../../../public/plugin/Onlyoffice/callback.php';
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

    public function testEditorDerivesCanEditForTheOwnersAttemptFromItsOwnStateNotFromReadOnlyParam(): void
    {
        $source = (string) file_get_contents(self::EDITOR_FILE);

        $this->assertStringContainsString(
            "\$canEdit = \$isOwnStudentAttemptFile\n        ? OnlyofficeTools::exerciseAttemptIsStillEditable((int) \$exeId)",
            $source,
            'editor.php must derive canEdit for the attempt owner from the attempt\'s own state, never from the caller-supplied readOnly parameter.'
        );
    }

    public function testCallbackReChecksAttemptEditabilityBeforeSaving(): void
    {
        $source = (string) file_get_contents(self::CALLBACK_FILE);

        $this->assertStringContainsString(
            'OnlyofficeTools::exerciseAttemptIsStillEditable($exeId)',
            $source,
            'callback.php must re-check attempt editability before saving - the hash\'s own canEdit claim only reflects the attempt\'s state when it was issued.'
        );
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

    private function createRawAttempt(string $status, ?DateTime $expiredTimeControl): int
    {
        $userId = $this->rawUser('ooex_user_'.(++$this->seq));
        $courseId = $this->createRawCourse();

        $this->conn->executeStatement(
            'INSERT INTO track_e_exercises
                (exe_user_id, c_id, session_id, exe_date, exe_exo_id, score, max_score, user_ip, status,
                 data_tracking, start_date, steps_counter, orig_lp_id, orig_lp_item_id, exe_duration,
                 expired_time_control, orig_lp_item_view_id, questions_to_check, blocked_categories)
             VALUES (?, ?, NULL, NOW(), NULL, 0, 100, \'127.0.0.1\', ?, \'\', NOW(), 0, 0, 0, 0, ?, 0, \'\', \'\')',
            [$userId, $courseId, $status, $expiredTimeControl?->format('Y-m-d H:i:s')]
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
