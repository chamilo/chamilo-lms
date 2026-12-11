<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Database;
use Doctrine\DBAL\Connection;
use ExerciseLib;
use FillBlanks;
use GradebookUtils;
use learnpath_processor;
use ReflectionMethod;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Attempt corrections (score, pending attempts, learning path view), the fill-the-blanks result matrix, the weights
 * of a gradebook category and the learning path search result lookup, all read/written with DQL. Titles start
 * with "w6x_" (sibling test files run against the same database).
 */
final class W6WorkExerciseQueriesTest extends KernelTestCase
{
    private const COURSE_ID = 1;
    private const OTHER_COURSE_ID = 2;
    private const USER_ID = 1;
    private const OTHER_USER_ID = 2;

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
        $session->set('_real_cid', self::COURSE_ID);
    }

    private function conn(): Connection
    {
        return Database::getManager()->getConnection();
    }

    private function newQuiz(string $title): int
    {
        $this->conn()->executeStatement(
            "INSERT INTO c_quiz (title, type, random, random_answers, results_disabled, max_attempt, feedback_type,
                expired_time, propagate_neg, review_answers, random_by_category, display_category_name,
                hide_question_title, page_result_configuration)
             VALUES (?, 1, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, '{}')",
            [$title]
        );

        return (int) $this->conn()->lastInsertId();
    }

    private function newAttempt(int $quizId, int $userId, string $status = 'incomplete', int $courseId = self::COURSE_ID, float $score = 1.0): int
    {
        $this->conn()->executeStatement(
            "INSERT INTO track_e_exercises (exe_user_id, c_id, exe_exo_id, exe_date, score, max_score, user_ip, status,
                data_tracking, start_date, steps_counter, orig_lp_id, orig_lp_item_id, exe_duration,
                orig_lp_item_view_id, questions_to_check)
             VALUES (?, ?, ?, '2030-01-01 10:00:00', ?, 10, '127.0.0.1', ?, '', '2030-01-01 09:00:00', 1, 0, 0, 0, 0, '')",
            [$userId, $courseId, $quizId, $score, $status]
        );

        return (int) $this->conn()->lastInsertId();
    }

    private function addAnswer(int $exeId, int $userId, int $questionId, string $answer, string $tms): void
    {
        $this->conn()->executeStatement(
            "INSERT INTO track_e_attempt (exe_id, user_id, question_id, answer, teacher_comment, marks, tms, seconds_spent)
             VALUES (?, ?, ?, ?, '', 0, ?, 0)",
            [$exeId, $userId, $questionId, $answer, $tms]
        );
    }

    private function scoreOf(int $exeId): float
    {
        return (float) $this->conn()->fetchOne('SELECT score FROM track_e_exercises WHERE exe_id = ?', [$exeId]);
    }

    private function statusOf(int $exeId): string
    {
        return (string) $this->conn()->fetchOne('SELECT status FROM track_e_exercises WHERE exe_id = ?', [$exeId]);
    }

    public function testUpdateAttemptScoreChangesOnlyTheGivenAttempt(): void
    {
        $quiz = $this->newQuiz('w6x_score');
        $a = $this->newAttempt($quiz, self::USER_ID, 'completed', self::COURSE_ID, 1.0);
        $b = $this->newAttempt($quiz, self::USER_ID, 'completed', self::COURSE_ID, 2.0);

        ExerciseLib::updateAttemptScore($a, 7.5);

        $this->assertSame(7.5, $this->scoreOf($a));
        $this->assertSame(2.0, $this->scoreOf($b), 'a sibling attempt keeps its score');
    }

    public function testCloseIncompleteAttemptOnlyClosesPendingAttemptsOfTheCourse(): void
    {
        $quiz = $this->newQuiz('w6x_close');
        $pending = $this->newAttempt($quiz, self::USER_ID, 'incomplete');
        $done = $this->newAttempt($quiz, self::USER_ID, 'completed');
        $foreign = $this->newAttempt($quiz, self::USER_ID, 'incomplete', self::OTHER_COURSE_ID);

        $this->assertSame(0, ExerciseLib::closeIncompleteAttempt($done, self::COURSE_ID), 'a finished attempt is not touched');
        $this->assertSame(0, ExerciseLib::closeIncompleteAttempt($foreign, self::COURSE_ID), 'an attempt of another course is not closed');
        $this->assertSame(1, ExerciseLib::closeIncompleteAttempt($pending, self::COURSE_ID));

        $this->assertSame('', $this->statusOf($pending));
        $this->assertSame('completed', $this->statusOf($done));
        $this->assertSame('incomplete', $this->statusOf($foreign));
    }

    public function testUpdateLpItemViewScoreSetsTheStatusOnlyWhenGiven(): void
    {
        $this->conn()->executeStatement(
            "INSERT INTO c_lp_item_view (view_count, start_time, total_time, score, status) VALUES (1, 0, 0, 1, 'incomplete')"
        );
        $iid = (int) $this->conn()->lastInsertId();
        $this->conn()->executeStatement(
            "INSERT INTO c_lp_item_view (view_count, start_time, total_time, score, status) VALUES (1, 0, 0, 1, 'incomplete')"
        );
        $other = (int) $this->conn()->lastInsertId();

        ExerciseLib::updateLpItemViewScore($iid, 4.5);
        $row = $this->conn()->fetchAssociative('SELECT score, status FROM c_lp_item_view WHERE iid = ?', [$iid]);
        $this->assertSame(4.5, (float) $row['score']);
        $this->assertSame('incomplete', $row['status'], 'no status given: unchanged');

        ExerciseLib::updateLpItemViewScore($iid, 6.0, 'failed');
        $row = $this->conn()->fetchAssociative('SELECT score, status FROM c_lp_item_view WHERE iid = ?', [$iid]);
        $this->assertSame(6.0, (float) $row['score']);
        $this->assertSame('failed', $row['status']);

        $this->assertSame('incomplete', $this->conn()->fetchOne('SELECT status FROM c_lp_item_view WHERE iid = ?', [$other]));
    }

    public function testFillTheBlankResultReadsTheAttemptsOfTheTestStudentsAndPeriodOldestFirst(): void
    {
        $quiz = $this->newQuiz('w6x_fib');
        $otherQuiz = $this->newQuiz('w6x_fib_other');
        $question = 987001;
        $answer = static fn (string $given): string => '[Paris]['.$given.'][1]::10:200:0@';

        $first = $this->newAttempt($quiz, self::USER_ID, 'completed');
        $second = $this->newAttempt($quiz, self::USER_ID, 'completed');
        $foreignQuiz = $this->newAttempt($otherQuiz, self::USER_ID, 'completed');
        $foreignCourse = $this->newAttempt($quiz, self::OTHER_USER_ID, 'completed', self::OTHER_COURSE_ID);
        $outside = $this->newAttempt($quiz, self::USER_ID, 'completed');

        // Oldest first: the wrong answer is overwritten by the later right one.
        $this->addAnswer($first, self::USER_ID, $question, $answer('London'), '2030-02-01 10:00:00');
        $this->addAnswer($second, self::USER_ID, $question, $answer('Paris'), '2030-02-02 10:00:00');
        // Not selected: other test, other course, other question, out of the period, other student.
        $this->addAnswer($foreignQuiz, self::USER_ID, $question, $answer('London'), '2030-02-03 10:00:00');
        $this->addAnswer($foreignCourse, self::OTHER_USER_ID, $question, $answer('Paris'), '2030-02-03 10:00:00');
        $this->addAnswer($second, self::USER_ID, $question + 1, $answer('London'), '2030-02-03 10:00:00');
        $this->addAnswer($outside, self::USER_ID, $question, $answer('London'), '2031-01-01 10:00:00');

        $result = FillBlanks::getFillTheBlankResult($quiz, $question, [self::USER_ID], '2030-02-01', '2030-02-28 23:59:59');

        $this->assertSame([self::USER_ID => [0 => 0]], $result, 'the later right answer wins, nothing else is counted');
        $this->assertSame([], FillBlanks::getFillTheBlankResult($quiz, $question, [self::OTHER_USER_ID], '2030-02-01', '2030-02-28'), 'the other student has no attempt in this course');
        $this->assertSame([], FillBlanks::getFillTheBlankResult($quiz, $question, [], '2030-02-01', '2030-02-28'));
    }

    public function testFillTheBlankPeriodIncludesBothBoundaries(): void
    {
        $quiz = $this->newQuiz('w6x_fib_bounds');
        $question = 987002;
        $right = '[Paris][Paris][1]::10:200:0@';

        $atStart = $this->newAttempt($quiz, self::USER_ID, 'completed');
        $atEnd = $this->newAttempt($quiz, self::OTHER_USER_ID, 'completed');
        $this->addAnswer($atStart, self::USER_ID, $question, $right, '2030-04-01 00:00:00');
        $this->addAnswer($atEnd, self::OTHER_USER_ID, $question, $right, '2030-04-30 23:59:59');

        $this->assertArrayHasKey(self::USER_ID, FillBlanks::getFillTheBlankResult($quiz, $question, [self::USER_ID], '2030-04-01 00:00:00', '2030-04-30 23:59:59'), 'an answer at the very start is in the period');
        $this->assertArrayHasKey(self::OTHER_USER_ID, FillBlanks::getFillTheBlankResult($quiz, $question, [self::OTHER_USER_ID], '2030-04-01 00:00:00', '2030-04-30 23:59:59'), 'an answer at the very end is in the period');
    }

    public function testCategoryLinkRowsListTheLinksOfTheCategoryOnly(): void
    {
        $conn = $this->conn();
        $node = static function (Connection $conn, string $title): int {
            $conn->executeStatement(
                'INSERT INTO resource_node (resource_type_id, parent_id, title, slug, created_at, updated_at, public, uuid)
                 VALUES (32, NULL, ?, ?, NOW(), NOW(), 0, UNHEX(REPLACE(UUID(), \'-\', \'\')))',
                [$title, $title]
            );

            return (int) $conn->lastInsertId();
        };
        $category = static function (Connection $conn, string $title): int {
            $conn->executeStatement(
                'INSERT INTO gradebook_category (title, weight, visible, locked, generate_certificates) VALUES (?, 100, 1, 0, 0)',
                [$title]
            );

            return (int) $conn->lastInsertId();
        };
        $cat = $category($conn, 'w6x_cat');
        $otherCat = $category($conn, 'w6x_cat_other');
        $link = static function (Connection $conn, int $categoryId, int $nodeId, int $type, float $weight): int {
            $conn->executeStatement(
                'INSERT INTO gradebook_link (category_id, ref_id, type, created_at, weight, visible, locked)
                 VALUES (?, ?, ?, NOW(), ?, 1, 0)',
                [$categoryId, $nodeId, $type, $weight]
            );

            return (int) $conn->lastInsertId();
        };
        $one = $link($conn, $cat, $node($conn, 'w6x_n1'), 1, 30);
        $two = $link($conn, $cat, $node($conn, 'w6x_n2'), 4, 70);
        $link($conn, $otherCat, $node($conn, 'w6x_n3'), 1, 55);

        $rows = GradebookUtils::getCategoryLinkRows($cat);

        $this->assertSame([$one, $two], array_column($rows, 'id'));
        $this->assertSame([1, 4], array_column($rows, 'type'));
        $this->assertEquals([30, 70], array_column($rows, 'weight'));
        $this->assertSame([], GradebookUtils::getCategoryLinkRows(0));
    }

    public function testLearningPathSearchInformationReadsTheFirstItemAndItsDocument(): void
    {
        $this->conn()->executeStatement(
            "INSERT INTO c_lp (lp_type, title, path, force_commit, content_maker, content_license, js_lib, debug, theme,
                author, prerequisite, hide_toc_frame, seriousgame_mode, autolaunch, max_attempts, subscribe_users,
                created_on, modified_on)
             VALUES (1, 'w6x_lp', '', 0, '', '', '', 0, '', 'w6x_author', 0, 0, 0, 0, 0, 0, '2030-01-01 00:00:00', '2030-01-01 00:00:00')"
        );
        $lp = (int) $this->conn()->lastInsertId();
        $this->conn()->executeStatement(
            "INSERT INTO c_document (title, filetype, readonly, template) VALUES ('w6x_pic.png.html', 'file', 0, 0)"
        );
        $doc = (int) $this->conn()->lastInsertId();
        $item = function (int $order, string $path) use ($lp): void {
            $this->conn()->executeStatement(
                "INSERT INTO c_lp_item (lp_id, title, item_type, ref, path, min_score, display_order, launch_data, lvl)
                 VALUES (?, 'w6x_item', 'document', '', ?, 0, ?, '', 1)",
                [$lp, $path, $order]
            );
        };
        $item(2, '999999');
        $item(1, (string) $doc);

        $courseCode = (string) $this->conn()->fetchOne('SELECT code FROM course WHERE id = ?', [self::COURSE_ID]);
        $processor = new learnpath_processor([]);
        $method = new ReflectionMethod($processor, 'get_information');
        $method->setAccessible(true);

        [$thumbnail, $image, $name, $author] = $method->invoke($processor, $courseCode, $lp, true);
        $this->assertStringEndsWith('/document/w6x_pic_thumb.png', $thumbnail);
        $this->assertStringEndsWith('/document/w6x_pic.png', $image);
        $this->assertSame('w6x_lp', $name);
        $this->assertSame('w6x_author', $author);

        [$thumbnail, $image, $name, $author] = $method->invoke($processor, $courseCode, $lp, false);
        $this->assertSame('w6x_lp', $name, 'without document id the first item is enough');
        $this->assertSame('w6x_author', $author);

        $this->assertSame(['', '', '', ''], $method->invoke($processor, $courseCode, 0, false), 'unknown lp: empty answer, no notice');
    }
}
