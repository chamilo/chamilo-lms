<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\Session as SessionEntity;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\GridFilter;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Repository\CQuizRepository;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Tracking;

use const SORT_NUMERIC;

/**
 * Tracking::get_exercise_progress(), the data of the exercise progress grid (model.ajax.php get_exercise_progress).
 *
 * It used to fatal on every call (count($sessions > 0) is a TypeError, the SQL read c_id columns that no longer
 * exist and the visibility check called a removed function): these tests pin the repaired behaviour, with the
 * structured grid options model.ajax.php hands over. Fixtures start with "epg_".
 */
final class TrackingExerciseProgressTest extends KernelTestCase
{
    use ChamiloTestTrait;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        Container::setContainer($container);
        Container::setLegacyServices($container);
        $session = new Session(new MockArraySessionStorage());
        Container::setSession($session);
        $request = Request::create('/main/inc/ajax/model.ajax.php');
        $request->setSession($session);
        Container::setRequest($request);
    }

    private function conn(): Connection
    {
        return Database::getManager()->getConnection();
    }

    /**
     * @param list<array{0: string, 1: string, 2: string}> $rules  [field, operator, value]
     * @param array{0: string, 1: string, 2: string}|null  $search the single search rule
     */
    private function gridOptions(array $rules = [], string $groupOperator = 'AND', ?array $search = null, ?array $order = null, ?array $limit = null): array
    {
        $options = [
            'filters' => array_map(static fn (array $rule): GridFilter => new GridFilter($rule[0], $rule[1], $rule[2]), $rules),
            'group_operator' => $groupOperator,
            'search_filter' => null !== $search ? new GridFilter($search[0], $search[1], $search[2]) : null,
        ];
        if (null !== $order) {
            $options['order'] = $order;
        }
        if (null !== $limit) {
            $options['limit'] = $limit;
        }

        return $options;
    }

    private function learner(string $username, string $firstname, string $lastname): User
    {
        $user = $this->createUser($username);
        $this->conn()->executeStatement(
            'UPDATE user SET firstname = ?, lastname = ? WHERE id = ?',
            [$firstname, $lastname, $user->getId()]
        );

        return $user;
    }

    private function sessionCourse(SessionEntity $session, Course $course): void
    {
        $this->conn()->executeStatement(
            'INSERT INTO session_rel_course (session_id, c_id, position, nbr_users) VALUES (?, ?, 0, 0)',
            [$session->getId(), $course->getId()]
        );
    }

    /**
     * A quiz of the course, published (or not) in the course and in each of the sessions.
     *
     * @param SessionEntity[] $sessions
     */
    private function quiz(Course $course, string $title, array $sessions = [], int $visibility = ResourceLink::VISIBILITY_PUBLISHED, bool $inCourse = true): CQuiz
    {
        $quiz = (new CQuiz())
            ->setTitle($title)
            ->setParent($course)
            ->setCreator($this->getAdmin())
        ;
        if ($inCourse) {
            $quiz->addCourseLink($course, null, null, $visibility);
        }
        foreach ($sessions as $session) {
            $quiz->addCourseLink($course, $session, null, $visibility);
        }
        self::getContainer()->get(CQuizRepository::class)->create($quiz);

        return $quiz;
    }

    private function question(CQuiz $quiz, string $text, string $description, int $order = 1): int
    {
        $this->conn()->executeStatement(
            'INSERT INTO c_quiz_question (question, description, ponderation, position, type, level, mandatory) VALUES (?, ?, 1, ?, 1, 1, 0)',
            [$text, $description, $order]
        );
        $questionId = (int) $this->conn()->lastInsertId();
        $this->conn()->executeStatement(
            'INSERT INTO c_quiz_rel_question (question_id, quiz_id, question_order) VALUES (?, ?, ?)',
            [$questionId, $quiz->getIid(), $order]
        );

        return $questionId;
    }

    private function answer(int $questionId, string $text, int $correct): int
    {
        $this->conn()->executeStatement(
            'INSERT INTO c_quiz_answer (question_id, answer, correct, ponderation, position) VALUES (?, ?, ?, 1, 1)',
            [$questionId, $text, $correct]
        );

        return (int) $this->conn()->lastInsertId();
    }

    /**
     * One attempt at the quiz with one answered question.
     */
    private function attempt(User $user, Course $course, ?SessionEntity $session, CQuiz $quiz, int $questionId, int|string $answer, string $when): int
    {
        $this->conn()->executeStatement(
            "INSERT INTO track_e_exercises (exe_user_id, c_id, session_id, exe_exo_id, exe_date, score, max_score, user_ip, status, data_tracking, start_date, steps_counter, orig_lp_id, orig_lp_item_id, exe_duration, orig_lp_item_view_id, questions_to_check)
             VALUES (?, ?, ?, ?, ?, 0, 1, '', '', '', ?, 0, 0, 0, 0, 0, '')",
            [$user->getId(), $course->getId(), $session?->getId(), $quiz->getIid(), $when, $when]
        );
        $exeId = (int) $this->conn()->lastInsertId();
        $this->conn()->executeStatement(
            "INSERT INTO track_e_attempt (exe_id, user_id, question_id, answer, teacher_comment, marks, tms, seconds_spent) VALUES (?, ?, ?, ?, '', 0, ?, 0)",
            [$exeId, $user->getId(), $questionId, (string) $answer, $when]
        );

        return $exeId;
    }

    /**
     * Course + session with two quizzes and three attempts:
     *   Ann Zed  - Alpha quiz - "Capital of France?" - Paris (right) - 2026-01-10 10:00
     *   Bob Yan  - Alpha quiz - "Capital of France?" - Rome (wrong)  - 2026-01-11 11:00
     *   Ann Zed  - Beta quiz  - "Two plus two?"      - 4 (right)     - 2026-01-12 12:00
     *
     * @return array<string, mixed>
     */
    private function classroom(string $tag): array
    {
        $course = $this->createCourse($tag.'_course');
        $session = $this->createSession($tag.'_session');
        $this->sessionCourse($session, $course);
        $ann = $this->learner($tag.'_ann', 'Ann', 'Zed');
        $bob = $this->learner($tag.'_bob', 'Bob', 'Yan');
        $alpha = $this->quiz($course, 'Alpha quiz', [$session]);
        $beta = $this->quiz($course, 'Beta quiz', [$session]);
        $q1 = $this->question($alpha, 'Capital of France?', 'geo');
        $paris = $this->answer($q1, 'Paris', 1);
        $rome = $this->answer($q1, 'Rome', 0);
        $q2 = $this->question($beta, 'Two plus two?', 'math');
        $four = $this->answer($q2, '4', 1);
        $this->attempt($ann, $course, $session, $alpha, $q1, $paris, '2026-01-10 10:00:00');
        $this->attempt($bob, $course, $session, $alpha, $q1, $rome, '2026-01-11 11:00:00');
        $this->attempt($ann, $course, $session, $beta, $q2, $four, '2026-01-12 12:00:00');

        return compact('course', 'session', 'ann', 'bob', 'alpha', 'beta', 'q1', 'q2', 'paris', 'rome', 'four');
    }

    /**
     * @return list<string> one column of the rows, in order
     */
    private function column(array $rows, string $key): array
    {
        return array_map(static fn (array $row) => (string) $row[$key], $rows);
    }

    private function progress(array $c, array $options = [], int $exerciseId = 0, ?string $from = null, ?string $to = null): array
    {
        return Tracking::get_exercise_progress($c['session']->getId(), $c['course']->getId(), $exerciseId, $from, $to, $options);
    }

    public function testRowsOfTheSessionCourseCarryEverythingTheGridShows(): void
    {
        $c = $this->classroom('epg_rows');

        $rows = $this->progress($c, $this->gridOptions(order: ['time', 'ASC']));

        self::assertCount(3, $rows);
        $first = $rows[0];
        self::assertSame('epg_rows_session', $first['session']);
        self::assertSame((int) $c['session']->getId(), (int) $first['session_id']);
        self::assertSame('c'.$c['course']->getId().'_e'.$c['alpha']->getIid(), $first['exercise_id']);
        self::assertSame((int) $c['alpha']->getIid(), (int) $first['quiz_id']);
        self::assertSame('Alpha quiz', $first['quiz_title']);
        self::assertSame('epg_rows_ann', $first['username']);
        self::assertSame('Ann', $first['firstname']);
        self::assertSame('Zed', $first['lastname']);
        self::assertSame('2026-01-10 10:00:00', $first['time']);
        self::assertSame((int) $c['q1'], (int) $first['question_id']);
        self::assertSame('Capital of France?', $first['question']);
        self::assertSame('geo', $first['description']);
        self::assertSame('Paris', $first['answer']);
        self::assertSame(get_lang('Yes'), $first['correct']);
        self::assertSame('Rome', $rows[1]['answer']);
        self::assertSame(get_lang('No'), $rows[1]['correct'], 'A wrong answer reads No.');
        self::assertSame(get_lang('Yes'), $rows[2]['correct']);
    }

    public function testNothingIsReturnedWithoutSessionAndCourse(): void
    {
        $this->classroom('epg_none');

        self::assertSame([], Tracking::get_exercise_progress(0, 0));
    }

    public function testSessionAloneReportsEveryCourseOfTheSessionWithoutMixingTheirAnswers(): void
    {
        $c = $this->classroom('epg_multi');
        $course2 = $this->createCourse('epg_multi_course2');
        $this->sessionCourse($c['session'], $course2);
        $quiz2 = $this->quiz($course2, 'Gamma quiz', [$c['session']]);
        $q3 = $this->question($quiz2, 'Colour of the sky?', 'sky');
        $blue = $this->answer($q3, 'Blue', 1);
        $this->attempt($c['ann'], $course2, $c['session'], $quiz2, $q3, $blue, '2026-01-13 13:00:00');

        $rows = Tracking::get_exercise_progress($c['session']->getId(), 0);

        self::assertCount(4, $rows);
        $byTitle = [];
        foreach ($rows as $row) {
            $byTitle[$row['quiz_title']][] = $row['answer'];
        }
        self::assertSame(['Blue'], $byTitle['Gamma quiz'], 'The rows of the second course keep their own answer.');
        self::assertEqualsCanonicalizing(['Paris', 'Rome'], $byTitle['Alpha quiz'], 'The rows of the first course are not rewritten by the second course.');
        self::assertSame(['4'], $byTitle['Beta quiz']);
    }

    public function testCourseAloneReportsTheAttemptsOfItsSessions(): void
    {
        $c = $this->classroom('epg_course');
        // An attempt in the base course, outside any session, and an attempt of another course.
        $q = $this->question($c['alpha'], 'Extra?', 'x', 2);
        $a = $this->answer($q, 'Yes', 1);
        $this->attempt($c['ann'], $c['course'], null, $c['alpha'], $q, $a, '2026-01-14 14:00:00');
        $other = $this->createCourse('epg_course_other');
        $otherQuiz = $this->quiz($other, 'Other quiz');
        $oq = $this->question($otherQuiz, 'Other?', 'o');
        $oa = $this->answer($oq, 'O', 1);
        $this->attempt($c['ann'], $other, null, $otherQuiz, $oq, $oa, '2026-01-15 15:00:00');

        $rows = Tracking::get_exercise_progress(0, $c['course']->getId());

        self::assertCount(3, $rows, 'Course alone: the attempts of the sessions of the course, not the base-course one nor another course.');
        self::assertNotContains('Other quiz', $this->column($rows, 'quiz_title'));
        self::assertSame(['epg_course_session'], array_values(array_unique($this->column($rows, 'session'))));
    }

    public function testCourseWithoutSessionReportsItsOwnAttemptsWithAnEmptySession(): void
    {
        $course = $this->createCourse('epg_nosession_course');
        $user = $this->learner('epg_nosession_user', 'Una', 'Solo');
        $quiz = $this->quiz($course, 'Solo quiz');
        $q = $this->question($quiz, 'Solo?', 's');
        $a = $this->answer($q, 'Sure', 1);
        $this->attempt($user, $course, null, $quiz, $q, $a, '2026-02-01 08:00:00');

        $rows = Tracking::get_exercise_progress(0, $course->getId());

        self::assertCount(1, $rows);
        self::assertSame('', $rows[0]['session']);
        self::assertSame('Solo quiz', $rows[0]['quiz_title']);
    }

    public function testSessionAndCourseTogetherLimitToThatSession(): void
    {
        $c = $this->classroom('epg_both');
        $session2 = $this->createSession('epg_both_session2');
        $this->sessionCourse($session2, $c['course']);
        $quiz = $this->quiz($c['course'], 'Delta quiz', [$session2]);
        $q = $this->question($quiz, 'Delta?', 'd');
        $a = $this->answer($q, 'D', 1);
        $this->attempt($c['ann'], $c['course'], $session2, $quiz, $q, $a, '2026-01-20 10:00:00');

        self::assertCount(3, $this->progress($c));
        self::assertSame(['Delta quiz'], $this->column(Tracking::get_exercise_progress($session2->getId(), $c['course']->getId()), 'quiz_title'));
    }

    public function testOnlyTheQuizzesVisibleInTheContextAreShown(): void
    {
        $c = $this->classroom('epg_vis');
        $hidden = $this->quiz($c['course'], 'Hidden quiz', [$c['session']], ResourceLink::VISIBILITY_DRAFT);
        $q = $this->question($hidden, 'Hidden?', 'h');
        $a = $this->answer($q, 'H', 1);
        $this->attempt($c['ann'], $c['course'], $c['session'], $hidden, $q, $a, '2026-01-16 10:00:00');
        // Published in the base course only: still shown in the session (the course content shows in sessions).
        $base = $this->quiz($c['course'], 'Base quiz');
        $bq = $this->question($base, 'Base?', 'b');
        $ba = $this->answer($bq, 'B', 1);
        $this->attempt($c['ann'], $c['course'], $c['session'], $base, $bq, $ba, '2026-01-17 10:00:00');

        $titles = $this->column($this->progress($c, $this->gridOptions(order: ['quiz_title', 'ASC'])), 'quiz_title');

        self::assertNotContains('Hidden quiz', $titles);
        self::assertSame(['Alpha quiz', 'Alpha quiz', 'Base quiz', 'Beta quiz'], $titles);
    }

    public function testTheVisibilityIsThatOfTheSessionOfTheAttempt(): void
    {
        $c = $this->classroom('epg_vsess');
        $session2 = $this->createSession('epg_vsess_session2');
        $this->sessionCourse($session2, $c['course']);
        // Draft in the course, published in the first session, draft in the second one.
        $quiz = $this->quiz($c['course'], 'Session quiz', [], ResourceLink::VISIBILITY_DRAFT);
        $quiz->addCourseLink($c['course'], $c['session'], null, ResourceLink::VISIBILITY_PUBLISHED);
        $quiz->addCourseLink($c['course'], $session2, null, ResourceLink::VISIBILITY_DRAFT);
        $this->getEntityManager()->flush();
        $q = $this->question($quiz, 'Visible here?', 'v');
        $a = $this->answer($q, 'Here', 1);
        $this->attempt($c['ann'], $c['course'], $session2, $quiz, $q, $a, '2026-01-21 10:00:00');
        $this->attempt($c['ann'], $c['course'], $c['session'], $quiz, $q, $a, '2026-01-22 10:00:00');

        $rows = Tracking::get_exercise_progress(0, $c['course']->getId(), (int) $quiz->getIid());

        self::assertSame([(int) $c['session']->getId()], array_map(static fn (array $row): int => (int) $row['session_id'], $rows), 'Only the attempt of the session where the quiz is published, whichever attempt comes first.');
    }

    public function testAnAttemptIsReportedInItsOwnCourseOnly(): void
    {
        $c = $this->classroom('epg_oncourse');
        $course2 = $this->createCourse('epg_oncourse_course2');
        $this->sessionCourse($c['session'], $course2);
        // The same quiz is published in both courses, the attempts were made in the first one.
        $c['alpha']->addCourseLink($course2, $c['session']);
        $this->getEntityManager()->flush();

        $rows = Tracking::get_exercise_progress($c['session']->getId(), 0, (int) $c['alpha']->getIid());

        self::assertCount(2, $rows, 'Paris and Rome, each once.');
    }

    public function testExerciseFilterKeepsOneQuiz(): void
    {
        $c = $this->classroom('epg_exo');

        $rows = $this->progress($c, [], (int) $c['beta']->getIid());

        self::assertSame(['Beta quiz'], $this->column($rows, 'quiz_title'));
    }

    public function testDateRangeIncludesTheWholeLastDay(): void
    {
        $c = $this->classroom('epg_date');

        $order = $this->gridOptions(order: ['time', 'ASC']);

        self::assertSame(['2026-01-10 10:00:00', '2026-01-11 11:00:00'], $this->column($this->progress($c, $order, 0, '2026-01-10', '2026-01-11'), 'time'));
        self::assertSame(['2026-01-12 12:00:00'], $this->column($this->progress($c, $order, 0, '2026-01-12', '2026-01-12'), 'time'));
        self::assertCount(3, $this->progress($c, $order, 0, '2026-01-10', ''), 'The range needs both dates.');
        self::assertSame([], $this->progress($c, $order, 0, '2025-01-01', '2025-12-31'));
    }

    public function testASoftDeletedLearnerKeepsHerRowsWithoutAName(): void
    {
        $c = $this->classroom('epg_del');
        $this->conn()->executeStatement('UPDATE user SET active = -2 WHERE id = ?', [$c['bob']->getId()]);

        $rows = $this->progress($c, $this->gridOptions(order: ['time', 'ASC']));

        self::assertCount(3, $rows);
        self::assertNull($rows[1]['username']);
        self::assertSame('epg_del_ann', $rows[0]['username']);
    }

    public function testAnAnswerThatIsNotAChoiceHasNoTextAndReadsNo(): void
    {
        $c = $this->classroom('epg_free');
        $q = $this->question($c['alpha'], 'Write something', 'w', 2);
        $this->attempt($c['bob'], $c['course'], $c['session'], $c['alpha'], $q, 'a free text', '2026-01-18 10:00:00');

        $rows = $this->progress($c, $this->gridOptions([['question_id', 'eq', (string) $q]]));

        self::assertCount(1, $rows);
        self::assertNull($rows[0]['answer']);
        self::assertSame(get_lang('No'), $rows[0]['correct']);
        self::assertSame('Write something', $rows[0]['question'], 'The question text does not depend on the question having answers.');
    }

    #[DataProvider('operatorProvider')]
    public function testEveryGridOperator(string $field, string $operator, string $value, array $expectedTitles): void
    {
        $c = $this->classroom('epg_op');

        $rows = $this->progress($c, $this->gridOptions([[$field, $operator, $value]], order: ['time', 'ASC']));

        self::assertSame($expectedTitles, $this->column($rows, 'quiz_title'));
    }

    public static function operatorProvider(): iterable
    {
        yield 'eq' => ['quiz_title', 'eq', 'Beta quiz', ['Beta quiz']];

        yield 'ne' => ['quiz_title', 'ne', 'Beta quiz', ['Alpha quiz', 'Alpha quiz']];

        yield 'lt' => ['quiz_title', 'lt', 'Beta quiz', ['Alpha quiz', 'Alpha quiz']];

        yield 'le' => ['quiz_title', 'le', 'Beta quiz', ['Alpha quiz', 'Alpha quiz', 'Beta quiz']];

        yield 'gt' => ['quiz_title', 'gt', 'Alpha quiz', ['Beta quiz']];

        yield 'ge' => ['quiz_title', 'ge', 'Beta quiz', ['Beta quiz']];

        yield 'bw' => ['quiz_title', 'bw', 'Alp', ['Alpha quiz', 'Alpha quiz']];

        yield 'bn' => ['quiz_title', 'bn', 'Alp', ['Beta quiz']];

        yield 'ew' => ['quiz_title', 'ew', 'ta quiz', ['Beta quiz']];

        yield 'en' => ['quiz_title', 'en', 'ta quiz', ['Alpha quiz', 'Alpha quiz']];

        yield 'cn' => ['quiz_title', 'cn', 'lph', ['Alpha quiz', 'Alpha quiz']];

        yield 'nc' => ['quiz_title', 'nc', 'lph', ['Beta quiz']];

        yield 'in' => ['quiz_title', 'in', 'et', ['Beta quiz']];

        yield 'ni' => ['quiz_title', 'ni', 'et', ['Alpha quiz', 'Alpha quiz']];

        yield 'description' => ['description', 'eq', 'math', ['Beta quiz']];

        yield 'question' => ['question', 'cn', 'France', ['Alpha quiz', 'Alpha quiz']];

        yield 'session' => ['session', 'eq', 'epg_op_session', ['Alpha quiz', 'Alpha quiz', 'Beta quiz']];

        yield 'session other' => ['session', 'eq', 'no such session', []];

        yield 'firstname' => ['firstname', 'eq', 'Bob', ['Alpha quiz']];

        yield 'lastname' => ['lastname', 'eq', 'Zed', ['Alpha quiz', 'Beta quiz']];

        yield 'username' => ['username', 'eq', 'epg_op_bob', ['Alpha quiz']];

        yield 'time' => ['time', 'ge', '2026-01-11', ['Alpha quiz', 'Beta quiz']];
    }

    public function testTheGroupOperatorAndTheSearchRuleCombineLikeTheGrid(): void
    {
        $c = $this->classroom('epg_grp');
        $rules = [['firstname', 'eq', 'Bob'], ['quiz_title', 'eq', 'Beta quiz']];

        self::assertSame(['Alpha quiz', 'Beta quiz'], $this->column($this->progress($c, $this->gridOptions($rules, 'OR', null, ['time', 'ASC'])), 'quiz_title'));
        self::assertSame([], $this->progress($c, $this->gridOptions($rules, 'AND')));
        self::assertSame(['Beta quiz'], $this->column($this->progress($c, $this->gridOptions([['firstname', 'eq', 'Ann']], 'AND', ['quiz_title', 'eq', 'Beta quiz'])), 'quiz_title'), 'The single search rule is AND-ed.');
    }

    /**
     * @param list<string> $ascending the values of the column, once sorted ascending
     */
    #[DataProvider('sortProvider')]
    public function testSortColumnsAndDirection(string $column, string $valueKey, array $ascending): void
    {
        $c = $this->classroom('epg_sort');

        $values = fn (string $direction): array => $this->column(
            $this->progress($c, $this->gridOptions(order: [$column, $direction])),
            $valueKey
        );

        self::assertSame($ascending, $values('ASC'));
        self::assertSame(array_reverse($ascending), $values('DESC'));
    }

    public static function sortProvider(): iterable
    {
        yield 'time' => ['time', 'time', ['2026-01-10 10:00:00', '2026-01-11 11:00:00', '2026-01-12 12:00:00']];

        yield 'quiz_title' => ['quiz_title', 'quiz_title', ['Alpha quiz', 'Alpha quiz', 'Beta quiz']];

        yield 'exercise_id' => ['exercise_id', 'quiz_title', ['Alpha quiz', 'Alpha quiz', 'Beta quiz']];

        yield 'lastname' => ['lastname', 'lastname', ['Yan', 'Zed', 'Zed']];

        yield 'firstname' => ['firstname', 'firstname', ['Ann', 'Ann', 'Bob']];

        yield 'username' => ['username', 'username', ['epg_sort_ann', 'epg_sort_ann', 'epg_sort_bob']];

        yield 'question' => ['question', 'question', ['Capital of France?', 'Capital of France?', 'Two plus two?']];

        yield 'description' => ['description', 'description', ['geo', 'geo', 'math']];
    }

    public function testAnUnknownSortColumnFallsBackToTheQuizTitleAndABadDirectionToAscending(): void
    {
        $c = $this->classroom('epg_fb');
        // The earliest attempt is the one of the last quiz title: sorting by time would put it first.
        $q = $this->question($c['beta'], 'Early?', 'e', 2);
        $a = $this->answer($q, 'E', 1);
        $this->attempt($c['ann'], $c['course'], $c['session'], $c['beta'], $q, $a, '2025-12-31 08:00:00');

        $titles = $this->column($this->progress($c, $this->gridOptions(order: ['correct', 'sideways'])), 'quiz_title');

        self::assertSame(['Alpha quiz', 'Alpha quiz', 'Beta quiz', 'Beta quiz'], $titles);
        $titles = $this->column($this->progress($c, $this->gridOptions(order: ['quiz_title', 'DESC'])), 'quiz_title');
        self::assertSame(['Beta quiz', 'Beta quiz', 'Alpha quiz', 'Alpha quiz'], $titles);
    }

    public function testTheExerciseIdSortFollowsTheQuizAndNotItsTitle(): void
    {
        $c = $this->classroom('epg_exsort');
        // Created last, first by title.
        $aardvark = $this->quiz($c['course'], 'Aardvark quiz', [$c['session']]);
        $q = $this->question($aardvark, 'Last?', 'l');
        $a = $this->answer($q, 'L', 1);
        $this->attempt($c['ann'], $c['course'], $c['session'], $aardvark, $q, $a, '2026-01-30 10:00:00');

        $titles = $this->column($this->progress($c, $this->gridOptions(order: ['exercise_id', 'ASC'])), 'quiz_title');

        self::assertSame(['Aardvark quiz', 'Alpha quiz', 'Alpha quiz', 'Beta quiz'], $this->column($this->progress($c, $this->gridOptions(order: ['quiz_title', 'ASC'])), 'quiz_title'));
        self::assertSame(['Alpha quiz', 'Alpha quiz', 'Beta quiz', 'Aardvark quiz'], $titles, 'In the order the quizzes were created.');
    }

    public function testPagingIsClampedAndAppliedToTheSortedRows(): void
    {
        $c = $this->classroom('epg_page');

        $page = fn (int $start, int $count): array => $this->column(
            $this->progress($c, $this->gridOptions(order: ['time', 'ASC'], limit: [$start, $count])),
            'time'
        );

        self::assertSame(['2026-01-10 10:00:00', '2026-01-11 11:00:00'], $page(0, 2));
        self::assertSame(['2026-01-12 12:00:00'], $page(2, 2));
        self::assertSame([], $page(3, 2));
        self::assertSame(['2026-01-10 10:00:00'], $page(-5, 1), 'A negative offset is 0.');
        self::assertSame([], $page(0, -1), 'A negative count is 0.');
    }

    /**
     * The classroom plus a second course of the session with one quiz ("Gamma quiz"), attempted on 2026-01-11 11:30
     * and, for its second row, on 2026-01-13 13:00: the rows of the two courses interleave when sorted by time.
     *
     * @return array<string, mixed>
     */
    private function twoCourses(string $tag): array
    {
        $c = $this->classroom($tag);
        $course2 = $this->createCourse($tag.'_course2');
        $this->sessionCourse($c['session'], $course2);
        $quiz2 = $this->quiz($course2, 'Gamma quiz', [$c['session']]);
        $q3 = $this->question($quiz2, 'Colour of the sky?', 'sky');
        $blue = $this->answer($q3, 'Blue', 1);
        $this->attempt($c['ann'], $course2, $c['session'], $quiz2, $q3, $blue, '2026-01-11 11:30:00');
        $this->attempt($c['bob'], $course2, $c['session'], $quiz2, $q3, $blue, '2026-01-13 13:00:00');

        return $c;
    }

    public function testTheOrderAndThePageApplyToTheRowsOfAllTheCoursesMerged(): void
    {
        $c = $this->twoCourses('epg_merge');
        $page = fn (array $options): array => $this->column(
            Tracking::get_exercise_progress($c['session']->getId(), 0, 0, null, null, $options),
            'time'
        );

        $all = [
            '2026-01-10 10:00:00',
            '2026-01-11 11:00:00',
            '2026-01-11 11:30:00',
            '2026-01-12 12:00:00',
            '2026-01-13 13:00:00',
        ];
        self::assertSame($all, $page($this->gridOptions(order: ['time', 'ASC'])), 'sorted across the courses');
        self::assertSame(array_reverse($all), $page($this->gridOptions(order: ['time', 'DESC'])));
        self::assertSame(['2026-01-11 11:00:00', '2026-01-11 11:30:00'], $page($this->gridOptions(order: ['time', 'ASC'], limit: [1, 2])), 'a page spans the courses');
        self::assertSame(['2026-01-13 13:00:00', '2026-01-12 12:00:00'], $page($this->gridOptions(order: ['time', 'DESC'], limit: [0, 2])));
        self::assertSame(['2026-01-13 13:00:00'], $page($this->gridOptions(order: ['time', 'ASC'], limit: [4, 10])));
        self::assertSame([], $page($this->gridOptions(order: ['time', 'ASC'], limit: [5, 10])));
        self::assertCount(5, $page($this->gridOptions(order: ['time', 'ASC'])), 'the count of model.ajax.php (no limit) is the total of the pages');
    }

    public function testTheMergedOrderFollowsTheColumnAndFallsBackToTheQuizTitle(): void
    {
        $c = $this->twoCourses('epg_mergecol');
        $titles = fn (array $order): array => $this->column(
            Tracking::get_exercise_progress($c['session']->getId(), 0, 0, null, null, $this->gridOptions(order: $order)),
            'quiz_title'
        );

        self::assertSame(['Alpha quiz', 'Alpha quiz', 'Beta quiz', 'Gamma quiz', 'Gamma quiz'], $titles(['quiz_title', 'ASC']));
        self::assertSame(['Gamma quiz', 'Gamma quiz', 'Beta quiz', 'Alpha quiz', 'Alpha quiz'], $titles(['quiz_title', 'DESC']));
        self::assertSame(['Alpha quiz', 'Alpha quiz', 'Beta quiz', 'Gamma quiz', 'Gamma quiz'], $titles(['correct', 'sideways']), 'unknown column: quiz title, bad direction: ascending');

        $lastnames = $this->column(
            Tracking::get_exercise_progress($c['session']->getId(), 0, 0, null, null, $this->gridOptions(order: ['lastname', 'ASC'])),
            'lastname'
        );
        self::assertSame(['Yan', 'Yan', 'Zed', 'Zed', 'Zed'], $lastnames);

        $ids = $this->column(
            Tracking::get_exercise_progress($c['session']->getId(), 0, 0, null, null, $this->gridOptions(order: ['question_id', 'DESC'])),
            'question_id'
        );
        $sorted = $ids;
        rsort($sorted, SORT_NUMERIC);
        self::assertSame($sorted, $ids, 'numeric columns sort as numbers');
    }

    public function testPagingSkipsTheQuizzesThatAreNotVisibleInsteadOfShorteningThePage(): void
    {
        $c = $this->classroom('epg_pagevis');
        $hidden = $this->quiz($c['course'], 'Hidden quiz', [$c['session']], ResourceLink::VISIBILITY_DRAFT);
        $q = $this->question($hidden, 'Hidden?', 'h');
        $a = $this->answer($q, 'Yes', 1);
        $this->attempt($c['ann'], $c['course'], $c['session'], $hidden, $q, $a, '2026-01-09 09:00:00');

        $rows = $this->progress($c, $this->gridOptions(order: ['time', 'ASC'], limit: [0, 2]));

        self::assertSame(['2026-01-10 10:00:00', '2026-01-11 11:00:00'], $this->column($rows, 'time'), 'the hidden attempt does not use a place of the page');
    }

    public function testAFreeFormSqlFragmentIsRefused(): void
    {
        $c = $this->classroom('epg_sql');

        foreach (['where' => '1 = 1', 'order' => 'time', 'limit' => '0, 5'] as $key => $value) {
            try {
                $this->progress($c, [$key => $value]);
                self::fail('A free-form "'.$key.'" must be refused.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testARuleOnAColumnOutsideTheGridIsRefusedAndAValueIsNeverSql(): void
    {
        $c = $this->classroom('epg_inj');

        try {
            $this->progress($c, $this->gridOptions([['password', 'eq', 'x']]));
            self::fail('A column that is not one of the grid must be refused.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        self::assertSame([], $this->progress($c, $this->gridOptions([['quiz_title', 'eq', "x' OR '1'='1"]])), 'The value is bound, not interpolated.');
        self::assertCount(3, $this->progress($c));
    }

    public function testAttemptsOfAnotherSessionOfTheSameCourseAreNotMixedIn(): void
    {
        $c = $this->classroom('epg_iso');
        $other = $this->createSession('epg_iso_other');
        $this->sessionCourse($other, $c['course']);
        $this->quiz($c['course'], 'Other session quiz', [$other]);
        $this->attempt($c['ann'], $c['course'], $other, $c['alpha'], $c['q1'], $c['paris'], '2026-01-25 10:00:00');

        self::assertCount(3, $this->progress($c));
    }
}
