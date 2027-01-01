<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use ChamiloSession;
use Doctrine\DBAL\Connection;
use Exercise;
use Question;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Characterization tests for the entity-persisting paths of Exercise and Question (save of a NEW quiz/question,
 * delete, copyExercise, duplicate). They create resource_node/resource_link rows through the repositories INSIDE the
 * test transaction (DAMA rolls everything back). Fixture titles start with "x2_".
 */
final class ExerciseSaveDeleteCharacterizationTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private Connection $conn;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $session = new Session(new MockArraySessionStorage());
        Container::setSession($session);
        $request = Request::create('/main/exercise/exercise.class.php');
        $request->setSession($session);
        Container::setRequest($request);

        $this->conn = $container->get('doctrine')->getConnection();
        // Inserting resource_node rows deadlocks when two PHPUnit processes do it at the same time on the shared
        // database (verified: three copies of this very suite in parallel). A named lock (session level, not rolled
        // back with the test transaction) serializes the copies of this suite; it is released in tearDown().
        $this->conn->fetchOne("SELECT GET_LOCK('chamilo_test_resource_nodes', 300)");
        $_SERVER['HTTP_USER_AGENT'] = 'x2_agent';
        $_SERVER['REQUEST_URI'] = '/x2_uri';
        unset($_REQUEST['learnpath_id'], $_REQUEST['learnpath_item_id'], $_REQUEST['learnpath_item_view_id'], $_POST['language']);
        ChamiloSession::erase('questionList');
        $this->setContext($this->getUser('admin'), $this->getCourse(1));
        $this->loginToken(true);
    }

    /**
     * A web request has the admin in the Security token (ResourceListener falls back on it for the creator and
     * api_is_platform_admin() reads it); CLI/cron/import code has none.
     */
    private function loginToken(bool $on): void
    {
        $storage = self::getContainer()->get('security.token_storage');
        if (!$on) {
            $storage->setToken(null);

            return;
        }
        $admin = $this->getUser('admin');
        $storage->setToken(new UsernamePasswordToken($admin, 'main', $admin->getRoles()));
    }

    protected function tearDown(): void
    {
        ChamiloSession::erase('questionList');
        unset($_POST['language']);
        $this->conn->fetchOne("SELECT RELEASE_LOCK('chamilo_test_resource_nodes')");
        parent::tearDown();
    }

    private function setContext(User $user, Course $course, int $sessionId = 0): void
    {
        ChamiloSession::write('_user', ['id' => $user->getId()]);
        ChamiloSession::write('_real_cid', $course->getId());
        ChamiloSession::write('_cid', $course->getCode());
        ChamiloSession::write('_course', api_get_course_info($course->getCode()));
        ChamiloSession::write('sid', $sessionId);
        ChamiloSession::erase('login_as');
    }

    private function setSetting(string $name, string $value): void
    {
        self::getContainer()->get(SettingsManager::class)->updateSetting($name, $value);
    }

    private function newExercise(string $title = 'x2_quiz'): Exercise
    {
        $exercise = new Exercise();
        $exercise->updateTitle($title);

        return $exercise;
    }

    // ---------------------------------------------------------------- helpers (rows)

    private function makeSession(): int
    {
        $this->conn->insert('session', [
            'title' => 'x2_session_'.uniqid(),
            'nbr_courses' => 0,
            'nbr_users' => 0,
            'nbr_classes' => 0,
            'visibility' => 1,
            'status' => 0,
        ]);

        return (int) $this->conn->lastInsertId();
    }

    private function quizRow(int $id): array
    {
        $row = $this->conn->fetchAssociative('SELECT * FROM c_quiz WHERE iid = ?', [$id]);
        $this->assertIsArray($row, 'c_quiz row '.$id);

        return $row;
    }

    private function countLinks(int $nodeId, bool $onlyLive = true): int
    {
        $sql = 'SELECT COUNT(*) FROM resource_link WHERE resource_node_id = ?'.($onlyLive ? ' AND deleted_at IS NULL' : '');

        return (int) $this->conn->fetchOne($sql, [$nodeId]);
    }

    private function makeQuestion(string $title, int $type = 1, float $weight = 1.0, array $o = []): int
    {
        $this->conn->insert('c_quiz_question', $o + [
            'question' => $title,
            'ponderation' => $weight,
            'position' => 0,
            'type' => $type,
            'level' => 0,
            'mandatory' => 0,
        ]);

        return (int) $this->conn->lastInsertId();
    }

    private function link(int $quizId, int $questionId, int $order): void
    {
        $this->conn->insert('c_quiz_rel_question', [
            'quiz_id' => $quizId,
            'question_id' => $questionId,
            'question_order' => $order,
        ]);
    }

    private function makeCategory(string $title): int
    {
        $this->conn->insert('c_quiz_question_category', ['title' => $title]);

        return (int) $this->conn->lastInsertId();
    }

    private function categorize(int $questionId, int $categoryId): void
    {
        $this->conn->insert('c_quiz_question_rel_category', ['question_id' => $questionId, 'category_id' => $categoryId]);
    }

    private function savedExercise(string $title = 'x2_quiz', array $props = []): Exercise
    {
        $exercise = $this->newExercise($title);
        foreach ($props as $k => $v) {
            $exercise->{$k} = $v;
        }
        $exercise->save();
        $this->assertGreaterThan(0, $exercise->getId());

        return $exercise;
    }

    private function reread(int $id, bool $parse = true): Exercise
    {
        $e = new Exercise();
        $this->assertTrue($e->read($id, $parse));

        return $e;
    }

    // ---------------------------------------------------------------- Exercise::save()

    // ---------------------------------------------------------------- Exercise::delete()

    // ---------------------------------------------------------------- Exercise::copyExercise()

    // ---------------------------------------------------------------- Question::save() / duplicate()

    private function newQuestion(string $title, int $type = UNIQUE_ANSWER, float $weight = 2.0): Question
    {
        $q = Question::getInstance($type);
        $q->updateTitle($title);
        $q->updateWeighting($weight);
        $q->updateDescription('x2 desc');

        return $q;
    }

    public function testDuplicateSetsTheCreatorWithoutASecurityToken(): void
    {
        $src = $this->makeQuestion('x2_dup_notoken');
        $origin = Question::read($src);
        $this->loginToken(false);

        // CLI, cron and import code has no Security token: save() sets the creator explicitly, so must duplicate().
        $newId = (int) $origin->duplicate();

        $this->assertGreaterThan(0, $newId);
        $nodeId = (int) $this->conn->fetchOne('SELECT resource_node_id FROM c_quiz_question WHERE iid = ?', [$newId]);
        $this->assertSame(
            (int) $this->getUser('admin')->getId(),
            (int) $this->conn->fetchOne('SELECT creator_id FROM resource_node WHERE id = ?', [$nodeId])
        );
    }

    // ---------------------------------------------------------------- in-memory list

    // ---------------------------------------------------------------- selection (random / by category)

    /**
     * @return array{0: Exercise, 1: int[]} quiz with 6 questions q0..q5 in order 1..6
     */
    private function quizOfSix(array $props = []): array
    {
        $e = $this->savedExercise('x2_six', $props);
        $ids = [];
        for ($i = 0; $i < 6; $i++) {
            $ids[$i] = $this->makeQuestion('x2_six_q'.$i);
            $this->link($e->getId(), $ids[$i], $i + 1);
        }

        return [$this->reread($e->getId()), $ids];
    }

    private function categorizedQuiz(int $type): array
    {
        [$e, $ids] = $this->quizOfSix(['questionSelectionType' => $type]);
        $catB = $this->makeCategory('x2_sel_b');
        $catA = $this->makeCategory('x2_sel_a');
        // B is created first (lower id) but sorts after A by title
        $this->categorize($ids[0], $catB);
        $this->categorize($ids[1], $catA);
        $this->categorize($ids[2], $catB);
        $this->categorize($ids[3], $catA);
        $this->categorize($ids[4], $catA);
        $e->saveCategoriesInExercise([$catB => 2, $catA => 2]);

        return [$this->reread($e->getId()), $ids, $catA, $catB];
    }

    // ---------------------------------------------------------------- results access / blocking

    private function setExtra(string $variable, int $quizId, string $value): void
    {
        $fieldId = (int) $this->conn->fetchOne(
            'SELECT id FROM extra_field WHERE variable = ? AND item_type = ?',
            [$variable, ExtraField::EXERCISE_FIELD_TYPE]
        );
        if (0 === $fieldId) {
            $this->conn->insert('extra_field', [
                'item_type' => ExtraField::EXERCISE_FIELD_TYPE,
                'value_type' => ExtraField::FIELD_TYPE_TEXT,
                'variable' => $variable,
                'display_text' => $variable,
                'visible_to_self' => 1,
                'visible_to_others' => 1,
                'changeable' => 1,
                'filter' => 0,
                'created_at' => '2020-01-01 00:00:00',
            ]);
            $fieldId = (int) $this->conn->lastInsertId();
        }
        $this->conn->insert('extra_field_values', [
            'field_id' => $fieldId,
            'item_id' => $quizId,
            'field_value' => $value,
            'created_at' => '2020-01-01 00:00:00',
            'updated_at' => '2020-01-01 00:00:00',
        ]);
    }

    // ---------------------------------------------------------------- attempts

    // ---------------------------------------------------------------- results page configuration read-back

    // ---------------------------------------------------------------- mail notification selection

    private function messageCount(): int
    {
        return (int) $this->conn->fetchOne('SELECT COUNT(*) FROM message');
    }

    /**
     * @param int[] $options
     */
    private function notifier(array $options): Exercise
    {
        $this->setSetting('exercise.allow_notification_setting_per_exercise', 'true');
        $e = $this->savedExercise('x2_mail_'.implode('', $options));
        $e->setNotifications($options);

        return $e;
    }

    // ---------------------------------------------------------------- generateStats (gradebook link statistics)

    private function exe(int $quizId, int $userId, float $score, float $max, string $status, string $date): int
    {
        $this->conn->insert('track_e_exercises', [
            'exe_user_id' => $userId, 'c_id' => 1, 'session_id' => null, 'exe_exo_id' => $quizId,
            'exe_date' => $date, 'score' => $score, 'max_score' => $max, 'user_ip' => '10.0.0.1',
            'status' => $status, 'data_tracking' => '', 'start_date' => $date, 'steps_counter' => 0,
            'orig_lp_id' => 0, 'orig_lp_item_id' => 0, 'exe_duration' => 0, 'orig_lp_item_view_id' => 0,
            'questions_to_check' => '',
        ]);

        return (int) $this->conn->lastInsertId();
    }

    /**
     * @return array{0: Exercise, 1: int} quiz with one 10 points question, and the id of its gradebook link
     */
    private function gradedQuiz(): array
    {
        $e = $this->savedExercise('x2_graded');
        $q = $this->makeQuestion('x2_graded_q', UNIQUE_ANSWER, 10.0);
        $this->link($e->getId(), $q, 1);
        $this->conn->insert('course_rel_user', ['user_id' => 2, 'c_id' => 1, 'relation_type' => 0, 'status' => 5, 'progress' => 0]);
        $this->conn->insert('gradebook_category', [
            'c_id' => 1, 'title' => 'x2_gb_cat', 'weight' => 100, 'visible' => 1, 'locked' => 0,
            'generate_certificates' => 0, 'is_requirement' => 0, 'calculation_mode' => 'weighted_average',
        ]);
        $categoryId = (int) $this->conn->lastInsertId();
        $this->conn->insert('gradebook_link', [
            'ref_id' => (int) $this->quizRow($e->getId())['resource_node_id'], 'c_id' => 1, 'category_id' => $categoryId,
            'type' => LINK_EXERCISE, 'created_at' => '2020-01-01 00:00:00', 'weight' => 10, 'visible' => 1, 'locked' => 0,
        ]);

        $linkId = (int) $this->conn->lastInsertId();

        return [$this->reread($e->getId()), $linkId];
    }

    // ---------------------------------------------------------------- tool visibility guard of the result pages

    /**
     * Source-level pin (the pages are procedural and end in api_not_allowed()/exit): the third argument of
     * api_protect_course_script() is the TOOL NAME checked against the course tool visibility. Passing `true`
     * becomes the string "1", no tool is called "1", and a student could keep using the pages of a course whose
     * teacher hid the tests tool.
     */
    public function testResultPagesNameTheQuizToolInTheCourseScriptGuard(): void
    {
        foreach (['stats.php', 'exercise_report.php', 'exercise_show.php'] as $page) {
            $source = (string) file_get_contents(__DIR__.'/../../../public/main/exercise/'.$page);
            $this->assertMatchesRegularExpression('/api_protect_course_script\([^;]*TOOL_QUIZ\)/', $source, $page);
            $this->assertDoesNotMatchRegularExpression('/api_protect_course_script\([^;]*, true\)/', $source, $page);
        }
        $this->assertSame('quiz', TOOL_QUIZ);
        $this->assertSame(
            1,
            (int) $this->conn->fetchOne("SELECT COUNT(DISTINCT title) FROM tool WHERE title = 'quiz'"),
            'the tool table knows the tool by this name'
        );
    }
}
