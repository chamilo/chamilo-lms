<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use ChamiloSession;
use Doctrine\DBAL\Connection;
use ExerciseLib;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Every page that takes an exe_id from the request must first prove that the attempt belongs to the current course and
 * session (ExerciseLib::attemptBelongsToCourse).
 */
final class ExerciseAccessControlTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private Connection $conn;
    private int $seq = 0;
    private int $courseId = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $session = new Session(new MockArraySessionStorage());
        Container::setSession($session);
        $request = Request::create('/main/exercise/exercise_report.php');
        $request->setSession($session);
        Container::setRequest($request);
        $this->conn = $container->get('doctrine')->getConnection();
        $this->courseId = (int) $this->createCourse('ea_course')->getId();
    }

    private function session(): int
    {
        $this->conn->insert('session', [
            'title' => 'ea_session_'.(++$this->seq).'_'.uniqid(),
            'nbr_courses' => 0,
            'nbr_users' => 0,
            'nbr_classes' => 0,
            'visibility' => 1,
            'status' => 0,
        ]);

        return (int) $this->conn->lastInsertId();
    }

    private function attempt(int $courseId, ?int $quizId = null, ?int $sessionId = null): int
    {
        $this->conn->insert('track_e_exercises', [
            'exe_user_id' => 1,
            'c_id' => $courseId,
            'session_id' => $sessionId,
            'exe_exo_id' => $quizId,
            'exe_date' => '2020-01-01 10:00:00',
            'score' => 0,
            'max_score' => 0,
            'user_ip' => '10.0.0.1',
            'status' => '',
            'data_tracking' => '',
            'start_date' => '2020-01-01 09:00:00',
            'steps_counter' => 0,
            'orig_lp_id' => 0,
            'orig_lp_item_id' => 0,
            'exe_duration' => 0,
            'orig_lp_item_view_id' => 0,
            'questions_to_check' => '',
        ]);

        return (int) $this->conn->lastInsertId();
    }

    public function testAttemptOfAnotherCourseIsRejected(): void
    {
        $exe = $this->attempt($this->courseId);

        $this->assertTrue(ExerciseLib::attemptBelongsToCourse($exe, $this->courseId));
        $this->assertFalse(ExerciseLib::attemptBelongsToCourse($exe, $this->courseId + 1));
    }

    /**
     * A coach must not open the attempts of another session of the same course, nor those of the base course.
     */
    public function testAttemptOfAnotherSessionIsRejected(): void
    {
        $sid = $this->session();
        $inSession = $this->attempt($this->courseId, null, $sid);
        $inBaseCourse = $this->attempt($this->courseId);

        $this->assertTrue(ExerciseLib::attemptBelongsToCourse($inSession, $this->courseId, $sid));
        $this->assertFalse(ExerciseLib::attemptBelongsToCourse($inSession, $this->courseId, $this->session()));
        $this->assertFalse(ExerciseLib::attemptBelongsToCourse($inSession, $this->courseId, 0));
        $this->assertTrue(ExerciseLib::attemptBelongsToCourse($inBaseCourse, $this->courseId, 0));
        $this->assertFalse(ExerciseLib::attemptBelongsToCourse($inBaseCourse, $this->courseId, $sid));
    }

    /**
     * The report of the base course can list the attempts of every session, so the pages it opens must accept them.
     */
    public function testBaseCourseOpensSessionAttemptsOnlyWhenTheReportListsThem(): void
    {
        $settings = self::getContainer()->get(SettingsManager::class);
        $exe = $this->attempt($this->courseId, null, $this->session());

        ChamiloSession::write('sid', 0);
        $settings->updateSetting('exercise.show_exercise_session_attempts_in_base_course', 'false');
        $this->assertFalse(ExerciseLib::attemptBelongsToCourse($exe, $this->courseId, ExerciseLib::getSessionIdOfListedAttempts()));

        $settings->updateSetting('exercise.show_exercise_session_attempts_in_base_course', 'true');
        $this->assertTrue(ExerciseLib::attemptBelongsToCourse($exe, $this->courseId, ExerciseLib::getSessionIdOfListedAttempts()));
        $this->assertFalse(ExerciseLib::attemptBelongsToCourse($exe, $this->courseId + 1, ExerciseLib::getSessionIdOfListedAttempts()));

        ChamiloSession::write('sid', $this->session());
        $this->assertFalse(
            ExerciseLib::attemptBelongsToCourse($exe, $this->courseId, ExerciseLib::getSessionIdOfListedAttempts()),
            'inside a session the report lists only that session'
        );
    }

    /**
     * The teacher of the base course reads and corrects the listed attempts of a session, but the attempts are removed
     * or closed by the coach of the session, or by a platform admin.
     */
    public function testOnlyAPlatformAdminRemovesSessionAttemptsFromTheBaseCourse(): void
    {
        self::getContainer()->get(SettingsManager::class)
            ->updateSetting('exercise.show_exercise_session_attempts_in_base_course', 'true')
        ;
        $sid = $this->session();
        $inSession = $this->attempt($this->courseId, null, $sid);
        $inBaseCourse = $this->attempt($this->courseId, null);
        $canRemove = fn (int $exe): bool => ExerciseLib::attemptBelongsToCourse($exe, $this->courseId, ExerciseLib::getSessionIdOfManageableAttempts());

        $this->loginAs($this->createUser('ea_teacher', '', '', 'ROLE_TEACHER'));
        ChamiloSession::write('sid', 0);
        $this->assertNull(ExerciseLib::getSessionIdOfListedAttempts(), 'the teacher still opens the session attempts');
        $this->assertFalse($canRemove($inSession));
        $this->assertTrue($canRemove($inBaseCourse));
        ChamiloSession::write('sid', $sid);
        $this->assertTrue($canRemove($inSession), 'inside the session of the attempt');

        $this->loginAs($this->getUser('admin'));
        ChamiloSession::write('sid', 0);
        $this->assertTrue($canRemove($inSession));
    }

    private function loginAs(User $user): void
    {
        ChamiloSession::write('_user', ['id' => $user->getId()]);
        self::getContainer()->get('security.token_storage')->setToken(
            new UsernamePasswordToken($user, 'main', $user->getRoles())
        );
    }

    public function testTheResultsPageOnlyScoresTheOpenAttemptOfTheRequest(): void
    {
        $source = (string) file_get_contents(__DIR__.'/../../../public/main/exercise/exercise_result.php');

        $this->assertStringContainsString("'incomplete' === \$attempt['status']", $source);
        $this->assertStringContainsString("(int) \$attempt['exe_user_id'] === (int) api_get_user_id()", $source);
        $this->assertStringContainsString('$objExercise->isAttemptOfRequest($attempt)', $source);
    }

    public function testAnAttemptIsSavedUnderARowLock(): void
    {
        foreach (['inc/ajax/exercise.ajax.php', 'exercise/exercise_result.php', 'exercise/exercise_submit_modal.php'] as $page) {
            $this->assertStringContainsString(
                'SELECT exe_id FROM track_e_exercises WHERE exe_id = ? FOR UPDATE',
                (string) file_get_contents(__DIR__.'/../../../public/main/'.$page),
                $page
            );
        }
    }

    public function testWritingAttemptsNeedsATeacherOrCoachOfTheCourse(): void
    {
        $report = (string) file_get_contents(__DIR__.'/../../../public/main/exercise/exercise_report.php');
        $this->assertStringContainsString('check(tutor: true, coach: true, sessionCoach: true)', $report);
        $this->assertStringContainsString('!$exerciseTokenIsValid || !$canManageAttempts || $locked', $report);

        $ajax = (string) file_get_contents(__DIR__.'/../../../public/main/inc/ajax/model.ajax.php');
        $this->assertStringContainsString("' AND te.exe_user_id IN ('.implode(',', \$followedUserIds ?: [0]).')'", $ajax);
    }
}
